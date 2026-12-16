<?php

declare(strict_types=1);

namespace flipbox\saml\sp\controllers;

use flipbox\saml\core\controllers\AbstractMetadataController;
use flipbox\saml\sp\traits\SamlPluginEnsured;

class MetadataController extends AbstractMetadataController
{
    use SamlPluginEnsured;
}
