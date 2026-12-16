<?php

declare(strict_types=1);

namespace flipbox\saml\sp\controllers\cp\view\metadata;

use flipbox\saml\core\controllers\cp\view\metadata\AbstractDefaultController;
use flipbox\saml\sp\traits\SamlPluginEnsured;

class DefaultController extends AbstractDefaultController
{
    use SamlPluginEnsured;
}
