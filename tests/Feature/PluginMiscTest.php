<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\User\Elements\User;
use flipbox\saml\core\containers\Saml2Container;
use flipbox\saml\core\models\SettingsInterface;
use flipbox\saml\core\services\Metadata;
use flipbox\saml\core\services\Session;
use flipbox\saml\sp\controllers\LoginController;
use flipbox\saml\sp\fields\ExternalIdentity;
use flipbox\saml\sp\models\Settings;
use flipbox\saml\sp\records\ProviderIdentityRecord;
use flipbox\saml\sp\records\ProviderRecord;
use flipbox\saml\sp\Saml;
use flipbox\saml\sp\services\Login;
use flipbox\saml\sp\services\login\User as UserService;
use flipbox\saml\sp\services\login\UserGroups;
use flipbox\saml\sp\services\messages\AuthnRequest;
use flipbox\saml\sp\services\Provider;
use flipbox\saml\sp\services\ProviderIdentity;
use SAML2\Compat\ContainerSingleton;

it('wires up its services', function () {
    $plugin = $this->plugin();

    expect($plugin->getAuthnRequest())->toBeInstanceOf(AuthnRequest::class)
        ->and($plugin->getLogin())->toBeInstanceOf(Login::class)
        ->and($plugin->getProvider())->toBeInstanceOf(Provider::class)
        ->and($plugin->getProviderIdentity())->toBeInstanceOf(ProviderIdentity::class)
        ->and($plugin->getMetadata())->toBeInstanceOf(Metadata::class)
        ->and($plugin->getSession())->toBeInstanceOf(Session::class)
        ->and($plugin->getUser())->toBeInstanceOf(UserService::class)
        ->and($plugin->getUserGroups())->toBeInstanceOf(UserGroups::class)
        ->and($plugin->getProviderRecordClass())->toBe(ProviderRecord::class)
        ->and($plugin->getProviderIdentityRecordClass())->toBe(ProviderIdentityRecord::class);
});

it('is a service provider', function () {
    expect($this->plugin()->getMyType())->toBe(SettingsInterface::SP)
        ->and($this->plugin()->getRemoteType())->toBe(SettingsInterface::IDP);
});

it('loads its saml2 container', function () {
    expect($this->plugin()->loadSaml2Container())->toBeInstanceOf(Saml2Container::class)
        ->and(ContainerSingleton::getInstance())->toBeInstanceOf(Saml2Container::class);
});

it('gives its controllers the SAML SP plugin', function () {
    expect(app(LoginController::class)->getPlugin())->toBe(Saml::getInstance());
});

it('defaults to secure settings', function () {
    $settings = new Settings;

    expect($settings->requireResponseToBeSigned)->toBeTrue()
        ->and($settings->requireAssertionToBeSigned)->toBeTrue()
        ->and($settings->requireSsoLogin)->toBeFalse()
        ->and($settings->allowedRedirectHosts)->toBe([])
        ->and($settings->encodeRelayState)->toBeTrue()
        ->and($settings->defaultGroupAssignments)->toBe([])
        ->and($settings->groupAttributeNames)->toBe(['groups'])
        ->and($settings->relayStateOverrideParam)->toBe('RelayState')
        ->and($settings->responseAttributeMap)->toHaveCount(6);
});

it('defaults the entity ID to the site URL and lets it be set', function () {
    $settings = new Settings;

    expect($settings->getEntityId())->toBeString()->not->toBe('');

    $settings->setEntityId('https://sp.example.com');

    expect($settings->getEntityId())->toBe('https://sp.example.com');
});

it('builds login and logout paths with the provider’s UID', function () {
    $idp = $this->createIdp();

    expect($idp->getLoginPath())->toContain('/login/')->toContain($idp->uid)
        ->and($idp->getLogoutPath())->toContain('/logout/')->toContain($idp->uid)
        ->and($idp->getLoginRequestPath())->toContain('/login/request/')->toContain($idp->uid)
        ->and($idp->isIdentityProvider())->toBeTrue()
        ->and($idp->isServiceProvider())->toBeFalse();
});

it('finds its own service provider and generates its metadata', function () {
    $sp = $this->createSp();

    expect($this->plugin()->getProvider()->findOwn()?->id)->toBe($sp->id)
        ->and($sp->isServiceProvider())->toBeTrue()
        ->and($sp->firstSpAcsService()?->getLocation())->toBe($sp->getLoginEndpoint())
        ->and($sp->toXmlString())->toContain('SPSSODescriptor')->toContain('KeyDescriptor');
});

it('registers the External Identity field type', function () {
    expect(Fields::getAllFieldTypes()->all())->toContain(ExternalIdentity::class)
        ->and(ExternalIdentity::displayName())->toBe('SAML External Identity')
        ->and(ExternalIdentity::dbType())->toBeNull();
});

it('lists a user’s identities in the External Identity field', function () {
    $idp = $this->createIdp();
    $user = $this->createUser('identity@example.com');
    ProviderIdentityRecord::query()->create(['providerId' => $idp->id, 'userId' => $user->id, 'nameId' => 'identity@example.com', 'lastLoginDate' => now()]);
    $field = new ExternalIdentity;

    expect($field->normalizeValue(null, $user)?->pluck('nameId')->all())->toBe(['identity@example.com'])
        ->and($field->normalizeValue(null, new User))->toBeNull()
        ->and($field->normalizeValue(null, null))->toBeNull();
});
