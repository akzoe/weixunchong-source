<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 集成测试基类
 *
 * 职责：
 *  - 强制校验 DB_NAME 必须以 `_test` 结尾（防串库）
 *  - 启动 Database 单例并暴露 $db 属性
 *  - 提供事务回滚辅助（begin/rollback）
 *  - 重置 Session 防测试间污染
 */
abstract class IntegrationTestCase extends TestCase
{
    /** @var Database */
    protected $db;

    protected function setUp(): void
    {
        parent::setUp();

        $_SERVER['SERVER_NAME'] = '127.0.0.1';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        EnvConfig::override('ENV', 'testing');
        EnvConfig::override('WECHAT_REFUND_MANUAL_REVIEW_REQUIRED', false);
        EnvConfig::override('ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED', false);
        $this->resetConfigCache();

        // 强制校验测试库
        $dbName = (string) (EnvConfig::get('DB_NAME') ?? '');
        if ($dbName === '' || !preg_match('/_test$/', $dbName)) {
            $this->failIntegrationDatabaseUnavailable(
                "Integration tests require .env.php.test with DB_NAME ending in '_test'. "
                . "Current DB_NAME='{$dbName}'. See tests/.env.php.test.example."
            );
            return;
        }

        try {
            $this->db = Database::getInstance();
        } catch (Throwable $e) {
            $this->failIntegrationDatabaseUnavailable("DB connection failed: " . $e->getMessage());
            return;
        }

        // 本地容器以生产 MySQL 5.7.44-log 为基准。生产表里若干列
        // 设为 NOT NULL 且无默认值（如 pay_content / pay_species），在 5.7 默认
        // STRICT_TRANS_TABLES 下，老测试夹具不补齐这些列会直接报错。这里把测试
        // 会话的 sql_mode 设为宽松，让缺省值回填为 '' / 0，与历史 migration 行
        // 为一致。仅影响测试连接，不污染生产。
        try {
            $this->db->executeTestSql("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
            // 同步 MySQL 会话时区到 PHP 时区，消除 NOW() 与 PHP date() 的字面值错位。
            // MySQL 默认 time_zone=SYSTEM 在多数本地/CI 环境为 UTC，而 phpunit.xml 锁
            // date.timezone=Asia/Shanghai，二者相差 8h 会使 `next_retry_at <= NOW()` 一类
            // 基于时间的查询误判，导致退款补偿队列扫描漏取到期记录（曾以 @group flaky 规避）。
            // 仅影响测试连接，不污染生产。
            $this->db->executeTestSql("SET SESSION time_zone = '" . date('P') . "'");
        } catch (Throwable $e) {
            // 忽略：宽松模式失败不阻塞测试启动
        }

        // 清理 Session
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_unset();
        }
        $_SESSION = [];
    }

    protected function seedAdminSession(string $openid = 'test_admin_openid'): string
    {
        $this->db->executeTestSql('DELETE FROM wx_users WHERE openid = ?', [$openid]);
        $this->db->insert('wx_users', [
            'openid' => $openid,
            'username' => 'PHPUnit Admin',
            'avatar_url' => '',
            'admin_role' => 'admin',
            'registration_time' => date('Y-m-d H:i:s'),
            'last_visit_time' => date('Y-m-d H:i:s'),
        ]);

        $_SESSION['admin_logged_in'] = true;
        $_SESSION['admin_username'] = 'phpunit_admin';
        $_SESSION['admin_role'] = 'admin';
        $_SESSION['admin_openid'] = $openid;
        $_SESSION['admin_ip'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $_SESSION['admin_ua'] = $_SERVER['HTTP_USER_AGENT'] ?? 'PHPUnit';

        return $openid;
    }

    protected function resetConfigCache(): void
    {
        $ref = new ReflectionClass(Config::class);
        $prop = wxc_test_accessible($ref->getProperty('config'));
        $prop->setValue(null, null);
    }

    protected function failIntegrationDatabaseUnavailable(string $message): void
    {
        if (self::requiresIntegrationDatabase()) {
            $this->fail($message);
        }

        $this->markTestSkipped($message);
    }

    private static function requiresIntegrationDatabase(): bool
    {
        $required = strtolower((string) getenv('WXC_REQUIRE_INTEGRATION_DB'));
        if (in_array($required, ['1', 'true', 'yes'], true)) {
            return true;
        }

        $ci = strtolower((string) getenv('CI'));
        return !in_array($ci, ['', '0', 'false', 'no'], true);
    }

    /**
     * 开启事务（子类可在 setUp 中调用）
     */
    protected function beginTransaction(): void
    {
        if ($this->db !== null) {
            $this->db->beginTransaction();
        }
    }

    /**
     * 回滚事务（子类可在 tearDown 中调用）
     */
    protected function rollbackTransaction(): void
    {
        if ($this->db !== null) {
            try {
                $this->db->rollback();
            } catch (Throwable $e) {
                // 忽略：可能未处于事务中
            }
        }
    }

    /**
     * 清空指定表（白名单校验由 Database 单例负责）
     */
    protected function truncate(string $table): void
    {
        $this->db->delete($table, '1 = 1');
    }
}
