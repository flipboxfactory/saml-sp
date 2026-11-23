<?php

declare(strict_types=1);

use CraftCms\Cms\Edition;
use CraftCms\Cms\User\Models\User;
use flipbox\keychain\KeyChain;
use flipbox\saml\sp\controllers\LogoutController;
use flipbox\saml\sp\tests\Support\KeyPair;

function misc_cpUser(): User
{
    Edition::set(Edition::Pro);

    return User::factory()->withPermissions(['accessCp'])->create(['admin' => false]);
}

function misc_remoteProvider(?string $uid): mixed
{
    return (new ReflectionMethod(LogoutController::class, 'getRemoteProvider'))->invoke(app(LogoutController::class), $uid);
}

it('resolves only identity providers as the remote side of a logout', function () {
    $idp = $this->createIdp([KeyPair::named('idp')]);
    $sp = $this->createSp();

    expect(misc_remoteProvider(null)?->id)->toBe($idp->id)
        ->and(misc_remoteProvider($idp->uid)?->id)->toBe($idp->id)
        // A service provider must never be used as the IdP side of a logout
        ->and(misc_remoteProvider($sp->uid))->toBeNull();
});

it('downloads this site’s SP metadata for admins', function () {
    $sp = $this->createSp();

    $response = $this->actingAs($this->admin(), 'craft')->get('/admin/actions/saml-sp/metadata')->assertOk();

    $document = new DOMDocument;
    expect($document->loadXML($response->getContent()))->toBeTrue()
        ->and($document->documentElement->localName)->toBe('EntityDescriptor')
        ->and($document->documentElement->getAttribute('entityID'))->toBe($sp->getEntityId());
});

it('doesn’t download metadata for non-admins or guests', function () {
    $this->createSp();

    $this->actingAs(misc_cpUser(), 'craft')->get('/admin/actions/saml-sp/metadata')->assertForbidden();
});

it('doesn’t download metadata for guests via the site action trigger', function () {
    $this->createSp();

    $response = $this->get('/actions/saml-sp/metadata');

    expect($response->status())->not->toBe(200)
        ->and((string) $response->getContent())->not->toContain('EntityDescriptor');
});

it('fails to download metadata when this site isn’t configured', function () {
    $this->plugin()->getSettings()->setEntityId('https://not-configured.example.com');

    $response = $this->actingAs($this->admin(), 'craft')->get('/admin/actions/saml-sp/metadata');

    expect($response->status())->toBeGreaterThanOrEqual(400)
        ->and((string) $response->getContent())->not->toContain('EntityDescriptor');
});

it('forbids non-admins from the control panel screens', function (string $uri) {
    $this->actingAs(misc_cpUser(), 'craft')->get($uri)->assertForbidden();
})->with([
    '/admin/saml-sp',
    '/admin/saml-sp/settings',
    '/admin/saml-sp/metadata',
    '/admin/saml-sp/metadata/new-idp',
    '/admin/saml-sp/metadata/my-provider',
    '/admin/saml-sp/keychain',
    '/admin/saml-sp/keychain/new',
    '/admin/saml-sp/keychain/new-openssl',
]);

it('forbids non-admins from the form actions', function (string $uri) {
    $this->actingAs(misc_cpUser(), 'craft')->post($uri)->assertForbidden();
})->with([
    '/admin/actions/saml-sp/metadata/save',
    '/admin/actions/saml-sp/metadata/auto-create',
    '/admin/actions/saml-sp/metadata/change-status',
    '/admin/actions/saml-sp/metadata/delete',
    '/admin/actions/saml-sp/settings/save',
]);

it('renders the keychain screens for admins', function (string $uri) {
    $this->actingAs($this->admin(), 'craft')->get($uri)->assertOk();
})->with([
    '/admin/saml-sp/keychain/new',
    '/admin/saml-sp/keychain/new-openssl',
]);

it('renders a key pair’s edit screen', function () {
    $keychain = KeyChain::getInstance()->getService()->generateOpenssl(['pluginHandle' => 'saml-sp', 'description' => 'SP signing key']);

    $this->actingAs($this->admin(), 'craft')->get("/admin/saml-sp/keychain/{$keychain->id}")
        ->assertOk()
        ->assertSee('SP signing key');
});
