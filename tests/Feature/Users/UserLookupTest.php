<?php

declare(strict_types=1);

use CraftCms\Cms\User\Elements\User;
use flipbox\saml\core\exceptions\InvalidMessage;
use flipbox\saml\core\helpers\ClaimTypes;
use flipbox\saml\sp\events\UserQueryCriteria;
use Illuminate\Support\Facades\Event;
use SAML2\Assertion;
use SAML2\Response as SamlResponse;

beforeEach(function () {
    $this->sp = $this->createSp(withKey: false);
    $this->idp = $this->createIdp();
    $this->settings = $this->plugin()->getSettings();
    $this->settings->createUser = true;
    $this->settings->nameIdAttributeOverride = null;
    $this->lookup = fn (string $nameId = 'jane@example.com', ?callable $tweak = null): User => $this->plugin()->getUser()
        ->getByResponse($this->idpResponse($this->sp, $tweak, $nameId), $this->sp, $this->idp, $this->settings);
});

it('matches an existing user by email', function () {
    $existing = $this->createUser('local-account', 'jane@example.com');

    expect(($this->lookup)()->id)->toBe($existing->id);
});

it('matches an existing user by username', function () {
    $existing = $this->createUser('jane@example.com', 'other@example.com');

    expect(($this->lookup)()->id)->toBe($existing->id);
});

it('matches an existing email when the NameID’s case differs (#242)', function () {
    $existing = $this->createUser('dande.sun@example.com');

    expect(($this->lookup)('Dande.Sun@Example.com')->id)->toBe($existing->id)
        ->and(User::find()->status(null)->count())->toBe(2); // admin + the existing user: none created
});

it('matches an existing username when the NameID’s case differs', function () {
    $existing = $this->createUser('JSmith', 'jsmith@example.com');

    expect(($this->lookup)('jsmith')->id)->toBe($existing->id);
});

it('prefers the exact match over case-insensitive ones', function () {
    // Craft only enforces unique emails for active/pending users, so legacy data can hold both
    $this->createUser('case.user', 'case.user@example.com', ['active' => false]);
    $exact = $this->createUser('Case.User', 'Case.User@example.com');

    expect(($this->lookup)('Case.User@example.com')->id)->toBe($exact->id);
});

it('rejects ambiguous case-insensitive matches instead of picking one', function () {
    // Craft only enforces unique usernames for active/pending users, so legacy data can hold both
    $this->createUser('dup.user@example.com', 'a@example.com', ['active' => false]);
    $this->createUser('DUP.USER@example.com', 'b@example.com');

    expect(fn () => ($this->lookup)('Dup.User@example.com'))
        ->toThrow(RuntimeException::class, 'Multiple users match this login.');
});

it('rejects a NameID that is one user’s username and another user’s email', function () {
    $this->createUser('shared@example.com', 'first@example.com');
    $this->createUser('second-user', 'shared@example.com');

    expect(fn () => ($this->lookup)('shared@example.com'))
        ->toThrow(RuntimeException::class, 'Multiple users match this login.');
});

it('returns a new, unsaved user for an unknown NameID when createUser is on', function () {
    $user = ($this->lookup)();

    expect($user->id)->toBeNull()
        ->and($user->username)->toBe('jane@example.com')
        ->and($user->admin)->toBeFalse();
});

it('rejects an unknown NameID when createUser is off', function () {
    $this->settings->createUser = false;

    expect(fn () => ($this->lookup)())->toThrow(RuntimeException::class, 'System doesn’t have permission to create a new user.');
    expect(User::find()->status(null)->count())->toBe(1);
});

it('rejects an assertion without a NameID', function () {
    expect(fn () => ($this->lookup)(tweak: fn (SamlResponse $r, Assertion $a) => $a->setNameId(null)))
        ->toThrow(InvalidMessage::class, 'Name ID is missing.');
});

it('rejects a Response without assertions', function () {
    expect(fn () => ($this->lookup)(tweak: fn (SamlResponse $r) => $r->setAssertions([])))
        ->toThrow(InvalidMessage::class);
});

it('rejects a blank NameID', function () {
    expect(fn () => ($this->lookup)('  '))->toThrow(InvalidMessage::class);
});

it('identifies the user by the IdP’s nameIdOverride attribute', function () {
    $this->idp->nameIdOverride = 'employeeId';

    $user = ($this->lookup)(tweak: fn (SamlResponse $r, Assertion $a) => $a->setAttributes(['employeeId' => ['emp-42']]));

    expect($user->username)->toBe('emp-42');
});

it('identifies the user by the nameIdAttributeOverride setting, even without a NameID', function () {
    $this->settings->nameIdAttributeOverride = ClaimTypes::EMAIL_ADDRESS;
    $existing = $this->createUser('jane', 'jane@example.com');

    $user = ($this->lookup)('someone-else@example.com', fn (SamlResponse $r, Assertion $a) => $a->setNameId(null));

    expect($user->id)->toBe($existing->id);
});

it('rejects the Response when the nameIdOverride attribute is missing', function () {
    $this->settings->nameIdAttributeOverride = 'employeeId';

    expect(fn () => ($this->lookup)())->toThrow(InvalidMessage::class);
});

it('lets a UserQueryCriteria listener replace the default lookup', function () {
    $target = $this->createUser('matched-by-event', 'event@example.com');
    Event::listen(function (UserQueryCriteria $event) use ($target) {
        expect($event->usernameOrEmail)->toBe('jane@example.com');
        $event->applyDefaultCriteria = false;
        $event->userQuery->id($target->id);
    });

    expect(($this->lookup)()->id)->toBe($target->id);
});

it('lets a UserQueryCriteria listener narrow the default lookup', function () {
    $this->createUser('jane@example.com');
    Event::listen(function (UserQueryCriteria $event) {
        $event->userQuery->id(-1);
    });

    expect(($this->lookup)()->id)->toBeNull();
});
