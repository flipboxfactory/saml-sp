<?php

declare(strict_types=1);

namespace flipbox\saml\sp\tests\Support;

use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;
use flipbox\keychain\KeyChain;
use flipbox\saml\core\helpers\ClaimTypes;
use flipbox\saml\core\helpers\MessageHelper;
use flipbox\saml\sp\records\ProviderRecord;
use Illuminate\Testing\TestResponse;
use RobRichards\XMLSecLibs\XMLSecurityKey;
use RuntimeException;
use SAML2\Assertion;
use SAML2\Constants;
use SAML2\DOMDocumentFactory;
use SAML2\EncryptedAssertion;
use SAML2\Message;
use SAML2\Response as SamlResponse;
use SAML2\XML\saml\Issuer;
use SAML2\XML\saml\NameID;
use SAML2\XML\saml\SubjectConfirmation;
use SAML2\XML\saml\SubjectConfirmationData;

/**
 * Providers and IdP Responses for the SSO tests: this site's SP, a partner IdP, and Responses signed by it.
 */
trait BuildsSaml
{
    public const IDP_ENTITY_ID = 'https://idp.example.com/metadata';

    public const IDP_SSO_URL = 'https://idp.example.com/sso';

    /**
     * This site's own service provider, saved, with a key pair (to decrypt assertions and sign AuthnRequests).
     */
    protected function createSp(bool $withKey = true, ?string $entityId = null): ProviderRecord
    {
        $plugin = $this->plugin();
        $provider = new ProviderRecord(['providerType' => ProviderRecord::TYPE_SP, 'entityId' => $entityId]);
        $provider->generateUid();

        if ($withKey) {
            $provider->setKeychain(KeyChain::getInstance()->getService()->generateOpenssl(['pluginHandle' => 'saml-sp']));
        }

        $provider->setMetadataModel($plugin->getMetadata()->create($plugin->getSettings(), $provider));
        $provider->entityId = (string) $provider->getEntityId();
        // As AbstractProviderService::create() does: prepareForSave() hashes `metadata` before writing the model's XML
        $provider->metadata = $provider->toXmlString();

        /** @var ProviderRecord */
        return $plugin->getProvider()->save($provider);
    }

    /**
     * A partner IdP, saved, that signs with the given key pairs (none: metadata without signing keys).
     *
     * @param  KeyPair[]  $signers
     * @param  array<string, mixed>  $attributes
     */
    protected function createIdp(array $signers = [], string $entityId = self::IDP_ENTITY_ID, array $attributes = []): ProviderRecord
    {
        $idp = new ProviderRecord(['providerType' => ProviderRecord::TYPE_IDP, 'label' => 'Test IdP', ...$attributes]);
        $idp->generateUid();
        $idp->setMetadataXml(self::idpMetadataXml($entityId, $signers));
        $idp->setMapping([
            ['attributeName' => ClaimTypes::EMAIL_ADDRESS, 'craftProperty' => 'email'],
            ['attributeName' => ClaimTypes::GIVEN_NAME, 'craftProperty' => 'firstName'],
            ['attributeName' => ClaimTypes::SURNAME, 'craftProperty' => 'lastName'],
        ]);

        /** @var ProviderRecord */
        return $this->plugin()->getProvider()->save($idp);
    }

    /**
     * @param  KeyPair[]  $signers
     */
    protected static function idpMetadataXml(string $entityId, array $signers = [], string $ssoBinding = Constants::BINDING_HTTP_POST): string
    {
        $keys = implode('', array_map(fn (KeyPair $k) => sprintf(
            '<md:KeyDescriptor use="signing"><ds:KeyInfo xmlns:ds="http://www.w3.org/2000/09/xmldsig#"><ds:X509Data><ds:X509Certificate>%s</ds:X509Certificate></ds:X509Data></ds:KeyInfo></md:KeyDescriptor>',
            $k->certificateBody(),
        ), $signers));

        return sprintf(
            '<?xml version="1.0"?><md:EntityDescriptor xmlns:md="urn:oasis:names:tc:SAML:2.0:metadata" entityID="%s">'.
            '<md:IDPSSODescriptor protocolSupportEnumeration="urn:oasis:names:tc:SAML:2.0:protocol">%s'.
            '<md:SingleLogoutService Binding="%s" Location="https://idp.example.com/slo"/>'.
            '<md:SingleSignOnService Binding="%s" Location="%s"/>'.
            '</md:IDPSSODescriptor></md:EntityDescriptor>',
            htmlspecialchars($entityId), $keys, Constants::BINDING_HTTP_POST, $ssoBinding, self::IDP_SSO_URL,
        );
    }

    /**
     * Default user attributes in IdP Responses.
     *
     * @return array<string, string[]>
     */
    protected static function userAttributes(): array
    {
        return [
            ClaimTypes::EMAIL_ADDRESS => ['jane@example.com'],
            ClaimTypes::GIVEN_NAME => ['Jane'],
            ClaimTypes::SURNAME => ['Doe'],
            'groups' => ['Åqua', 'Teal'],
        ];
    }

    /**
     * A successful Response from the IdP for the SP, unsigned. Pass `$tweak` to change the Response or assertion.
     *
     * @param  callable(SamlResponse, Assertion): void|null  $tweak
     */
    protected function idpResponse(ProviderRecord $sp, ?callable $tweak = null, string $nameId = 'jane@example.com', ?array $attributes = null, string $issuer = self::IDP_ENTITY_ID): SamlResponse
    {
        $acs = (string) $sp->firstSpAcsService()?->getLocation();

        $response = new SamlResponse;
        $response->setIssuer(tap(new Issuer, fn (Issuer $i) => $i->setValue($issuer)));
        $response->setId(MessageHelper::generateId());
        $response->setDestination($acs);
        $response->setIssueInstant(time());
        $response->setStatus(['Code' => Constants::STATUS_SUCCESS]);

        $assertion = new Assertion;
        $assertion->setIssuer(tap(new Issuer, fn (Issuer $i) => $i->setValue($issuer)));
        $assertion->setNameId(tap(new NameID, fn (NameID $n) => $n->setValue($nameId)));
        $assertion->setValidAudiences([(string) $sp->getEntityId()]);
        $assertion->setNotBefore(time() - 300);
        $assertion->setNotOnOrAfter(time() + 300);
        $assertion->setAuthnInstant(time());
        $assertion->setSessionNotOnOrAfter(time() + 3600);
        $assertion->setSessionIndex(MessageHelper::generateId());
        $assertion->setAuthnContextClassRef(Constants::AC_PASSWORD_PROTECTED_TRANSPORT);
        $assertion->setAttributes($attributes ?? static::userAttributes());

        $data = new SubjectConfirmationData;
        $data->setNotOnOrAfter(time() + 300);
        $data->setRecipient($acs);
        $confirmation = new SubjectConfirmation;
        $confirmation->setMethod(Constants::CM_BEARER);
        $confirmation->setSubjectConfirmationData($data);
        $assertion->setSubjectConfirmation([$confirmation]);

        $response->setAssertions([$assertion]);

        if ($tweak) {
            $tweak($response, $assertion);
        }

        return $response;
    }

    /**
     * Sets InResponseTo on the Response and its SubjectConfirmationData.
     */
    protected static function inResponseTo(string $requestId): callable
    {
        return function (SamlResponse $response, Assertion $assertion) use ($requestId) {
            $response->setInResponseTo($requestId);
            foreach ($assertion->getSubjectConfirmation() as $confirmation) {
                $confirmation->getSubjectConfirmationData()?->setInResponseTo($requestId);
            }
        };
    }

    /**
     * Signs (and optionally encrypts) the Response, serialises it and parses it back, as the ACS receives it.
     */
    protected function sign(
        SamlResponse $response,
        ?KeyPair $responseSigner,
        ?KeyPair $assertionSigner = null,
        ?ProviderRecord $encryptFor = null,
        string $algorithm = XMLSecurityKey::RSA_SHA256,
    ): SamlResponse {
        return self::parse($this->toXml($response, $responseSigner, $assertionSigner, $encryptFor, $algorithm));
    }

    /**
     * The Response's XML, signed by `$responseSigner` (Response) and `$assertionSigner` (assertions).
     */
    protected function toXml(
        SamlResponse $response,
        ?KeyPair $responseSigner,
        ?KeyPair $assertionSigner = null,
        ?ProviderRecord $encryptFor = null,
        string $algorithm = XMLSecurityKey::RSA_SHA256,
    ): string {
        $assertions = [];
        foreach ($response->getAssertions() as $assertion) {
            if ($assertion instanceof Assertion && $assertionSigner) {
                $assertion->setSignatureKey($assertionSigner->signingKey($algorithm));
                $assertion->setCertificates([$assertionSigner->certificatePem]);
            }

            if ($assertion instanceof Assertion && $encryptFor) {
                $encrypted = new EncryptedAssertion;
                $encrypted->setAssertion($assertion, self::encryptionKey($encryptFor));
                $assertion = $encrypted;
            }

            $assertions[] = $assertion;
        }
        $response->setAssertions($assertions);

        if ($responseSigner) {
            $response->setSignatureKey($responseSigner->signingKey($algorithm));
            $response->setCertificates([$responseSigner->certificatePem]);
        }

        $element = $responseSigner ? $response->toSignedXML() : $response->toUnsignedXML();

        return (string) $element->ownerDocument?->saveXML($element);
    }

    protected static function encryptionKey(ProviderRecord $sp): XMLSecurityKey
    {
        $certificate = $sp->keychain?->getDecryptedCertificate() ?? throw new RuntimeException('The SP has no key pair.');

        $key = new XMLSecurityKey(XMLSecurityKey::RSA_OAEP_MGF1P, ['type' => 'public']);
        $key->loadKey($certificate, false, true);

        return $key;
    }

    protected static function parse(string $xml): SamlResponse
    {
        $message = Message::fromXML(DOMDocumentFactory::fromString($xml)->documentElement);
        if (! $message instanceof SamlResponse) {
            throw new RuntimeException('Not a Response.');
        }

        return $message;
    }

    /**
     * Posts the Response to the ACS, signed by `$responseSigner` and `$assertionSigner`.
     *
     * @param  array<string, mixed>  $extra
     */
    protected function postToAcs(
        SamlResponse $response,
        ?KeyPair $responseSigner,
        ?KeyPair $assertionSigner = null,
        ?string $relayState = null,
        string $uri = '/sso/login',
        ?ProviderRecord $encryptFor = null,
        array $extra = [],
    ): TestResponse {
        $data = ['SAMLResponse' => base64_encode($this->toXml($response, $responseSigner, $assertionSigner, $encryptFor)), ...$extra];
        if ($relayState !== null) {
            $data['RelayState'] = $relayState;
        }

        return $this->post($uri, $data);
    }

    protected function createUser(string $username, ?string $email = null, array $attributes = []): User
    {
        $user = new User(['username' => $username, 'email' => $email ?? $username, 'active' => true, 'pending' => false, ...$attributes]);
        if (! Elements::saveElement($user)) {
            throw new RuntimeException('Could not save user: '.json_encode($user->errors()->toArray()));
        }

        return $user;
    }
}
