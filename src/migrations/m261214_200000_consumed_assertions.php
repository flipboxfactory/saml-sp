<?php

namespace flipbox\saml\sp\migrations;

use craft\db\Migration;
use flipbox\saml\sp\records\ConsumedAssertionRecord;

class m261214_200000_consumed_assertions extends Migration
{
    public function safeUp(): bool
    {
        $this->createTable(ConsumedAssertionRecord::tableName(), [
            'replayKey' => $this->char(64),
            'expires' => $this->bigInteger()->notNull(),
            'PRIMARY KEY([[replayKey]])',
        ]);

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(ConsumedAssertionRecord::tableName());
        return true;
    }
}
