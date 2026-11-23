<?php

declare(strict_types=1);

namespace flipbox\saml\sp\validators;

use flipbox\saml\core\records\AbstractProvider;
use SAML2\Assertion\Validation\Result as AssertionResult;
use SAML2\Configuration\Destination;
use SAML2\Response as SamlResponse;
use SAML2\Response\Validation\ConstraintValidator\DestinationMatches;
use SAML2\Response\Validation\ConstraintValidator\IsSuccessful;
use SAML2\Response\Validation\Result as ResponseResult;

class Response
{
    /**
     * @var AbstractProvider
     */
    private $identityProvider;

    /**
     * @var AbstractProvider
     */
    private $serviceProvider;

    /**
     * @var bool
     */
    private $requireResponseToBeSigned = true;

    /**
     * @var bool
     */
    private $requireAssertionsToBeSigned = true;

    /**
     * @var array<IsSuccessful|DestinationMatches|SignedElement>
     */
    private array $validators = [];

    private InResponseTo $inResponseTo;

    /**
     * Response constructor.
     *
     * @param  InResponseTo|null  $inResponseTo  defaults to allowing unsolicited responses, like the plugin setting
     */
    public function __construct(
        AbstractProvider $identityProvider,
        AbstractProvider $serviceProvider,
        bool $requireResponseToBeSigned = true,
        bool $requireAssertionsToBeSigned = true,
        ?InResponseTo $inResponseTo = null,
    ) {
        $this->identityProvider = $identityProvider;
        $this->serviceProvider = $serviceProvider;
        $this->requireResponseToBeSigned = $requireResponseToBeSigned;
        $this->requireAssertionsToBeSigned = $requireAssertionsToBeSigned;
        $this->inResponseTo = $inResponseTo ?? new InResponseTo;

        $this->addValidators();
    }

    private function addValidators(): void
    {
        $this->validators = [
            new IsSuccessful,
            new DestinationMatches(
                new Destination(
                    $this->serviceProvider->firstSpAcsService()->getLocation()
                )
            ),

        ];
        if ($keyStore = $this->identityProvider->signingXMLSecurityKeyStore()) {
            $this->validators[] = new SignedElement($keyStore, $this->requireResponseToBeSigned, 'Response');
        } elseif ($this->requireResponseToBeSigned) {
            throw new \Exception('Response must be signed');
        }
    }

    public function validate(SamlResponse $response): ResponseResult
    {
        $responseResult = new ResponseResult;
        foreach ($this->validators as $validator) {
            $validator->validate($response, $responseResult);
        }
        foreach ($this->inResponseTo->validateResponse($response) as $error) {
            $responseResult->addError($error);
        }

        $this->validateAssertions($response, $responseResult);

        foreach ($this->inResponseTo->finish() as $error) {
            $responseResult->addError($error);
        }

        return $responseResult;
    }

    protected function validateAssertions(SamlResponse $response, ResponseResult $responseResult): void
    {
        $assertionResult = null;
        foreach ($response->getAssertions() as $assertion) {
            $validator = new Assertion(
                $response,
                $this->identityProvider,
                $this->serviceProvider,
                $this->requireAssertionsToBeSigned,
                $this->inResponseTo
            );

            $assertionResult = $validator->validate($assertion);

            $this->addErrorsToResult($responseResult, $assertionResult);
        }
    }

    private function addErrorsToResult(ResponseResult $responseResult, AssertionResult $assertionResult): void
    {
        foreach ($assertionResult->getErrors() as $error) {
            $responseResult->addError($error);
        }
    }
}
