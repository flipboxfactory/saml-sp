<?php

declare(strict_types=1);

namespace flipbox\saml\sp\services\messages;

use flipbox\saml\core\exceptions\InvalidMetadata;
use flipbox\saml\core\helpers\MessageHelper;
use flipbox\saml\core\records\AbstractProvider;
use flipbox\saml\core\services\PluginService;
use flipbox\saml\sp\events\AuthnRequest as AuthnRequestCreated;
use flipbox\saml\sp\models\Settings;
use flipbox\saml\sp\records\ProviderRecord;
use SAML2\AuthnRequest as SamlAuthnRequest;
use SAML2\Constants;
use SAML2\XML\md\EndpointType;
use SAML2\XML\saml\Issuer;

class AuthnRequest extends PluginService
{
    private function firstIdpSsoService(AbstractProvider $identityProvider): EndpointType
    {
        return $identityProvider->firstIdpSsoService(Constants::BINDING_HTTP_POST)
            ?? $identityProvider->firstIdpSsoService()
            ?? throw new InvalidMetadata('IdP Metadata is missing SSO Service');
    }

    /**
     * An AuthnRequest from this SP to the IdP, signed when the SP has a key pair and `signAuthnRequest` is on.
     */
    public function create(ProviderRecord $serviceProvider, AbstractProvider $identityProvider): SamlAuthnRequest
    {
        $idpSsoService = $this->firstIdpSsoService($identityProvider);
        /** @var Settings $settings */
        $settings = $this->getPlugin()->getSettings();

        $authnRequest = new SamlAuthnRequest;
        $authnRequest->setAssertionConsumerServiceURL($serviceProvider->getLoginEndpoint());
        $authnRequest->setProtocolBinding($idpSsoService->getBinding());
        $authnRequest->setId(MessageHelper::generateId());
        $authnRequest->setIssueInstant(time());
        $authnRequest->setDestination($idpSsoService->getLocation());

        $issuer = new Issuer;
        $issuer->setValue((string) $serviceProvider->getEntityId());
        $authnRequest->setIssuer($issuer);

        if ($serviceProvider->keychain && $settings->signAuthnRequest) {
            $authnRequest->setSignatureKey($serviceProvider->keychainPrivateXmlSecurityKey());
        }

        event(new AuthnRequestCreated($authnRequest));

        return $authnRequest;
    }
}
