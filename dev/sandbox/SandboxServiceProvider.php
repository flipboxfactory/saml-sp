<?php

/**
 * Sandbox only: setup commands, login hooks and template globals for the saml-sp sandbox. Not part of the plugin.
 *
 *   php artisan sandbox:setup <idp-metadata.xml> <output.json>
 *   php artisan sandbox:set-groups <email> [handle,handle]   (used by dev/idp-login --test-groups)
 *   php artisan sandbox:groups <email>
 *
 * Login hooks do nothing unless /runtime/saml-sp.overrides.json has a "hooks" key:
 *   readGroupsBeforeSync  Load the user's (cached) groups before the user is synced, as another listener or plugin
 *                         might.
 *   assignDuringLogin     Group handles to add in UserTransformed with Users::assignUserToGroups(), without
 *                         $user->setGroups().
 */

namespace Sandbox;

use CraftCms\Cms\Edition;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Twig;
use CraftCms\Cms\Support\Facades\UserGroups;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Data\UserGroup;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\View\TemplateMode;
use flipbox\keychain\KeyChain;
use flipbox\saml\sp\events\UserTransformed;
use flipbox\saml\sp\events\UserTransforming;
use flipbox\saml\sp\records\ProviderRecord;
use flipbox\saml\sp\Saml;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;

class SandboxServiceProvider extends ServiceProvider
{
    private const OVERRIDES = '/runtime/saml-sp.overrides.json';

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->registerCommands();
        }

        $this->registerHooks();

        // `saml` and `samlIdp` for resources/views/index.twig
        Twig::registerExtension(new class extends AbstractExtension implements GlobalsInterface
        {
            public function getGlobals(): array
            {
                $saml = Saml::getInstance();

                return [
                    'saml' => $saml,
                    'samlIdp' => $saml?->getProvider()->findByIdp()->where('enabled', true)->first(),
                ];
            }
        }, TemplateMode::Site);
    }

    private function registerCommands(): void
    {
        Artisan::command('sandbox:setup {idpMetadata} {output}', function (string $idpMetadata, string $output) {
            /** @var Command $this */
            // Solo allows a single user; SAML needs to create users and groups. Pro is free on localhost.
            Edition::set(Edition::Pro);

            $plugin = Saml::getInstance();
            $settings = $plugin->getSettings();
            $providers = $plugin->getProvider();

            // This site's SP, with a fresh signing/encryption key pair
            $sp = new ProviderRecord([
                'providerType' => ProviderRecord::TYPE_SP,
                'label' => 'Sandbox SP',
                'entityId' => $settings->getEntityId(),
                'enabled' => true,
            ]);
            $sp->generateUid();
            $sp->setKeychain(KeyChain::getInstance()->getService()->generateOpenssl([
                'pluginHandle' => $plugin->handle,
                'description' => 'Sandbox SP key pair',
            ]));
            $sp->setMetadataModel($plugin->getMetadata()->create($settings, $sp));
            $providers->save($sp);

            // The saml-tool IdP, from the metadata dev/up generated
            $idp = new ProviderRecord(['providerType' => ProviderRecord::TYPE_IDP, 'label' => 'saml-tool', 'enabled' => true]);
            $idp->generateUid();
            $idp->setMetadataXml((string) file_get_contents($idpMetadata));
            $idp->entityId = (string) $idp->getEntityId();
            $providers->save($idp);

            // Groups for testing group sync (send a "groups" attribute with these handles/names)
            $groupIds = [];
            foreach (['Editors' => 'editors', 'Reviewers' => 'reviewers'] as $name => $handle) {
                $group = new UserGroup(['name' => $name, 'handle' => $handle]);
                if (! UserGroups::saveGroup($group)) {
                    $this->error("Could not save group $handle: ".json_encode($group->errors()->toArray()));

                    return Command::FAILURE;
                }
                $groupIds[$handle] = (int) $group->id;
            }

            $base = rtrim((string) env('APP_URL'), '/');
            $info = [
                'siteUrl' => $base,
                'cpUrl' => Url::cpUrl(),
                'sp' => [
                    'uid' => $sp->uid,
                    'entityId' => $sp->entityId,
                    'acsUrl' => $sp->firstSpAcsService()?->getLocation(),
                    'metadataUrl' => $base.'/actions/saml-sp/metadata',
                ],
                'idp' => [
                    'uid' => $idp->uid,
                    'entityId' => $idp->entityId,
                    'loginRequestUrl' => $base.$idp->getLoginRequestPath(),
                    'logoutRequestUrl' => $base.$idp->getLogoutRequestPath(),
                ],
                'groups' => $groupIds,
            ];

            $json = json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
            file_put_contents(dirname($output).'/sp-metadata.xml', (string) $sp->metadata);
            // Written last: dev/up waits for this file
            file_put_contents($output, $json);
            $this->line($json);

            return Command::SUCCESS;
        })->purpose('Sandbox only: create the SP, the saml-tool IdP and test groups');

        // Creates the user (active) if needed and sets their groups to exactly these handles
        Artisan::command('sandbox:set-groups {email} {handles?}', function (string $email, ?string $handles = null) {
            /** @var Command $this */
            $user = User::find()->email($email)->status(null)->one();
            if (! $user) {
                $user = new User(['username' => $email, 'email' => $email, 'active' => true, 'pending' => false]);
                if (! Elements::saveElement($user, false)) {
                    $this->error("Could not create $email");

                    return Command::FAILURE;
                }
            }

            $ids = [];
            foreach (array_filter(explode(',', (string) $handles)) as $handle) {
                $group = UserGroups::getGroupByHandle($handle);
                if (! $group) {
                    $this->error("No group with handle $handle");

                    return Command::FAILURE;
                }
                $ids[] = (int) $group->id;
            }
            Users::assignUserToGroups((int) $user->id, $ids);

            return Command::SUCCESS;
        })->purpose('Sandbox only: set a user\'s groups');

        // Prints the user's stored group handles, sorted and comma-separated ("-" for none)
        Artisan::command('sandbox:groups {email}', function (string $email) {
            /** @var Command $this */
            $user = User::find()->email($email)->status(null)->one();
            $handles = $user
                ? UserGroups::getGroupsByUserId((int) $user->id)->map(fn (UserGroup $g) => $g->handle)->all()
                : [];
            sort($handles);
            $this->line($handles ? implode(',', $handles) : '-');

            return Command::SUCCESS;
        })->purpose('Sandbox only: print a user\'s groups');
    }

    private function registerHooks(): void
    {
        $hooks = is_file(self::OVERRIDES)
            ? (json_decode((string) file_get_contents(self::OVERRIDES), true)['hooks'] ?? [])
            : [];

        if (! empty($hooks['readGroupsBeforeSync'])) {
            Event::listen(UserTransforming::class, function (UserTransforming $event) {
                if ($event->user->id) {
                    $event->user->getGroups();
                }
            });
        }

        if (! empty($hooks['assignDuringLogin'])) {
            Event::listen(UserTransformed::class, function (UserTransformed $event) use ($hooks) {
                $id = (int) $event->user->id;
                $ids = UserGroups::getGroupsByUserId($id)->map(fn (UserGroup $g) => (int) $g->id)->all();
                foreach ($hooks['assignDuringLogin'] as $handle) {
                    $ids[] = UserGroups::getGroupByHandle($handle)?->id;
                }
                Users::assignUserToGroups($id, array_values(array_filter($ids)));
            });
        }
    }
}
