<?php

declare(strict_types=1);

namespace flipbox\saml\sp\services;

use CraftCms\Cms\User\Elements\User;
use flipbox\saml\core\services\PluginService;
use flipbox\saml\sp\events\UserTransformed;
use flipbox\saml\sp\events\UserTransforming;
use flipbox\saml\sp\models\Settings;
use flipbox\saml\sp\records\ProviderIdentityRecord;
use flipbox\saml\sp\records\ProviderRecord;
use flipbox\saml\sp\Saml;
use flipbox\saml\sp\services\login\AssertionTrait;
use SAML2\Response as SamlResponse;

class Login extends PluginService
{
    use AssertionTrait;

    /**
     * Applies the (validated) Response to the user and saves them.
     */
    public function transformToUser(User $user, SamlResponse $response, ProviderRecord $idp, ProviderRecord $sp, Settings $settings): User
    {
        event(new UserTransforming($user, $response));

        Saml::getInstance()->getUser()->sync($user, $response, $idp, $sp, $settings);

        event(new UserTransformed($user, $response));

        return $user;
    }

    /**
     * Logs the identity's user in and records the login.
     */
    public function byIdentity(ProviderIdentityRecord $identityRecord): void
    {
        Saml::getInstance()->getUser()->login($identityRecord);

        $identityRecord->lastLoginDate = now();
        Saml::getInstance()->getProviderIdentity()->save($identityRecord);
    }
}
