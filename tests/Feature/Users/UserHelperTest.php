<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use flipbox\saml\sp\helpers\UserHelper;

beforeEach(function () {
    $this->makeUser = fn (array $attributes = []) => $this->createUser(uniqid('saml').'@example.com', attributes: $attributes);
});

function usr_fresh(User $user): User
{
    return Users::getUserById((int) $user->id);
}

it('reports nothing unusual about an unsaved user', function () {
    $user = new User(['username' => 'tester', 'email' => 'test@example.com']);

    expect(UserHelper::isUserArchived($user))->toBeFalse()
        ->and(UserHelper::isUserLocked($user))->toBeFalse()
        ->and(UserHelper::isUserSuspended($user))->toBeFalse()
        ->and(UserHelper::isUserPending($user))->toBeFalse();
});

it('leaves an active user alone', function () {
    $user = ($this->makeUser)(['active' => true]);

    expect(UserHelper::isUserActive($user))->toBeTrue()
        ->and(UserHelper::isUserPending($user))->toBeFalse()
        ->and(UserHelper::isUserSuspended($user))->toBeFalse()
        ->and(UserHelper::isUserArchived($user))->toBeFalse()
        ->and(UserHelper::isUserLocked($user))->toBeFalse();

    UserHelper::enableUser($user);

    expect(usr_fresh($user)->getStatus())->toBe(User::STATUS_ACTIVE);
});

it('reports a locked-out user as locked', function () {
    $user = ($this->makeUser)(['active' => true]);
    UserModel::query()->whereKey($user->id)->update(['locked' => true, 'lockoutDate' => now()->utc()]);

    expect(UserHelper::isUserLocked(usr_fresh($user)))->toBeTrue()
        ->and(usr_fresh($user)->isLocked())->toBeTrue();
});

it('leaves a lockout in place when enabling a user', function () {
    $user = ($this->makeUser)(['active' => true, 'enabled' => false]);
    UserModel::query()->whereKey($user->id)->update(['locked' => true, 'lockoutDate' => now()->utc()]);
    $user = usr_fresh($user);

    UserHelper::enableUser($user);

    expect($user->enabled)->toBeTrue()
        ->and(usr_fresh($user)->locked)->toBeTrue();
});

it('activates a pending user', function () {
    $user = ($this->makeUser)(['pending' => true]);
    expect(UserHelper::isUserPending($user))->toBeTrue();

    UserHelper::enableUser($user);

    expect(usr_fresh($user)->getStatus())->toBe(User::STATUS_ACTIVE)
        ->and(usr_fresh($user)->pending)->toBeFalse();
});

it('activates an inactive user', function () {
    $user = ($this->makeUser)(['active' => false]);
    expect($user->getStatus())->toBe(User::STATUS_INACTIVE)
        ->and(UserHelper::isUserActive($user))->toBeFalse();

    UserHelper::enableUser($user);

    expect(usr_fresh($user)->getStatus())->toBe(User::STATUS_ACTIVE);
});

it('unsuspends a suspended user', function () {
    $user = ($this->makeUser)(['active' => true]);
    Users::suspendUser($user);
    $user = usr_fresh($user);
    expect(UserHelper::isUserSuspended($user))->toBeTrue();

    UserHelper::enableUser($user);

    expect(usr_fresh($user)->suspended)->toBeFalse()
        ->and(usr_fresh($user)->getStatus())->toBe(User::STATUS_ACTIVE);
});

it('re-enables a disabled user in memory', function () {
    $user = ($this->makeUser)(['active' => true, 'enabled' => false]);
    expect(UserHelper::isUserActive($user))->toBeFalse();

    UserHelper::enableUser($user);

    // enableUser() only changes the element in memory; callers save it
    expect($user->enabled)->toBeTrue()
        ->and(UserHelper::isUserActive($user))->toBeTrue();
});

it('restores an archived user in memory', function () {
    $user = ($this->makeUser)(['active' => true]);
    $user->archived = true;
    expect(UserHelper::isUserArchived($user))->toBeTrue();

    UserHelper::enableUser($user);

    expect($user->archived)->toBeFalse()
        ->and(UserHelper::isUserActive($user))->toBeTrue();
});
