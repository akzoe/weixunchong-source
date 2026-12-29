<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/OrderList/OrderListProjection.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

final class OrderListProjectionTest extends TestCase
{
    private function repository(array $rows, array &$queries): OrderRepository
    {
        $db = new class($rows, $queries) extends Database {
            /** @var array<int,array<string,mixed>> */
            private array $rows;
            /** @var array<int,array{sql:string,params:array}> */
            private array $queries;

            public function __construct(array $rows, array &$queries)
            {
                $this->rows = $rows;
                $this->queries =& $queries;
            }

            public function getAllStrict($sql, $params = [])
            {
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                return $this->rows;
            }
        };

        return new OrderRepository($db);
    }

    /** @return array<string,mixed> */
    private static function orderRow(int $number): array
    {
        return [
            'source_type' => 'order',
            'order_number' => '20260421120000abcdef' . str_pad((string) $number, 2, '0', STR_PAD_LEFT),
            'order_state' => 'USING',
            'order_msg' => '进行中',
            'submit_time' => '2026-08-14 10:00:00',
            'pay_time_stamp' => time(),
            'vip_days' => 7,
            'pay_plan' => 138,
            'pay_name' => '测试联系人',
            'pay_petname' => '小花',
            'trade_state' => 'SUCCESS',
            'aftersales_state' => 'NOT_APPLIED',
            'voucher_code' => '',
            'voucher_status' => '',
            'refund_status' => '',
            'sort_time' => '2026-08-14 10:00:00',
            'sort_id' => $number,
        ];
    }

    public function testOwnerScopedPageUsesBoundedUnifiedQueryAndDeterministicNavigation(): void
    {
        $queries = [];
        $rows = [];
        for ($i = 1; $i <= 21; $i++) {
            $rows[] = self::orderRow($i);
        }
        $page = (new OrderListProjection($this->repository($rows, $queries)))
            ->pageForOpenid('openid-owner', 'all', 1, time());

        self::assertCount(20, $page['orders']);
        self::assertSame(1, $page['pagination']['page']);
        self::assertFalse($page['pagination']['has_prev']);
        self::assertTrue($page['pagination']['has_next']);
        self::assertStringStartsWith('/app/orders?status=all&cursor=', $page['pagination']['next_url']);
        self::assertSame('', $page['pagination']['prev_url']);
        self::assertCount(1, $queries);
        self::assertStringContainsString('UNION ALL', $queries[0]['sql']);
        self::assertStringContainsString('FROM wx_submitted_info WHERE openid = ?', $queries[0]['sql']);
        self::assertStringContainsString('FROM wx_voucher v WHERE user_openid = ?', $queries[0]['sql']);
        self::assertStringContainsString('ORDER BY sort_time DESC, source_type ASC, sort_id DESC', $queries[0]['sql']);
        self::assertStringContainsString('LIMIT 21', $queries[0]['sql']);
        self::assertSame(['openid-owner', 'openid-owner', 'openid-owner'], $queries[0]['params']);
    }

    public function testFilteredPageDoesNotOfferEmptyNextPage(): void
    {
        $rows = [];
        for ($i = 1; $i <= 20; $i++) {
            $rows[] = self::orderRow($i);
        }
        $notMatching = self::orderRow(21);
        $notMatching['order_state'] = 'PENDINGPAY';
        $notMatching['pay_time_stamp'] = 1;
        $rows[] = $notMatching;
        $calls = 0;
        $db = new class($rows, $calls) extends Database {
            /** @var array<int,array<string,mixed>> */
            private array $rows;
            private int $calls;

            public function __construct(array $rows, int &$calls)
            {
                $this->rows = $rows;
                $this->calls =& $calls;
            }

            public function getAllStrict($sql, $params = [])
            {
                unset($sql, $params);
                $this->calls++;
                return $this->calls === 1 ? $this->rows : [];
            }
        };
        $page = (new OrderListProjection(new OrderRepository($db)))
            ->pageForOpenid('openid-owner', 'in_use', '', time());

        self::assertCount(20, $page['orders']);
        self::assertFalse($page['pagination']['has_next']);
        self::assertSame('', $page['pagination']['next_url']);
        self::assertSame(2, $calls, '筛选 lookahead 必须查到数据结束才声明没有下一页。');
    }

    public function testFilteredPageCarriesLookaheadMatchToNextPageWithoutRepeatingIt(): void
    {
        $rows = [];
        for ($i = 1; $i <= 20; $i++) {
            $rows[] = self::orderRow($i);
        }
        $notMatching = self::orderRow(21);
        $notMatching['order_state'] = 'PENDINGPAY';
        $notMatching['pay_time_stamp'] = 1;
        $rows[] = $notMatching;
        $twentyFirstMatch = self::orderRow(22);

        $queries = [];
        $db = new class($rows, [$twentyFirstMatch], $queries) extends Database {
            /** @var array<int,array<string,mixed>> */
            private array $firstPage;
            /** @var array<int,array<string,mixed>> */
            private array $secondPage;
            /** @var array<int,array{sql:string,params:array}> */
            private array $queries;

            public function __construct(array $firstPage, array $secondPage, array &$queries)
            {
                $this->firstPage = $firstPage;
                $this->secondPage = $secondPage;
                $this->queries =& $queries;
            }

            public function getAllStrict($sql, $params = [])
            {
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                return count($this->queries) === 1 ? $this->firstPage : $this->secondPage;
            }
        };
        $projection = new OrderListProjection(new OrderRepository($db));
        $first = $projection->pageForOpenid('openid-owner', 'in_use', '', time());
        parse_str((string) parse_url($first['pagination']['next_url'], PHP_URL_QUERY), $query);
        $second = $projection->pageForOpenid('openid-owner', 'in_use', (string) ($query['cursor'] ?? ''), time());

        self::assertCount(20, $first['orders']);
        self::assertTrue($first['pagination']['has_next']);
        self::assertSame(self::orderRow(22)['order_number'], $second['orders'][0]['order_number']);
        self::assertFalse($second['pagination']['has_next']);
        self::assertCount(3, $queries);
        self::assertSame('2026-08-14 10:00:00', $queries[2]['params'][3]);
        self::assertSame('order', $queries[2]['params'][7]);
        self::assertSame(20, $queries[2]['params'][8]);
    }

    public function testNextPageEvaluatesLifecycleAtRequestTimeAcrossAnExpiryBoundary(): void
    {
        // #409：游标 as_of 只定位翻页位置，不得冻结「还能不能付/在不在用」判定。
        // 第一页时刻窗口内；用户翻到第二页时已过期——行必须以第二页请求时刻重判。
        $now = 2000000000;
        $rows = [];
        for ($i = 1; $i <= 21; $i++) {
            $row = self::orderRow($i);
            $row['pay_time_stamp'] = $now - 86399;
            $row['vip_days'] = 1;
            $rows[] = $row;
        }
        $queries = [];
        $db = new class($rows, $queries) extends Database {
            /** @var array<int,array<string,mixed>> */
            private array $rows;
            /** @var array<int,array{sql:string,params:array}> */
            private array $queries;
            private int $calls = 0;

            public function __construct(array $rows, array &$queries)
            {
                $this->rows = $rows;
                $this->queries =& $queries;
            }

            public function getAllStrict($sql, $params = [])
            {
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                $this->calls++;
                return $this->calls === 1 ? $this->rows : [$this->rows[20]];
            }
        };
        $projection = new OrderListProjection(new OrderRepository($db));
        $first = $projection->pageForOpenid('openid-owner', 'in_use', '', $now);
        parse_str((string) parse_url($first['pagination']['next_url'], PHP_URL_QUERY), $query);
        $second = $projection->pageForOpenid('openid-owner', 'in_use', (string) ($query['cursor'] ?? ''), $now + 2);

        self::assertCount(20, $first['orders']);
        self::assertTrue($first['pagination']['has_next']);
        // 第 21 行在第一页时刻仍 in_use；第二页请求时刻已越过 vip_days=1 边界 → FINISHED，
        // 不再出现在 in_use 页，只能在 finished 维度看到。
        self::assertSame([], $second['orders']);
        $secondFinished = $projection->pageForOpenid('openid-owner', 'finished', (string) ($query['cursor'] ?? ''), $now + 2);
        self::assertSame(self::orderRow(21)['order_number'], $secondFinished['orders'][0]['order_number']);
        self::assertSame('FINISHED', $secondFinished['orders'][0]['order_state']);
    }

    public function testStaleCursorAsOfCannotKeepExpiredOrderPayable(): void
    {
        // #409：攻击/陈旧的 cursor 携带过去的 as_of，也不能让超时订单继续显示「待支付」。
        $now = 2000000000;
        $row = self::orderRow(1);
        $row['pay_time_stamp'] = 0;
        $row['trade_state'] = 'PENDING';
        $row['order_state'] = 'PENDINGPAY';
        $row['submit_time'] = date('Y-m-d H:i:s', $now - 100);
        $row['sort_time'] = $row['submit_time'];
        // 伪造 cursor：as_of 指向过去（窗口内），但请求发生在窗口外。
        $cursor = self::cursorUrl([
            't' => date('Y-m-d H:i:s', $now - 99),
            's' => 'order', 'i' => 9, 'a' => $now - 100,
        ]);
        $queries = [];
        $page = (new OrderListProjection($this->repository([$row], $queries)))
            ->pageForOpenid('openid-owner', 'all', $cursor, $now + 2000);

        self::assertCount(1, $page['orders']);
        self::assertSame('CANCELED', $page['orders'][0]['order_state']);
    }

    public function testUsedAndExpiredVouchersNeverProjectAsPendingUse(): void
    {
        $queries = [];
        $rows = [];
        foreach (['used', 'expired'] as $voucherStatus) {
            $rows[] = [
                'source_type' => 'voucher', 'voucher_code' => 'XC' . strtoupper($voucherStatus),
                'voucher_status' => $voucherStatus, 'refund_status' => '', 'sort_time' => '2026-08-14 10:00:00',
                'sort_id' => count($rows) + 1, 'pay_plan' => 138, 'plan_type' => 'standard',
            ];
        }
        $projection = new OrderListProjection($this->repository($rows, $queries));

        $all = $projection->pageForOpenid('openid-owner', 'all', '', time());
        self::assertSame(['VOUCHER_USED', 'VOUCHER_EXPIRED'], array_column($all['orders'], 'order_state'));
        self::assertSame([], $projection->pageForOpenid('openid-owner', 'pending_use', '', time())['orders']);
        self::assertSame(
            ['VOUCHER_USED', 'VOUCHER_EXPIRED'],
            array_column($projection->pageForOpenid('openid-owner', 'finished', '', time())['orders'], 'order_state')
        );
    }

    public function testInvalidFilterAndPageFailClosedToCanonicalFirstPage(): void
    {
        $queries = [];
        $page = (new OrderListProjection($this->repository([], $queries)))
            ->pageForOpenid('openid-owner', "all<script>", -20, time());

        self::assertSame('all', $page['active_status']);
        self::assertSame(1, $page['pagination']['page']);
        self::assertSame('', $page['pagination']['next_url']);
        self::assertSame(['openid-owner', 'openid-owner', 'openid-owner'], $queries[0]['params']);
    }

    public function testAcceptedStatusesAreTheNavTabsAndDeepLinkAliases(): void
    {
        $queries = [];
        self::assertSame(
            ['all', 'todo', 'pending_pay', 'in_use', 'finished', 'pending_use', 'aftersales'],
            OrderListProjection::ACCEPTED_STATUSES
        );
        self::assertTrue(OrderListProjection::acceptsStatus('finished'));
        self::assertFalse(OrderListProjection::acceptsStatus('done'));
        self::assertSame(
            'all',
            (new OrderListProjection($this->repository([], $queries)))->pageForOpenid('openid-owner', 'done', '', time())['active_status']
        );
    }

    public function testEmptySubjectDoesNotQueryAndHasNoNavigation(): void
    {
        $queries = [];
        $page = (new OrderListProjection($this->repository([], $queries)))
            ->pageForOpenid('', 'all', 1, time());

        self::assertSame([], $page['orders']);
        self::assertSame([], $queries);
        self::assertFalse($page['pagination']['has_prev']);
        self::assertFalse($page['pagination']['has_next']);
    }

    public function testFilteredPageSkipsNonMatchingRowWithoutStopping(): void
    {
        $nonMatching = self::orderRow(1);
        $nonMatching['pay_time_stamp'] = 100;
        $nonMatching['vip_days'] = 1;
        $rows = [$nonMatching];
        for ($i = 2; $i <= 21; $i++) {
            $rows[] = self::orderRow($i);
        }
        $queries = [];
        $db = new class($rows, $queries) extends Database {
            /** @var array<int,array<string,mixed>> */
            private array $rows;
            /** @var array<int,array{sql:string,params:array}> */
            private array $queries;

            public function __construct(array $rows, array &$queries)
            {
                $this->rows = $rows;
                $this->queries =& $queries;
            }

            public function getAllStrict($sql, $params = [])
            {
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                return count($this->queries) === 1 ? $this->rows : [];
            }
        };
        $page = (new OrderListProjection(new OrderRepository($db)))
            ->pageForOpenid('openid-owner', 'in_use', '', time());

        self::assertCount(20, $page['orders']);
        self::assertSame(self::orderRow(21)['order_number'], $page['orders'][19]['order_number']);
        self::assertSame(21, $queries[1]['params'][8]);
        self::assertSame(['USING'], array_unique(array_column($page['orders'], 'order_state')));
    }

    public function testExactlyFullPageDeclaresNoNextPageInOneQuery(): void
    {
        $rows = [];
        for ($i = 1; $i <= 20; $i++) {
            $rows[] = self::orderRow($i);
        }
        $queries = [];
        $page = (new OrderListProjection($this->repository($rows, $queries)))
            ->pageForOpenid('openid-owner', 'all', '', time());

        self::assertCount(20, $page['orders']);
        self::assertFalse($page['pagination']['has_next']);
        self::assertCount(1, $queries, '满页且无 lookahead 时不应多发一次查询。');
    }

    public function testVoucherUnderRefundReviewProjectsAndFiltersCorrectly(): void
    {
        $queries = [];
        $rows = [[
            'source_type' => 'voucher', 'voucher_code' => 'XCREFUND01', 'voucher_status' => 'pending',
            'refund_status' => 'pending', 'sort_time' => '2026-08-14 10:00:00', 'sort_id' => 1,
            'pay_plan' => 138, 'plan_type' => 'standard',
        ]];
        $projection = new OrderListProjection($this->repository($rows, $queries));

        $all = $projection->pageForOpenid('openid-owner', 'all', '', time());
        self::assertSame('VOUCHER_REFUND_REVIEW', $all['orders'][0]['order_state']);
        self::assertSame(138.0, $all['orders'][0]['pay_plan']);
        self::assertSame('standard', $all['orders'][0]['pay_petname']);

        self::assertCount(1, $projection->pageForOpenid('openid-owner', 'aftersales', '', time())['orders']);
        self::assertSame([], $projection->pageForOpenid('openid-owner', 'pending_use', '', time())['orders']);
    }

    public function testPendingPayFilterIncludesPendingPayOrders(): void
    {
        $queries = [];
        $now = 2000000000;
        $row = self::orderRow(1);
        $row['pay_time_stamp'] = 0;
        $row['trade_state'] = 'NOTPAY';
        $row['submit_time'] = date('Y-m-d H:i:s', $now - 100);
        $page = (new OrderListProjection($this->repository([$row], $queries)))
            ->pageForOpenid('openid-owner', 'pending_pay', '', $now);

        self::assertCount(1, $page['orders']);
        self::assertSame('PENDINGPAY', $page['orders'][0]['order_state']);
    }

    public function testFinishedTabExcludesPendingPayOrders(): void
    {
        $queries = [];
        $now = 2000000000;
        $pending = self::orderRow(1);
        $pending['pay_time_stamp'] = 0;
        $pending['trade_state'] = 'NOTPAY';
        $pending['submit_time'] = date('Y-m-d H:i:s', $now - 100);
        $finished = self::orderRow(2);
        $finished['pay_time_stamp'] = $now - (10 * 86400);
        $finished['vip_days'] = 7;
        $finished['trade_state'] = 'SUCCESS';
        $page = (new OrderListProjection($this->repository([$pending, $finished], $queries)))
            ->pageForOpenid('openid-owner', 'finished', '', $now);

        self::assertCount(1, $page['orders']);
        self::assertSame($finished['order_number'], $page['orders'][0]['order_number']);
        self::assertSame('FINISHED', $page['orders'][0]['order_state']);
        self::assertSame('finished', $page['active_status']);
    }

    public function testVoucherOrderPreservesSortTimeInProjection(): void
    {
        $queries = [];
        $rows = [[
            'source_type' => 'voucher', 'voucher_code' => 'XCSORT01', 'voucher_status' => 'pending',
            'refund_status' => '', 'sort_time' => '2026-08-14 10:00:00', 'sort_id' => 1,
            'pay_plan' => 138, 'plan_type' => 'standard',
        ]];
        $page = (new OrderListProjection($this->repository($rows, $queries)))
            ->pageForOpenid('openid-owner', 'all', '', time());

        self::assertSame('2026-08-14 10:00:00', $page['orders'][0]['sort_time']);
    }

    public function testTodoFilterIncludesPendingUseVouchers(): void
    {
        $queries = [];
        $rows = [[
            'source_type' => 'voucher', 'voucher_code' => 'XCTODO01', 'voucher_status' => 'pending',
            'refund_status' => '', 'sort_time' => '2026-08-14 10:00:00', 'sort_id' => 1,
            'pay_plan' => 138, 'plan_type' => 'standard',
        ]];
        $projection = new OrderListProjection($this->repository($rows, $queries));

        // 待使用卡券在 todo 与 pending_use 两个过滤下都应计入（todo 语义包含待使用）。
        self::assertCount(1, $projection->pageForOpenid('openid-owner', 'todo', '', time())['orders']);
        self::assertCount(1, $projection->pageForOpenid('openid-owner', 'pending_use', '', time())['orders']);
        self::assertSame([], $projection->pageForOpenid('openid-owner', 'aftersales', '', time())['orders']);
    }

    public function testManagedOrdersCarryDeliverySecondaryStatusFromRealRows(): void
    {
        // #476：次级状态来自真实交付行，不从权益时钟推断；凭证行不参与本次查询。
        $orderRows = [
            self::orderRow(1),
            self::orderRow(2),
            [
                'source_type' => 'voucher', 'voucher_code' => 'XCKEEP01', 'voucher_status' => 'pending',
                'refund_status' => '', 'sort_time' => '2026-08-14 10:00:00', 'sort_id' => 3,
                'pay_plan' => 138, 'plan_type' => 'standard',
            ],
        ];
        $repoDb = new RecordingFakeDatabase(null, $orderRows);
        $deliveryDb = new RecordingFakeDatabase(null, [
            ['out_trade_no' => self::orderRow(1)['order_number'], 'status' => 'generating', 'expires_at' => ''],
            ['out_trade_no' => self::orderRow(2)['order_number'], 'status' => 'recovered', 'expires_at' => ''],
        ]);

        $page = (new OrderListProjection(new OrderRepository($repoDb), new PetMaterialDelivery($deliveryDb)))
            ->pageForOpenid('openid-owner', 'all', '', time());

        self::assertSame('正在生成', $page['orders'][0]['delivery_status_label']);
        self::assertSame('已找回', $page['orders'][1]['delivery_status_label']);
        self::assertArrayNotHasKey('delivery_status_label', $page['orders'][2]);
        // 一次属主绑定 IN 查询，而不是逐单查询
        self::assertCount(1, $deliveryDb->queries);
        self::assertStringContainsString('owner_openid = ?', $deliveryDb->queries[0]['sql']);
        self::assertSame('openid-owner', $deliveryDb->queries[0]['params'][0]);
        // 五态并存回归：进行中筛选语义不受次级状态影响
        $inUse = (new OrderListProjection(new OrderRepository($repoDb), new PetMaterialDelivery($deliveryDb)))
            ->pageForOpenid('openid-owner', 'in_use', '', time());
        self::assertSame(2, count($inUse['orders']));
        self::assertSame(['USING', 'USING'], array_column($inUse['orders'], 'order_state'));
    }

    public function testDeliveryStatusLookupFailureKeepsOrderListRenderable(): void
    {
        $repoDb = new RecordingFakeDatabase(null, [self::orderRow(1)]);
        $deliveryDb = new RecordingFakeDatabase(null, static function () {
            throw new RuntimeException('delivery store down');
        });

        $page = (new OrderListProjection(new OrderRepository($repoDb), new PetMaterialDelivery($deliveryDb)))
            ->pageForOpenid('openid-owner', 'all', '', time());

        self::assertCount(1, $page['orders']);
        self::assertArrayNotHasKey('delivery_status_label', $page['orders'][0]);
    }

    public function testDeliveryStatusLabelsAreSkippedWithoutDeliveryReader(): void
    {
        $queries = [];
        $page = (new OrderListProjection($this->repository([self::orderRow(1)], $queries)))
            ->pageForOpenid('openid-owner', 'all', '', time());

        self::assertCount(1, $page['orders']);
        self::assertArrayNotHasKey('delivery_status_label', $page['orders'][0]);
    }

    public function testClaimedMaterialWithoutHistoricalOrderKeepsItsSourceAndNoLegacyClock(): void
    {
        $queries = [];
        $row = self::orderRow(1);
        $row['source_type'] = 'material';
        $row['vip_days'] = 0;
        $row['pay_time_stamp'] = time() - 60 * 86400;
        $page = (new OrderListProjection($this->repository([$row], $queries)))
            ->pageForOpenid('openid-owner', 'in_use', '', time());
        self::assertCount(1, $page['orders']);
        self::assertSame('material', $page['orders'][0]['source_type']);
        self::assertSame('USING', $page['orders'][0]['order_state']);
        self::assertStringContainsString('d.owner_openid = ?', $queries[0]['sql']);
        self::assertStringContainsString('provider_transaction_id', $queries[0]['sql']);
        self::assertStringContainsString('NOT EXISTS', $queries[0]['sql']);
        self::assertSame(['openid-owner', 'openid-owner', 'openid-owner'], $queries[0]['params']);
    }

    public function testPaidMaterialsUseTheSameTasksInAccountAndOrderFilters(): void
    {
        $material = static function (int $id, array $facts): array {
            return $facts + [
                'source_type' => 'material', 'pay_time_stamp' => time() - 20 * 86400, 'vip_days' => 0,
            ] + self::orderRow($id);
        };
        $failed = $material(1, ['generation_failed' => 1]);
        $clue = $material(2, ['has_new_clue' => 1]);
        $processing = $material(3, ['aftersales_state' => 'IN_PROCESS', 'has_new_clue' => 1]);
        $resolved = $material(4, ['aftersales_state' => 'COMPLETED']);
        $rows = [$failed, $clue, $processing, $resolved];
        $queries = [];
        $list = new OrderListProjection($this->repository($rows, $queries));
        self::assertSame([1, 2, 3], array_column($list->pageForOpenid('owner', 'todo', '')['orders'], 'sort_id'));
        self::assertSame([3, 4], array_column($list->pageForOpenid('owner', 'aftersales', '')['orders'], 'sort_id'));
        self::assertSame([1, 2, 3, 4], array_column($list->pageForOpenid('owner', 'in_use', '')['orders'], 'sort_id'));
        $account = AccountActionProjection::buildForRows($rows, []);
        self::assertSame(3, $account['summary']['todo_total']);
        self::assertSame(1, $account['counts']['aftersales']);
        self::assertSame('/app/orders?status=todo', $account['primary_action']['url']);
        foreach ([[$failed, '生成失败'], [$clue, '新线索']] as [$order, $reason]) {
            $action = AccountActionProjection::buildForRows([$order], [])['primary_action'];
            self::assertSame('/app/orders?status=todo', $action['url']);
            self::assertStringContainsString($reason, $action['label']);
        }
    }

    public function testMaterialCursorIsAcceptedWithoutDroppingThePageBoundary(): void
    {
        $queries = [];
        $cursor = self::cursorUrl(['t' => '2026-08-14 10:00:00', 's' => 'material', 'i' => 20]);
        (new OrderListProjection($this->repository([], $queries)))->pageForOpenid('openid-owner', 'all', $cursor);
        self::assertContains('material', $queries[0]['params']);
        self::assertStringContainsString('WHERE sort_time < ?', $queries[0]['sql']);
    }

    private static function cursorUrl(array $payload): string
    {
        return rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=');
    }

    /** @return array<string,mixed> */
    private static function decodeCursorUrl(string $nextUrl): array
    {
        parse_str((string) parse_url($nextUrl, PHP_URL_QUERY), $query);
        $decoded = json_decode((string) base64_decode(strtr((string) ($query['cursor'] ?? ''), '-_', '+/')), true);
        return is_array($decoded) ? $decoded : [];
    }

    public function testOversizedCursorIsRejectedEvenWhenWellFormed(): void
    {
        $cursor = self::cursorUrl(['t' => str_repeat('a', 160), 's' => 'order', 'i' => 5]);
        self::assertGreaterThan(180, strlen($cursor));
        $queries = [];
        (new OrderListProjection($this->repository([], $queries)))
            ->pageForOpenid('openid-owner', 'all', $cursor, time());

        self::assertSame(['openid-owner', 'openid-owner', 'openid-owner'], $queries[0]['params'],
            '超过长度上限的游标必须按无效处理，不能注入 cursor 谓词。');
    }

    public function testCursorWithSortIdOneIsAccepted(): void
    {
        $cursor = self::cursorUrl(['t' => '2026-08-14 10:00:00', 's' => 'order', 'i' => 1]);
        $queries = [];
        (new OrderListProjection($this->repository([], $queries)))
            ->pageForOpenid('openid-owner', 'all', $cursor, time());

        self::assertSame(1, $queries[0]['params'][8] ?? null);
    }

    public function testCursorAsOfIsIgnoredAndNotPropagated(): void
    {
        // #409：as_of 不再参与状态判定也不再写回游标——每页都按请求时刻评估生命周期。
        $now = 2000000000;
        $rows = [];
        for ($i = 1; $i <= 21; $i++) {
            $rows[] = self::orderRow($i);
        }
        foreach ([['a' => 0], ['a' => 'abc'], ['a' => $now - 3600]] as $extra) {
            $cursor = self::cursorUrl(['t' => '2026-08-14 10:00:00', 's' => 'order', 'i' => 5] + $extra);
            $queries = [];
            $page = (new OrderListProjection($this->repository($rows, $queries)))
                ->pageForOpenid('openid-owner', 'all', $cursor, $now);

            self::assertArrayNotHasKey('a', self::decodeCursorUrl($page['pagination']['next_url']),
                '游标不得携带 as_of：翻页不得固化生命周期判定时刻。');
        }
    }

    public function testStringSortIdStaysIntThroughCursorRoundTrip(): void
    {
        $rows = [];
        for ($i = 1; $i <= 21; $i++) {
            $row = self::orderRow($i);
            $row['sort_id'] = (string) $i;
            $rows[] = $row;
        }
        $queries = [];
        $page = (new OrderListProjection($this->repository($rows, $queries)))
            ->pageForOpenid('openid-owner', 'all', '', time());

        self::assertSame(20, self::decodeCursorUrl($page['pagination']['next_url'])['i'] ?? null);
    }

    public function testOwnerCanOpenDetailIsSubjectBound(): void
    {
        $db = new RecordingFakeDatabase(['order_number' => '20260604000000abcdef0a']);
        $orders = new OrderRepository($db);
        $list = new OrderListProjection($orders);

        self::assertTrue($list->ownerCanOpenDetail('oOwner', '20260604000000abcdef0a'));
        self::assertFalse((new OrderListProjection(new OrderRepository(new RecordingFakeDatabase(null))))
            ->ownerCanOpenDetail('oOwner', '20260604000000abcdef0a'));
        self::assertSame(['20260604000000abcdef0a', 'oOwner'], $db->queries[0]['params']);
    }
}
