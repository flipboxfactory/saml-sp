<?php

declare(strict_types=1);

namespace flipbox\saml\sp\validators;

use flipbox\saml\core\AbstractPlugin;
use flipbox\saml\core\exceptions\InvalidMessage;
use flipbox\saml\core\helpers\SecurityHelper;
use flipbox\saml\core\records\AbstractProvider;
use Illuminate\Support\Facades\Log;
use SAML2\Assertion as SamlAssertion;
use SAML2\Assertion\Validation\AssertionConstraintValidator;
use SAML2\Assertion\Validation\ConstraintValidator;
use SAML2\Assertion\Validation\Result;
use SAML2\Assertion\Validation\SubjectConfirmationConstraintValidator;
use SAML2\Configuration\Destination;
use SAML2\EncryptedAssertion;
use SAML2\Response;
use SAML2\XML\saml\SubjectConfirmation;

class Assertion
{
    /**
     * @var AbstractProvider
     */
    private $identityProvider;

    /**
     * @var AbstractProvider
     */
    private $serviceProvider;

    private bool $requireSignature = true;

    /**
     * @var Response
     */
    private $response;

    /**
     * @var array<AssertionConstraintValidator|SubjectConfirmationConstraintValidator|SignedElement>
     */
    private array $validators = [];

    private InResponseTo $inResponseTo;

    /**
     * Assertion constructor.
     *
     * @param  InResponseTo|null  $inResponseTo  shared with the Response validator so a request ID is consumed once
     *
     * @throws \Exception
     */
    public function __construct(
        Response $response,
        AbstractProvider $identityProvider,
        AbstractProvider $serviceProvider,
        bool $requireSignature = true,
        ?InResponseTo $inResponseTo = null,
    ) {
        $this->identityProvider = $identityProvider;
        $this->serviceProvider = $serviceProvider;
        $this->response = $response;
        $this->requireSignature = $requireSignature;
        $this->inResponseTo = $inResponseTo ?? new InResponseTo;

        $this->addValidators();
    }

    /**
     * @throws \Exception
     */
    private function addValidators(): void
    {
        $this->validators = [
            new ConstraintValidator\NotBefore,
            new ConstraintValidator\NotOnOrAfter,
            new AudienceRestriction((string) $this->serviceProvider->getEntityId()),
            new ConstraintValidator\SessionNotOnOrAfter,
            new ConstraintValidator\SubjectConfirmationMethod,
            new ConstraintValidator\SubjectConfirmationNotBefore,
            new ConstraintValidator\SubjectConfirmationNotOnOrAfter,
            new ConstraintValidator\SubjectConfirmationRecipientMatches(
                new Destination(
                    $this->serviceProvider->firstSpAcsService()->getLocation()
                )
            ),
            new ConstraintValidator\SubjectConfirmationResponseToMatches(
                $this->response
            ),

        ];
        if ($keyStore = $this->identityProvider->signingXMLSecurityKeyStore()) {
            $this->validators[] = new SignedElement($keyStore, $this->requireSignature, 'Assertion');
        } elseif ($this->requireSignature) {
            throw new \Exception('Assertion must be signed');
        }
    }

    public function validate(SamlAssertion|EncryptedAssertion $assertion): Result
    {
        // Decrypt if needed
        if ($assertion instanceof EncryptedAssertion) {
            $keychain = $this->serviceProvider->keychain
                ?? throw new InvalidMessage('The assertion is encrypted, but this service provider has no key pair.');
            $assertion = SecurityHelper::decryptAssertion($assertion, $keychain->getDecryptedKey());
        }

        /** @var SamlAssertion $assertion */
        $result = new Result;

        foreach ($this->validators as $validator) {
            if ($validator instanceof SubjectConfirmationConstraintValidator) {
                $this->validateSubjectConfirmations(
                    $validator,
                    $assertion->getSubjectConfirmation(),
                    $result
                );
            } else {

                /** @var SignedElement|AssertionConstraintValidator $validator */
                $validator->validate($assertion, $result);
            }
            Log::debug(sprintf('%s validation errors: %s', $validator::class, json_encode($result->getErrors())), ['category' => AbstractPlugin::SAML_CORE_HANDLE]);
        }

        foreach ($assertion->getSubjectConfirmation() as $subjectConfirmation) {
            foreach ($this->inResponseTo->validateSubjectConfirmation($subjectConfirmation) as $error) {
                $result->addError($error);
            }
        }

        return $result;
    }

    /**
     * @param  SubjectConfirmation[]  $subjectConfirmations
     */
    protected function validateSubjectConfirmations(
        SubjectConfirmationConstraintValidator $validator,
        array $subjectConfirmations,
        Result $result,
    ): void {
        foreach ($subjectConfirmations as $subjectConfirmation) {
            $validator->validate($subjectConfirmation, $result);
        }
    }
}
