<?php

declare(strict_types=1);

namespace flipbox\saml\sp\events;

use SAML2\AuthnRequest as SamlAuthnRequest;

/**
 * An AuthnRequest was created. Listeners may change it before it's signed and sent.
 */
class AuthnRequest
{
    public function __construct(public SamlAuthnRequest $message) {}
}
