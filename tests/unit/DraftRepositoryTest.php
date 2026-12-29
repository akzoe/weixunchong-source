<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/modules/PaymentOperations/Internal/DraftRepository.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * DraftRepositoryTest —— 支付回调链路草稿查找的契约钉板。
 *
 * 覆盖 escaped mutants：
 *   - Coalesce   构造器 `$db ?? Database::getInstance()` 优先级（注入必须赢过单例）
 *   - CastInt    `(int) $draft['id']` 归一化（非规范值不得冒 TypeError 到回调路径）
 *   - LogicalAnd `$draft && !empty($draft['id'])`（id=0 的行必须按「无草稿」处理）
 */
final class DraftRepositoryTest extends TestCase
{
    private $previousDatabaseInstance = null;

    protected function setUp(): void
    {
        $this->previousDatabaseInstance = wxc_test_database_instance_property()->getValue();
    }

    protected function tearDown(): void
    {
        wxc_test_database_instance_property()->setValue(null, $this->previousDatabaseInstance);
    }

    public function testInjectedDatabaseWinsOverSingleton(): void
    {
        $singleton = new RecordingFakeDatabase(['id' => 111]);
        wxc_test_database_instance_property()->setValue(null, $singleton);
        $injected = new RecordingFakeDatabase(['id' => 222]);

        $repo = new DraftRepository($injected);

        self::assertSame(222, $repo->findLatestActiveIdByOpenid('oINJECT'));
        self::assertCount(1, $injected->queries, '注入的连接必须接收查询');
        self::assertCount(0, $singleton->queries, '单例不得在注入存在时被使用');
    }

    public function testEmptyOpenidReturnsNullWithoutQuery(): void
    {
        $db = new RecordingFakeDatabase(['id' => 1]);
        $repo = new DraftRepository($db);

        self::assertNull($repo->findLatestActiveIdByOpenid(''));
        self::assertCount(0, $db->queries, '空 openid 不得触库');
    }

    public function testReturnsNullWhenNoActiveDraft(): void
    {
        $repo = new DraftRepository(new RecordingFakeDatabase(null));

        self::assertNull($repo->findLatestActiveIdByOpenid('oNONE'));
    }

    public function testNumericStringIdIsNormalizedToInt(): void
    {
        $repo = new DraftRepository(new RecordingFakeDatabase(['id' => '42']));

        self::assertSame(42, $repo->findLatestActiveIdByOpenid('oNUM'));
    }

    public function testNonNumericIdCoercesToZeroInsteadOfTypeError(): void
    {
        $repo = new DraftRepository(new RecordingFakeDatabase(['id' => 'x12']));

        self::assertSame(
            0,
            $repo->findLatestActiveIdByOpenid('oDIRTY'),
            '脏 id 必须按 (int) 语义归一化，不得在支付回调路径抛 TypeError'
        );
    }

    public function testZeroIdRowIsTreatedAsNoDraft(): void
    {
        $repo = new DraftRepository(new RecordingFakeDatabase(['id' => 0]));

        self::assertNull(
            $repo->findLatestActiveIdByOpenid('oZERO'),
            'id=0 的草稿行与「无草稿」等价，必须返回 null'
        );
    }

    public function testStringZeroIdRowIsTreatedAsNoDraft(): void
    {
        $repo = new DraftRepository(new RecordingFakeDatabase(['id' => '0']));

        self::assertNull($repo->findLatestActiveIdByOpenid('oZERO_STR'));
    }

    public function testQueryBindsOpenidSubject(): void
    {
        $db = new RecordingFakeDatabase(null);
        $repo = new DraftRepository($db);

        $repo->findLatestActiveIdByOpenid('oSUBJECT_01');

        self::assertCount(1, $db->queries);
        self::assertSame(['oSUBJECT_01'], $db->queries[0]['params']);
        self::assertStringContainsString('user_openid = ?', $db->queries[0]['sql']);
        self::assertStringContainsString("status = 'active'", $db->queries[0]['sql']);
    }
}
