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

        $expires = $this->expiry($assertion);
        if ($expires === null) {
            $result->addError('SAML assertion requires NotOnOrAfter on Conditions or on every SubjectConfirmationData.');
            return;
        }

        $this->rows[] = [hash('sha256', $this->issuer . "\0" . $assertion->getId()), $expires + 60];
    }

    /**
     * When the assertion stops being accepted, or null if that can't be bounded.
     *
     * The replay row must outlive the assertion. A SubjectConfirmationData without NotOnOrAfter puts no time
     * limit on its confirmation, so without a Conditions NotOnOrAfter every confirmation needs one, and the
     * row is kept until the latest of them.
     */
    private function expiry(Assertion $assertion): ?int
    {
        $expires = $assertion->getNotOnOrAfter();
        if ($expires !== null) {
            return $expires;
        }

        foreach ($assertion->getSubjectConfirmation() as $confirmation) {
            $candidate = $confirmation->getSubjectConfirmationData()?->getNotOnOrAfter();
            if ($candidate === null) {
                return null;
            }
            $expires = max($expires ?? $candidate, $candidate);
        }

        return $expires;
    }

    /**
     * Records the validated assertions as used, or adds an error if one already was. Call it once the whole
     * Response is valid.
     */
    public function consume(Result|ResponseResult $result): void
    {
        $rows = $this->rows;
        $this->rows = [];
        if (!$result->isValid() || !$rows) {
            return;
        }

        try {
            Db::batchInsert(ConsumedAssertionRecord::tableName(), ['replayKey', 'expires'], $rows);
        } catch (IntegrityException) {
            $result->addError('SAML assertion already used.');
        }
    }
}
