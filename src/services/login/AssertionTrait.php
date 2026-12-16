<?php

declare(strict_types=1);

namespace flipbox\saml\sp\services\login;

use flipbox\saml\core\exceptions\InvalidMessage;
use flipbox\saml\core\helpers\SecurityHelper;
use flipbox\saml\core\records\AbstractProvider;
use SAML2\Assertion;
use SAML2\EncryptedAssertion;
use SAML2\Response as SamlResponse;

/**
 * Reads a Response's assertions, decrypting encrypted ones with this SP's key.
 */
trait AssertionTrait
{
    public function getFirstAssertion(SamlResponse $response, AbstractProvider $serviceProvider): Assertion
    {
        return $this->getAssertions($response, $serviceProvider)[0]
            ?? throw new InvalidMessage('Invalid message. No assertions found in response.');
    }

    /**
     * The Response's assertions, decrypted. They replace the Response's own assertions, so this decrypts once.
     *
     * @return list<Assertion>
     */
    protected function getAssertions(SamlResponse $response, AbstractProvider $ownProvider): array
    {
        $assertions = [];
        foreach ($response->getAssertions() as $assertion) {
            if ($assertion instanceof EncryptedAssertion) {
                $keychain = $ownProvider->keychain ?? throw new InvalidMessage('The assertion is encrypted, but this service provider has no key pair.');
                $assertion = SecurityHelper::decryptAssertion($assertion, $keychain->getDecryptedKey());
            }
            $assertions[] = $assertion;
        }

        $response->setAssertions($assertions);

        return $assertions;
    }
}
