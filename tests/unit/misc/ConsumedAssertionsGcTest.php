<?php

namespace flipbox\saml\sp\tests\unit\misc;

use Codeception\Test\Unit;
use craft\helpers\Db;
use craft\services\Gc;
use flipbox\saml\sp\records\ConsumedAssertionRecord;

class ConsumedAssertionsGcTest extends Unit
{
    public function testGcDeletesOnlyExpiredAssertions(): void
    {
        Db::batchInsert(ConsumedAssertionRecord::tableName(), ['replayKey', 'expires'], [
            [str_repeat('a', 64), time() - 1],
            [str_repeat('b', 64), time() + 3600],
        ]);

        \Craft::$app->getGc()->trigger(Gc::EVENT_RUN);

        $this->assertFalse(ConsumedAssertionRecord::find()->where(['replayKey' => str_repeat('a', 64)])->exists());
        $this->assertTrue(ConsumedAssertionRecord::find()->where(['replayKey' => str_repeat('b', 64)])->exists());
    }

    public function testGcRunsBeforeTheTableIsCreated(): void
    {
        $db = \Craft::$app->getDb();
        $prefix = $db->tablePrefix;
        // Point the table name at one that doesn't exist, as before the plugin's migrations have run
        $db->tablePrefix = 'missing_';

        try {
            $this->assertFalse($db->tableExists(ConsumedAssertionRecord::tableName()));
            \Craft::$app->getGc()->trigger(Gc::EVENT_RUN);
        } finally {
            $db->tablePrefix = $prefix;
        }
    }
}
