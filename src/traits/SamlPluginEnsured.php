<?php

declare(strict_types=1);

namespace flipbox\saml\sp\traits;

use flipbox\saml\core\AbstractPlugin;
use flipbox\saml\sp\Saml;

trait SamlPluginEnsured
{
    public function getPlugin(): AbstractPlugin
    {
        return Saml::getInstance();
    }
}
