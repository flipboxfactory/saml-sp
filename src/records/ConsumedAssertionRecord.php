<?php

namespace flipbox\saml\sp\records;

use craft\db\ActiveRecord;
use flipbox\saml\core\records\traits\Ember;

/**
 * @property string $assertionId
 * @property int|null $expires
 */
class ConsumedAssertionRecord extends ActiveRecord
{
    use Ember;

    public const TABLE_ALIAS = 'saml_sp_consumed_assertions';
}
