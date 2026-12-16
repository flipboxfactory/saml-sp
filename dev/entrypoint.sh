#!/usr/bin/env bash
# Builds a fresh Craft 6 site with saml-sp on every container start, then serves it.
set -euo pipefail

log() { echo "[sandbox] $*"; }

# Container restart (not dev/up): the site already exists, just serve it
if [ -f /app/artisan ] && [ -f /runtime/sandbox.json ]; then
    exec apache2-foreground
fi

rm -f /runtime/sandbox.json

log "Creating Craft project"
# --no-scripts: the starter's post-create script runs the interactive installer. --no-install: dependencies are
# resolved once, below, with saml-sp and the Craft beta constraint in place.
composer create-project "craftcms/craft:^6.0.0-beta.1" /app --no-interaction --no-scripts --no-install --quiet

cd /app
# What the starter's post-create script does, minus the installer
mv composer.json.default composer.json
cat > .env <<ENV
APP_NAME="saml-sp sandbox"
APP_ENV=local
APP_KEY=
APP_DEBUG=true
APP_URL=${SANDBOX_URL}
ALLOW_ADMIN_CHANGES=true
ALLOW_UPDATES=false
DISALLOW_ROBOTS=true
LOG_CHANNEL=stderr
LOG_LEVEL=debug
DB_CONNECTION=mysql
DB_HOST=db
DB_PORT=3306
DB_DATABASE=craft
DB_USERNAME=root
DB_PASSWORD=root
SESSION_DRIVER=file
CACHE_STORE=file
QUEUE_CONNECTION=sync
MAIL_MAILER=log
ENV
composer config allow-plugins.craftcms/plugin-installer true

# saml-sp always comes from the working copy (symlinked, so edits are live)
composer config repositories.saml-sp '{"type":"path","url":"/plugins/saml-sp","options":{"symlink":true}}'
if [ "${LOCAL_DEPS}" = "1" ]; then
    log "Using local saml-core and keychain checkouts"
    [ -f /siblings/saml-core/composer.json ] && [ -f /siblings/keychain/composer.json ] \
        || { log "LOCAL_DEPS=1 needs saml-core and keychain next to saml-sp (or set SIBLINGS_DIR)"; exit 1; }
    composer config repositories.saml-core '{"type":"path","url":"/siblings/saml-core","options":{"symlink":true}}'
    composer config repositories.keychain '{"type":"path","url":"/siblings/keychain","options":{"symlink":true}}'
fi

# Sandbox artisan commands, login hooks and template globals (dev/sandbox/SandboxServiceProvider.php)
cat > bootstrap/providers.php <<'PHP'
<?php

require_once '/sandbox/SandboxServiceProvider.php';

return [
    App\Providers\AppServiceProvider::class,
    Sandbox\SandboxServiceProvider::class,
];
PHP

# Plugin settings; dev/idp-login --test-groups writes temporary overrides to /runtime/saml-sp.overrides.json
cat > config/craft/saml-sp.php <<'PHP'
<?php
$overrides = is_file('/runtime/saml-sp.overrides.json')
    ? json_decode((string) file_get_contents('/runtime/saml-sp.overrides.json'), true)
    : [];
return array_merge(['entityId' => env('APP_URL')], $overrides['settings'] ?? []);
PHP
cp -R /sandbox-templates/. resources/views/

log "Installing Craft and saml-sp packages"
# Until GA the starter's craftcms/cms ^6.0.0 resolves to 6.x-dev. (6.0.0-beta.2 pins twig/twig ~3.30.0, which
# Composer blocks for security advisories.)
composer require --no-update --no-interaction "flipboxfactory/saml-sp:*@dev"
# Scripts run after key:generate, which needs vendor/
if ! composer update --no-interaction --no-progress --no-scripts >/tmp/composer.log 2>&1 \
    || ! composer show flipboxfactory/saml-sp >/dev/null 2>&1; then
    cat /tmp/composer.log
    log "saml-sp failed to install (Composer output above)"
    exit 1
fi
php artisan key:generate --force --no-interaction >/dev/null
composer run-script post-autoload-dump --no-interaction >/dev/null
for p in craftcms/cms flipboxfactory/saml-sp flipboxfactory/saml-core flipboxfactory/keychain simplesamlphp/saml2; do
    printf '[sandbox]   %-28s %s\n' "$p" "$(composer show "$p" | sed -n 's/^versions : \* //p') $(composer show "$p" | sed -n 's/^dist *: \[path\] \([^ ]*\).*/(local: \1)/p' | head -1)"
done

log "Installing Craft"
php artisan craft:install --no-interaction \
    --username=admin --password=password --email=admin@example.com \
    --siteName="saml-sp sandbox" --siteUrl="${SANDBOX_URL}" --language=en-US --timezone=UTC
php artisan craft:plugin:install keychain --no-interaction
php artisan craft:plugin:install saml-sp --no-interaction

log "Configuring SP and IdP"
php artisan sandbox:setup /runtime/idp-metadata.xml /runtime/sandbox.json --no-interaction

chown -R www-data:www-data storage bootstrap/cache public/cpresources config
log "Ready at ${SANDBOX_URL}"
exec apache2-foreground
