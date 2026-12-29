<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';

/**
 * OrderRepository 单元测试
 *
 * 测试范围：参数验证、边界条件、鉴权隔离
 * 注：涉及数据库查询的完整流程测试归集成测试
 */
final class OrderRepositoryTest extends TestCase
{
    private function fakeDb(): Database
    {
        return new class extends Database {
            /** @var array<int, array{sql:string,params:array}> */
            public array $queries = [];

            /** @var array<int, array{table:string,data:array,where:string,params:array}> */
            public array $updates = [];

            public bool $transactionOpen = false;
            public int $strictReads = 0;

            public function __construct()
            {
            }

            public function getRow($sql, $params = [])
            {
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                return null;
            }

            public function getAll($sql, $params = [])
            {
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                return [];
            }

            public function getRowStrict($sql, $params = [])
            {
                $this->strictReads++;
                return $this->getRow($sql, $params);
            }

            public function getAllStrict($sql, $params = [])
            {
                return $this->getAll($sql, $params);
            }

            public function update($table, $data, $where, $whereParams = [])
            {
                $this->updates[] = ['table' => $table, 'data' => $data, 'where' => $where, 'params' => $whereParams];
                return 1;
            }

            public function query($sql, $params = [])
            {
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                return 1;
            }

            public function inTransaction(): bool
            {
                return $this->transactionOpen;
            }
        };
    }

    // ── findByOrderNumberAndOpenid 参数验证 ───────────────────────

    public function testFindByOrderNumberAndOpenidReturnsNullWhenOrderNumberIsEmpty(): void
    {
        $repo = new OrderRepository();

        $result = $repo->findDetailByOrderNumberAndOpenid('', 'test_openid');

        $this->assertNull($result);
    }

    public function testFindByOrderNumberAndOpenidReturnsNullWhenOpenidIsEmpty(): void
    {
        $repo = new OrderRepository();

        $result = $repo->findDetailByOrderNumberAndOpenid('123456', '');

        $this->assertNull($result);
    }

    public function testFindByOrderNumberAndOpenidReturnsNullWhenBothAreEmpty(): void
    {
        $repo = new OrderRepository();

        $result = $repo->findDetailByOrderNumberAndOpenid('', '');

        $this->assertNull($result);
    }

    public function testFindByOrderNumberAndOpenidReturnsNullWhenOrderNumberDoesNotMatchKnownFormat(): void
    {
        $repo = new OrderRepository();

        $result = $repo->findDetailByOrderNumberAndOpenid('abc123', 'test_openid');

        $this->assertNull($result);
    }

    /** @return array<string, array{0:string}> */
    public static function invalidOrderNumberProvider(): array
    {
        return [
            'contains letters'     => ['abc123'],
            'contains spaces'      => ['123 456'],
            'contains special chars' => ['123-456'],
            'too short numeric'     => ['123456'],
            'date plus non-hex'     => ['20260416150813zzzzzzzz'],
            'refund number not submitted order' => ['RF20260416150813abcdef12'],
            'sql injection attempt' => ["123' OR '1'='1"],
            'xss attempt'          => ['<script>alert(1)</script>'],
        ];
    }

    /** @dataProvider invalidOrderNumberProvider */
    public function testFindByOrderNumberAndOpenidRejectsInvalidOrderNumber(string $invalidOrderNumber): void
    {
        $repo = new OrderRepository();

        $result = $repo->findDetailByOrderNumberAndOpenid($invalidOrderNumber, 'test_openid');

        $this->assertNull($result);
    }

    /** @return array<string, array{0:string}> */
    public static function validOrderNumberProvider(): array
    {
        return [
            'legacy 8hex generated format' => ['20260416150813abcdef12'],
            'legacy 8hex uppercase hex' => ['20260416150813ABCDEF12'],
            // 2026-06 防枚举加宽：generateOrderNumber 改为 8 字节随机（16 hex）。
            // InputFilter::validateOrderNumber 已兼容，OrderRepository 鉴权守卫必须同步，
            // 否则用户访问自己加宽后订单的详情/续付/同步/售后会被误判越权。
            'widened 16hex generated format' => ['20260416150813abcdef0123456789'],
            'widened 16hex uppercase' => ['20260416150813ABCDEF0123456789'],
            'legacy 18 digit format' => ['123456789012345678'],
        ];
    }

    /** @dataProvider validOrderNumberProvider */
    public function testFindByOrderNumberAndOpenidAcceptsCurrentAndLegacyFormats(string $orderNumber): void
    {
        $db = $this->fakeDb();
        $repo = new OrderRepository($db);

        $this->assertNull($repo->findDetailByOrderNumberAndOpenid($orderNumber, 'test_openid'));
        $this->assertSame([$orderNumber, 'test_openid'], $db->queries[0]['params']);
    }

    public function testFindDetailByOrderNumberAndOpenidSelectsDetailColumns(): void
    {
        $db = $this->fakeDb();
        $repo = new OrderRepository($db);

        $repo->findDetailByOrderNumberAndOpenid('20260416150813abcdef12', 'test_openid');

        $this->assertStringContainsString('pay_content', $db->queries[0]['sql']);
        $this->assertStringContainsString('trade_msg', $db->queries[0]['sql']);
        $this->assertStringContainsString('aftersales_issue_type', $db->queries[0]['sql']);
        $this->assertStringContainsString('WHERE order_number = ? AND openid = ?', $db->queries[0]['sql']);
        $this->assertSame(['20260416150813abcdef12', 'test_openid'], $db->queries[0]['params']);
    }

    /**
     * 回归：2026-06 防枚举把 generateOrderNumber 加宽到 16 hex 后，订单详情/续付/同步/
     * 售后等鉴权读取都经 isValidSubmittedInfoOrderNumber 守卫。该守卫若仍只认 8 hex，
     * 会把用户访问自己加宽后订单的请求误判为越权（详情 302 到 cant-visit-others、续付回跳 /buy）。
     * 这里钉死四条读取路径都接受加宽订单号并真正发起带 openid 的查询。
     */
    public function testWidenedSixteenHexOrderNumberPassesAuthGuardOnAllReadPaths(): void
    {
        $widened = '20260416150813abcdef0123456789'; // 14 位日期 + 16 hex（8 字节随机）

        foreach (
            [
                'findDetailByOrderNumberAndOpenid',
                'findResumeCheckoutSnapshotByOrderNumberAndOpenid',
                'findSyncSnapshotByOrderNumberAndOpenid',
                'findAftersalesApplySnapshotByOrderNumberAndOpenid',
            ] as $method
        ) {
            $db = $this->fakeDb();
            $repo = new OrderRepository($db);
            $repo->{$method}($widened, 'openid_123');

            $this->assertNotEmpty(
                $db->queries,
                "{$method} 应接受加宽 16hex 订单号并发起查询（守卫不得拒绝）"
            );
            $this->assertSame([$widened, 'openid_123'], $db->queries[0]['params'], $method);
        }
    }

    public function testFindAccountProjectionRowsByOpenidUsesSubjectScopeAndOmitsPii(): void
    {
        $db = $this->fakeDb();
        $repo = new OrderRepository($db);

        $this->assertSame([], $repo->findAccountProjectionRowsByOpenid(''));
        $this->assertSame([], $db->queries);

        $repo->findAccountProjectionRowsByOpenid('openid_123');

        $sql = $db->queries[0]['sql'];
        $this->assertStringContainsString('FROM wx_submitted_info WHERE openid = ?', $sql);
        $this->assertStringNotContainsString('pay_number', $sql);
        $this->assertStringNotContainsString('pay_name', $sql);
        $this->assertStringNotContainsString('pay_petname', $sql);
        $this->assertStringNotContainsString('snapshot_json', $sql);
        $this->assertStringContainsString('d.owner_openid = ?', $sql);
        $this->assertStringContainsString("i.status = 'matched'", $sql);
        $this->assertStringContainsString('i.provider_transaction_id IS NOT NULL', $sql);
        $this->assertStringContainsString('i.payment_confirmed_at IS NOT NULL', $sql);
        $this->assertSame(['openid_123', 'openid_123'], $db->queries[0]['params']);
    }

    public function testFindListRowsByOpenidAndOrderNumbersScopesAndFiltersInvalidNumbers(): void
    {
        $db = $this->fakeDb();
        $repo = new OrderRepository($db);

        $repo->findListRowsByOpenidAndOrderNumbers('openid_123', [
            '20260416150813abcdef12',
            'not-an-order',
            '20260416150813abcdef12',
            '20260416150813abcdef0123456789',
        ]);

        $this->assertStringContainsString('FROM wx_submitted_info WHERE openid = ? AND order_number IN (?,?)', $db->queries[0]['sql']);
        $this->assertSame(['openid_123', '20260416150813abcdef12', '20260416150813abcdef0123456789'], $db->queries[0]['params']);
    }


    public function testFindListPageByOpenidFailsLoudlyWhenTheTimelineReadFails(): void
    {
        $db = new class extends Database {
            public bool $strictRead = false;

            public function __construct()
            {
            }

            public function getAll($sql, $params = [])
            {
                throw new RuntimeException('timeline page must use strict read');
            }

            public function getAllStrict($sql, $params = [])
            {
                $this->strictRead = true;
                return [];
            }
        };

        self::assertSame([], (new OrderRepository($db))->findListPageByOpenid('openid_123', 21));
        self::assertTrue($db->strictRead);
    }

    public function testFindListPageByOpenidUsesStableOwnerScopedKeysetAndBoundsLimit(): void
    {
        $db = $this->fakeDb();
        $repo = new OrderRepository($db);

        $repo->findListPageByOpenid('openid_123', 999, [
            'sort_time' => '2026-08-14 10:00:00',
            'source_type' => 'voucher',
            'sort_id' => 18,
        ]);

        self::assertStringContainsString('UNION ALL', $db->queries[0]['sql']);
        self::assertStringContainsString('FROM wx_submitted_info WHERE openid = ?', $db->queries[0]['sql']);
        self::assertStringContainsString('FROM wx_voucher v WHERE user_openid = ?', $db->queries[0]['sql']);
        self::assertStringContainsString('ORDER BY sort_time DESC, source_type ASC, sort_id DESC', $db->queries[0]['sql']);
        self::assertStringContainsString('LIMIT 51', $db->queries[0]['sql']);
        self::assertSame([
            'openid_123', 'openid_123', 'openid_123',
            '2026-08-14 10:00:00', '2026-08-14 10:00:00', 'voucher',
            '2026-08-14 10:00:00', 'voucher', 18,
        ], $db->queries[0]['params']);
    }

    public function testFindPendingVouchersAsOrderRowsUsesOpenidScope(): void
    {
        $db = $this->fakeDb();
        $repo = new OrderRepository($db);

        $repo->findPendingVouchersAsOrderRows('openid_123', 100);

        $this->assertStringContainsString('FROM wx_voucher', $db->queries[0]['sql']);
        $this->assertStringContainsString('user_openid = ?', $db->queries[0]['sql']);
        // 2026-07-02 用户旅程审查：退款域凭证（refunding/refunded/退款单进行中）必须可见，
        // 查询扩到三态 + 最新退款单状态子查询（钱的去向不允许从列表蒸发）。
        $this->assertStringContainsString("v.status IN ('pending','refunding','refunded')", $db->queries[0]['sql']);
        $this->assertStringContainsString('AS refund_status', $db->queries[0]['sql']);
        $this->assertSame(['openid_123'], $db->queries[0]['params']);
    }

    public function testFindSyncSnapshotByOrderNumberAndOpenidSelectsMinimalStateColumns(): void
    {
        $db = $this->fakeDb();
        $repo = new OrderRepository($db);

        $repo->findSyncSnapshotByOrderNumberAndOpenid('20260416150813abcdef12', 'test_openid');

        $this->assertStringContainsString('pay_time_stamp, vip_days, order_state', $db->queries[0]['sql']);
        $this->assertStringContainsString('WHERE order_number = ? AND openid = ?', $db->queries[0]['sql']);
    }

    public function testFindResumeCheckoutSnapshotByOrderNumberAndOpenidSelectsPaymentColumns(): void
    {
        $db = $this->fakeDb();
        $repo = new OrderRepository($db);

        $repo->findResumeCheckoutSnapshotByOrderNumberAndOpenid('20260416150813abcdef12', 'test_openid');

        $this->assertStringContainsString('pay_number, pay_plan, vip_days', $db->queries[0]['sql']);
        $this->assertStringContainsString('WHERE order_number = ? AND openid = ?', $db->queries[0]['sql']);
        $this->assertStringContainsString('LIMIT 1', $db->queries[0]['sql']);
    }

    public function testFindAftersalesApplySnapshotByOrderNumberAndOpenidSelectsMinimalColumns(): void
    {
        $db = $this->fakeDb();
        $repo = new OrderRepository($db);

        $repo->findAftersalesApplySnapshotByOrderNumberAndOpenid('20260416150813abcdef12', 'openid_123');

        $this->assertStringContainsString('aftersales_state, pay_plan, pay_number, trade_state, pay_time_stamp', $db->queries[0]['sql']);
        $this->assertStringContainsString('WHERE order_number = ? AND openid = ?', $db->queries[0]['sql']);
        $this->assertSame(['20260416150813abcdef12', 'openid_123'], $db->queries[0]['params']);
    }

    public function testFindAftersalesApplySnapshotLockRequiresTransaction(): void
    {
        $repo = new OrderRepository($this->fakeDb());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('after-sales lock requires an active transaction');

        $repo->findAftersalesApplySnapshotByOrderNumberAndOpenid(
            '20260416150813abcdef12',
            'openid_123',
            true
        );
    }

    public function testFindAftersalesApplySnapshotLocksOwnedOrderInsideTransaction(): void
    {
        $db = $this->fakeDb();
        $db->transactionOpen = true;
        $repo = new OrderRepository($db);

        $this->assertNull($repo->findAftersalesApplySnapshotByOrderNumberAndOpenid(
            '20260416150813abcdef12',
            'openid_123',
            true
        ));

        $this->assertStringContainsString('SELECT id, aftersales_state, pay_plan, pay_number, trade_state, pay_time_stamp', $db->queries[0]['sql']);
        $this->assertStringContainsString('WHERE order_number = ? AND openid = ? FOR UPDATE', $db->queries[0]['sql']);
        $this->assertSame(['20260416150813abcdef12', 'openid_123'], $db->queries[0]['params']);
        $this->assertSame(1, $db->strictReads);
    }

    public function testMarkAftersalesAppliedUsesScopedOptimisticGuard(): void
    {
        $db = $this->fakeDb();
        $repo = new OrderRepository($db);

        $affected = $repo->markAftersalesApplied(
            '20260416150813abcdef12',
            'openid_123',
            '联系不到客服,信息修改',
            '13800138000',
            '请尽快处理售后',
            '部分退款',
            '88.00'
        );

        $this->assertSame(1, $affected);
        $this->assertSame('wx_submitted_info', $db->updates[0]['table']);
        $this->assertSame(AftersalesState::APPLIED, $db->updates[0]['data']['aftersales_state']);
        $this->assertSame('联系不到客服,信息修改', $db->updates[0]['data']['aftersales_issue_type']);
        $this->assertArrayHasKey('aftersales_apply_time', $db->updates[0]['data']);
        $this->assertSame('order_number = ? AND openid = ? AND (aftersales_state = ? OR aftersales_state = ?)', $db->updates[0]['where']);
        $this->assertSame(
            ['20260416150813abcdef12', 'openid_123', AftersalesState::NOT_APPLIED, AftersalesState::LEGACY_NOT_APPLIED_CN],
            $db->updates[0]['params']
        );
    }

    public function testFindDeletionBlockingOrderByOpenidUsesActiveOrderStates(): void
    {
        $db = $this->fakeDb();
        $repo = new OrderRepository($db);

        $this->assertNull($repo->findDeletionBlockingOrderByOpenid('openid_123'));

        $this->assertStringContainsString('SELECT order_number, order_state FROM wx_submitted_info', $db->queries[0]['sql']);
        $this->assertStringContainsString("order_state IN (?, '进行中')", $db->queries[0]['sql']);
        $this->assertStringContainsString('order_state = ? AND submit_time >= ?', $db->queries[0]['sql']);
        $this->assertStringContainsString('order_state IS NULL', $db->queries[0]['sql']);
        // #410 起提交即立 PENDINGPAY 行：仅续付窗口内的待支付单才阻塞注销。
        $this->assertSame('openid_123', $db->queries[0]['params'][0]);
        $this->assertSame(OrderState::USING, $db->queries[0]['params'][1]);
        $this->assertSame(OrderState::PENDINGPAY, $db->queries[0]['params'][2]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $db->queries[0]['params'][3]);
    }

    public function testAnonymizeByOpenidClearsSubmittedInfoPii(): void
    {
        $db = $this->fakeDb();
        $repo = new OrderRepository($db);

        $this->assertSame(1, $repo->anonymizeByOpenid('openid_123'));

        $this->assertSame('wx_submitted_info', $db->updates[0]['table']);
        $this->assertSame('', $db->updates[0]['data']['pay_name']);
        $this->assertNull($db->updates[0]['data']['aftersales_description']);
        $this->assertSame('openid = ?', $db->updates[0]['where']);
        $this->assertSame(['openid_123'], $db->updates[0]['params']);
    }

    public function testUpdateNormalizedSnapshotRequiresOpenidScope(): void
    {
        $db = $this->fakeDb();
        $repo = new OrderRepository($db);

        $repo->updateNormalizedSnapshot('20260416150813abcdef12', 'openid_123', ['order_state' => OrderState::USING]);

        $this->assertSame('wx_submitted_info', $db->updates[0]['table']);
        $this->assertSame('order_number = ? AND openid = ?', $db->updates[0]['where']);
        $this->assertSame(['20260416150813abcdef12', 'openid_123'], $db->updates[0]['params']);
    }

    public function testAttachOpenidIfEmptyByOrderNumberUsesEmptyOnlyGuard(): void
    {
        $db = $this->fakeDb();
        $repo = new OrderRepository($db);

        $this->assertSame(1, $repo->attachOpenidIfEmptyByOrderNumber('20260416150813abcdef12', 'openid_123'));

        $this->assertSame('wx_submitted_info', $db->updates[0]['table']);
        $this->assertSame(['openid' => 'openid_123'], $db->updates[0]['data']);
        $this->assertSame("order_number = ? AND (openid IS NULL OR openid = '')", $db->updates[0]['where']);
        $this->assertSame(['20260416150813abcdef12'], $db->updates[0]['params']);
    }

    // ── IDOR 防御验证 ─────────────────────────────────────────────

    public function testRepositoryEnforcesOpenidScopeInAllQueries(): void
    {
        // 验证所有查询方法都包含 openid 鉴权
        // 这是一个契约测试，确保不会出现 OWASP A01 IDOR 漏洞
        $db = $this->fakeDb();
        $repo = new OrderRepository($db);

        // findByOrderNumberAndOpenid 必须同时要求 order_number 和 openid
        $this->assertNull($repo->findDetailByOrderNumberAndOpenid('', 'test_openid'));
        $this->assertNull($repo->findDetailByOrderNumberAndOpenid('123456', ''));

        $this->assertSame([], $repo->findAccountProjectionRowsByOpenid(''));
        $this->assertSame([], $repo->findListRowsByOpenidAndOrderNumbers('', ['20260416150813abcdef12']));
        $this->assertSame([], $repo->findListRowsByOpenidAndOrderNumbers('openid_123', []));
        $this->assertSame([], $db->queries);
    }

    // ── mutation-kill：空 openid 守卫必须短路（不触库）───────────────

    /** 合法 orderNumber + 空 openid 也不得查询（`||`→`&&` 会漏掉这个鉴权门） */
    public function testFindByOrderNumberAndOpenidRejectsEmptyOpenidWithoutQuery(): void
    {
        $db = new RecordingFakeDatabase(['order_number' => 'leak']);
        $repo = new OrderRepository($db);

        $this->assertNull($repo->findDetailByOrderNumberAndOpenid('20260416150813abcdef12', ''));
        $this->assertSame([], $db->queries);
    }

    /** 续付路径同样的主体守卫 */
    public function testFindResumeCheckoutRejectsEmptyOpenidWithoutQuery(): void
    {
        $db = new RecordingFakeDatabase(['order_number' => 'leak']);
        $repo = new OrderRepository($db);

        $this->assertNull($repo->findResumeCheckoutSnapshotByOrderNumberAndOpenid('20260416150813abcdef12', ''));
        $this->assertSame([], $db->queries);
    }

    /** 详情查询必须是合法 SELECT 且命中行原样返回 */
    public function testFindByOrderNumberAndOpenidBuildsValidSelectAndReturnsHit(): void
    {
        $db = new RecordingFakeDatabase(['order_number' => '20260416150813abcdef12']);
        $repo = new OrderRepository($db);

        $row = $repo->findDetailByOrderNumberAndOpenid('20260416150813abcdef12', 'o_1');

        $this->assertStringStartsWith('SELECT ', $db->queries[0]['sql']);
        $this->assertSame(['order_number' => '20260416150813abcdef12'], $row);
    }

    /** IN 批量查询必须是合法 SELECT */
    public function testFindListRowsByOpenidAndOrderNumbersSqlStartsWithSelect(): void
    {
        $db = new RecordingFakeDatabase();
        $repo = new OrderRepository($db);

        $repo->findListRowsByOpenidAndOrderNumbers('o_1', ['20260416150813abcdef12']);

        $this->assertStringStartsWith('SELECT ', $db->queries[0]['sql']);
    }

    // ── mutation-kill：cursor 规整与谓词 ───────────────────────────

    /** sort_time 非字符串必须 cast 为 string，sort_id 字符串必须 cast 为 int */
    public function testListPageCursorCastsSortFieldsToStrictTypes(): void
    {
        $db = new RecordingFakeDatabase();
        $repo = new OrderRepository($db);

        $repo->findListPageByOpenid('o_1', 10, [
            'sort_time' => 1700000000,
            'source_type' => 'order',
            'sort_id' => '9',
        ]);

        $this->assertSame(
            ['o_1', 'o_1', 'o_1', '1700000000', '1700000000', 'order', '1700000000', 'order', 9],
            $db->queries[0]['params']
        );
    }

    /** 缺 sort_id 的 cursor 必须整体忽略（`?? 0` 缺省不可上浮） */
    public function testListPageIgnoresCursorMissingSortId(): void
    {
        $db = new RecordingFakeDatabase();
        $repo = new OrderRepository($db);

        $repo->findListPageByOpenid('o_1', 10, [
            'sort_time' => '2026-01-01 00:00:00',
            'source_type' => 'order',
        ]);

        $this->assertSame(['o_1', 'o_1', 'o_1'], $db->queries[0]['params']);
        $this->assertStringNotContainsString('sort_time < ?', $db->queries[0]['sql']);
    }

    /** sortTime='' 的 cursor 不得触发 keyset 谓词 */
    public function testListPageIgnoresCursorWithEmptySortTime(): void
    {
        $db = new RecordingFakeDatabase();
        $repo = new OrderRepository($db);

        $repo->findListPageByOpenid('o_1', 10, [
            'sort_time' => '',
            'source_type' => 'order',
            'sort_id' => 5,
        ]);

        $this->assertSame(['o_1', 'o_1', 'o_1'], $db->queries[0]['params']);
        $this->assertStringNotContainsString('sort_time < ?', $db->queries[0]['sql']);
    }

    /** sort_id=0 不合法（`> 0` 的边界是 0） */
    public function testListPageIgnoresCursorWithZeroSortId(): void
    {
        $db = new RecordingFakeDatabase();
        $repo = new OrderRepository($db);

        $repo->findListPageByOpenid('o_1', 10, [
            'sort_time' => '2026-01-01 00:00:00',
            'source_type' => 'order',
            'sort_id' => 0,
        ]);

        $this->assertSame(['o_1', 'o_1', 'o_1'], $db->queries[0]['params']);
    }

    /** keyset WHERE 必须出现在 UNION 外层并保序（时间→来源→主键） */
    public function testListPageCursorClauseKeepsWhereBeforeOrOutsideUnion(): void
    {
        $db = new RecordingFakeDatabase();
        $repo = new OrderRepository($db);

        $repo->findListPageByOpenid('o_1', 10, [
            'sort_time' => '2026-08-14 10:00:00',
            'source_type' => 'voucher',
            'sort_id' => 18,
        ]);

        $this->assertStringContainsString(
            ') AS owner_records WHERE sort_time < ? OR (sort_time = ? AND source_type > ?) OR (sort_time = ? AND source_type = ? AND sort_id < ?)',
            $db->queries[0]['sql']
        );
    }

    // ── mutation-kill：pending vouchers 查询 ──────────────────────

    /** 默认 100 行上限（虚拟订单归并预算），且必须是合法 SELECT */
    public function testFindPendingVouchersAsOrderRowsDefaultsToLimit100(): void
    {
        $db = new RecordingFakeDatabase();
        $repo = new OrderRepository($db);

        $repo->findPendingVouchersAsOrderRows('o_1');

        $this->assertStringStartsWith('SELECT ', $db->queries[0]['sql']);
        $this->assertStringContainsString('LIMIT 100', $db->queries[0]['sql']);
    }

    /** limit=0 必须被抬升到 1，不得原样进入 SQL */
    public function testFindPendingVouchersAsOrderRowsBoundsZeroLimitToOne(): void
    {
        $db = new RecordingFakeDatabase();
        $repo = new OrderRepository($db);

        $repo->findPendingVouchersAsOrderRows('o_1', 0);

        // 外层 LIMIT 在 SQL 末尾；子查询里的 'LIMIT 1' 不算
        $this->assertStringEndsWith('LIMIT 1', $db->queries[0]['sql']);
    }

    // ── mutation-kill：写路径空参守卫 ─────────────────────────────

    /** 空 openid 不得触发 UPDATE（`||`→`&&` 会漏写守卫） */
    public function testAttachOpenidIfEmptyByOrderNumberRejectsBlankOpenidWithoutWrite(): void
    {
        $db = new RecordingFakeDatabase();
        $repo = new OrderRepository($db);

        $this->assertSame(0, $repo->attachOpenidIfEmptyByOrderNumber('20260416150813abcdef12', ''));
        $this->assertSame([], $db->updates);
    }

    /** 售后乐观锁空 openid 不得触发 UPDATE */
    public function testMarkAftersalesAppliedRejectsBlankOpenidWithoutWrite(): void
    {
        $db = new RecordingFakeDatabase();
        $repo = new OrderRepository($db);

        $this->assertSame(0, $repo->markAftersalesApplied(
            '20260416150813abcdef12', '', 'quality', '138', 'desc', 'refund', null
        ));
        $this->assertSame([], $db->updates);
    }
}
