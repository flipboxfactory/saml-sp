# saml-sp sandbox

A throwaway Craft 6 site running saml-sp from this working copy, with [saml-tool](https://github.com/dsmrt/saml-tool) as the identity provider. Every `dev/up` starts from scratch; `dev/down` deletes everything.

## Requirements

- The Craft 6 line of saml-sp (`craft/6.0`). The Craft 5 sandbox lives on `master`.
- Docker
- [Bun](https://bun.sh) and a saml-tool checkout with an IdP cert/key in `certs/` (default `~/Code/dsmrt/saml-tool`; override with `SAML_TOOL_DIR`)

## Use

```bash
dev/up            # fresh site on http://localhost:8080 (admin / password)
dev/idp-login     # IdP-initiated login: saml-tool POSTs a signed Response in your browser
dev/down          # destroy containers, database and generated config
```

`dev/up` does the following:

1. Generates IdP metadata from saml-tool.
2. Builds a new Craft 6 project (PHP 8.5, `craftcms/cms` 6.x) with saml-sp installed from this checkout. The install is symlinked, so code edits apply immediately and you don't need to re-run `dev/up`.
3. Runs `php artisan sandbox:setup`, which creates the SP (with a fresh KeyChain key pair), the saml-tool IdP, and the `Editors`/`Reviewers` groups.
4. Writes `dev/.runtime/saml-tool.config.ts`, the Response config that `dev/idp-login` sends.

The home page shows who is logged in and their groups, plus SP-initiated login and logout links.

### SP-initiated login

```bash
# From the saml-sp root
(export SAML_RESPONSE_CONFIG="$PWD/dev/.runtime/saml-tool.config.ts"; cd ~/Code/dsmrt/saml-tool && bun run receiver)
```

Click **SP-initiated login** on http://localhost:8080. The receiver (http://localhost:3000) shows the AuthnRequest. Answer it from the receiver page, or reply with its ID and RelayState:

```bash
dev/idp-login --in-response-to <ID> -r <RelayState>
```

Without `SAML_RESPONSE_CONFIG`, the receiver answers with saml-tool's own `.saml-response-config.ts`, and saml-sp rejects it ("Identity Provider is not found").

### Trying other responses

`dev/idp-login` passes extra options to saml-tool's `send-response.ts`:

```bash
dev/idp-login --no-sign-assertion     # should be rejected
dev/idp-login --no-sign-response      # should be rejected
dev/idp-login -o xml                  # print the Response instead of sending it
```

For different users, groups or attributes, edit `dev/.runtime/saml-tool.config.ts`. `-n` changes only the NameID; Craft takes the email from the `email` attribute. Groups match by name or handle (`Editors`/`editors`).

### Group sync checks

```bash
dev/idp-login --test-groups
```

Runs `dev/test-groups.ts` against the running sandbox, without a browser. For each scenario it:

1. sets plugin settings and login hooks in `dev/.runtime/saml-sp.overrides.json`;
2. gives the config's user a starting set of groups;
3. POSTs a signed Response asserting `Editors`;
4. checks the user's stored groups.

It covers `syncGroups`/`mergeExistingGroups` combinations, default groups, and a group assigned during login after the user's groups were cached. The overrides file is deleted afterwards. Sandboxes created before this was added need `dev/up` again.

## Options

| Variable | Default | |
|---|---|---|
| `SANDBOX_PORT` | `8080` | Site port |
| `LOCAL_DEPS` | `0` | `1` installs saml-core and keychain from the sibling checkouts instead of Packagist |
| `SIBLINGS_DIR` | `..` of this repo | Directory containing the `saml-core` and `keychain` checkouts |
| `SAML_TOOL_DIR` | `~/Code/dsmrt/saml-tool` | saml-tool checkout |
| `IDP_URL` | `http://localhost:3000` | saml-tool base URL used in the IdP metadata |

Example: `LOCAL_DEPS=1 dev/up`.

## Notes

- **Sandbox only.** The admin password and edition switch (Pro, which is free on localhost) are deliberately insecure. The `sandbox:*` artisan commands, login hooks and home page globals are in `dev/sandbox/SandboxServiceProvider.php`, which is not part of the plugin.
- **Settings.** Plugin settings come from the project's `config/craft/saml-sp.php`, which `--test-groups` overrides per scenario.
- **Composer.** saml2 4.19.x needs `webmozart/assert ^1.9`, so the sandbox resolves all dependencies together in one `composer update`. Until GA, Craft resolves to `6.x-dev`: `6.0.0-beta.2` pins `twig/twig ~3.30.0`, which Composer blocks for security advisories.
- **Logs and shell.** `docker compose -f dev/compose.yaml logs -f web` shows the logs, and `docker compose -f dev/compose.yaml exec web bash` opens a shell; the Craft project is at `/app` (`php artisan …`).
