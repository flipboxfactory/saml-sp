<?php

namespace flipbox\saml\sp\records;

use craft\db\ActiveRecord;

/**
 * @property string $replayKey
 * @property int $expires
 */
class ConsumedAssertionRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%saml_sp_consumed_assertions}}';
    }
}
