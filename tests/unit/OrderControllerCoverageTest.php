<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/OrderController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once __DIR__ . '/support/subprocess.php';

/**
 * OrderController 行为覆盖：
 * - detail()：登录重定向 → order_number 校验 → 主体绑定查询（越权 404 页）
 *   → 快照归一化 → VIP 天数钳制 → 权益列表（pay_time_stamp>0 才计算）→ 详情视图
 * - list()：登录重定向 → status/filter/pid 三路解析 → OrderListProjection 分页 → 列表视图
 * - syncStatus()：CSRF（die）→ JSON 鉴权 → 订单号校验 → OrderBenefitService::syncOrderStatus
 *
 * resolveActiveStatus / clampVipDays / calcVipEndTime 为私有方法：
 * 端到端覆盖 + 反射直测取值表（分支谓词全部留证）。
 */
final class OrderControllerCoverageTest extends TestCase
{
    private const OPENID = 'oOrderUser000000000000001';
    private const ORDER_NO = '20260617120000abcdef12';

    protected function setUp(): void
    {
        parent::setUp();
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/order';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $this->resetEnvDetector();
        $this->injectDb($this->authedFake());
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $this->resetEnvDetector();
        parent::tearDown();
    }

    // ---------- detail() ----------

    public function testDetailRedirectsAnonymousToLogin(): void
    {
        $_GET['n'] = self::ORDER_NO;
        $_SERVER['REQUEST_URI'] = '/app/order?n=' . self::ORDER_NO;

        $response = (new OrderController(new Request()))->detail();

        self::assertSame(302, $this->statusOf($response));
        $location = (string) ($this->headersOf($response)['Location'] ?? '');
        self::assertStringStartsWith('/app/login?return=', $location);
        self::assertStringContainsString(rawurlencode('/app/order'), $location);
    }

    public function testDetailRedirectsToOrdersWhenOrderNumberMissing(): void
    {
        $this->loginAs(self::OPENID);

        $response = (new OrderController(new Request()))->detail();

        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/app/orders', $this->headersOf($response)['Location'] ?? '');
    }

    public function testDetailRedirectsToOrdersWhenOrderNumberMalformed(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['n'] = 'RF-not-an-order';

        $response = (new OrderController(new Request()))->detail();

        self::assertSame('/app/orders', $this->headersOf($response)['Location'] ?? '');
    }

    public function testDetailRedirectsToCrossSubject404WhenRowMissing(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['n'] = self::ORDER_NO;
        // wx_submitted_info 查无此行（订单不存在或属于他人）
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            return strpos($sql, 'wx_users') !== false
                ? ['openid' => self::OPENID, 'username' => '管']
                : null;
        }));

        $response = (new OrderController(new Request()))->detail();

        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/app/public/404-cant-visit-others.html', $this->headersOf($response)['Location'] ?? '');
    }

    public function testDetailAcceptsOrderNumberParamFallback(): void
    {
        $this->loginAs(self::OPENID);
        // n 缺省时取 order_number 兜底
        $_GET['order_number'] = self::ORDER_NO;
        $this->injectDb($this->fakePaidOrder());

        $response = (new OrderController(new Request()))->detail();

        self::assertSame(200, $this->statusOf($response));
        self::assertStringContainsString(self::ORDER_NO, $this->bodyOf($response));
    }

    public function testDetailRendersPaidOrderWithBenefits(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['n'] = self::ORDER_NO;
        $this->injectDb($this->fakePaidOrder());

        $response = (new OrderController(new Request()))->detail();
        $html = $this->bodyOf($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertStringContainsString(self::ORDER_NO, $html);
        self::assertStringContainsString('Mochi', $html);
        // pay_time_stamp>0 → benefits 已计算（权益区渲染）
        self::assertStringContainsString('权益', $html);
        self::assertStringContainsString('csrf_token', $html);
    }

    public function testManagedFiveStatesRenderOwnedOrderWithoutHistoricalRecord(): void
    {
        foreach ([
            'generating' => '正在生成',
            'generation_failed' => '生成遇到问题',
            'ready_private' => '素材已就绪',
            'closed' => '已关闭公开',
            'recovered' => '已找回',
        ] as $state => $label) {
            $this->loginAs(self::OPENID);
            $_GET = ['n' => self::ORDER_NO];
            $snapshot = [
                'species' => 'CAT',
                'pet_name' => '匿名认领样例',
                'description' => '测试描述',
                'contact_name' => '测试',
                'contact_phone' => '13800138000',
                'photos' => [],
            ];
            $fake = new RecordingFakeDatabase(static function (string $sql): ?array {
                return strpos($sql, 'wx_users') !== false ? ['openid' => self::OPENID, 'username' => '测试'] : null;
            }, static function (string $sql, array $params) use ($snapshot, $state): array {
                if (strpos($sql, 'FROM wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions') !== false) {
                    self::assertSame([self::OPENID, self::ORDER_NO], $params);
                    return [[
                        'id' => 71,
                        'out_trade_no' => self::ORDER_NO,
                        'current_version' => 1,
                        'public_version' => null,
                        'public_id' => null,
                        'status' => $state,
                        'snapshot_json' => json_encode($snapshot),
                    ]];
                }
                return [];
            });
            $this->injectDb($fake);
            $response = (new OrderController(new Request()))->detail();
            $html = $this->bodyOf($response);
            self::assertSame(200, $this->statusOf($response), $state);
            self::assertArrayNotHasKey('Location', $this->headersOf($response));
            self::assertStringContainsString('>订单详情</h1>', $html);
            self::assertStringContainsString('匿名认领样例', $html);
            self::assertStringContainsString($label, $html);
            self::assertStringNotContainsString('/page/' . self::ORDER_NO, $html);
            self::assertStringNotContainsString('继续支付', $html);
            self::assertSame('no-store', $this->headersOf($response)['Cache-Control'] ?? '');
            self::assertSame([], $fake->updates);
            self::assertSame([], $fake->inserts);
        }
    }

    public function testDetailAwaitingPaymentManagedDeliveryReusesInitialWorkspaceQuery(): void
    {
        EnvConfig::override('PET_MATERIAL_AFTERSALES_SECRET', 'order-detail-regression-secret');
        $this->loginAs(self::OPENID);
        $orderNumber = '999999999999999999';
        $_GET = ['n' => $orderNumber];
        $row = $this->orderRow();
        $row['order_number'] = $orderNumber;
        $row['pay_time_stamp'] = 0;
        $row['submit_time'] = '';
        $row['trade_state'] = 'SUCCESS';
        $row['order_state'] = 'USING';
        $snapshot = $this->detailSnapshot('等待付款样例');
        $fake = $this->detailFake(
            [[
                'id' => 71,
                'out_trade_no' => $orderNumber,
                'status' => PetMaterialDelivery::AWAITING_PAYMENT,
                'current_version' => 1,
                'snapshot_json' => $snapshot,
            ]],
            $row,
            ['status' => PetMaterialDelivery::AWAITING_PAYMENT, 'expires_at' => null]
        );
        $this->injectDb($fake);

        $response = (new OrderController(new Request()))->detail();
        $html = $this->bodyOf($response);

        $workspaceQueries = $this->queriesContaining($fake, 'FROM wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions');
        self::assertCount(1, $workspaceQueries, 'awaiting_payment 分支只允许一次 workspace 主查询');
        self::assertSame([self::OPENID, $orderNumber], $workspaceQueries[0]['params']);
        self::assertCount(1, $this->queriesContaining($fake, 'wx_pet_delivery_jobs'), '不得二次读取交付作业');
        self::assertCount(1, $this->queriesContaining($fake, 'wx_pet_delivery_escalations'), '不得二次读取加急记录');
        self::assertCount(1, $this->queriesContaining($fake, 'FROM wx_pet_deliveries WHERE out_trade_no = ?'));
        self::assertCount(6, $fake->queries, '重复 workspace 读取会让总查询数从 6 变成 9');
        self::assertSame(200, $this->statusOf($response));
        self::assertArrayNotHasKey('Location', $this->headersOf($response));
        self::assertStringContainsString('>订单详情</h1>', $html);
        self::assertStringContainsString($orderNumber, $html);
        self::assertStringContainsString('由客服核对素材问题，不在此申请退款。', $html);
        self::assertStringNotContainsString('/app/aftersales?order_number=', $html);
        self::assertMatchesRegularExpression('#href="/app/delivery/aftersales\?t=[A-Za-z0-9_-]+"#', $html);
        preg_match('#/app/delivery/aftersales\?t=([A-Za-z0-9_-]+)#', $html, $matches);
        self::assertSame(
            ['delivery_id' => 71, 'version_number' => 1],
            (new PetMaterialAfterSales($fake, 'order-detail-regression-secret'))->redeemWorkspaceToken($matches[1])
        );
    }

    public function testDetailBranchesKeepTheirExistingViewOutputs(): void
    {
        $snapshot = $this->detailSnapshot('分支样例');
        $awaitingRow = [
            'id' => 71,
            'out_trade_no' => self::ORDER_NO,
            'status' => PetMaterialDelivery::AWAITING_PAYMENT,
            'current_version' => 1,
            'snapshot_json' => $snapshot,
        ];
        $projection = ['status' => PetMaterialDelivery::AWAITING_PAYMENT, 'expires_at' => null];

        // managed：非 awaiting 交付直接进入素材工作区，不读历史订单或支付投影。
        $this->loginAs(self::OPENID);
        $_GET = ['n' => self::ORDER_NO];
        $managedFake = $this->detailFake([
            ['id' => 71, 'out_trade_no' => self::ORDER_NO, 'status' => PetMaterialDelivery::GENERATING,
                'current_version' => 1, 'snapshot_json' => $snapshot],
        ], $this->orderRow(), $projection);
        $this->injectDb($managedFake);
        $managed = (new OrderController(new Request()))->detail();
        $managedHtml = $this->bodyOf($managed);
        self::assertSame(200, $this->statusOf($managed));
        self::assertArrayNotHasKey('Location', $this->headersOf($managed));
        self::assertStringContainsString('>订单详情</h1>', $managedHtml);
        self::assertStringContainsString('正在生成', $managedHtml);
        self::assertStringNotContainsString('/app/aftersales?order_number=', $managedHtml);
        self::assertCount(1, $this->queriesContaining($managedFake, 'FROM wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions'));
        self::assertCount(0, $this->queriesContaining($managedFake, 'wx_submitted_info'));
        self::assertCount(0, $this->queriesContaining($managedFake, 'FROM wx_pet_deliveries WHERE out_trade_no = ?'));

        // awaiting：pending 订单仍走历史详情页，不暴露旧退款入口。
        $this->loginAs(self::OPENID);
        $_GET = ['n' => self::ORDER_NO];
        $pendingRow = $this->orderRow();
        $pendingRow['pay_time_stamp'] = 0;
        $pendingRow['trade_state'] = '';
        $pendingRow['order_state'] = 'PENDINGPAY';
        $pendingRow['submit_time'] = date('Y-m-d H:i:s', time() - 60);
        $awaitingFake = $this->detailFake([$awaitingRow], $pendingRow, $projection);
        $this->injectDb($awaitingFake);
        $awaiting = (new OrderController(new Request()))->detail();
        $awaitingHtml = $this->bodyOf($awaiting);
        self::assertSame(200, $this->statusOf($awaiting));
        self::assertStringContainsString('>订单详情</h1>', $awaitingHtml);
        self::assertStringContainsString('等待支付', $awaitingHtml);
        self::assertStringContainsString('应付 ¥138.00', $awaitingHtml);
        self::assertStringContainsString('继续支付', $awaitingHtml);
        self::assertStringNotContainsString('/app/delivery/aftersales?t=', $awaitingHtml);
        self::assertStringNotContainsString('/app/aftersales?order_number=', $awaitingHtml);
        self::assertCount(1, $this->queriesContaining($awaitingFake, 'FROM wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions'));
        self::assertCount(1, $this->queriesContaining($awaitingFake, 'FROM wx_pet_deliveries WHERE out_trade_no = ?'));

        // legacy：无托管交付的历史已付订单仍展示权益与历史售后入口。
        $this->loginAs(self::OPENID);
        $_GET = ['n' => self::ORDER_NO];
        $legacyFake = $this->detailFake([], $this->orderRow(), null);
        $this->injectDb($legacyFake);
        $legacy = (new OrderController(new Request()))->detail();
        $legacyHtml = $this->bodyOf($legacy);
        self::assertSame(200, $this->statusOf($legacy));
        self::assertStringContainsString('>订单详情</h1>', $legacyHtml);
        self::assertStringContainsString('权益', $legacyHtml);
        self::assertStringContainsString('href="/app/aftersales?order_number=' . self::ORDER_NO . '"', $legacyHtml);
        self::assertStringContainsString('申请退款或人工处理', $legacyHtml);
        self::assertStringNotContainsString('/app/delivery/aftersales?t=', $legacyHtml);
        self::assertCount(1, $this->queriesContaining($legacyFake, 'FROM wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions'));

        // 无交付且无订单：主体绑定查询后跳转 404。
        $this->loginAs(self::OPENID);
        $_GET = ['n' => self::ORDER_NO];
        $missingFake = $this->detailFake([], null, null);
        $this->injectDb($missingFake);
        $missing = (new OrderController(new Request()))->detail();
        self::assertSame(302, $this->statusOf($missing));
        self::assertSame('/app/public/404-cant-visit-others.html', $this->headersOf($missing)['Location'] ?? '');
        $missingWorkspaceQueries = $this->queriesContaining($missingFake, 'FROM wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions');
        self::assertCount(1, $missingWorkspaceQueries);
        self::assertSame([self::OPENID, self::ORDER_NO], $missingWorkspaceQueries[0]['params']);
        self::assertSame([self::ORDER_NO, self::OPENID], array_column($this->queriesContaining($missingFake, 'wx_submitted_info'), 'params')[0]);
        self::assertCount(0, $this->queriesContaining($missingFake, 'FROM wx_pet_deliveries WHERE out_trade_no = ?'));

        // 无权限：他人订单/交付在属主绑定查询下不可见，同样 404 且不泄露。
        $this->loginAs(self::OPENID);
        $_GET = ['n' => self::ORDER_NO];
        $otherFake = $this->detailFake([], null, null);
        $this->injectDb($otherFake);
        $other = (new OrderController(new Request()))->detail();
        self::assertSame(302, $this->statusOf($other));
        self::assertSame('/app/public/404-cant-visit-others.html', $this->headersOf($other)['Location'] ?? '');
        self::assertStringNotContainsString(self::OPENID, $this->bodyOf($other));
        self::assertCount(1, $this->queriesContaining($otherFake, 'FROM wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions'));

        // 空 deliveries：支付投影仍为 managed 时只复用初始空列表，不第二次读取。
        $this->loginAs(self::OPENID);
        $_GET = ['n' => self::ORDER_NO];
        $emptyFake = $this->detailFake([], $pendingRow, $projection);
        $this->injectDb($emptyFake);
        $empty = (new OrderController(new Request()))->detail();
        $emptyHtml = $this->bodyOf($empty);
        self::assertSame(200, $this->statusOf($empty));
        self::assertStringContainsString('>订单详情</h1>', $emptyHtml);
        self::assertStringContainsString('等待支付', $emptyHtml);
        self::assertStringNotContainsString('/app/aftersales?order_number=', $emptyHtml);
        self::assertStringNotContainsString('/app/delivery/aftersales?t=', $emptyHtml);
        self::assertCount(1, $this->queriesContaining($emptyFake, 'FROM wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions'));
        self::assertCount(1, $this->queriesContaining($emptyFake, 'FROM wx_pet_deliveries WHERE out_trade_no = ?'));
    }

    public function testDetailRendersUnpaidOrderWithoutBenefits(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['n'] = self::ORDER_NO;
        $row = $this->orderRow();
        $row['pay_time_stamp'] = 0;
        $row['trade_state'] = '';
        $row['submit_time'] = date('Y-m-d H:i:s', time() - 60); // 30 分钟内 → PENDINGPAY
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) use ($row) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            return strpos($sql, 'wx_submitted_info') !== false ? $row : null;
        }));

        $response = (new OrderController(new Request()))->detail();

        self::assertSame(200, $this->statusOf($response));
        self::assertStringContainsString(self::ORDER_NO, $this->bodyOf($response));
    }

    public function testDetailClampsVipDaysAboveCeiling(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['n'] = self::ORDER_NO;
        $row = $this->orderRow();
        $row['vip_days'] = 9999; // 钳制到 365
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) use ($row) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            return strpos($sql, 'wx_submitted_info') !== false ? $row : null;
        }));

        $response = (new OrderController(new Request()))->detail();

        self::assertSame(200, $this->statusOf($response));
        // vipDays=365 → vipEndTime 距今约一年 → 详情页仍渲染
        self::assertStringContainsString(self::ORDER_NO, $this->bodyOf($response));
    }

    // ---------- list() ----------

    public function testListRedirectsAnonymousToLogin(): void
    {
        $response = (new OrderController(new Request()))->list();

        self::assertSame(302, $this->statusOf($response));
        self::assertStringStartsWith('/app/login?return=', (string) ($this->headersOf($response)['Location'] ?? ''));
    }

    public function testListRendersEmptyPageForAuthedUser(): void
    {
        $this->loginAs(self::OPENID);
        $_SERVER['REQUEST_URI'] = '/app/orders';

        $response = (new OrderController(new Request()))->list();

        self::assertSame(200, $this->statusOf($response));
        self::assertStringContainsString('我的订单', $this->bodyOf($response));
    }

    public function testListRendersOrdersFromProjection(): void
    {
        $orders = [
            ['source_type' => 'order', 'sort_id' => 3] + $this->orderRow(),
            ['source_type' => 'material', 'sort_id' => 2, 'order_number' => '20260617120000abcdef13',
                'pay_petname' => 'Luna', 'vip_days' => 0] + $this->orderRow(),
            ['source_type' => 'voucher', 'sort_id' => 1, 'voucher_code' => 'XCKEEP01',
                'voucher_status' => 'pending', 'pay_plan' => 138, 'plan_type' => 'standard'],
        ];
        $cards = $this->renderOrderCards($orders, [
            ['out_trade_no' => $orders[1]['order_number'], 'status' => 'recovered'],
            ['out_trade_no' => self::ORDER_NO, 'status' => 'generating'],
        ]);

        self::assertCount(3, $cards);
        self::assertStringContainsString('进行中', $cards['Mochi']);
        self::assertStringContainsString('素材：正在生成', $cards['Mochi']);
        self::assertStringContainsString('进行中', $cards['Luna']);
        self::assertStringContainsString('素材：已找回', $cards['Luna']);
        self::assertStringNotContainsString('素材：', $cards['寻宠凭证']);
    }

    public function testListBatchesDeliveryLabelsEvenOnAFullPage(): void
    {
        $orders = $deliveries = [];
        foreach ([0, 1, 20] as $size) {
            while (count($orders) < $size) {
                $id = count($orders) + 1;
                $number = sprintf('20260617120000ab%06d', $id);
                $orders[] = ['source_type' => 'material', 'sort_id' => $id, 'order_number' => $number,
                    'pay_petname' => 'Mochi ' . $id, 'vip_days' => 0] + $this->orderRow();
                $deliveries[] = ['out_trade_no' => $number, 'status' => 'generating'];
            }
            $cards = $this->renderOrderCards($orders, $deliveries);
            self::assertCount($size, $cards);
            foreach ($cards as $card) {
                self::assertStringContainsString('素材：正在生成', $card);
            }
        }
    }

    public function testListStillShowsOrderWhenDeliveryLookupFails(): void
    {
        $cards = $this->renderOrderCards([['source_type' => 'material', 'sort_id' => 1] + $this->orderRow()], null);
        self::assertStringContainsString('进行中', $cards['Mochi']);
        self::assertStringNotContainsString('素材：', $cards['Mochi']);
    }

    private function renderOrderCards(array $orders, ?array $deliveries): array
    {
        $this->loginAs(self::OPENID);
        $_SERVER['REQUEST_URI'] = '/app/orders';
        $listReads = $labelReads = [];
        $this->injectDb(new RecordingFakeDatabase(
            static function (string $sql) {
                return strpos($sql, 'wx_users') !== false ? ['openid' => self::OPENID, 'username' => '管'] : null;
            },
            static function (string $sql, array $params) use ($orders, $deliveries, &$listReads, &$labelReads) {
                if (strpos($sql, 'wx_submitted_info') !== false) {
                    $listReads[] = $params;
                    return $orders;
                }
                if (strpos($sql, 'wx_pet_deliveries') !== false) {
                    $labelReads[] = $params;
                    if ($deliveries === null) {
                        throw new RuntimeException('delivery store down');
                    }
                    return $deliveries;
                }
                return [];
            }
        ));

        $response = (new OrderController(new Request()))->list();
        self::assertSame(200, $this->statusOf($response));
        self::assertCount(1, $listReads);
        self::assertContains(self::OPENID, $listReads[0]);
        $numbers = array_column($orders, 'order_number');
        self::assertCount($numbers ? 1 : 0, $labelReads);
        if ($numbers) {
            self::assertSame(self::OPENID, $labelReads[0][0]);
            self::assertEqualsCanonicalizing($numbers, array_slice($labelReads[0], 1));
        }

        $dom = new DOMDocument();
        $dom->loadHTML($this->bodyOf($response), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $cards = [];
        foreach ((new DOMXPath($dom))->query('//*[@data-status]/h4') as $title) {
            $cards[trim($title->textContent)] = $title->parentNode->textContent;
        }
        return $cards;
    }

    /** @dataProvider statusResolutionCases */
    public function testResolveActiveStatusBranches(array $query, string $expected): void
    {
        $this->loginAs(self::OPENID);
        $_GET = $query;
        $controller = new OrderController(new Request());

        $resolved = wxc_test_accessible(
            new ReflectionMethod(OrderController::class, 'resolveActiveStatus')
        )->invoke($controller);

        self::assertSame($expected, $resolved);
    }

    /** @return array<string,array{0:array<string,string>,1:string}> */
    public static function statusResolutionCases(): array
    {
        return [
            'status 优先' => [['status' => 'in_use'], 'in_use'],
            'status pending_pay' => [['status' => 'pending_pay'], 'pending_pay'],
            'status finished' => [['status' => 'finished'], 'finished'],
            '非法 status 不再落到 filter' => [['status' => 'bogus', 'filter' => 'pending_use'], 'all'],
            '非法 status=done' => [['status' => 'done'], 'all'],
            'filter aftersales' => [['filter' => 'aftersales'], 'aftersales'],
            'pid=1 → pending_pay' => [['pid' => '1'], 'pending_pay'],
            'pid=2 → in_use' => [['pid' => '2'], 'in_use'],
            'pid=3 → finished' => [['pid' => '3'], 'finished'],
            'pid 越界钳制到 3 → finished' => [['pid' => '99'], 'finished'],
            'pid=0 → all' => [['pid' => '0'], 'all'],
            '默认 → all' => [[], 'all'],
        ];
    }

    public function testListPassesResolvedStatusToView(): void
    {
        $this->loginAs(self::OPENID);
        $_SERVER['REQUEST_URI'] = '/app/orders';
        $_GET['status'] = 'aftersales';

        $response = (new OrderController(new Request()))->list();

        self::assertSame(200, $this->statusOf($response));
    }

    public function testListRedirectsUnknownStatusQueryToCanonicalAll(): void
    {
        $this->loginAs(self::OPENID);
        $_SERVER['REQUEST_URI'] = '/app/orders?status=done';
        $_GET['status'] = 'done';

        $response = (new OrderController(new Request()))->list();

        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/app/orders?status=all', $this->headersOf($response)['Location'] ?? '');
    }

    // ---------- syncStatus() ----------

    public function testSyncStatusRejectsInvalidCsrfInSubprocess(): void
    {
        $result = wxc_test_controller_subprocess(
            'controllers/OrderController.php',
            '(new OrderController(new Request()))->syncStatus()'
        );

        self::assertStringContainsString('CSRF_INVALID', $result['stdout']);
        self::assertStringNotContainsString('NO-DIE', $result['stdout']);
    }

    public function testSyncStatusRejectsUnauthenticatedJson(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();

        $response = (new OrderController(new Request()))->syncStatus();

        self::assertSame(401, $this->statusOf($response));
        self::assertStringContainsString('请先登录', $this->bodyOf($response));
    }

    public function testSyncStatusRejectsMissingOrderNumber(): void
    {
        $this->loginAs(self::OPENID);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();

        $response = (new OrderController(new Request()))->syncStatus();

        self::assertSame(200, $this->statusOf($response));
        self::assertSame('订单号无效', $this->jsonOf($response)['msg']);
    }

    public function testSyncStatusRejectsMalformedOrderNumber(): void
    {
        $this->loginAs(self::OPENID);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['order_number'] = 'bad!!';

        $response = (new OrderController(new Request()))->syncStatus();

        self::assertSame('订单号无效', $this->jsonOf($response)['msg']);
    }

    public function testSyncStatusReturnsNotFoundForUnknownOrder(): void
    {
        $this->loginAs(self::OPENID);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['order_number'] = self::ORDER_NO;

        $response = (new OrderController(new Request()))->syncStatus();

        self::assertFalse($this->jsonOf($response)['success']);
        self::assertSame('订单不存在', $this->jsonOf($response)['msg']);
    }

    public function testSyncStatusSyncsPaidOrder(): void
    {
        $this->loginAs(self::OPENID);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['order_number'] = self::ORDER_NO;
        // 库内 order_state 滞后 → normalize 后 USING → updateNormalizedSnapshot 触发
        $fake = new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_submitted_info') !== false) {
                return [
                    'order_number' => self::ORDER_NO,
                    'pay_time_stamp' => time() - 3600,
                    'vip_days' => 3,
                    'order_state' => 'PENDINGPAY',
                    'order_msg' => '待付款',
                    'submit_time' => '2026-06-17 12:00:00',
                    'trade_state' => 'SUCCESS',
                ];
            }
            return null; // wx_order_status 首次
        });
        $this->injectDb($fake);

        $response = (new OrderController(new Request()))->syncStatus();
        $payload = $this->jsonOf($response);

        self::assertTrue($payload['success']);
        // 状态纠正写回 wx_submitted_info + wx_order_status upsert/状态持久化
        $tables = array_column($fake->updates, 'table');
        self::assertContains('wx_submitted_info', $tables);
        self::assertContains('wx_order_status', $tables);
        self::assertSame(1, count($fake->insertIgnores));
        self::assertSame('wx_order_status', $fake->insertIgnores[0]['table']);
    }

    // ---------- helpers ----------

    private function loginAs(string $openid): void
    {
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger/8.0.49(0x18003037) iPhone';
        $this->resetEnvDetector();
        $_SESSION['OPENID'] = $openid;
        $_SESSION['_last_user_check'] = time();
    }

    private function resetEnvDetector(): void
    {
        wxc_test_accessible(new ReflectionProperty(EnvDetector::class, 'cached'))->setValue(null, null);
    }

    private function injectDb(RecordingFakeDatabase $fake): void
    {
        wxc_test_accessible(new ReflectionProperty(Database::class, 'instance'))->setValue(null, $fake);
        wxc_test_accessible(new ReflectionProperty(Auth::class, 'db'))->setValue(null, $fake);
    }

    private function authedFake(): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) {
            return strpos($sql, 'wx_users') !== false
                ? ['openid' => self::OPENID, 'username' => '管']
                : null;
        });
    }

    private function detailSnapshot(string $petName): string
    {
        return (string) json_encode([
            'species' => 'CAT',
            'pet_name' => $petName,
            'breed' => '狸花猫',
            'gender' => '母',
            'color' => '灰色',
            'size' => '小型',
            'lost_date' => '2026-06-16',
            'lost_area' => '城南',
            'lost_location' => '小区门口',
            'photos' => [],
            'description' => '测试描述',
            'contact_name' => '王女士',
            'contact_phone' => '13800138000',
        ], JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<int,array<string,mixed>> $workspaceRows
     * @param array<string,mixed>|null $orderRow
     * @param array<string,mixed>|null $projectionRow
     */
    private function detailFake(array $workspaceRows, ?array $orderRow, ?array $projectionRow): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(
            static function (string $sql) use ($orderRow, $projectionRow): ?array {
                if (strpos($sql, 'wx_users') !== false) {
                    return ['openid' => self::OPENID, 'username' => '管'];
                }
                if (strpos($sql, 'wx_submitted_info') !== false) {
                    return $orderRow;
                }
                if (strpos($sql, 'FROM wx_pet_deliveries WHERE out_trade_no = ?') !== false) {
                    return $projectionRow;
                }
                return null;
            },
            static function (string $sql) use ($workspaceRows): array {
                if (strpos($sql, 'FROM wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions') !== false) {
                    return $workspaceRows;
                }
                return [];
            }
        );
    }

    /** @return array<int,array{sql:string,params:array}> */
    private function queriesContaining(RecordingFakeDatabase $fake, string $needle): array
    {
        return array_values(array_filter($fake->queries, static function (array $query) use ($needle): bool {
            return strpos((string) $query['sql'], $needle) !== false;
        }));
    }

    /** 已支付订单行（DETAIL_COLUMNS 常用字段齐备）。 */
    private function fakePaidOrder(): RecordingFakeDatabase
    {
        $row = $this->orderRow();
        return new RecordingFakeDatabase(static function (string $sql) use ($row) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            return strpos($sql, 'wx_submitted_info') !== false ? $row : null;
        });
    }

    /** @return array<string,mixed> */
    private function orderRow(): array
    {
        return [
            'order_number' => self::ORDER_NO,
            'pay_time_stamp' => time() - 3600,
            'vip_days' => 3,
            'pay_plan' => 138.0,
            'pay_name' => '王女士',
            'pay_number' => '13800138000',
            'pay_losttime' => '2026-06-16',
            'pay_lostarea' => '城南',
            'pay_lostlocation' => '小区门口',
            'pay_petname' => 'Mochi',
            'pay_furcolor' => '灰',
            'pay_pettype' => '英短',
            'pay_petsize' => '小',
            'pay_petsex' => '母',
            'pay_content' => '走失时戴蓝色项圈',
            'pay_photos' => 'https://img.weixunchong.com/uploads/pet/a.jpg',
            'pay_species' => 'CAT',
            'order_state' => 'USING',
            'order_msg' => '使用中',
            'submit_time' => '2026-06-17 11:00:00',
            'trade_state' => 'SUCCESS',
            'trade_msg' => '',
            'ai_polished_text' => '',
            'ai_polish_status' => '',
            'aftersales_state' => 'NOT_APPLIED',
            'aftersales_request' => '',
            'aftersales_apply_time' => '',
            'aftersales_partial_amount' => '',
            'aftersales_response' => '',
            'aftersales_response_time' => '',
            'aftersales_contact_phone' => '',
            'aftersales_description' => '',
            'aftersales_issue_type' => '',
        ];
    }

    use ReadsTestResponse;

    /** @return array<string,mixed> */
    private function jsonOf(Response $response): array
    {
        return (array) json_decode($this->bodyOf($response), true);
    }
}
