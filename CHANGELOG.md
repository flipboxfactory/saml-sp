# Release Notes for SAML SP

## Unreleased

### Fixed
- Saving an IdP provider now rejects an attribute mapping whose Craft User Property isn't offered in the list (a native property or a custom field in the user field layout), and names the unsupported values. A provider saved with a site that doesn't exist shows an error instead of stopping with debug output. Requires `flipboxfactory/saml-core` ^5.0.14 ([saml-sp#283](https://github.com/flipboxfactory/saml-sp/issues/283)).

## 5.3.1 - 2026-12-30

### Fixed
- Attribute mappings can no longer set protected user properties such as `admin`, `suspended`, `locked`, `id` or `newPassword`. A mapping, from an IdP's **Mapping** or from `responseAttributeMap`, may only target a custom field or `username`, `email`, `firstName`, `lastName` or `fullName`. Other mappings are ignored and logged as a warning. Sites that map to another native property on purpose should switch to a callable in `responseAttributeMap`. See [Settings](https://saml-sp.flipboxfactory.com/configure/settings.html#attribute-mapping) ([saml-sp#283](https://github.com/flipboxfactory/saml-sp/issues/283)).

## 5.3.0 - 2026-12-16

### Added
- Assertion replay protection: each SAML assertion can only be used once, even after logout or in another browser. Used assertions are kept in a new `saml_sp_consumed_assertions` table until they expire, and Craft's garbage collection removes them after that. See [Settings](https://saml-sp.flipboxfactory.com/configure/settings.html#single-use-assertions).

### Changed
- Assertions must have an expiry: `NotOnOrAfter` on `Conditions`, or on every `SubjectConfirmationData`. Logins from an IdP that sends neither now fail with "SAML assertion requires NotOnOrAfter". Check your IdP's assertions before upgrading. See [Settings](https://saml-sp.flipboxfactory.com/configure/settings.html#single-use-assertions).
- `flipbox\saml\sp\validators\Assertion` takes an optional `Replay`. `Response` shares one and consumes it once the whole Response is valid. Code that uses `Assertion` without one gets a deprecation warning, and each valid assertion is consumed as soon as it validates.

## 5.2.10 - 2026-11-20

### Fixed
- Logins from Microsoft Entra ID no longer fail with "not a valid audience" when the Entity ID is the app's bare application ID (GUID). Entra sends the audience as `spn:<application ID>`, which is now accepted alongside the Entity ID ([saml-sp#272](https://github.com/flipboxfactory/saml-sp/issues/272)).

### Added
- `allowedAudiences` setting (default `[]`): extra exact values accepted in an assertion's `AudienceRestriction`, for IdPs that send an audience other than the Entity ID. See [Settings](https://saml-sp.flipboxfactory.com/configure/settings.html#audience).

## 5.2.9 - 2026-11-19

### Fixed
- SP-initiated logins started on a host other than the ACS URL's (such as a separate control panel domain, or www vs. the bare domain) no longer fail with "The Response InResponseTo does not match an outstanding AuthnRequest from this browser" when the browser already has a session on the ACS host. The login request now redirects to the ACS host before sending the AuthnRequest, keeping the return URL ([saml-sp#266](https://github.com/flipboxfactory/saml-sp/issues/266)).

## 5.2.8 - 2026-11-18 [CRITICAL]

Security release. Update REQUIRED. Craft 4 sites: the same fixes are in 4.3.3.

### Fixed
- [GHSA-mm3h-q67x-4779](https://github.com/flipboxfactory/saml-sp/security/advisories/GHSA-mm3h-q67x-4779) (high): login Responses were accepted without checking the assertion's `AudienceRestriction` or the Response's `InResponseTo`, and RelayState could redirect users off-site.
  - An assertion the IdP issued for another service provider could log a user in when its `SubjectConfirmationData` had no `Recipient`, or when both service providers share an ACS URL. Assertions must now be audience-restricted to this site's Entity ID; one with no `AudienceRestriction` is rejected.
  - A captured Response could be replayed, and a Response from one login could be used in another browser. A Response (or `SubjectConfirmationData`) with `InResponseTo` must now answer an AuthnRequest from this site, sent within the last hour, from the same browser session when its cookie is present, and each one can be used only once.
  - After login, users were redirected to any URL in `RelayState`, an unsigned form field, which allowed phishing via links like `/actions/saml-sp/login/request?RelayState=https://evil.example`. RelayState is now only followed to a path or a URL on this site's hosts; anything else goes to Craft's default post-login URL.

### Added
- `allowIdpInitiatedLogin` setting (default `true`). Set it to `false` to reject unsolicited (IdP-initiated) Responses.
- `allowedRedirectHosts` setting (default `[]`): extra hosts RelayState may redirect to, for frontends on a different domain from Craft.

### Changed
- Assertions without an `AudienceRestriction` for this site are rejected. If logins fail with "not a valid audience" or "no AudienceRestriction": set the IdP's audience to this site's Entity ID. See [Settings](https://saml-sp.flipboxfactory.com/configure/settings.html#audience).
- `flipbox\saml\sp\validators\Response` and `Assertion` now reject any `InResponseTo` not issued through `LoginController::actionRequest`. Code that validates solicited Responses directly must record each AuthnRequest with `flipbox\saml\sp\validators\InResponseTo::remember()`.
- RelayState redirects to other domains are ignored. Sites whose frontend is on another domain must list its hosts in `allowedRedirectHosts`. See [Settings](https://saml-sp.flipboxfactory.com/configure/settings.html#redirect-after-login).

## 5.2.7 - 2026-11-18

### Fixed
- Saving the plugin settings page no longer removes the plugin's other settings from project config on Craft 5.8.22+. Settings such as `enableUsers`, `createUser` and `syncGroups` went back to their defaults when the page was saved ([saml-sp#262](https://github.com/flipboxfactory/saml-sp/issues/262)). Requires `flipboxfactory/saml-core` ^5.0.13.

## 5.2.6 - 2026-11-07

### Security
- Requires `flipboxfactory/keychain` ^5.0.3 to fix [GHSA-346v-p9mw-hc87](https://github.com/flipboxfactory/keychain/security/advisories/GHSA-346v-p9mw-hc87). Earlier KeyChain versions stored the private key of key pairs created with "bring your own key" unencrypted in the `keychain.settings` column, even with "Encrypt at Rest" on, and showed decrypted private keys on the key pair edit page. KeyChain 5.0.3 removes the stored copies on update and hides private keys behind a password-confirmed **Reveal** button. If you used a pasted (BYOK) key pair, consider rotating it: database backups made before the update may contain the plaintext key.

### Changed
- Requires `flipboxfactory/saml-core` ^5.0.12, whose control panel pages use Craft's own markup and styles.

## 5.2.5 - 2026-11-07

### Fixed
- With `mergeExistingGroups` on (the default), group sync now merges with the user's stored groups, not just the groups cached on the user element. Previously, if the user's groups had already been loaded earlier in the login (e.g. by another listener or plugin), groups assigned after that without `setGroups()` (e.g. by `Users::assignUserToGroups()` in `Login::EVENT_AFTER_RESPONSE_TO_USER`) were removed. Default group assignment uses the same list.

### Changed
- `UserGroupAssign::$existingGroups` now holds the user's stored groups plus any set on the element but not saved yet, instead of only `$user->getGroups()`.

## 5.2.4 - 2026-11-07

### Fixed
- With `syncGroups` set to `false`, logins no longer remove a user's groups. Previously, if `mergeExistingGroups` was also `false`, every SAML login removed all of the user's groups except `defaultGroupAssignments`, including groups assigned earlier in the same login (e.g. in `Login::EVENT_AFTER_RESPONSE_TO_USER`). `UserGroups::EVENT_BEFORE_USER_GROUP_ASSIGN` still fires and can change the assignment.

## 5.2.3 - 2026-11-07

### Fixed
- SSO login now runs Craft's own login checks (`craft\helpers\User::getAuthStatus()`, as Craft's built-in SSO does) and refuses users who are locked out, suspended, pending or inactive, or who lack control panel or offline access where the request needs it. Previously the login step reactivated any non-active user itself.
- Locked-out users are no longer signed in while their lockout is active. `UserHelper::isUserLocked()` now reads Craft 5's `locked` flag (Craft 5 never reports a `locked` status, so it always returned false).

### Changed
- New users created at login (`createUser`) are created active, instead of being activated by the login step afterwards.
- Reactivating existing users is handled only by the `enableUsers` setting. `UserHelper::enableUser()` no longer clears a lockout on a user who is otherwise active.

## 5.2.2 - 2026-11-07

### Fixed
- SSO and SLO endpoints now also respond on control panel requests, so SAML login works for headless installs and control panels on their own domain (`baseCpUrl` without a `cpTrigger`). Previously they returned 404 there. Thanks to @kabel ([#233](https://github.com/flipboxfactory/saml-sp/pull/233)).

## 5.2.1 - 2026-11-07

### Fixed
- On PostgreSQL, matching the NameID to an existing user's username or email is now case-insensitive, like Craft. Before, an IdP sending different casing (e.g. Azure AD sending `Jane.Doe@example.com` for `jane.doe@example.com`) created a duplicate user and failed with `Email "…" has already been taken.` ([#242](https://github.com/flipboxfactory/saml-sp/issues/242))

### Changed
- If more than one user matches the NameID, a user whose username or email matches exactly is used; otherwise the login is now rejected ("Multiple users match this login.") instead of picking one arbitrarily. The matching user IDs are logged.

## 5.2.0 - 2026-11-07

### Added
- `requireSsoLogin` setting: only allow sign-in through SAML. Craft password and passkey sign-in is rejected for every user, and the control panel login page and the session-expired and identity modals show only the IdP buttons ([#52](https://github.com/flipboxfactory/saml-sp/issues/52)).

## 5.1.4 - 2026-11-07 [CRITICAL]

Security release. Update REQUIRED. Run `composer update flipboxfactory/saml-sp -W` (see the Upgrading notes under Changed).

### Fixed
- Requires `flipboxfactory/saml-core` ^5.0.11, which moves `simplesamlphp/saml2` to 4.19.4 and `robrichards/xmlseclibs` to 3.1.5. Fixes:
  - [GHSA-6vhm-xfmv-94pj](https://github.com/simplesamlphp/saml2/security/advisories/GHSA-6vhm-xfmv-94pj) (high): unauthenticated denial of service; a small compressed HTTP-Redirect message could exhaust PHP memory.
  - [GHSA-5cjr-mxj5-wmrx](https://github.com/advisories/GHSA-5cjr-mxj5-wmrx) / CVE-2026-49289 (high): denial of service via XPath Transform.
  - [GHSA-6929-8p9f-26jx](https://github.com/advisories/GHSA-6929-8p9f-26jx) / CVE-2026-49283 (high): HTTP-Artifact cross-IdP authentication bypass.
  - [GHSA-4v26-v6cg-g6f9](https://github.com/advisories/GHSA-4v26-v6cg-g6f9) / CVE-2026-32313 (high): xmlseclibs did not validate the AES-GCM authentication tag on encrypted assertions.
  - [GHSA-c4cc-x928-vjw9](https://github.com/advisories/GHSA-c4cc-x928-vjw9) / CVE-2025-66578 (medium): xmlseclibs canonicalization error could bypass digest/signature validation.
  - saml-core now enforces decryption algorithm blacklists that were previously ignored.
- Requires Craft CMS ^5.10.8, so saml-sp no longer installs alongside Craft releases with published advisories, including:
  - [GHSA-wg23-69c2-gjc8](https://github.com/advisories/GHSA-wg23-69c2-gjc8) (critical): passkey login accepted replayed WebAuthn assertions.
  - [GHSA-p8x7-9vfw-p7vc](https://github.com/advisories/GHSA-p8x7-9vfw-p7vc) (high): arbitrary user password reset leading to admin account takeover.
  - [GHSA-265m-7826-wjqm](https://github.com/advisories/GHSA-265m-7826-wjqm) / CVE-2026-72778 and [GHSA-f5wm-88jv-g5hx](https://github.com/advisories/GHSA-f5wm-88jv-g5hx) / CVE-2026-72781 (high): authenticated remote code execution.
  - [GHSA-v64r-7wg9-23pr](https://github.com/advisories/GHSA-v64r-7wg9-23pr) / CVE-2025-68456 (high): unauthenticated database backup.
  - [GHSA-f3gw-9ww9-jmc3](https://github.com/advisories/GHSA-f3gw-9ww9-jmc3) / CVE-2025-32432 (critical): remote code execution.
- saml-sp 5.1.3 and earlier could resolve to saml-core 5.0.10 with saml2 4.20.x on `composer update`, which fails to install (blocked Composer plugin) or breaks SAML at runtime. 5.1.4 prevents that combination.

### Changed
- Requires `flipboxfactory/keychain` ^5.0.1 directly (previously only through saml-core).
- Upgrading: update Craft CMS to 5.10.8 or later first if you're on an older 5.x release.
- Upgrading: saml2 4.19.x needs `webmozart/assert` 1.x, while recent Craft projects lock 2.x. If Composer reports a `webmozart/assert` conflict, add `-W`: `composer update flipboxfactory/saml-sp -W`.

### Added
- Test suite with 97% line coverage, coding standards (craftcms/ecs) and static analysis (craftcms/phpstan) in CI
- Merging a version bump to master now tags and publishes the GitHub release automatically

## 5.1.3 - 2025-01-29

### Fixed
- admin login screen buttons kicking off sso

## 5.1.2 - 2024-12-03 [CRITICAL]

### Fixed
- SECURITY PATCH with saml-core/saml2 dependencies. Update REQUIRED! More info can be found here: https://github.com/simplesamlphp/saml2/security/advisories/GHSA-pxm4-r5ph-q2m2#event-375127

## 5.1.1
### Feature
- Allow to modify UserQuery in getByUsernameOrEmail (#216)

## 5.0.0 - 2024-04-17

### Fixed
- Craft 5.0 compatibility

## 4.1.1 - 2024-02-10

### Feature
- Add `samlSpLogoutUrl` for easier logout url generation

## 4.1.0 - 2024-02-10

### Fixed
- Fixing issue with multi-site linking for the external id field

## 4.0.7 - 2023-11-29

### Fixed
- bumping saml-core to use pinned psr/log at 1.1.4

## 4.0.6.1 - 2023-11-28

### Fixed
- revert: issue with logger interface compatibility #197

## 4.0.6 - 2023-11-28

### Fixed
- issue with logger interface compatibility #197

## 4.0.5 - 2022-12-15

### Fixed
- issue with ui https://github.com/flipboxfactory/saml-sp/issues/182

## 4.0.4 - 2022-11-09

### Fixed
- issue with craft version being off compared to the composer version 🤪. fixes #179

## 4.0.3 - 2022-09-29

### Fixed
- issue with custom attributes not being picked up by the validation #177

## 4.0.2 - 2022-09-01

### Fixed
- excluding disabled IdPs in login controller findByEntityId() closing #175

## 4.0.1 2022-08-11

### Fixed
- issues with 4.0 typing matching craft parent classes (saml-core)

## 4.0.0 2022-06-18

### Fixed
- Craft 4.0 support

## 2.7.4 - 2022-05-31

### Fixed
- issue with using the default settings for entity id instead of the provider entity id, closing #171

## 2.7.5 - 2022-09-01

### Fixed
- excluding disabled IdPs in login controller findByEntityId() closing #175

## 2.7.3 - 2021-10-27

### Fixed
- updated saml-core: When "This site has it's own base URL" isn't checked but the site is selected. ref: https://github.com/flipboxfactory/saml-sp/issues/139

## 2.7.2 - 2021-10-04

### Fixed
- fixed missing config being passed to the validator for controls on assertions being signed (thanks @lindseydiloreto for catching this and PR). Ref: https://github.com/flipboxfactory/saml-sp/issues/126

## 2.7.1 - 2021-10-01
> {warning} Encrypted Assertions are now set to be decrypted before events may interact with them. If you currently decrypt assertions in an custom event, verify the assertion is an instance of `\SAML2\EncryptedAssertion` before decryption.

### Added
- Event `\flipbox\saml\sp\events\UserGroupAssign` and `\flipbox\saml\sp\services\login\UserGroups::EVENT_BEFORE_USER_GROUP_ASSIGN` manipulate groups to be assigned before assignment #133
- Config (which can be added in `config/saml-sp.php`) `mergeExistingGroups` to opt-in to merging groups if desired. Default is true, the groups will be merged. #133

### Changed
- Add decrypted assertions to Response after assertions are initially decrypted. See above warning.

## 2.7.0 - 2021-09-13 [CRITICAL]
> {warning} Setting have been added to improve security (requireResponseToBeSigned and requireAssertionToBeSigned). It's recommend to update ASAP and leave these enabled. Test login before deploying.

### Fixed
- Adding controls to require Response and assertions to be signed. Ref: https://github.com/flipboxfactory/saml-sp/issues/126

### Added
- `\flipbox\saml\sp\validators\Response`
- `\flipbox\saml\sp\validators\Assertion`
- `\flipbox\saml\sp\validators\SignedElement`
- `\flipbox\saml\sp\models\Settings::$requireResponseToBeSigned`
- `\flipbox\saml\sp\models\Settings::$requireAssertionToBeSigned`

## 2.6.10 - 2021-09-02
### Fixed
- Fixing validation errors that don't throw exceptions: https://github.com/flipboxfactory/saml-sp/issues/126

## 2.6.9 - 2021-05-14
### Fixed
- Issue with clipboard (using navigator.clipboard with a fallback of the previous method) #113
- Disallow viewing to settings when allowAdminChanges is false #114

## 2.6.8 - 2021-04-13

### Fixed
- *Possible* issue with SP initiated SSO. Result from 2.6.7 controller changes.

## 2.6.7 - 2021-04-13

### Added
- Ability to be explicit with internal provider when passing a request url.
- docs updates

## 2.6.5 - 2021-03-11

### Fixed
- adding support for when there is not NameID sent and admin is using nameIDOverride.

## 2.6.4 - 2021-02-12

### Fixed
- Fixing migration issue with duplicate metadataOptions error.

## 2.6.3 - 2021-02-11

### Fixed
- Forcing core update for those updating to Craft CMS 3.6 (from a lower version).

## 2.6.2 - 2021-02-10

### Fixed
- Fixing latest login page.`dashboard` isn't a variable, it's the destination (string).

## 2.6.1 - 2021-01-28

### Fixed
- Updated login for Craft version 3.5.18 and greater.

## 2.6.0 - 2021-01-08

> {warning} Breaking changes: There are significant endpoint and metadata changes with this release. Please make sure you have a testing site and test this upgrade with your code when you apply this change.

### Added
- Better multisite support.
- EntityID is is now editible

## Changed
- Breaking change: Url formating from settings (if you are using the settings model for URLs, check this!)
- Breaking change: `flipbox\saml\core\services\Metadata::create` (moved to providers records)

## 2.5.3 - 2020-12-16
### Added
- Github Actions CICD! 🚀

## 2.5.2 - 2020-10-29
### Fixed
- Issue where SP and IdP plugin couldn't be installed on the same craft db due to table conflicts.

## 2.5.1 - 2020-10-01

### Fixed
- Issue with EntityID override (added in 2.5.0), fixing https://github.com/flipboxfactory/saml-sp/issues/84

## 2.5.0 - 2020-09-22
> {warning} Breaking changes

### Changed
- Breaking change: Changed `\flipbox\saml\sp\services\login\User::getByResponse` parameters.

### Added
- Added ability to set NameId Override per IdP provider in the backend.
- Added event for before user save, `\flipbox\saml\sp\services\login\User::EVENT_BEFORE_USER_SAVE`.

## 2.4.1 - 2020-08-31

### Fixed
- Missing event `EVENT_AFTER_RESPONSE_TO_USER`. Event was added back in.

## 2.4.0 - 2020-08-25

> {warning} Breaking changes: Changed `\flipbox\saml\sp\services\messages\AuthnRequest::EVENT_AFTER_MESSAGE_CREATED` event to use
new class `\flipbox\saml\sp\events\AuthnRequest` instead of `\yii\base\Event`

### Changed
- Changed the event object used from `\flipbox\saml\sp\services\messages\AuthnRequest::EVENT_AFTER_MESSAGE_CREATED` event to use
new class `\flipbox\saml\sp\events\AuthnRequest` instead of `\yii\base\Event`. AuthnRequest message is now in the `$message` property instead of `$data`.

## 2.3.1 - 2020-08-06

### Fixed
- Issue with constraint on the Provider Identity table when the user's NameID changes.

## 2.3.0 - 2020-08-05

> {warning} ** `autoCreateGroups` functionality has been removed. Automatic creation of user groups, has been removed. ** This is due to the project
>config changes in Craft CMS 3.5. Users are still assigned to a user group when the group
>match one existing within Craft. If a user group is not in Craft, the group is logged (as a warning)
>and no error is thrown.

> {warning} `responseAttributeMap` functionality has been removed. Please use the admin panel interface.

### Added
- Added `nameIdAttributeOverride` setting. This is a system level setting override allowing you to map a username
to a different assertion attribute, besides the NameID.

### Fixed
- Issue with the `createUser` setting which allowed the user to be created but not login.
The user will no longer be created.

### Removed / Deprecated
- The following settings have been deprecated while the functionality of the those
settings have been removed:
    - `mergeLocalUsers`
    - `autoCreateGroups`
    - `responseAttributeMap`

## 2.2.0 - 2020-07-14

### Added
- More unit testing!

### Changed
- Updated saml-core which upgraded the `simplesamlphp/saml2` library.
- `\flipbox\saml\sp\services\login\UserGroups::assignDefaultGroups` to a protected method
- `\flipbox\saml\sp\services\login\UserGroups::syncByAssertion` to a protected method
- `\flipbox\saml\sp\services\login\UserGroups::getDefaultGroups` to a protected method

### Removed
- `\flipbox\saml\sp\services\Login::login`

## 2.1.12 - 2020-07-10
### Fixed
- Issue with diabled provider (My Provider) being picked as own provider when there's an enabled and disable provider
with the same EntityId #68

## 2.1.11 - 2020-07-10
### Fixed
- Issue with `autoCreateGroups` plugin setting not doing what it's supposed to do. #65

## 2.1.10 - 2020-07-09
### Fixed
- Issue with saving groups with non-ascii conforming groups.

## 2.1.9 - 2020-05-18
### Added
- Adding Yii events to allow devs to modify RelayState

## 2.1.8 - 2020-05-15
### Added
- Adding setting to turn off base64 encoding of the RelayState: `encodeRelayState`.

## 2.1.7 - 2020-05-06
### Fixed
- Missed a spot with https://github.com/flipboxfactory/saml-sp/issues/57

## 2.1.6 - 2020-05-05
### Fixed
- Issue with missing Assertion Consumer Service URL: Fixing https://github.com/flipboxfactory/saml-sp/issues/58
- Issue CP panel presenting the SLO endpoint, fixing: https://github.com/flipboxfactory/saml-sp/issues/57

## 2.1.5 - 2020-03-12
### Fixed
- Fixed issue with Metadata URL not overwriting the metadata correctly via the control panel and cli.

### Added
- CLI command for listing all providers. See `./craft saml-sp/metadata`.

## 2.1.4 - 2020-03-05
### Fixed
- Fixed issue introduced in 2.1.3 Fixes: https://github.com/flipboxfactory/saml-sp/issues/53
- Fixed issue with attributes statements with one attribute (they'd be skipped over). Fixes: https://github.com/flipboxfactory/saml-sp/issues/54

## 2.1.3 - 2020-03-04
### Fixed
- Fixes issue with `GeneralConfig::headlessMode` by explicitly setting response to HTML. Fixes: https://github.com/flipboxfactory/saml-sp/issues/53
- Fixed issue with setting custom fields in Craft 3.4. Now using `setFieldValue`. Fixes: https://github.com/flipboxfactory/saml-sp/issues/53

## 2.1.2 - 2020-02-06
### Fixed
- Fixing issue with migration from 1.x to 2.x. Fixes: https://github.com/flipboxfactory/saml-sp/issues/51

## 2.1.1.2 - 2020-01-08
### Fixed
- Fixing issue with Craft 3.2 twig error within the editableTable

## 2.1.1.1 - 2020-01-08
### Fixed
- Fixing table name for craft installs with prefixes.

## 2.1.1 - 2020-01-08
### Fixed
- Fixing issue with postgres uid - https://github.com/flipboxfactory/saml-sp/issues/49

## 2.1.0 - 2020-01-07
### Fixed
- Fixing issue with requiring admin when project config when `allowAdminChanges` general config is set.
- Duplicate `metadata` html attribute id on the edit page
- Fixed issue with large Metadata too big for the db metadata column (requires migration) https://github.com/flipboxfactory/saml-sp/issues/48

### Added
- Support for Saving Metadata via url (requires migration) https://github.com/flipboxfactory/saml-sp/issues/47
- Support for 3.4 login page

## 2.0.15 - 2020-01-03
### Fixed
- RelayState when going directly to `/admin/login`. If the siteUrl matches the returnUrl, the user will now be redirected to the dashboard (`cpUrl('dashboard')`).

## 2.0.14 - 2019-11-26
### Added
- Fixed admin login `Via <IdP>` button relay state, redirecting properly now.

## 2.0.13 - 2019-11-21
### Added
- Added support for HTTP-Redirect https://github.com/flipboxfactory/saml-sp/issues/41

## 2.0.12 - 2019-11-21
### Fixed
- Fixed issue with too many redirects when the site is set to offline. https://github.com/flipboxfactory/saml-sp/issues/42

## 2.0.11 - 2019-11-18
### Added
- Added support for parsing multiple assertions. Possibly related to https://github.com/flipboxfactory/saml-sp/issues/40

## 2.0.9 - 2019-10-07
### Removed
- Removed flipboxfactory/craft-ember package for easier updates with dependancies.

## 2.0.7 - 2019-09-26
### Fixed
- Fixed issue with decrypting assertions

## 2.0.6 - 2019-09-25
### Fixed
- Fixing more xsd schema compatibility. Changed message ids to be compatible.
- Fixed exception when the user tries to logout (SLO) when they are already logged out.

## 2.0.5 - 2019-09-25
> {warning} **THE 2.0 UPGRADE HAS BREAKING CHANGES.** All existing events have changed. Please reference: https://saml-sp.flipboxfactory.com/installation.html#upgrading-to-2-0
### Fixed
- Added protocolSupportEnumeration in the metadata. That is required by SAML and stricter IdPs will complain.

## 2.0.4 - 2019-09-20
> {warning} **THE 2.0 UPGRADE HAS BREAKING CHANGES.** All existing events have changed. Please reference: https://saml-sp.flipboxfactory.com/installation.html#upgrading-to-2-0
### Fixed
- Fixed AssertionConsumerServiceIndex type. Made it an int like it's intended to be.

### Added
- More friendly exceptions when there are configuration issues with IdP or SP, therefore not being found.

## 2.0.3 - 2019-09-20
> {warning} **THE 2.0 UPGRADE HAS BREAKING CHANGES.** All existing events have changed. Please reference: https://saml-sp.flipboxfactory.com/installation.html#upgrading-to-2-0

### Fixed
- Issue with the `Via` buttons on the login page pointing to the incorrect endpoint. https://github.com/flipboxfactory/saml-sp/issues/31

## 2.0.2 - 2019-09-18
> {warning} **THE 2.0 UPGRADE HAS BREAKING CHANGES.** All existing events have changed. Please reference: https://saml-sp.flipboxfactory.com/installation.html#upgrading-to-2-0

## 2.0.1 - 2019-09-17
> {warning} **THE 2.0 UPGRADE HAS BREAKING CHANGES.** All existing events have changed. Please reference: https://saml-sp.flipboxfactory.com/installation.html#upgrading-to-2-0

## 2.0.0 - 2019-09-17
> {warning} **THE 2.0 UPGRADE HAS BREAKING CHANGES.** All existing events have changed. If you have hooked or have a custom `attributeMap` (within `config/saml-sp.php`), please test the upgrade and sso login completely. Changes will most likely be needed.

> {warning} Any references to the [LightSaml](https://github.com/lightSAML/lightSAML) php package need to be changed. LightSAML has been swapped out for the simplesamlphp core package [simplesamlphp](https://github.com/simplesamlphp/saml2)

### Removed
- Remove static method and associated (deprecated) constants: `\flipbox\saml\sp\services\messages\Metadata::getLoginLocation`. Get this from the settings model now.
- Remove static method and associated (deprecated) constants: `\flipbox\saml\sp\services\messages\Metadata::getLogoutRequestLocation`. Get this from the settings model now.
- Remove static method and associated (deprecated) constants: `\flipbox\saml\sp\services\messages\Metadata::getLogoutResponseLocation`. Get this from the settings model now.
- Removed the LightSaml package

### Changed
- Switched from the php LightSaml package to the simplesamlphp core lib

### Fixed
- Typo in attribute map in the provider table (requires migration)

### Added
- Support for environmental variables in the plugin settings. Works better with the project config.

## 1.0.6 - 2018-10-24
### Fixed
- Fixed issues with `\flipbox\saml\sp\services\login\UserGroups::syncByAssertion` deleting existing user groups

## 1.0.4 - 2018-10-22
### Added
- Added config `defaultGroupAssignments` to give the ability to add users by default to certain groups.

## 1.0.3.1 - 2018-10-05
### Fixed
- issue with ACS within the auth and request presented in 1.0.3

## 1.0.3 - 2018-10-05
### Changed
- Broke/cleaned up the Login service

## 1.0.0 - 2018-09-26
### Added
- New Docs! and Tests!
