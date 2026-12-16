<?php

declare(strict_types=1);

use flipbox\saml\core\exceptions\InvalidMetadata;
use flipbox\saml\sp\events\AuthnRequest as AuthnRequestCreated;
use flipbox\saml\sp\records\ProviderRecord;
use flipbox\saml\sp\tests\Support\KeyPair;
use Illuminate\Support\Facades\Event;
use RobRichards\XMLSecLibs\XMLSecurityKey;
use SAML2\AuthnRequest;
use SAML2\Constants;
use SAML2\DOMDocumentFactory;
use SAML2\Message;

beforeEach(function () {
    $this->sp = $this->createSp();
    $this->idp = $this->createIdp([KeyPair::named('idp')]);
});

it('prefers the IdP’s HTTP-POST SSO service and addresses the SP and IdP', function () {
    $created = [];
    Event::listen(AuthnRequestCreated::class, function (AuthnRequestCreated $event) use (&$created) {
        $created[] = $event->message;
    });

    $request = $this->plugin()->getAuthnRequest()->create($this->sp, $this->idp);

    expect($request->getProtocolBinding())->toBe(Constants::BINDING_HTTP_POST)
        ->and($request->getDestination())->toBe(self::IDP_SSO_URL)
        ->and($request->getIssuer()?->getValue())->toBe($this->sp->getEntityId())
        ->and($request->getAssertionConsumerServiceURL())->toBe($this->sp->getLoginEndpoint())
        ->and($request->getId())->toMatch('/^_[0-9a-f]+$/')
        ->and($created)->toBe([$request]);
});

it('falls back to the first SSO service when the IdP has no HTTP-POST binding', function () {
    $this->idp->setMetadataXml(self::idpMetadataXml(self::IDP_ENTITY_ID, [KeyPair::named('idp')], Constants::BINDING_HTTP_REDIRECT));

    expect($this->plugin()->getAuthnRequest()->create($this->sp, $this->idp)->getProtocolBinding())
        ->toBe(Constants::BINDING_HTTP_REDIRECT);
});

it('rejects an IdP without an SSO service', function () {
    $idp = new ProviderRecord(['providerType' => ProviderRecord::TYPE_IDP]);
    $idp->setMetadataXml('<md:EntityDescriptor xmlns:md="urn:oasis:names:tc:SAML:2.0:metadata" entityID="https://no-sso.example.com"><md:IDPSSODescriptor protocolSupportEnumeration="urn:oasis:names:tc:SAML:2.0:protocol"/></md:EntityDescriptor>');

    $this->plugin()->getAuthnRequest()->create($this->sp, $idp);
})->throws(InvalidMetadata::class, 'IdP Metadata is missing SSO Service');

it('signs with the SP’s key when signAuthnRequest is on', function () {
    $this->plugin()->getSettings()->signAuthnRequest = true;

    $request = $this->plugin()->getAuthnRequest()->create($this->sp, $this->idp);
    $xml = $request->toSignedXML();
    $parsed = Message::fromXML(DOMDocumentFactory::fromString($xml->ownerDocument->saveXML($xml))->documentElement);

    $certificate = new XMLSecurityKey(XMLSecurityKey::RSA_SHA256, ['type' => 'public']);
    $certificate->loadKey($this->sp->keychain->getDecryptedCertificate(), false, true);

    expect($parsed)->toBeInstanceOf(AuthnRequest::class)
        ->and($parsed->validate($certificate))->toBeTrue();
});

it('doesn’t sign when signAuthnRequest is off', function () {
    $this->plugin()->getSettings()->signAuthnRequest = false;

    expect($this->plugin()->getAuthnRequest()->create($this->sp, $this->idp)->getSignatureKey())->toBeNull();
});

it('doesn’t sign when the SP has no key pair', function () {
    $this->plugin()->getSettings()->signAuthnRequest = true;

    $this->sp->setKeychain(null);

    expect($this->plugin()->getAuthnRequest()->create($this->sp, $this->idp)->getSignatureKey())->toBeNull();
});
