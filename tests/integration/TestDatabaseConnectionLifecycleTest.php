<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/tests/support/TestStateResetHook.php';

final class TestDatabaseConnectionLifecycleTest extends IntegrationTestCase
{
    public function testResetClosesConnectionsEvenWhenTestCasesRetainDatabaseObjects(): void
    {
        $sql = 'SELECT COUNT(*) AS n FROM information_schema.PROCESSLIST WHERE DB = ?';
        $params = [(string) EnvConfig::get('DB_NAME')];
        $before = (int) $this->db->getRowStrict($sql, $params)['n'];
        $retained = [];
        $hook = new TestStateResetHook();
        for ($index = 0; $index < 32; $index++) {
            $retained[] = Database::getInstance();
            self::assertSame(1, (int) end($retained)->getRowStrict('SELECT 1 AS alive')['alive']);
            $hook->executeAfterTest(self::class, 0.0);
        }
        $after = (int) Database::getInstance()->getRowStrict($sql, $params)['n'];
        self::assertLessThanOrEqual($before + 1, $after, 'Reset must release MySQL connections rather than exhaust max_connections');
        self::assertCount(32, $retained);
    }
}
