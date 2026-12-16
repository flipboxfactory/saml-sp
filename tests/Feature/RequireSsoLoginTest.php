<?php

declare(strict_types=1);

use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Auth\Enums\AuthError;

// PluginTestCase installs Craft with this admin password
const ADMIN_PASSWORD = 'craftcms2018!!';

it('allows password sign-in by default', function () {
    expect(app(AuthMethods::class)->authenticate($this->admin(), ['password' => ADMIN_PASSWORD]))->toBeTrue();
});

it('blocks password sign-in when requireSsoLogin is on, even with the right password', function () {
    $this->plugin()->getSettings()->requireSsoLogin = true;
    $auth = app(AuthMethods::class);

    expect($auth->authenticate($this->admin(), ['password' => ADMIN_PASSWORD]))->toBeFalse()
        ->and($auth->authError)->toBe(AuthError::InvalidCredentials);
});

it('blocks sign-in without a password when requireSsoLogin is on', function () {
    // Craft 6 authenticates without checking the password when performAuthentication is false; it must never be
    // the way requireSsoLogin blocks sign-in
    $this->plugin()->getSettings()->requireSsoLogin = true;

    expect(app(AuthMethods::class)->authenticate($this->admin(), ['password' => null]))->toBeFalse()
        ->and(app(AuthMethods::class)->authenticate($this->admin(), ['password' => 'wrong']))->toBeFalse();
});

it('accepts the control panel login form by default', function () {
    // Control for the test below: proves the form logs in, so its rejection isn't vacuous
    $this->postJson('/admin/actions/users/login', ['loginName' => $this->admin()->username, 'password' => ADMIN_PASSWORD])
        ->assertOk();

    $this->assertLoggedInAs($this->admin());
});

it('rejects the control panel login form when requireSsoLogin is on', function () {
    $this->plugin()->getSettings()->requireSsoLogin = true;

    $this->postJson('/admin/actions/users/login', ['loginName' => $this->admin()->username, 'password' => ADMIN_PASSWORD])
        ->assertStatus(400);

    $this->assertNotLoggedIn();
});
