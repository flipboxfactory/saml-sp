<?php

declare(strict_types=1);

namespace flipbox\saml\sp\controllers;

use flipbox\saml\core\controllers\messages\AbstractLogoutController;
use flipbox\saml\core\records\AbstractProvider;
use flipbox\saml\sp\traits\SamlPluginEnsured;

class LogoutController extends AbstractLogoutController
{
    use SamlPluginEnsured;

    protected function getRemoteProvider(?string $uid = null): ?AbstractProvider
    {
        return $this->getPlugin()->getProvider()->findByIdp($uid ? ['uid' => $uid] : [])->first();
    }
}
