<?php

declare(strict_types=1);

namespace flipbox\saml\sp\validators;

use flipbox\saml\core\AbstractPlugin;
use Illuminate\Support\Facades\Log;
use RobRichards\XMLSecLibs\XMLSecurityKey;
use SAML2\Assertion\Validation\Result as AssertionResult;
use SAML2\Response\Validation\Result as ResponseResult;
use SAML2\SignedElement as SamlSignedElement;

class SignedElement
{
    /**
     * @var XMLSecurityKey[]
     */
    private $xmlSecurityKeyStore;

    /**
     * @var bool
     */
    private $requireSignature;

    /**
     * @var string
     */
    private $elementName;

    /**
     * SignedElement constructor.
     *
     * @param  XMLSecurityKey[]  $xmlSecurityKeyStore
     */
    public function __construct(array $xmlSecurityKeyStore, bool $requireSignature = true, string $elementName = '')
    {
        $this->xmlSecurityKeyStore = $xmlSecurityKeyStore;
        $this->requireSignature = $requireSignature;
        $this->elementName = $elementName;
    }

    public function validate(SamlSignedElement $signedElement, AssertionResult|ResponseResult $result): AssertionResult|ResponseResult
    {
        /** @var \Exception[] $errors */
        $errors = [];
        foreach ($this->xmlSecurityKeyStore as $key) {
            try {
                // returns false when the signature
                $isValid = $signedElement->validate($key);
                if ($isValid !== false) {
                    // return on success ... no need to continue
                    Log::debug('Signature valid and verified.', ['category' => AbstractPlugin::SAML_CORE_HANDLE]);

                    return $result;
                } else {
                    if ($this->requireSignature) {
                        throw new \Exception("Signature required but not found: $this->elementName");
                    }
                }
            } catch (\Exception $e) {
                $errors[] = $e;
                // this is a warning due to there possibly being another key that can be used to verify the signature
                Log::warning($e->getMessage(), ['category' => AbstractPlugin::SAML_CORE_HANDLE]);
            }
        }

        if (! empty($errors)) {
            throw $errors[0];
        }

        return $result;
    }
}
