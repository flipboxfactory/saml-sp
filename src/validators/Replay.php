<?php

namespace flipbox\saml\sp\validators;

use craft\helpers\Db;
use flipbox\saml\sp\records\ConsumedAssertionRecord;
use SAML2\Assertion;
use SAML2\Assertion\Validation\AssertionConstraintValidator;
use SAML2\Assertion\Validation\Result;
use SAML2\Response\Validation\Result as ResponseResult;
use yii\db\IntegrityException;

class Replay implements AssertionConstraintValidator
{
    /** @var list<array{string, int}> */
    private array $rows = [];

    public function __construct(private string $issuer)
    {
    }

    public function validate(Assertion $assertion, Result $result): void
    {
        if (!$result->isValid()) {
            return;
        }

        $expires = $assertion->getNotOnOrAfter();
        if ($expires === null) {
            foreach ($assertion->getSubjectConfirmation() as $confirmation) {
                $candidate = $confirmation->getSubjectConfirmationData()?->getNotOnOrAfter();
                if ($candidate !== null && ($expires === null || $candidate > $expires)) {
                    $expires = $candidate;
                }
            }
        }

        if ($expires === null) {
            $result->addError('SAML assertion requires NotOnOrAfter on Conditions or SubjectConfirmationData.');
            return;
        }

        $this->rows[] = [hash('sha256', $this->issuer . "\0" . $assertion->getId()), $expires + 60];
    }

    public function consume(ResponseResult $result): void
    {
        if (!$result->isValid() || !$this->rows) {
            return;
        }

        try {
            Db::batchInsert(ConsumedAssertionRecord::tableName(), ['replayKey', 'expires'], $this->rows);
        } catch (IntegrityException) {
            $result->addError('SAML assertion already used.');
        }
    }
}
