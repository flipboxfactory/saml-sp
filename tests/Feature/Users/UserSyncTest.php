<?php

declare(strict_types=1);

use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Users;
use CraftCms\Cms\User\Elements\User;
use flipbox\saml\core\exceptions\InvalidMessage;
use flipbox\saml\core\helpers\ClaimTypes;
use flipbox\saml\sp\events\UserSaving;
use flipbox\saml\sp\events\UserTransformed;
use flipbox\saml\sp\events\UserTransforming;
use flipbox\saml\sp\helpers\UserHelper;
use flipbox\saml\sp\records\ProviderRecord;
use Illuminate\Support\Facades\Event;
use SAML2\Assertion;
use SAML2\Response as SamlResponse;

beforeEach(function () {
    $this->sp = $this->createSp(withKey: false);
    $this->idp = $this->createIdp();
    $this->settings = $this->plugin()->getSettings();
    $this->sync = fn (User $user, ?array $attributes = null, ?callable $tweak = null) => $this->plugin()->getUser()
        ->sync($user, $this->idpResponse($this->sp, $tweak, attributes: $attributes), $this->idp, $this->sp, $this->settings);
});

function usr_reload(User $user): User
{
    return Users::getUserById((int) $user->id) ?? throw new RuntimeException('User not found.');
}

it('maps the IdP’s attributes, saves the user and fires UserSaving', function () {
    $events = [];
    Event::listen(function (UserSaving $event) use (&$events) {
        $events[] = $event->isNew;
    });
    $user = new User(['username' => 'jane@example.com']);

    ($this->sync)($user);

    $saved = usr_reload($user);
    expect($events)->toBe([true])
        ->and($saved->email)->toBe('jane@example.com')
        ->and($saved->firstName)->toBe('Jane')
        ->and($saved->lastName)->toBe('Doe');
});

it('creates new users active, not pending, so they can log in', function () {
    $this->settings->enableUsers = false;
    $user = new User(['username' => 'brand-new@example.com']);

    ($this->sync)($user);

    expect(usr_reload($user)->getStatus())->toBe(User::STATUS_ACTIVE);
});

it('never makes a user an admin from Response attributes', function () {
    $user = new User(['username' => 'jane@example.com']);

    ($this->sync)($user, [
        ClaimTypes::EMAIL_ADDRESS => ['jane@example.com'],
        'admin' => ['1'],
        'username' => ['root'],
        'suspended' => ['0'],
    ]);

    $saved = usr_reload($user);
    expect($saved->admin)->toBeFalse()
        ->and($saved->username)->toBe('jane@example.com')
        ->and($saved->getGroups())->toBe([]);
});

it('doesn’t change an existing admin’s unmapped properties', function () {
    $user = $this->createUser('boss', 'boss@example.com', ['firstName' => 'Original', 'admin' => true]);

    ($this->sync)($user, [ClaimTypes::EMAIL_ADDRESS => ['boss@example.com'], 'firstname' => ['Changed'], 'admin' => ['0']]);

    $saved = usr_reload($user);
    expect($saved->firstName)->toBe('Original')
        ->and($saved->admin)->toBeTrue();
});

it('ignores IdP mappings to protected user properties', function (string $property, mixed $value) {
    // Even an admin-configured mapping may not grant privileges or change account state
    $this->idp->setMapping([
        ['attributeName' => ClaimTypes::EMAIL_ADDRESS, 'craftProperty' => 'email'],
        ['attributeName' => 'evil', 'craftProperty' => $property],
    ]);
    $user = new User(['username' => 'jane@example.com']);

    ($this->sync)($user, [ClaimTypes::EMAIL_ADDRESS => ['jane@example.com'], 'evil' => [$value]]);

    $saved = usr_reload($user);
    expect($saved->admin)->toBeFalse()
        ->and($saved->getStatus())->toBe(User::STATUS_ACTIVE)
        ->and($saved->email)->toBe('jane@example.com')
        ->and($saved->passwordResetRequired)->toBeFalse();
})->with([
    ['admin', '1'],
    ['Admin', '1'],
    ['suspended', '1'],
    ['locked', '1'],
    ['pending', '1'],
    ['active', '0'],
    ['archived', '1'],
    ['enabled', '0'],
    ['passwordResetRequired', '1'],
    ['password', 'hunter2'],
    ['newPassword', 'hunter2'],
]);

it('still applies the other mapped attributes alongside a protected one', function () {
    $this->idp->setMapping([
        ['attributeName' => ClaimTypes::GIVEN_NAME, 'craftProperty' => 'firstName'],
        ['attributeName' => 'role', 'craftProperty' => 'admin'],
    ]);
    $user = new User(['username' => 'jane@example.com', 'email' => 'jane@example.com']);

    ($this->sync)($user, [ClaimTypes::GIVEN_NAME => ['Jane'], 'role' => ['1']]);

    $saved = usr_reload($user);
    expect($saved->firstName)->toBe('Jane')
        ->and($saved->admin)->toBeFalse();
});

it('applies only the first value of a multi-valued attribute', function () {
    $user = new User(['username' => 'jane@example.com']);

    ($this->sync)($user, [ClaimTypes::EMAIL_ADDRESS => ['jane@example.com'], ClaimTypes::GIVEN_NAME => ['First', 'Second']]);

    expect(usr_reload($user)->firstName)->toBe('First');
});

it('throws, and saves nothing, when the user can’t be saved', function () {
    $user = new User(['username' => 'bad-email']);

    expect(fn () => ($this->sync)($user, [ClaimTypes::EMAIL_ADDRESS => ['not-an-email']]))
        ->toThrow(RuntimeException::class, 'User save failed');
    expect($user->id)->toBeNull()
        ->and(User::find()->username('bad-email')->status(null)->exists())->toBeFalse();
});

it('denies an inactive user when enableUsers is off', function () {
    $user = $this->createUser('suspended@example.com', attributes: ['active' => true]);
    Users::suspendUser($user);
    $this->settings->enableUsers = false;

    expect(fn () => ($this->sync)(usr_reload($user)))->toThrow(RuntimeException::class, 'User access denied.');
    expect(usr_reload($user)->getStatus())->toBe(User::STATUS_SUSPENDED);
});

it('re-enables an inactive user when enableUsers is on', function () {
    $user = $this->createUser('suspended2@example.com', attributes: ['active' => true]);
    Users::suspendUser($user);
    $user = usr_reload($user);
    expect(UserHelper::isUserActive($user))->toBeFalse();
    $this->settings->enableUsers = true;

    ($this->sync)($user, [ClaimTypes::EMAIL_ADDRESS => ['suspended2@example.com']]);

    expect(UserHelper::isUserActive(usr_reload($user)))->toBeTrue();
});

it('uses the username as the email when the assertion has no attributes', function () {
    $user = new User(['username' => 'fallback@example.com']);

    ($this->sync)($user, []);

    expect(usr_reload($user)->email)->toBe('fallback@example.com');
});

it('uses the responseAttributeMap setting, with callables, when the IdP has no mapping', function () {
    $this->idp->setMapping([]);
    $received = null;
    $this->settings->responseAttributeMap = [
        ClaimTypes::EMAIL_ADDRESS => 'email',
        'groups' => function (User $user, array $attribute) use (&$received) {
            $received = $attribute;
            $user->firstName = 'From callable';
        },
    ];
    $user = new User(['username' => 'callable@example.com']);

    ($this->sync)($user);

    expect(usr_reload($user)->email)->toBe('jane@example.com')
        ->and($user->firstName)->toBe('From callable')
        // callables get every value, not just the first
        ->and($received)->toBe(['groups' => ['Åqua', 'Teal']]);
});

it('maps an attribute to a custom field', function () {
    $field = new PlainText(['name' => 'Department', 'handle' => 'department']);
    expect(Fields::saveField($field))->toBeTrue();
    $layout = Fields::getLayoutByType(User::class);
    $layout->setTabs([new FieldLayoutTab(['layout' => $layout, 'name' => 'Content', 'elements' => [CustomField::make($field)]])]);
    expect(Users::saveLayout($layout))->toBeTrue();
    $this->idp->setMapping([
        ['attributeName' => ClaimTypes::EMAIL_ADDRESS, 'craftProperty' => 'email'],
        ['attributeName' => 'dept', 'craftProperty' => 'department'],
    ]);
    $user = new User(['username' => 'field@example.com']);

    ($this->sync)($user, [ClaimTypes::EMAIL_ADDRESS => ['field@example.com'], 'dept' => ['Security', 'Ignored']]);

    expect(usr_reload($user)->getFieldValue('department'))->toBe('Security');
});

it('fires UserTransforming before and UserTransformed after the user is saved', function () {
    $calls = [];
    $user = new User(['username' => 'jane@example.com']);
    $response = $this->idpResponse($this->sp);
    Event::listen(function (UserTransforming $event) use (&$calls, $user, $response) {
        expect($event->user)->toBe($user)->and($event->response)->toBe($response);
        $calls[] = 'before:'.($event->user->id ? 'saved' : 'new');
    });
    Event::listen(function (UserTransformed $event) use (&$calls) {
        $calls[] = 'after:'.($event->user->id ? 'saved' : 'new');
    });

    $returned = $this->plugin()->getLogin()->transformToUser($user, $response, $this->idp, $this->sp, $this->settings);

    expect($returned)->toBe($user)
        ->and($calls)->toBe(['before:new', 'after:saved'])
        ->and($user->firstName)->toBe('Jane');
});

it('reads encrypted assertions with the SP’s key', function () {
    // Only one SP: saml-core hashes SP metadata before it's written, so two collide on sha256
    $this->sp->delete();
    $sp = $this->createSp();
    $response = $this->sign($this->idpResponse($sp), null, encryptFor: $sp);
    $user = new User(['username' => 'jane@example.com']);

    $this->plugin()->getUser()->sync($user, $response, $this->idp, $sp, $this->settings);

    expect(usr_reload($user)->firstName)->toBe('Jane')
        ->and($this->plugin()->getUser()->getFirstAssertion($response, $sp))->toBeInstanceOf(Assertion::class);
});

it('rejects an encrypted assertion when the SP has no key pair', function () {
    $this->sp->delete();
    $keyed = $this->createSp();
    $response = $this->sign($this->idpResponse($keyed), null, encryptFor: $keyed);
    $keyless = new ProviderRecord(['providerType' => ProviderRecord::TYPE_SP]);

    expect(fn () => $this->plugin()->getUser()->getFirstAssertion($response, $keyless))
        ->toThrow(InvalidMessage::class, 'no key pair');
});

it('rejects a Response without assertions', function () {
    $response = $this->idpResponse($this->sp, fn (SamlResponse $r) => $r->setAssertions([]));

    expect(fn () => $this->plugin()->getUser()->getFirstAssertion($response, $this->sp))
        ->toThrow(InvalidMessage::class);
});
