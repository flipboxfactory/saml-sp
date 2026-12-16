<?php

declare(strict_types=1);

namespace flipbox\saml\sp\services;

use CraftCms\Cms\User\Elements\User;
use flipbox\saml\core\exceptions\InvalidMessage;
use flipbox\saml\core\records\AbstractProvider;
use flipbox\saml\core\services\AbstractProviderIdentityService;
use flipbox\saml\sp\records\ProviderIdentityRecord;
use flipbox\saml\sp\services\login\AssertionTrait;
use SAML2\Assertion;
use SAML2\Response as SamlResponse;

class ProviderIdentity extends AbstractProviderIdentityService
{
    use AssertionTrait;

    /**
     * The assertion's NameID, or, when it has none, the IdP's `nameIdOverride` attribute.
     */
    private function getNameId(Assertion $assertion, AbstractProvider $idpProvider): string
    {
        if ($assertion->getNameId() === null && $idpProvider->nameIdOverride) {
            $value = $assertion->getAttributes()[$idpProvider->nameIdOverride][0] ?? null;
        } else {
            $value = $assertion->getNameId()?->getValue();
        }

        if (! is_string($value) || $value === '') {
            throw new InvalidMessage('Name ID is missing.');
        }

        return $value;
    }

    /**
     * The user's identity at the IdP for this Response (unsaved), with the session index from the assertion.
     */
    public function getByUserAndResponse(
        User $user,
        SamlResponse $response,
        AbstractProvider $serviceProvider,
        AbstractProvider $idpProvider,
    ): ProviderIdentityRecord {
        $firstAssertion = $this->getFirstAssertion($response, $serviceProvider);
        $identity = $this->forceGet($this->getNameId($firstAssertion, $idpProvider), $idpProvider);

        $identity->userId = (int) $user->id;
        $identity->enabled = true;
        $identity->sessionId = $firstAssertion->getSessionIndex();

        return $identity;
    }

    protected function forceGet(string $nameId, AbstractProvider $provider): ProviderIdentityRecord
    {
        /** @var ProviderIdentityRecord|null $identity */
        $identity = $this->findByNameId($nameId, $provider)->first();

        return $identity ?? new ProviderIdentityRecord(['providerId' => $provider->id, 'nameId' => $nameId]);
    }
}
