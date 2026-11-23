<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use flipbox\saml\sp\records\ProviderIdentityRecord;
use Illuminate\Database\QueryException;

beforeEach(function () {
    $this->idp = $this->createIdp();
    $this->identityFor = fn (User $user, array $attributes = []) => ProviderIdentityRecord::query()->create([
        'providerId' => $this->idp->id, 'userId' => $user->id, 'nameId' => $user->email, 'enabled' => true, 'lastLoginDate' => now()->subDay(), ...$attributes,
    ]);
    $this->assertLoginRejected = function (User $user) {
        // Unsaved, as for a first login
        $identity = new ProviderIdentityRecord(['providerId' => $this->idp->id, 'userId' => $user->id, 'nameId' => $user->email]);

        expect(fn () => $this->plugin()->getUser()->login($identity))->toThrow(RuntimeException::class, 'User login failed.');
        $this->assertNotLoggedIn();
        expect($identity->lastLoginDate)->toBeNull();
    };
});

function usr_lockOut(User $user): User
{
    UserModel::query()->whereKey($user->id)->update(['locked' => true, 'invalidLoginCount' => 5, 'lockoutDate' => now()->utc()]);

    return Users::getUserById((int) $user->id);
}

it('logs in an active user and records the login', function () {
    $user = $this->createUser('active@example.com', attributes: ['active' => true]);
    $identity = ($this->identityFor)($user);

    expect($this->plugin()->getUser()->login($identity))->toBeTrue();

    $this->assertLoggedInAs($user);
    expect($identity->lastLoginDate->diffInSeconds(now(), true))->toBeLessThan(60);
});

it('rejects an identity without a user', function () {
    expect(fn () => $this->plugin()->getUser()->login(new ProviderIdentityRecord(['userId' => 999999])))
        ->toThrow(RuntimeException::class, 'User login failed.');
    $this->assertNotLoggedIn();
});

it('rejects a pending user, and leaves them pending', function () {
    // login() used to activate any non-active user itself, regardless of enableUsers
    $user = $this->createUser('pending@example.com', attributes: ['pending' => true]);
    expect($user->getStatus())->toBe(User::STATUS_PENDING);

    ($this->assertLoginRejected)($user);
    expect(Users::getUserById((int) $user->id)->getStatus())->toBe(User::STATUS_PENDING);
});

it('rejects an inactive user', function () {
    $user = $this->createUser('inactive@example.com', attributes: ['active' => false]);
    expect($user->getStatus())->toBe(User::STATUS_INACTIVE);

    ($this->assertLoginRejected)($user);
});

it('rejects a suspended user, and leaves them suspended', function () {
    $user = $this->createUser('suspended@example.com', attributes: ['active' => true]);
    Users::suspendUser($user);

    ($this->assertLoginRejected)($user);
    expect(User::find()->id($user->id)->status(null)->one()->suspended)->toBeTrue();
});

it('logs in a user locked out by failed sign-in attempts, and leaves the lockout in place', function () {
    // The lockout protects Craft credentials, which SAML doesn't use; requireSsoLogin would let anyone trigger it
    $user = usr_lockOut($this->createUser('locked@example.com', attributes: ['active' => true]));
    expect($user->isLocked())->toBeTrue();

    expect($this->plugin()->getUser()->login(($this->identityFor)($user)))->toBeTrue();

    $this->assertLoggedInAs($user);
    expect((bool) UserModel::query()->findOrFail($user->id)->locked)->toBeTrue();
});

it('still applies Craft’s other checks to a locked-out user', function () {
    // getAuthError() stops at the lockout, so the rest must be checked again without it
    $user = usr_lockOut($this->createUser('locked-offline@example.com', attributes: ['active' => true]));
    $this->app->maintenanceMode()->activate([]);

    try {
        ($this->assertLoginRejected)($user);
    } finally {
        $this->app->maintenanceMode()->deactivate();
    }
});

it('rejects a locked-out user who is also suspended', function () {
    $user = usr_lockOut($this->createUser('locked-suspended@example.com', attributes: ['active' => true]));
    UserModel::query()->whereKey($user->id)->update(['suspended' => true]);

    ($this->assertLoginRejected)(Users::getUserById((int) $user->id));
});

it('rejects a disabled user', function () {
    $user = $this->createUser('disabled@example.com', attributes: ['active' => true, 'enabled' => false]);

    ($this->assertLoginRejected)($user);
});

it('logs a newly provisioned user in', function () {
    $this->plugin()->getSettings()->enableUsers = false;
    $sp = $this->createSp(withKey: false);
    $user = new User(['username' => 'brand-new@example.com']);
    $this->plugin()->getUser()->sync($user, $this->idpResponse($sp), $this->idp, $sp, $this->plugin()->getSettings());

    expect($this->plugin()->getUser()->login(($this->identityFor)($user)))->toBeTrue();
    $this->assertLoggedInAs($user);
});

it('logs in by identity and saves the last login date', function () {
    $user = $this->createUser('identity-login@example.com', attributes: ['active' => true]);
    $identity = ($this->identityFor)($user, ['lastLoginDate' => now()->subDay()]);

    $this->plugin()->getLogin()->byIdentity($identity);

    $this->assertLoggedInAs($user);
    expect(ProviderIdentityRecord::query()->find($identity->id)->lastLoginDate->diffInSeconds(now(), true))->toBeLessThan(60);
});

it('fails when the identity can’t be saved', function () {
    $user = $this->createUser('identity-invalid@example.com', attributes: ['active' => true]);
    $identity = ($this->identityFor)($user);
    $identity->providerId = null;

    expect(fn () => $this->plugin()->getLogin()->byIdentity($identity))->toThrow(QueryException::class);
    $this->assertNotLoggedIn();
});

it('doesn’t log in by identity a user who may not log in', function () {
    $user = $this->createUser('pending-identity@example.com', attributes: ['pending' => true]);
    $identity = ($this->identityFor)($user);
    $lastLogin = $identity->lastLoginDate->getTimestamp();

    expect(fn () => $this->plugin()->getLogin()->byIdentity($identity))->toThrow(RuntimeException::class);
    $this->assertNotLoggedIn();
    expect(ProviderIdentityRecord::query()->find($identity->id)->lastLoginDate->getTimestamp())->toBe($lastLogin);
});
