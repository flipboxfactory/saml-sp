<?php

declare(strict_types=1);

namespace flipbox\saml\sp\services\login;

use CraftCms\Cms\Auth\AuthMethods;
use CraftCms\Cms\Auth\Enums\AuthError;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User as UserElement;
use flipbox\saml\core\exceptions\InvalidMessage;
use flipbox\saml\core\helpers\ProviderHelper;
use flipbox\saml\core\services\PluginService;
use flipbox\saml\sp\events\UserQueryCriteria;
use flipbox\saml\sp\events\UserSaving;
use flipbox\saml\sp\helpers\UserHelper;
use flipbox\saml\sp\models\Settings;
use flipbox\saml\sp\records\ProviderIdentityRecord;
use flipbox\saml\sp\records\ProviderRecord;
use flipbox\saml\sp\Saml;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SAML2\Response as SamlResponse;

use function CraftCms\Cms\craftAuth;

/**
 * Finds or creates the Craft user for a SAML Response, applies the mapped attributes, and logs them in.
 */
class User extends PluginService
{
    use AssertionTrait;

    /**
     * The user the Response is for: matched by NameID (or the configured attribute) against usernames and emails,
     * or a new, unsaved user when `createUser` is on.
     */
    public function getByResponse(SamlResponse $response, ProviderRecord $serviceProvider, ProviderRecord $identityProvider, Settings $settings): UserElement
    {
        $username = null;
        $nameIdOverride = $settings->nameIdAttributeOverride ?? $identityProvider->nameIdOverride;

        if ($nameIdOverride) {
            foreach ($this->getAssertions($response, $serviceProvider) as $assertion) {
                $attributes = $assertion->getAttributes();
                if (isset($attributes[$nameIdOverride])) {
                    $username = $this->getAttributeValue($attributes[$nameIdOverride]);
                }
            }
        } else {
            $nameId = $this->getFirstAssertion($response, $serviceProvider)->getNameId()
                ?? throw new InvalidMessage('Name ID is missing.');
            $username = $nameId->getValue();
        }

        if (! is_string($username) || trim($username) === '') {
            throw new InvalidMessage('The Response doesn’t identify the user.');
        }

        return $this->forceGet($username);
    }

    /**
     * User properties an attribute mapping may never set: they control access and privileges, not profile data.
     */
    public const PROTECTED_PROPERTIES = [
        'id', 'uid', 'admin', 'active', 'pending', 'locked', 'suspended', 'archived', 'enabled', 'trashed',
        'password', 'newpassword', 'currentpassword', 'passwordresetrequired', 'lastpasswordchangedate',
        'lockoutdate', 'invalidlogincount', 'invalidloginwindowstart', 'verificationcode', 'verificationcodeissueddate',
    ];

    /**
     * Logs the identity's user in, if their account allows it (see {@see ensureCanLogin()}).
     *
     * Craft's own two-step verification is skipped: Craft trusts the IdP's authentication, as it does for OAuth.
     *
     * @throws RuntimeException if the user can't log in
     */
    public function login(ProviderIdentityRecord $identity): bool
    {
        $user = $this->ensureCanLogin($identity);

        craftAuth()->loginUsingId($user->id);
        $identity->lastLoginDate = now();

        return true;
    }

    /**
     * The identity's user, if their account allows a login: active, not suspended, pending or archived.
     *
     * A lockout from failed sign-in attempts doesn't block SAML logins. It protects the user's Craft credentials
     * (password, 2FA, passkeys), which SAML doesn't use, and with `requireSsoLogin` on, anyone could lock a user
     * out of SSO by trying passwords.
     *
     * @throws RuntimeException if the user can't log in
     */
    public function ensureCanLogin(ProviderIdentityRecord $identity): UserElement
    {
        $user = $identity->getUser() ?? throw new RuntimeException('User login failed.');

        if ($authError = $this->getAuthError($user)) {
            Saml::warning(sprintf('Login denied for user %s: %s', $user->id, $authError->value));

            throw new RuntimeException('User login failed.');
        }

        return $user;
    }

    private function getAuthError(UserElement $user): ?AuthError
    {
        $authMethods = app(AuthMethods::class);
        $authError = $authMethods->getAuthError($user, false);

        if ($authError !== AuthError::AccountLocked && $authError !== AuthError::AccountCooldown) {
            return $authError;
        }

        // Check everything else Craft checks, as if the account weren't locked
        $unlocked = clone $user;
        $unlocked->locked = false;

        return $authMethods->getAuthError($unlocked, false);
    }

    /**
     * Applies the Response to the user and saves them.
     */
    public function sync(UserElement $user, SamlResponse $response, ProviderRecord $idp, ProviderRecord $sp, Settings $settings): void
    {
        $this->construct($user, $response, $idp, $sp, $settings);
        $this->save($user);
    }

    protected function save(UserElement $user): void
    {
        event(new UserSaving($user, ! $user->id));

        if (! Elements::saveElement($user)) {
            Saml::error('User save failed: '.json_encode($user->errors()->toArray()));

            throw new RuntimeException('User save failed: '.json_encode($user->errors()->toArray()));
        }
    }

    protected function construct(UserElement $user, SamlResponse $response, ProviderRecord $idp, ProviderRecord $sp, Settings $settings): void
    {
        if (! $user->id) {
            $user->active = true;
            $user->pending = false;
        } elseif (! UserHelper::isUserActive($user)) {
            if (! $settings->enableUsers) {
                throw new RuntimeException('User access denied.');
            }

            UserHelper::enableUser($user);
        }

        foreach ($this->getAssertions($response, $sp) as $assertion) {
            if (count($assertion->getAttributes()) > 0) {
                $this->transform($user, $response, $idp, $sp, $settings);
            } else {
                Saml::warning('No attribute statements found! Trying to assign username as the email.');
                $user->email = $user->email ?: $user->username;
            }
        }
    }

    /**
     * Applies the IdP's attribute mapping (or the plugin's `responseAttributeMap`) to the user. Only mapped attributes
     * are applied.
     */
    protected function transform(UserElement $user, SamlResponse $response, ProviderRecord $idp, ProviderRecord $sp, Settings $settings): UserElement
    {
        $attributeMap = ProviderHelper::providerMappingToKeyValue($idp) ?: $settings->responseAttributeMap;

        foreach ($this->getAssertions($response, $sp) as $assertion) {
            foreach ($assertion->getAttributes() as $attributeName => $attributeValue) {
                if (isset($attributeMap[$attributeName])) {
                    $this->assignProperty($user, (string) $attributeName, $attributeValue, $attributeMap[$attributeName]);
                }
            }
        }

        return $user;
    }

    protected function assignProperty(UserElement $user, string $attributeName, mixed $attributeValue, mixed $craftProperty): void
    {
        $originalValues = $attributeValue;
        $value = $this->getAttributeValue($attributeValue);

        if (is_string($craftProperty)) {
            if (in_array(strtolower($craftProperty), self::PROTECTED_PROPERTIES, true)) {
                Saml::warning(sprintf('Ignoring the mapping of attribute %s to the protected user property %s.', $attributeName, $craftProperty));

                return;
            }

            $this->setSimpleProperty($user, $craftProperty, $value);
        } elseif (is_callable($craftProperty)) {
            $craftProperty($user, [$attributeName => $originalValues]);
        }
    }

    private function setSimpleProperty(UserElement $user, string $name, mixed $value): void
    {
        if ($user->getFieldLayout()?->getFieldByHandle($name) !== null) {
            $user->setFieldValue($name, $value);
        } else {
            $user->{$name} = $value;
        }
    }

    protected function forceGet(string $username): UserElement
    {
        if ($user = $this->getByUsernameOrEmail($username)) {
            return $user;
        }

        if (! Saml::getInstance()->getSettings()->createUser) {
            throw new RuntimeException('System doesn’t have permission to create a new user.');
        }

        return new UserElement(['username' => $username]);
    }

    /**
     * The one user whose username or email matches (case-insensitively). Ambiguous matches are refused.
     */
    protected function getByUsernameOrEmail(string $usernameOrEmail, bool $archived = false): ?UserElement
    {
        event($event = new UserQueryCriteria(UserElement::find(), $usernameOrEmail, $archived));

        if (! $event->applyDefaultCriteria) {
            /** @var UserElement|null */
            return $event->userQuery->one();
        }

        $value = mb_strtolower($event->usernameOrEmail);

        /** @var list<UserElement> $users */
        $users = $event->userQuery
            ->where(fn ($query) => $query
                ->where(DB::raw('lower(users.username)'), $value)
                ->orWhere(DB::raw('lower(users.email)'), $value))
            ->status(null)
            ->archived($event->archived)
            ->all();

        return $this->resolveSingleUser($users, $event->usernameOrEmail);
    }

    /**
     * @param  list<UserElement>  $users
     */
    private function resolveSingleUser(array $users, string $usernameOrEmail): ?UserElement
    {
        if (count($users) <= 1) {
            return $users[0] ?? null;
        }

        $exact = array_values(array_filter($users, fn (UserElement $user) => $user->username === $usernameOrEmail || $user->email === $usernameOrEmail));

        if (count($exact) === 1) {
            return $exact[0];
        }

        Saml::error(sprintf(
            'Login rejected: %d users match the SAML username/email, refusing to pick one. User IDs: %s',
            count($users),
            implode(', ', array_map(fn (UserElement $user) => (string) $user->id, $users)),
        ));

        throw new RuntimeException('Multiple users match this login. Contact your administrator.');
    }

    private function getAttributeValue(mixed $attributeValue): mixed
    {
        return is_array($attributeValue) ? ($attributeValue[0] ?? null) : $attributeValue;
    }
}
