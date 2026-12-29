<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/AdminCollection/AdminCollectionWorkbench.php';
require_once APP_ROOT . '/tests/unit/support/AdminCollectionWorkbenchFakeDatabase.php';

final class AdminCollectionWorkbenchTest extends TestCase
{
    public function testOrderPageDelegatesCollectionAssemblyToWorkbench(): void
    {
        $controller = (string) file_get_contents(APP_ROOT . '/admin/controllers/OrderController.php');
        $view = (string) file_get_contents(APP_ROOT . '/admin/views/orders/index.php');

        self::assertStringContainsString('new AdminCollectionWorkbench($this->db)', $controller);
        self::assertStringContainsString('$workbench->orders($_GET, 20)', $controller);
        self::assertStringContainsString("'collection' => \$workbench->orders", $controller);
        self::assertStringContainsString("\$collection = \$viewData['collection'];", $view);
        self::assertStringContainsString("\$rows = \$collection['rows'];", $view);
        self::assertStringContainsString("\$filter = \$collection['filter'];", $view);
        self::assertStringNotContainsString('$filter->', $view);
        self::assertSame(1, substr_count($view, 'data-decision='));

        $indexStart = strpos($controller, 'public function index()');
        $indexEnd = strpos($controller, 'public function refund()', $indexStart ?: 0);
        self::assertNotFalse($indexStart);
        self::assertNotFalse($indexEnd);
        $indexSource = substr($controller, (int) $indexStart, (int) $indexEnd - (int) $indexStart);
        self::assertStringNotContainsString('SELECT ', $indexSource);
    }

    public function testBothIndexActionsContainNoCollectionSqlOrPresentationAssembly(): void
    {
        $cases = [
            ['admin/controllers/OrderController.php', 'public function index()', 'public function refund()'],
            ['admin/controllers/RefundController.php', 'public function index()', 'public function review()'],
        ];

        foreach ($cases as [$relative, $startNeedle, $endNeedle]) {
            $source = (string) file_get_contents(APP_ROOT . '/' . $relative);
            $start = strpos($source, $startNeedle);
            $end = strpos($source, $endNeedle, $start === false ? 0 : $start);
            self::assertNotFalse($start, $relative);
            self::assertNotFalse($end, $relative);
            $indexSource = substr($source, (int) $start, (int) $end - (int) $start);
            self::assertStringContainsString('AdminCollectionWorkbench', $indexSource, $relative);
            self::assertStringNotContainsString('SELECT ', $indexSource, $relative);
            self::assertStringNotContainsString('getRow(', $indexSource, $relative);
            self::assertStringNotContainsString('getAll(', $indexSource, $relative);
        }
    }

    public function testOrdersExposeCanonicalFilterAndPaginationThroughWorkbench(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([], 41);
        $collection = (new AdminCollectionWorkbench($db))->orders([
            'status' => 'pending',
            'keyword' => '100%',
            'p' => '3',
            'date_from' => '2026-07-01',
            'dt_k' => 'k', 'dt_t' => 't', 'dt_s' => 's',
        ], 20);

        $model = $collection['filter'];
        self::assertSame('pending', $model['status']);
        self::assertSame('100%', $model['keyword']);
        self::assertSame(['date_from' => '2026-07-01'], $model['advanced']);
        self::assertSame(['dt_k' => 'k', 'dt_t' => 't', 'dt_s' => 's'], $model['ticket']);
        self::assertSame('待核验 · 关键词「100%」 · 更多筛选 1 项 · 41 条 · 第 3 / 3 页', $model['context_label']);
        self::assertTrue($model['has_active_filters']);
        self::assertSame('page=orders&dt_k=k&dt_t=t&dt_s=s', $model['links']['clear']);
        self::assertSame('page=orders&status=pending&date_from=2026-07-01&dt_k=k&dt_t=t&dt_s=s', $model['links']['clear_keyword']);
        self::assertSame('page=orders&status=pending&keyword=100%25&date_from=2026-07-01&dt_k=k&dt_t=t&dt_s=s', $model['links']['status']['pending']);
        self::assertSame('page=orders&status=pending&keyword=100%25&date_from=2026-07-01&dt_k=k&dt_t=t&dt_s=s&p=', $model['links']['page_base']);
        self::assertSame([
            'page' => 3,
            'page_size' => 20,
            'offset' => 40,
            'total' => 41,
            'total_pages' => 3,
        ], $model['pagination']);
        self::assertSame('empty', $collection['state']);
        self::assertSame(['getRowStrict', 'getAllStrict'], array_column($db->reads, 'method'));
        self::assertSame('%100\%%', $db->reads[0]['params'][0]);
        self::assertSame([20, 40], array_slice($db->reads[1]['params'], -2));
    }

    public function testOrdersClampOutOfRangePageBeforeReadingRecords(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([], 41);
        $collection = (new AdminCollectionWorkbench($db))->orders(['p' => '99'], 20);

        self::assertSame(3, $collection['pagination']['page']);
        self::assertSame(40, $collection['pagination']['offset']);
        self::assertSame(3, $collection['filter']['pagination']['page']);
        self::assertSame([20, 40], array_slice($db->reads[1]['params'], -2));
    }

    public function testRefundsClampOutOfRangePageBeforeReadingRecords(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([], 22);
        $collection = (new AdminCollectionWorkbench($db))->refunds(['p' => '99'], 20);

        self::assertSame(2, $collection['pagination']['page']);
        self::assertSame(20, $collection['pagination']['offset']);
        self::assertSame(2, $collection['filter']['pagination']['page']);
        self::assertSame([20, 20], array_slice($db->reads[1]['params'], -2));
    }

    public function testOrdersProduceOneCanonicalCollectionModel(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([[
            'id' => 7,
            'voucher_code' => 'VX-7',
            'price' => '12.50',
            'status' => 'pending',
            'user_phone' => '13812345678',
            'user_openid' => 'secret-openid',
            'plan_type' => 'standard',
            'payment_channel' => 'wechat',
            'purchase_time' => '2026-07-21 10:00:00',
        ]], 41);

        $collection = (new AdminCollectionWorkbench($db))->orders([
            'status' => 'pending',
            'keyword' => '100%_cat',
            'p' => '2',
            'date_from' => '2026-07-01',
            'channel' => 'wechat',
            'dt_k' => 'k', 'dt_t' => 't', 'dt_s' => 's',
        ], 20);

        self::assertSame('ready', $collection['state']);
        self::assertSame('pending', $collection['filter']['status']);
        self::assertSame('100%_cat', $collection['filter']['keyword']);
        self::assertSame(['date_from' => '2026-07-01', 'channel' => 'wechat'], $collection['filter']['advanced']);
        self::assertSame(2, $collection['pagination']['page']);
        self::assertSame(20, $collection['pagination']['offset']);
        self::assertSame(41, $collection['pagination']['total']);
        self::assertSame(3, $collection['pagination']['total_pages']);
        self::assertSame('138****5678 · 已绑定', $collection['rows'][0]['fields']['user']);
        self::assertSame(['verify', 'refund'], array_column($collection['rows'][0]['actions'], 'key'));
        self::assertArrayNotHasKey('user_openid', $collection['rows'][0]['action_payload']);
        self::assertArrayNotHasKey('user_phone', $collection['rows'][0]['action_payload']);

        self::assertSame(['getRowStrict', 'getAllStrict'], array_column($db->reads, 'method'));
        self::assertStringContainsString('FROM wx_voucher WHERE 1=1', $db->reads[0]['sql']);
        self::assertStringContainsString('voucher_code LIKE ? OR user_phone LIKE ? OR user_openid LIKE ?', $db->reads[0]['sql']);
        self::assertSame('%100\\%\\_cat%', $db->reads[0]['params'][0]);
        self::assertSame([20, 20], array_slice($db->reads[1]['params'], -2));
    }

    public function testRefundsProduceOneCanonicalCollectionModel(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([[
            'id' => 9,
            'voucher_id' => 7,
            'voucher_code' => 'RF-9',
            'refund_no' => 'R-9',
            'refund_amount' => '30.00',
            'refund_reason' => '用户申请',
            'status' => 'pending',
            'admin_note' => '',
            'approved_by' => '',
            'created_at' => '2026-07-21 10:00:00',
            'approved_at' => null,
            'refund_time' => null,
            'updated_at' => '2026-07-21 10:00:00',
            'plan_type' => 'standard',
            'original_amount' => '50.00',
            'payment_channel' => 'alipay',
            'expire_time' => '2026-08-21 10:00:00',
            'purchase_time' => '2026-07-20 10:00:00',
        ]], 22);

        $collection = (new AdminCollectionWorkbench($db))->refunds([
            'status' => 'pending',
            'keyword' => 'RF%_',
            'p' => '2',
            'date_from' => '2026-07-01',
            'channel' => 'alipay',
            'subject' => '1380000',
            'dt_k' => 'k', 'dt_t' => 't', 'dt_s' => 's',
        ], 20);

        self::assertSame('ready', $collection['state']);
        self::assertSame('pending', $collection['filter']['status']);
        self::assertSame('RF%_', $collection['filter']['keyword']);
        self::assertSame(2, $collection['pagination']['page']);
        self::assertSame(20, $collection['pagination']['offset']);
        self::assertSame(22, $collection['pagination']['total']);
        self::assertSame(['reject', 'approve'], array_column($collection['rows'][0]['actions'], 'key'));
        self::assertSame('支付宝', $collection['rows'][0]['decision']['evidence']['channel']);
        self::assertArrayNotHasKey('user_openid', $collection['rows'][0]['action_payload']);
        self::assertArrayNotHasKey('user_phone', $collection['rows'][0]['action_payload']);

        self::assertSame(['getRowStrict', 'getAllStrict'], array_column($db->reads, 'method'));
        self::assertStringContainsString('FROM wx_refund_requests r LEFT JOIN wx_voucher v', $db->reads[0]['sql']);
        self::assertStringContainsString('r.voucher_code LIKE ? OR r.refund_no LIKE ?', $db->reads[0]['sql']);
        self::assertSame('%RF\\%\\_%', $db->reads[0]['params'][1]);
        self::assertSame([20, 20], array_slice($db->reads[1]['params'], -2));
    }

    public function testRefundWorkbenchExposesManualRetryForExhaustedApprovedRows(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([[
            'id' => 10,
            'voucher_id' => 8,
            'voucher_code' => 'RF-10',
            'refund_no' => 'R-10',
            'refund_amount' => '30.00',
            'refund_reason' => '用户申请',
            'status' => 'approved',
            'admin_note' => '',
            'approved_by' => 'admin-a',
            'retry_count' => RefundExecutionService::DEFAULT_MAX_RETRIES,
            'next_retry_at' => null,
            'last_error' => '网关结果连续未确认',
            'created_at' => '2026-07-21 10:00:00',
            'approved_at' => '2026-07-21 10:01:00',
            'refund_time' => null,
            'updated_at' => '2026-07-21 11:00:00',
            'original_amount' => '50.00',
            'payment_channel' => 'alipay',
        ]], 1);

        $collection = (new AdminCollectionWorkbench($db))->refunds(['status' => 'approved'], 20);

        self::assertSame(['retry'], array_column($collection['rows'][0]['actions'], 'key'));
        self::assertStringContainsString('r.retry_count', $db->reads[1]['sql']);
        self::assertStringContainsString('r.next_retry_at', $db->reads[1]['sql']);
        self::assertStringContainsString('r.last_error', $db->reads[1]['sql']);
    }

    public function testInvalidRefundRangesReturnValidationStateWithoutDatabaseReads(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([], 0);
        $collection = (new AdminCollectionWorkbench($db))->refunds([
            'date_from' => '2026-07-23',
            'date_to' => '2026-07-01',
            'amount_min' => '200',
            'amount_max' => '100',
        ], 20);

        self::assertSame('invalid', $collection['state']);
        self::assertSame([], $collection['rows']);
        self::assertSame([], $db->reads);
        self::assertArrayHasKey('date_range', $collection['filter']['errors']);
        self::assertArrayHasKey('amount_range', $collection['filter']['errors']);
        self::assertSame(0, $collection['pagination']['total']);
    }

    public function testOrdersAdvancedFiltersLandInSqlAndParams(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([], 0);
        (new AdminCollectionWorkbench($db))->orders([
            'keyword' => 'cat',
            'status' => 'pending',
            'date_from' => '2026-07-01',
            'date_to' => '2026-07-31',
            'amount_min' => '5.125',
            'amount_max' => '9.99',
            'channel' => 'wechat',
            'subject' => '1380000',
        ], 20);

        self::assertCount(2, $db->reads);
        $countSql = $db->reads[0]['sql'];
        self::assertStringContainsString('WHERE 1=1', $countSql);
        foreach ([
            'voucher_code LIKE ? OR user_phone LIKE ? OR user_openid LIKE ?',
            'AND status = ?',
            'AND purchase_time >= ?',
            'AND purchase_time <= ?',
            'AND price >= ?',
            'AND price <= ?',
            'AND payment_channel = ?',
            'user_phone LIKE ? OR user_openid LIKE ?',
        ] as $clause) {
            self::assertStringContainsString($clause, $countSql);
        }

        $expectedParams = [
            '%cat%', '%cat%', '%cat%',
            'pending',
            '2026-07-01 00:00:00',
            '2026-07-31 23:59:59',
            5.13,
            9.99,
            'wechat',
            '%1380000%', '%1380000%',
        ];
        self::assertSame($expectedParams, $db->reads[0]['params']);

        $rowsSql = $db->reads[1]['sql'];
        self::assertStringStartsWith('SELECT id, voucher_code', $rowsSql);
        self::assertStringContainsString('ORDER BY id DESC LIMIT ? OFFSET ?', $rowsSql);
        self::assertSame(array_merge($expectedParams, [20, 0]), $db->reads[1]['params']);
    }

    public function testKeywordBoundaryIsExactly100Chars(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([], 0);
        $collection = (new AdminCollectionWorkbench($db))->orders([
            'keyword' => str_repeat('a', 100) . 'zzz',
        ], 20);

        self::assertSame(100, strlen($collection['filter']['keyword']));
        self::assertSame('%' . str_repeat('a', 100) . '%', $db->reads[0]['params'][0]);
    }

    public function testInvalidOrderRangesExposeZeroTotalPagination(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([], 0);
        $collection = (new AdminCollectionWorkbench($db))->orders([
            'date_from' => '2026-07-23',
            'date_to' => '2026-07-01',
        ], 20);

        self::assertSame('invalid', $collection['state']);
        self::assertSame(0, $collection['pagination']['total']);
        self::assertSame([], $db->reads);
    }

    public function testMissingCountRowFallsBackToZeroTotal(): void
    {
        $db = new RecordingFakeDatabase([]);
        $collection = (new AdminCollectionWorkbench($db))->orders([], 20);

        self::assertSame('empty', $collection['state']);
        self::assertSame(0, $collection['pagination']['total']);
    }

    public function testRefundsSubjectFilterWrapsPatternOnBothSides(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([], 0);
        (new AdminCollectionWorkbench($db))->refunds([
            'subject' => '1380000',
        ], 20);

        self::assertStringContainsString('v.user_phone LIKE ? OR v.user_openid LIKE ?', $db->reads[0]['sql']);
        $params = $db->reads[0]['params'];
        self::assertSame('%1380000%', $params[count($params) - 2]);
        self::assertSame('%1380000%', $params[count($params) - 1]);
    }

    public function testKeywordIsTruncatedAtHundredChars(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([], 0);
        $long = str_repeat('x', 101);
        $collection = (new AdminCollectionWorkbench($db))->orders(['keyword' => $long], 20);

        self::assertSame(str_repeat('x', 100), $collection['filter']['keyword']);
    }

    /** @dataProvider collectionFailureCases */
    public function testDatabaseReadFailuresPropagateInsteadOfBecomingEmptyCollections(string $method, string $failureStage): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('strict ' . $failureStage . ' failed');
        (new AdminCollectionWorkbench(new AdminCollectionWorkbenchFailureDatabase($failureStage)))->{$method}([], 20);
    }

    public static function collectionFailureCases(): array
    {
        return [
            ['orders', 'count'],
            ['orders', 'rows'],
            ['refunds', 'count'],
            ['refunds', 'rows'],
        ];
    }

    /** 数据库驱动返回的 COUNT(*) 可能是字符串——分页 total 必须归一为 int。 */
    public function testStringCountRowIsNormalizedToIntTotal(): void
    {
        $db = new AdminCollectionWorkbenchStringTotalDatabase();
        $collection = (new AdminCollectionWorkbench($db))->orders([], 20);

        self::assertSame(7, $collection['pagination']['total']);
        self::assertStringContainsString('7 条', $collection['filter']['context_label']);
    }

    /** 未登记的状态值必须回退到默认（全部）状态，不得透传进过滤模型与 SQL。 */
    public function testUnknownOrderStatusFallsBackToAllStatus(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([], 0);
        $collection = (new AdminCollectionWorkbench($db))->orders(['status' => 'bogus'], 20);

        self::assertSame('', $collection['filter']['status']);
        self::assertArrayHasKey('', $collection['filter']['links']['status'], '「全部状态」链接必须存在');
        self::assertStringNotContainsString('bogus', $db->reads[0]['sql']);
    }

    /** dt_* ticket 值必须统一为字符串，保证下游 query/link 重建行为稳定。 */
    public function testDashboardTicketValuesAreNormalizedToStrings(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([], 0);
        $collection = (new AdminCollectionWorkbench($db))->orders([
            'dt_k' => 'k', 'dt_t' => 123, 'dt_s' => 's',
        ], 20);

        self::assertSame(['dt_k' => 'k', 'dt_t' => '123', 'dt_s' => 's'], $collection['filter']['ticket']);
    }

    public function testVoucherStatusCountsDropUnknownStatuses(): void
    {
        $db = new RecordingFakeDatabase(null, [
            ['status' => 'pending', 'n' => 3],
            ['status' => 'used', 'n' => 5],
            ['status' => 'legacy_unknown', 'n' => 99],
        ]);
        $stats = (new AdminCollectionWorkbench($db))->voucherStatusCounts();
        self::assertSame(3, $stats['pending']);
        self::assertSame(5, $stats['used']);
        self::assertSame(8, $stats['total']);
        self::assertStringContainsString('GROUP BY status', $db->queries[0]['sql']);
    }

    public function testRefundStatusSummaryReadsWxRefundRequests(): void
    {
        $db = new RecordingFakeDatabase([
            'total' => 9,
            'pending' => 3,
            'pending_amount' => '276.00',
        ]);
        $stats = (new AdminCollectionWorkbench($db))->refundStatusSummary();
        self::assertSame(9, $stats['total']);
        self::assertSame(3, $stats['pending']);
        self::assertStringContainsString('FROM wx_refund_requests', $db->queries[0]['sql']);
        self::assertStringContainsString('pending_amount', $db->queries[0]['sql']);
    }
}

/** getRowStrict 返回字符串 'total'，模拟 mysqli 驱动返回形态。 */
final class AdminCollectionWorkbenchStringTotalDatabase extends RecordingFakeDatabase
{
    public function getRowStrict($sql, $params = [])
    {
        return ['total' => '7'];
    }

    public function getAllStrict($sql, $params = [])
    {
        return [];
    }
}
