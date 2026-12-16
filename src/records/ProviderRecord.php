<?php

declare(strict_types=1);

namespace flipbox\saml\sp\records;

use flipbox\saml\core\helpers\UrlHelper;
use flipbox\saml\core\models\AbstractSettings;
use flipbox\saml\core\records\AbstractProvider;
use flipbox\saml\sp\Saml;

/**
 * An identity provider, or this site's own service provider.
 */
class ProviderRecord extends AbstractProvider
{
    public const TABLE_ALIAS = 'saml_sp_providers';

    protected function getDefaultSettings(): AbstractSettings
    {
        return Saml::getInstance()->getSettings();
    }

    /**
     * `/sso/login/{uid}` for an IdP: where it posts its Responses (the ACS).
     */
    public function getLoginPath(): string
    {
        return UrlHelper::buildEndpointUrl($this->getDefaultSettings(), UrlHelper::LOGIN_ENDPOINT, $this, false);
    }

    /**
     * `/sso/logout/{uid}` for an IdP: its single logout endpoint here.
     */
    public function getLogoutPath(): string
    {
        return UrlHelper::buildEndpointUrl($this->getDefaultSettings(), UrlHelper::LOGOUT_ENDPOINT, $this, false);
    }
}
