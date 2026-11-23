<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\TemplateHooks;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\User\Models\User as UserModel;
use flipbox\saml\sp\models\Settings;
use flipbox\saml\sp\tests\Support\KeyPair;

it('is off by default', function () {
    expect((new Settings)->requireSsoLogin)->toBeFalse()
        ->and((new Settings)->enableCpLoginButtons)->toBeTrue();
});

function misc_loginHook(): string
{
    $context = [];

    return TemplateHooks::invoke('cp.login.alternative-login-methods', $context);
}

it('renders a button per IdP from the login hook', function () {
    $idp = $this->createIdp(attributes: ['label' => 'Corporate SSO']);
    $this->plugin()->getSettings()->enableCpLoginButtons = true;

    $html = misc_loginHook();

    expect($html)->toContain('Via Corporate SSO')
        ->and($html)->toContain(htmlspecialchars($idp->getLoginRequestPath()))
        ->and($html)->not->toContain('.login-form-container');
});

it('renders nothing from the login hook when buttons are disabled', function () {
    $this->createIdp(attributes: ['label' => 'Corporate SSO']);
    $this->plugin()->getSettings()->enableCpLoginButtons = false;

    expect(misc_loginHook())->not->toContain('Corporate SSO');
});

it('hides the native login form from the login hook when requireSsoLogin is on', function () {
    $this->createIdp(attributes: ['label' => 'Corporate SSO']);
    $settings = $this->plugin()->getSettings();
    $settings->enableCpLoginButtons = true;
    $settings->requireSsoLogin = true;

    expect(misc_loginHook())->toContain('.login-form-container')
        ->and(misc_loginHook())->toContain('Via Corporate SSO');
});

it('keeps the native login form when requireSsoLogin is on but there are no buttons', function () {
    $settings = $this->plugin()->getSettings();
    $settings->enableCpLoginButtons = false;
    $settings->requireSsoLogin = true;

    expect(misc_loginHook())->not->toContain('.login-form-container');
});

it('renders a button per IdP on the control panel login screen', function () {
    $idp = $this->createIdp(attributes: ['label' => 'Corporate SSO']);
    $this->plugin()->getSettings()->enableCpLoginButtons = true;

    $this->get('/admin/login')->assertOk()
        ->assertSee('Via Corporate SSO')
        ->assertSee($idp->getLoginRequestPath(), false)
        ->assertDontSee('.login-form-container', false);
})->skip('BUG: Craft 6’s CP login page (Inertia auth/Login) never invokes cp.login.alternative-login-methods, so SSO buttons don’t show');

it('hides the native login form on the control panel login screen when requireSsoLogin is on', function () {
    $this->createIdp(attributes: ['label' => 'Corporate SSO']);
    $settings = $this->plugin()->getSettings();
    $settings->enableCpLoginButtons = true;
    $settings->requireSsoLogin = true;

    $this->get('/admin/login')->assertOk()
        ->assertSee('.login-form-container', false)
        ->assertSee('Via Corporate SSO');
})->skip('BUG: Craft 6’s CP login page (Inertia auth/Login) never invokes cp.login.alternative-login-methods, so SSO buttons don’t show');

function misc_failedLogins(object $test, string $loginName, int $times): void
{
    foreach (range(1, $times) as $ignored) {
        $test->postJson('/admin/actions/users/login', ['loginName' => $loginName, 'password' => 'wrong-password']);
    }
}

it('counts failed password attempts when requireSsoLogin is off', function () {
    // Control for the test below
    $admin = $this->admin();

    misc_failedLogins($this, $admin->username, 2);

    expect((int) UserModel::query()->findOrFail($admin->id)->invalidLoginCount)->toBeGreaterThan(0);
});

it('logs a user with a password in with SAML when requireSsoLogin is on', function () {
    // Control for the test below
    $this->plugin()->getSettings()->requireSsoLogin = true;
    $signer = KeyPair::named('idp');
    $sp = $this->createSp();
    $this->createIdp([$signer]);

    $this->postToAcs($this->idpResponse($sp, nameId: $this->admin()->username, attributes: []), $signer, $signer)->assertRedirect();

    $this->assertLoggedInAs($this->admin());
});

it('still logs a user with a password in with SAML after password attempts were rejected by requireSsoLogin', function () {
    $this->plugin()->getSettings()->requireSsoLogin = true;
    $signer = KeyPair::named('idp');
    $sp = $this->createSp();
    $this->createIdp([$signer]);
    $admin = $this->admin();

    // Craft still counts the rejected attempts and locks users who have a password (e.g. admins); SSO ignores that lock
    misc_failedLogins($this, $admin->username, 6);
    $this->postToAcs($this->idpResponse($sp, nameId: $admin->username, attributes: []), $signer, $signer);

    expect((bool) UserModel::query()->findOrFail($admin->id)->locked)->toBeTrue();
    $this->assertLoggedInAs($admin);
});

it('still logs users in with SAML when requireSsoLogin is on', function () {
    $this->plugin()->getSettings()->requireSsoLogin = true;
    $signer = KeyPair::named('idp');
    $sp = $this->createSp();
    $this->createIdp([$signer]);

    $this->postToAcs($this->idpResponse($sp), $signer, $signer)->assertRedirect();

    $this->assertLoggedInAs(User::find()->username('jane@example.com')->one());
});
