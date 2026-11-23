<?php

declare(strict_types=1);

namespace flipbox\saml\sp\fields;

use flipbox\saml\core\fields\AbstractExternalIdentity;
use flipbox\saml\sp\traits\SamlPluginEnsured;

class ExternalIdentity extends AbstractExternalIdentity
{
    use SamlPluginEnsured;
}
