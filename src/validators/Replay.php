<?php

namespace flipbox\saml\sp\validators;

use craft\helpers\Db;
use flipbox\saml\sp\records\ConsumedAssertionRecord;
use SAML2\Assertion;
use SAML2\Assertion\Validation\AssertionConstraintValidator;
use SAML2\Assertion\Validation\Result;
use yii\db\IntegrityException;

class Replay implements AssertionConstraintValidator
{
    public function validate(Assertion $assertion, Result $result): void
    {
        if (!$result->isValid()) {
            return;
        }

        $expires = $assertion->getNotOnOrAfter();

        try {
            Db::insert(ConsumedAssertionRecord::tableName(), [
                'assertionId' => $assertion->getId(),
                'expires' => $expires === null ? null : $expires + 60,
            ]);
        } catch (IntegrityException) {
            $result->addError('SAML assertion already used.');
        }
    }
}
