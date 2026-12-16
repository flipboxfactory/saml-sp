<?php

declare(strict_types=1);

use CraftCms\Cms\User\Elements\User;
use flipbox\saml\core\exceptions\InvalidMessage;
use flipbox\saml\core\records\AbstractProviderIdentity;
use flipbox\saml\sp\records\ProviderIdentityRecord;
use flipbox\saml\sp\records\ProviderRecord;
use SAML2\Assertion;
use SAML2\Response as SamlResponse;

beforeEach(function () {
    $this->sp = $this->createSp(withKey: false);
    $this->idp = $this->createIdp();
    $this->identity = fn (User $user, ?callable $tweak = null, ?SamlResponse $response = null) => $this->plugin()->getProviderIdentity()
        ->getByUserAndResponse($user, $response ?? $this->idpResponse($this->sp, $tweak), $this->sp, $this->idp);
});

it('uses the plugin’s identity record', function () {
    $class = $this->plugin()->getProviderIdentityRecordClass();

    expect(new $class)->toBeInstanceOf(ProviderIdentityRecord::class)->toBeInstanceOf(AbstractProviderIdentity::class)
        ->and(ProviderIdentityRecord::tableName())->toContain('saml_sp_provider_identity');
});

it('reuses the existing identity and binds it to the user', function () {
    $user = $this->createUser('identity-owner@example.com');
    $existing = ProviderIdentityRecord::query()->create([
        'providerId' => $this->idp->id, 'nameId' => 'jane@example.com', 'userId' => $user->id, 'enabled' => false, 'lastLoginDate' => now()->subDay(),
    ]);
    $response = $this->idpResponse($this->sp);

    $identity = ($this->identity)($user, response: $response);

    expect($identity->id)->toBe($existing->id)
        ->and($identity->userId)->toBe($user->id)
        ->and($identity->enabled)->toBeTrue()
        ->and($identity->sessionId)->toBe($response->getAssertions()[0]->getSessionIndex());
});

it('doesn’t reuse another IdP’s identity with the same NameID', function () {
    $other = $this->createIdp(entityId: 'https://other-idp.example.com');
    $victim = $this->createUser('victim@example.com');
    $foreign = ProviderIdentityRecord::query()->create(['providerId' => $other->id, 'nameId' => 'jane@example.com', 'userId' => $victim->id, 'lastLoginDate' => now()]);
    $user = $this->createUser('jane@example.com');

    $identity = ($this->identity)($user);

    expect($identity->exists)->toBeFalse()
        ->and($identity->providerId)->toBe($this->idp->id)
        ->and($identity->userId)->toBe($user->id)
        ->and(ProviderIdentityRecord::query()->find($foreign->id)->userId)->toBe($victim->id);
});

it('creates an unsaved identity for an unknown NameID', function () {
    $identity = ($this->identity)(new User(['id' => 999999]));

    expect($identity->exists)->toBeFalse()
        ->and($identity->nameId)->toBe('jane@example.com')
        ->and($identity->providerId)->toBe($this->idp->id)
        ->and($identity->userId)->toBe(999999);
});

it('uses the nameIdOverride attribute when the NameID is missing', function () {
    $this->idp->nameIdOverride = 'uid';

    $identity = ($this->identity)(new User, function (SamlResponse $r, Assertion $a) {
        $a->setNameId(null);
        $a->setAttributes(['uid' => ['user-123']]);
    });

    expect($identity->nameId)->toBe('user-123');
});

it('fails closed without a NameID or override', function () {
    expect(fn () => ($this->identity)(new User, fn (SamlResponse $r, Assertion $a) => $a->setNameId(null)))
        ->toThrow(InvalidMessage::class, 'Name ID is missing.');
});

it('fails closed when the nameIdOverride attribute is missing too', function () {
    $this->idp->nameIdOverride = 'uid';

    expect(fn () => ($this->identity)(new User, fn (SamlResponse $r, Assertion $a) => $a->setNameId(null)))
        ->toThrow(InvalidMessage::class, 'Name ID is missing.');
});

it('resolves its provider and user', function () {
    $user = $this->createUser('relations@example.com', attributes: ['active' => true]);
    $identity = ProviderIdentityRecord::query()->create(['providerId' => $this->idp->id, 'userId' => $user->id, 'nameId' => 'name-id-1', 'lastLoginDate' => now()]);

    $reloaded = ProviderIdentityRecord::query()->find($identity->id);

    expect($reloaded->provider)->toBeInstanceOf(ProviderRecord::class)
        ->and($reloaded->provider->id)->toBe($this->idp->id)
        ->and($reloaded->getProvider()?->id)->toBe($this->idp->id)
        ->and($reloaded->getUser()?->id)->toBe($user->id);
});
