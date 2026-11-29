<?php

declare(strict_types=1);

namespace flipbox\saml\sp\controllers\cp\view\keychain;

use CraftCms\Cms\Plugin\Contracts\PluginInterface;
use flipbox\keychain\controllers\cp\view\AbstractEditController;
use flipbox\saml\sp\Saml;

/**
 * KeyChain's screens under SAML SP (`saml-sp/keychain`).
 */
class EditController extends AbstractEditController
{
    protected function getPlugin(): PluginInterface
    {
        return Saml::getInstance();
    }
}
