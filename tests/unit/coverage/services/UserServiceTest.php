<?php

namespace flipbox\saml\sp\tests\unit\coverage\services;

use Codeception\Test\Unit;
use craft\db\Table;
use craft\elements\User as UserElement;
use craft\events\ElementEvent;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\helpers\Db;
use craft\models\FieldLayoutTab;
use flipbox\saml\core\exceptions\InvalidMessage;
use flipbox\saml\core\helpers\ClaimTypes;
use flipbox\saml\sp\events\UserQueryCriteria;
use flipbox\saml\sp\helpers\UserHelper;
use flipbox\saml\sp\records\ProviderIdentityRecord;
use flipbox\saml\sp\services\login\User as UserService;
use SAML2\XML\saml\NameID;
use yii\base\UserException;

class UserServiceTest extends Unit
{
    use \ServiceFixtures;
    use \ScopedEvents;

    protected function _before(): void
    {
        $this->setUpFixtures();
    }

    protected function _after(): void
    {
        $this->offScopedEvents();
        \Craft::$app->getUser()->logout(false);
        $this->tearDownFixtures();
    }

    public function testMatchesExistingUserByEmail(): void
    {
        $existing = $this->savedUser('local-account', $this->responseFactory->getEmail());
        $idp = $this->idp();
        $sp = $this->sp();

        $user = (new UserService())->getByResponse($this->signedResponse($idp, $sp), $sp, $idp, $this->settings());

        $this->assertSame($existing->id, $user->id);
    }

    public function testMatchesExistingUserByUsername(): void
    {
        $existing = $this->savedUser($this->responseFactory->getEmail(), 'other@example.com');
        $idp = $this->idp();
        $sp = $this->sp();

        $user = (new UserService())->getByResponse($this->signedResponse($idp, $sp), $sp, $idp, $this->settings());

        $this->assertSame($existing->id, $user->id);
    }

    /**
     * #242: Azure AD sent "Dande.Sun@…" for a user stored as "dande.sun@…". On Postgres the lookup missed,
     * a second (inactive) user was created and activating it failed with 'Email … has already been taken'.
     */
    public function testMatchesExistingUserWhenNameIdCaseDiffers(): void
    {
        $existing = $this->savedUser('dande.sun@example.com');

        $user = $this->getByNameId('Dande.Sun@Example.com', ['createUser' => true]);

        $this->assertSame($existing->id, $user->id);
    }

    public function testMatchesExistingUsernameWhenNameIdCaseDiffers(): void
    {
        $existing = $this->savedUser('JSmith', 'jsmith@example.com');

        $user = $this->getByNameId('jsmith', ['createUser' => true]);

        $this->assertSame($existing->id, $user->id);
    }

    public function testExactMatchWinsOverCaseInsensitiveMatch(): void
    {
        // Craft only enforces unique emails for active/pending users, so legacy data can hold both
        $this->savedUser('case.user@example.com');
        $exact = $this->savedUser('Case.User@example.com');

        $user = $this->getByNameId('Case.User@example.com');

        $this->assertSame($exact->id, $user->id);
    }

    public function testAmbiguousCaseInsensitiveMatchesAreRejected(): void
    {
        $this->savedUser('dup.user@example.com');
        $this->savedUser('DUP.USER@example.com');

        $this->expectException(UserException::class);
        $this->expectExceptionMessage('Multiple users match this login.');

        $this->getByNameId('Dup.User@example.com', ['createUser' => true]);
    }

    public function testUsernameOfOneUserAndEmailOfAnotherIsRejected(): void
    {
        $this->savedUser('shared@example.com', 'first@example.com');
        $this->savedUser('second-user', 'shared@example.com');

        $this->expectException(UserException::class);
        $this->expectExceptionMessage('Multiple users match this login.');

        $this->getByNameId('shared@example.com', ['createUser' => true]);
    }

    public function testUnknownUserIsCreatedUnsavedWhenAllowed(): void
    {
        $idp = $this->idp();
        $sp = $this->sp();

        $user = (new UserService())->getByResponse(
            $this->signedResponse($idp, $sp),
            $sp,
            $idp,
            $this->settings(['createUser' => true])
        );

        $this->assertNull($user->id);
        $this->assertSame($this->responseFactory->getEmail(), $user->username);
    }

    private function getByNameId(string $nameIdValue, array $settings = []): UserElement
    {
        $idp = $this->idp();
        $sp = $this->sp();
        $response = $this->signedResponse($idp, $sp);
        $nameId = new NameID();
        $nameId->setValue($nameIdValue);
        $response->getAssertions()[0]->setNameId($nameId);

        return (new UserService())->getByResponse(
            $response,
            $sp,
            $idp,
            $this->settings(['nameIdAttributeOverride' => null] + $settings)
        );
    }

    public function testUnknownUserIsRejectedWhenCreationDisabled(): void
    {
        $idp = $this->idp();
        $sp = $this->sp();

        $this->expectException(UserException::class);
        $this->expectExceptionMessage("System doesn't have permission to create a new user.");

        (new UserService())->getByResponse(
            $this->signedResponse($idp, $sp),
            $sp,
            $idp,
            $this->settings(['createUser' => false])
        );
    }

    public function testMissingNameIdIsRejected(): void
    {
        $idp = $this->idp();
        $sp = $this->sp();
        $response = $this->signedResponse($idp, $sp);
        $response->getAssertions()[0]->setNameId(null);

        $this->expectException(InvalidMessage::class);
        $this->expectExceptionMessage('Name ID is missing.');

        (new UserService())->getByResponse($response, $sp, $idp, $this->settings(['nameIdAttributeOverride' => null]));
    }

    public function testProviderNameIdOverrideUsesAttribute(): void
    {
        $idp = $this->idp();
        $idp->nameIdOverride = 'employeeId';
        $sp = $this->sp();
        $response = $this->signedResponse($idp, $sp);
        $response->getAssertions()[0]->setAttributes(['employeeId' => ['emp-42']]);

        $user = (new UserService())->getByResponse($response, $sp, $idp, $this->settings(['nameIdAttributeOverride' => null]));

        $this->assertSame('emp-42', $user->username);
    }

    public function testCustomCriteriaEventReplacesDefaultLookup(): void
    {
        $target = $this->savedUser('matched-by-event', 'event@example.com');
        $this->onEvent(
            UserService::class,
            UserService::EVENT_GET_CUSTOM_USER_CRITERIA,
            function(UserQueryCriteria $event) use ($target) {
                $this->assertSame($this->responseFactory->getEmail(), $event->usernameOrEmail);
                $event->applyDefaultCriteria = false;
                $event->userQuery->id($target->id);
            }
        );
        $idp = $this->idp();
        $sp = $this->sp();

        $user = (new UserService())->getByResponse($this->signedResponse($idp, $sp), $sp, $idp, $this->settings());

        $this->assertSame($target->id, $user->id);
    }

    public function testSyncMapsAttributesSavesUserAndFiresEvent(): void
    {
        $idp = $this->idp();
        $sp = $this->sp();
        $events = [];
        $service = new UserService();
        $service->on(UserService::EVENT_BEFORE_USER_SAVE, function(ElementEvent $event) use (&$events) {
            $events[] = $event->isNew;
        });
        $user = new UserElement(['username' => $this->responseFactory->getEmail()]);

        $service->sync($user, $this->signedResponse($idp, $sp), $idp, $sp, $this->settings());

        $this->assertNotNull($user->id);
        $this->assertSame([true], $events);
        $this->assertSame($this->responseFactory->getEmail(), $user->email);
        $this->assertSame($this->responseFactory->getFirstName(), $user->firstName);
        $this->assertSame($this->responseFactory->getLastName(), $user->lastName);
    }

    public function testSyncThrowsWhenUserCannotBeSaved(): void
    {
        $idp = $this->idp();
        $sp = $this->sp();
        $response = $this->signedResponse($idp, $sp);
        $response->getAssertions()[0]->setAttributes([ClaimTypes::EMAIL_ADDRESS => ['not-an-email']]);

        $this->expectException(UserException::class);
        $this->expectExceptionMessage('User save failed');

        (new UserService())->sync(new UserElement(['username' => 'bad-email']), $response, $idp, $sp, $this->settings());
    }

    public function testInactiveUserIsDeniedWhenEnablingIsOff(): void
    {
        $user = $this->savedUser('suspended@example.com');
        \Craft::$app->getUsers()->suspendUser($user);
        $idp = $this->idp();
        $sp = $this->sp();

        $this->expectException(UserException::class);
        $this->expectExceptionMessage('User access denied.');

        (new UserService())->sync($user, $this->signedResponse($idp, $sp), $idp, $sp, $this->settings(['enableUsers' => false]));
    }

    public function testInactiveUserIsReEnabledWhenAllowed(): void
    {
        $user = $this->savedUser('suspended2@example.com');
        \Craft::$app->getUsers()->suspendUser($user);
        $this->assertFalse(UserHelper::isUserActive($user));
        $idp = $this->idp();
        $sp = $this->sp();

        (new UserService())->sync($user, $this->signedResponse($idp, $sp), $idp, $sp, $this->settings(['enableUsers' => true]));

        $reloaded = \Craft::$app->getUsers()->getUserById($user->id);
        $this->assertTrue(UserHelper::isUserActive($reloaded));
    }

    public function testAssertionWithoutAttributesFallsBackToUsernameAsEmail(): void
    {
        $idp = $this->idp();
        $sp = $this->sp();
        $response = $this->signedResponse($idp, $sp);
        $response->getAssertions()[0]->setAttributes([]);
        $user = new UserElement(['username' => 'fallback@example.com']);

        (new UserService())->sync($user, $response, $idp, $sp, $this->settings());

        $this->assertSame('fallback@example.com', $user->email);
    }

    public function testSettingsMapWithCallableIsUsedWhenProviderHasNoMapping(): void
    {
        $idp = $this->idp();
        $idp->setMapping([]);
        $sp = $this->sp();
        $received = null;
        $settings = $this->settings([
            'responseAttributeMap' => [
                ClaimTypes::EMAIL_ADDRESS => 'email',
                'groups' => function(UserElement $user, array $attribute) use (&$received) {
                    $received = $attribute;
                    $user->firstName = 'From callable';
                },
            ],
        ]);
        $user = new UserElement(['username' => 'callable@example.com']);

        (new UserService())->sync($user, $this->signedResponse($idp, $sp), $idp, $sp, $settings);

        $this->assertSame($this->responseFactory->getEmail(), $user->email);
        $this->assertSame('From callable', $user->firstName);
        // callables get every value, not just the first
        $this->assertSame(['groups' => $this->responseFactory->getGroups()], $received);
    }

    public function testProviderMappingCannotSetProtectedUserProperties(): void
    {
        $user = $this->savedUser('protected@example.com');
        $originalId = $user->id;
        $idp = $this->idp();
        $idp->setMapping([
            ['attributeName' => ClaimTypes::EMAIL_ADDRESS, 'craftProperty' => 'email'],
            ['attributeName' => 'isAdmin', 'craftProperty' => 'admin'],
            ['attributeName' => 'isSuspended', 'craftProperty' => 'suspended'],
            ['attributeName' => 'pw', 'craftProperty' => 'newPassword'],
            ['attributeName' => 'userId', 'craftProperty' => 'id'],
        ]);
        $sp = $this->sp();
        $response = $this->signedResponse($idp, $sp);
        $response->getAssertions()[0]->setAttributes([
            ClaimTypes::EMAIL_ADDRESS => ['protected@example.com'],
            'isAdmin' => ['1'],
            'isSuspended' => ['1'],
            'pw' => ['idp-chosen-password'],
            'userId' => ['1'],
        ]);

        (new UserService())->sync($user, $response, $idp, $sp, $this->settings());

        $this->assertSame($originalId, $user->id);
        $reloaded = \Craft::$app->getUsers()->getUserById($originalId);
        $this->assertFalse((bool)$reloaded->admin);
        $this->assertFalse((bool)$reloaded->suspended);
        $this->assertNull($user->newPassword);
        $this->assertSame('protected@example.com', $reloaded->email);
    }

    public function testSettingsMapCannotSetAdmin(): void
    {
        $idp = $this->idp();
        $idp->setMapping([]);
        $sp = $this->sp();
        $response = $this->signedResponse($idp, $sp);
        $response->getAssertions()[0]->setAttributes([
            ClaimTypes::EMAIL_ADDRESS => ['settings-admin@example.com'],
            'isAdmin' => ['1'],
        ]);
        $settings = $this->settings([
            'responseAttributeMap' => [
                ClaimTypes::EMAIL_ADDRESS => 'email',
                'isAdmin' => 'admin',
            ],
        ]);
        $user = new UserElement(['username' => 'settings-admin@example.com']);

        (new UserService())->sync($user, $response, $idp, $sp, $settings);

        $reloaded = \Craft::$app->getUsers()->getUserById($user->id);
        $this->assertFalse((bool)$reloaded->admin);
        $this->assertSame('settings-admin@example.com', $reloaded->email);
    }

    public function testAttributeMappedToCustomField(): void
    {
        $field = new PlainText(['name' => 'Department', 'handle' => 'department']);
        $this->assertTrue(\Craft::$app->getFields()->saveField($field));
        $layout = \Craft::$app->getFields()->getLayoutByType(UserElement::class);
        $tab = new FieldLayoutTab(['layout' => $layout, 'name' => 'Content']);
        $tab->setElements([new CustomField($field)]);
        $layout->setTabs([$tab]);
        $this->assertTrue(\Craft::$app->getUsers()->saveLayout($layout));

        $idp = $this->idp();
        $idp->setMapping([['attributeName' => 'dept', 'craftProperty' => 'department']]);
        $sp = $this->sp();
        $response = $this->signedResponse($idp, $sp);
        $response->getAssertions()[0]->setAttributes(['dept' => ['Security', 'Ignored']]);
        $user = new UserElement(['username' => 'field@example.com', 'email' => 'field@example.com']);

        (new UserService())->sync($user, $response, $idp, $sp, $this->settings());

        $this->assertSame('Security', $user->getFieldValue('department'));
    }

    public function testLoginStartsSessionForActiveUser(): void
    {
        $user = $this->userWith(['active' => true]);
        $identity = new ProviderIdentityRecord(['userId' => $user->id]);

        $this->assertTrue($this->loginWithoutUaCheck($identity));

        $this->assertSame($user->id, \Craft::$app->getUser()->getId());
        // Craft's ActiveRecord stores dates as UTC DB strings
        $this->assertEqualsWithDelta(time(), (new \DateTime($identity->lastLoginDate, new \DateTimeZone('UTC')))->getTimestamp(), 60);
    }

    /**
     * login() used to activate any non-active user itself, regardless of Settings::$enableUsers.
     */
    public function testLoginRejectsPendingUser(): void
    {
        $user = $this->userWith(['pending' => true]);
        $this->assertSame(UserElement::STATUS_PENDING, $user->getStatus());

        $this->assertLoginRejected($user);
        $this->assertSame(
            UserElement::STATUS_PENDING,
            \Craft::$app->getUsers()->getUserById($user->id)->getStatus()
        );
    }

    public function testLoginRejectsSuspendedUser(): void
    {
        $user = $this->userWith(['active' => true]);
        \Craft::$app->getUsers()->suspendUser($user);

        $this->assertLoginRejected($user);
        $this->assertTrue((bool)UserElement::find()->id($user->id)->status(null)->one()->suspended);
    }

    public function testLoginRejectsLockedOutUser(): void
    {
        $user = $this->userWith(['active' => true]);
        // Craft doesn't store lockoutDate for new users, and a lock without one expires on load
        \Craft::$app->getDb()->createCommand()->update(Table::USERS, [
            'locked' => true,
            'invalidLoginCount' => 5,
            'lockoutDate' => Db::prepareDateForDb(new \DateTime()),
        ], ['id' => $user->id])->execute();

        $this->assertLoginRejected($user);
    }

    public function testSyncCreatesNewUsersActiveSoTheyCanLogIn(): void
    {
        $idp = $this->idp();
        $sp = $this->sp();
        $user = new UserElement(['username' => 'brand-new@example.com']);

        (new UserService())->sync($user, $this->signedResponse($idp, $sp), $idp, $sp, $this->settings(['enableUsers' => false]));

        $this->assertSame(UserElement::STATUS_ACTIVE, \Craft::$app->getUsers()->getUserById($user->id)->getStatus());
        $this->assertTrue($this->loginWithoutUaCheck(new ProviderIdentityRecord(['userId' => $user->id])));
        $this->assertSame($user->id, \Craft::$app->getUser()->getId());
    }

    private function userWith(array $attributes): UserElement
    {
        $handle = uniqid('saml');
        $user = new UserElement(array_merge(['username' => $handle, 'email' => $handle . '@example.com'], $attributes));
        $this->assertTrue(\Craft::$app->getElements()->saveElement($user, false));

        return $user;
    }

    private function assertLoginRejected(UserElement $user): void
    {
        $identity = new ProviderIdentityRecord(['userId' => $user->id]);
        try {
            $this->loginWithoutUaCheck($identity);
            $this->fail('Login should have been rejected.');
        } catch (UserException $e) {
            $this->assertSame('User login failed.', $e->getMessage());
        }

        $this->assertTrue(\Craft::$app->getUser()->getIsGuest());
        $this->assertEmpty($identity->lastLoginDate);
    }

    private function loginWithoutUaCheck(ProviderIdentityRecord $identity): bool
    {
        // CLI test requests have no user agent/IP, which Craft otherwise requires for a session
        $general = \Craft::$app->getConfig()->getGeneral();
        $requireUa = $general->requireUserAgentAndIpForSession;
        $general->requireUserAgentAndIpForSession = false;
        try {
            return (new UserService())->login($identity);
        } finally {
            $general->requireUserAgentAndIpForSession = $requireUa;
        }
    }
}
