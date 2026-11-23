<?php

declare(strict_types=1);

namespace flipbox\saml\sp;

use CraftCms\Cms\Auth\Enums\AuthError;
use CraftCms\Cms\Auth\Events\UserAuthenticating;
use CraftCms\Cms\Support\Facades\TemplateHooks;
use CraftCms\Cms\Support\Facades\Twig;
use CraftCms\Cms\View\TemplateMode;
use flipbox\saml\core\AbstractPlugin;
use flipbox\saml\core\containers\Saml2Container;
use flipbox\saml\sp\commands\MetadataCommand;
use flipbox\saml\sp\commands\RefreshMetadataCommand;
use flipbox\saml\sp\fields\ExternalIdentity;
use flipbox\saml\sp\models\Settings;
use flipbox\saml\sp\records\ProviderIdentityRecord;
use flipbox\saml\sp\records\ProviderRecord;
use flipbox\saml\sp\services\Login;
use flipbox\saml\sp\services\login\User;
use flipbox\saml\sp\services\login\UserGroups;
use flipbox\saml\sp\services\messages\AuthnRequest;
use flipbox\saml\sp\services\Provider;
use flipbox\saml\sp\services\ProviderIdentity;
use flipbox\saml\sp\twig\Extension;
use Illuminate\Support\Facades\Event;
use SAML2\Compat\AbstractContainer;
use SAML2\Compat\ContainerSingleton;

use function CraftCms\Cms\template;

/**
 * SAML Service Provider: single sign-on into Craft from identity providers.
 *
 * @method Settings getSettings()
 * @method Provider getProvider()
 * @method ProviderIdentity getProviderIdentity()
 */
class Saml extends AbstractPlugin
{
    public string $schemaVersion = '3.0.0';

    protected array $fieldTypes = [
        ExternalIdentity::class,
    ];

    protected array $commands = [
        MetadataCommand::class,
        RefreshMetadataCommand::class,
    ];

    public function boot(): void
    {
        parent::boot();

        // Only allow SAML sign-in (requireSsoLogin)
        Event::listen(UserAuthenticating::class, [static::class, 'onUserAuthenticating']);

        // SSO buttons on the control panel login screen
        TemplateHooks::register('cp.login.alternative-login-methods', function (array &$context) {
            $settings = $this->getSettings();

            return template('saml-sp/_hooks/login', [
                'providers' => $settings->enableCpLoginButtons ? $this->getProvider()->findByIdp()->get() : [],
                'requireSsoLogin' => $settings->requireSsoLogin,
            ], TemplateMode::Cp);
        });

        Twig::registerExtension(new Extension, TemplateMode::Site);
    }

    /**
     * Blocks password sign-in when `requireSsoLogin` is on.
     *
     * Craft 6 authenticates *without* checking the password when `performAuthentication` is false, so blocking must
     * set `authError` instead.
     */
    public static function onUserAuthenticating(UserAuthenticating $event): void
    {
        $plugin = static::getInstance();

        if (! $plugin instanceof self || ! $plugin->getSettings()->requireSsoLogin) {
            return;
        }

        $event->authError = AuthError::InvalidCredentials;
        $event->performAuthentication = true;
    }

    protected function services(): array
    {
        return [
            ...parent::services(),
            'authnRequest' => AuthnRequest::class,
            'login' => Login::class,
            'user' => User::class,
            'userGroups' => UserGroups::class,
            'provider' => Provider::class,
            'providerIdentity' => ProviderIdentity::class,
        ];
    }

    protected function controllers(): array
    {
        return [
            'login' => controllers\LoginController::class,
            'logout' => controllers\LogoutController::class,
            'metadata' => controllers\MetadataController::class,
            'settings' => controllers\SettingsController::class,
            'cp.general' => controllers\cp\view\GeneralController::class,
            'cp.metadata.default' => controllers\cp\view\metadata\DefaultController::class,
            'cp.metadata.edit' => controllers\cp\view\metadata\EditController::class,
            'cp.keychain.index' => controllers\cp\view\keychain\IndexController::class,
            'cp.keychain.edit' => controllers\cp\view\keychain\EditController::class,
        ];
    }

    protected static function createSettings(): Settings
    {
        return new Settings;
    }

    public function getAuthnRequest(): AuthnRequest
    {
        /** @var AuthnRequest */
        return $this->service('authnRequest');
    }

    public function getLogin(): Login
    {
        /** @var Login */
        return $this->service('login');
    }

    public function getUser(): User
    {
        /** @var User */
        return $this->service('user');
    }

    public function getUserGroups(): UserGroups
    {
        /** @var UserGroups */
        return $this->service('userGroups');
    }

    public function loadSaml2Container(): AbstractContainer
    {
        $container = new Saml2Container($this);
        ContainerSingleton::setContainer($container);

        return $container;
    }

    public function getProviderRecordClass(): string
    {
        return ProviderRecord::class;
    }

    public function getProviderIdentityRecordClass(): string
    {
        return ProviderIdentityRecord::class;
    }
}
