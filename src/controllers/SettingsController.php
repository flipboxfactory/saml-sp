<?php

declare(strict_types=1);

namespace flipbox\saml\sp\controllers;

use flipbox\saml\core\controllers\AbstractSettingsController;
use flipbox\saml\sp\traits\SamlPluginEnsured;

class SettingsController extends AbstractSettingsController
{
    use SamlPluginEnsured;
}
