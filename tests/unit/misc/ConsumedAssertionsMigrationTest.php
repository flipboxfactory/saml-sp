<?php

namespace flipbox\saml\sp\tests\unit\misc;

use Codeception\Test\Unit;
use flipbox\saml\sp\migrations\m261214_200000_consumed_assertions;
use flipbox\saml\sp\records\ConsumedAssertionRecord;

class ConsumedAssertionsMigrationTest extends Unit
{
    public function testMigrationSucceedsWhenTheTableAlreadyExists(): void
    {
        $this->assertTrue(\Craft::$app->getDb()->tableExists(ConsumedAssertionRecord::tableName()));

        $migration = new m261214_200000_consumed_assertions();

        $this->assertTrue($migration->safeUp());
        $this->assertTrue(\Craft::$app->getDb()->tableExists(ConsumedAssertionRecord::tableName()));
    }
}
