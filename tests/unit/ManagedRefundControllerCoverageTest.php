<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/admin/controllers/ManagedRefundController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * ManagedRefundControllerCoverageTest — 素材退款后台控制器刻画。
 *
 * 运行真实 secure-post 链（POST 方法 → CSRF → 二级密码 → 限流 → 服务层），
 * DB 走 RecordingFakeDatabase；accepted 路径借助 WECHAT_REFUND_MANUAL_REVIEW_REQUIRED
 * 人工复核阀门，使 dispatchApproved 在网关前返回 accepted，避免真实渠道调用。
 */
final class ManagedRefundControllerCoverageTest extends TestCase
{
    private const SEC_PASSWORD = 'sec-ok-123';

    /** @var mixed */
    private $previousDbInstance;
    /** @var list<string> */
    private array $rateFilesCreated = [];

    protected function setUp(): void
    {
        parent::setUp();
        $prop = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        $this->previousDbInstance = $prop->getValue();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_GET = [];
        $_POST = [];
        $_SESSION = ['admin_auth_mode' => 'password', 'admin_username' => 'tester'];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        EnvConfig::override('DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH', password_hash(self::SEC_PASSWORD, PASSWORD_BCRYPT));
        EnvConfig::override('WECHAT_REFUND_MANUAL_REVIEW_REQUIRED', false);
        EnvConfig::override('ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED', false);
        // 角色守护豁免要求 APP_ENV=testing 且 !Config::isProduction()；
        // Config 缓存 EnvConfig，须显式 reload。
        EnvConfig::override('ENV', 'test');
        Config::reload();
        DashboardConfig::reload();
    }

    protected function tearDown(): void
    {
        foreach ($this->rateFilesCreated as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->rateFilesCreated = [];
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $this->previousDbInstance);
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        EnvConfig::resetForTesting();
        Config::reload();
        DashboardConfig::reload();
        parent::tearDown();
    }

    private function controller(RecordingFakeDatabase $db): ManagedRefundController
    {
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $db);
        return new ManagedRefundController();
    }

    private function rateFile(string $key): string
    {
        return wxc_test_rate_limit_dir() . md5($key) . '.txt';
    }

    /** 把指定 key 的限流窗口预先打满，下一次 check 必须拒绝。 */
    private function exhaustRateLimit(string $key, int $count): void
    {
        $dir = rtrim(wxc_test_rate_limit_dir(), '/');
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $file = $this->rateFile($key);
        file_put_contents($file, time() . '|' . $count);
        $this->rateFilesCreated[] = $file;
    }

    private function postSecure(array $extra = []): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SESSION['CSRF_TOKEN'] = 'tok-' . bin2hex(random_bytes(4));
        $_SESSION['CSRF_TOKEN_TIME'] = time();
        $_POST = array_merge([
            'csrf_token' => $_SESSION['CSRF_TOKEN'],
            'sec_password' => self::SEC_PASSWORD,
        ], $extra);
    }

    /** @return array{status:int,body:array<string,mixed>} */
    private function captureApprove(ManagedRefundController $controller): array
    {
        ob_start();
        $controller->approve();
        $raw = (string) ob_get_clean();
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded, 'approve 必须输出 JSON：' . $raw);
        return ['status' => http_response_code(), 'body' => $decoded];
    }

    public function testPageDefinitionDeclaresManagedRefundsAsset(): void
    {
        self::assertSame('js/pages/managed-refunds.js', AdminPageDefinition::resolve('managed-refunds')['page_script']);
    }

    public function testIndexDefaultsToPendingApprovalAndRendersView(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                return strpos($sql, 'COUNT(*)') !== false ? ['total' => 0] : null;
            },
            static function (): array {
                return [];
            }
        );
        $controller = $this->controller($db);

        $_GET = [];
        ob_start();
        $controller->index();
        $html = (string) ob_get_clean();

        self::assertStringContainsString('当前没有对应的素材退款', $html);
        self::assertStringContainsString('id="managedRefundModal"', $html);
        $listQueries = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'wx_pet_delivery_aftersales') !== false;
        }));
        self::assertCount(2, $listQueries, 'index 必须跑 COUNT + 列表两条查询');
        self::assertStringContainsString('r.id IS NULL', $listQueries[0]['sql'], '默认状态必须过滤待审核');
        self::assertSame([30, 0], array_slice($listQueries[1]['params'], -2), '默认第 1 页 offset=0');
    }

    public function testIndexSanitizesStatusAndPageAndPassesRowsToView(): void
    {
        $row = [
            'id' => 0, 'aftersales_case_id' => 5, 'delivery_id' => 81, 'version_number' => 1,
            'refund_no' => null, 'refund_amount' => null, 'status' => null,
            'approved_at' => null, 'refund_time' => null,
            'candidate_amount' => '138.00',
            'out_trade_no' => '20261021011234abcdef01',
            'snapshot_json' => json_encode(['pet_name' => '豆豆']),
        ];
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                return strpos($sql, 'COUNT(*)') !== false ? ['total' => 45] : null;
            },
            static function (string $sql) use ($row): array {
                return strpos($sql, 'COUNT(*)') === false ? [$row] : [];
            }
        );
        $controller = $this->controller($db);

        // status 非法 → 回退 pending_approval；p 超出上限 → 回退 1
        $_GET = ['status' => 'bogus', 'p' => '99999999'];
        ob_start();
        $controller->index();
        $html = (string) ob_get_clean();

        $listQueries = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'wx_pet_delivery_aftersales') !== false
                && strpos($q['sql'], 'COUNT(*)') === false;
        }));
        self::assertCount(1, $listQueries);
        self::assertStringContainsString('r.id IS NULL', $listQueries[0]['sql'], '非法 status 必须回落到待审核');
        self::assertSame([30, 0], array_slice($listQueries[0]['params'], -2), '非法页码必须回落到第 1 页');
        self::assertStringContainsString('豆豆', $html);
        self::assertStringContainsString('data-refund-pet="豆豆"', $html);
        self::assertStringContainsString('data-refund-amount="138.00"', $html);
        self::assertStringContainsString('data-order-tail="cdef01"', $html);
        self::assertStringContainsString('审核并提交退款', $html, '无退款行的候选项必须可审核');
        self::assertStringContainsString('条素材退款', $html, 'total=45 必须渲染分页');
    }

    public function testIndexPassesNamedStatusFilterAsParam(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                return strpos($sql, 'COUNT(*)') !== false ? ['total' => 0] : null;
            },
            static function (): array {
                return [];
            }
        );
        $controller = $this->controller($db);

        $_GET = ['status' => 'completed', 'p' => '2'];
        ob_start();
        $controller->index();
        ob_get_clean();

        $listQueries = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'wx_pet_delivery_aftersales') !== false
                && strpos($q['sql'], 'COUNT(*)') === false;
        }));
        self::assertSame('completed', $listQueries[0]['params'][0] ?? null, '具名状态必须走参数化过滤');
    }

    public function testRecoveryButtonsOnlyAppearForOverdueOrConfirmedRefunds(): void
    {
        $row = [
            'payment_channel' => 'wechat', 'status' => 'refunding', 'out_trade_no' => 'PM000001',
            'refund_amount' => '19.99', 'approved_at' => date('Y-m-d H:i:s', time() - 601),
        ];
        $db = new RecordingFakeDatabase(['total' => 4], [
            ['id' => 1, 'dispatch_started_at' => date('Y-m-d H:i:s')] + $row,
            ['id' => 2] + $row,
            ['id' => 3, 'status' => 'failed_review', 'retry_count' => 5] + $row,
            ['id' => 4, 'status' => 'failed_review', 'retry_count' => 5, 'provider_succeeded_at' => '2026-08-14 10:00:00'] + $row,
        ]);
        $_GET['status'] = 'all';
        ob_start();
        $this->controller($db)->index();
        $html = (string) ob_get_clean();
        self::assertSame(2, substr_count($html, 'data-managed-refund-id='));
        self::assertStringContainsString('data-managed-refund-id="2"', $html);
        self::assertStringContainsString('data-managed-refund-id="4"', $html);
        self::assertStringContainsString('微信退款回调超时', $html);
        self::assertStringContainsString('渠道已退款，素材待关闭', $html);
        self::assertStringNotContainsString('data-managed-refund-case=', $html);
    }

    public function testRecoveryRequiresSecondaryPasswordAndIgnoresPostedEvidence(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 71, 'delivery_id' => 81, 'version_number' => 1, 'refund_no' => 'PMR1', 'refund_amount' => '19.99',
            'payment_channel' => 'wechat', 'status' => 'failed_review', 'retry_count' => 5,
        ]);
        $controller = $this->controller($db);
        $ip = (string) $_SERVER['REMOTE_ADDR'];
        $this->rateFilesCreated[] = $this->rateFile('admin_sec_password_global_' . hash('sha256', $ip));
        $this->rateFilesCreated[] = $this->rateFile('admin_sec_password_fail_' . hash('sha256', AdminActor::current() . '|' . $ip . '|sec_password'));
        foreach (['verify', 'retryClosure'] as $method) {
            $this->postSecure(['refund_id' => 71, 'sec_password' => 'wrong-password']);
            ob_start();
            $controller->{$method}();
            $error = json_decode((string) ob_get_clean(), true);
            self::assertSame(403, http_response_code());
            self::assertSame('二级密码验证失败', $error['message']);
        }
        self::assertSame([], $db->queries);
        $this->postSecure(['refund_id' => 71, 'provider_succeeded_at' => '2026-08-14 10:00:00', 'provider_refund_id' => 'fake']);
        ob_start();
        $controller->retryClosure();
        $body = json_decode((string) ob_get_clean(), true);
        self::assertSame(409, http_response_code());
        self::assertFalse($body['success']);
        self::assertSame([], $db->updates);
        $this->rateFilesCreated[] = $this->rateFile('admin_managed_refunds_' . AdminActor::current());
    }

    public function testApproveRejectsNonPostRequest(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $res = $this->captureApprove($controller);

        self::assertSame(405, $res['status']);
        self::assertFalse($res['body']['success']);
        self::assertSame('Method Not Allowed', $res['body']['message']);
    }

    public function testApproveRejectsInvalidCsrf(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SESSION['CSRF_TOKEN'] = 'real-token';
        $_SESSION['CSRF_TOKEN_TIME'] = time();
        $_POST = ['csrf_token' => 'forged', 'sec_password' => self::SEC_PASSWORD];

        $res = $this->captureApprove($controller);

        self::assertSame(403, $res['status']);
        self::assertSame('CSRF验证失败', $res['body']['message']);
    }

    public function testApproveRejectsWrongSecondaryPassword(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['sec_password' => 'wrong-password']);
        // 二级密码失败会写限流计数与审计日志；登记清理
        $ip = (string) $_SERVER['REMOTE_ADDR'];
        $actor = AdminActor::current();
        $this->rateFilesCreated[] = $this->rateFile('admin_sec_password_global_' . hash('sha256', $ip));
        $this->rateFilesCreated[] = $this->rateFile('admin_sec_password_fail_' . hash('sha256', $actor . '|' . $ip . '|sec_password'));

        $res = $this->captureApprove($controller);

        self::assertSame(403, $res['status']);
        self::assertSame('二级密码验证失败', $res['body']['message']);
    }

    public function testApproveRateLimitedReturns429(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['case_id' => 5]);
        $key = 'admin_managed_refunds_' . AdminActor::current();
        $this->exhaustRateLimit($key, 10);

        $res = $this->captureApprove($controller);

        self::assertSame(429, $res['status']);
        self::assertFalse($res['body']['success']);
        self::assertSame('操作过于频繁，请稍后再试', $res['body']['message']);
    }

    public function testApproveInvalidCaseIdReturnsConflict409(): void
    {
        $controller = $this->controller(new RecordingFakeDatabase());
        $this->postSecure(['case_id' => 0]);
        $this->rateFilesCreated[] = $this->rateFile('admin_managed_refunds_' . AdminActor::current());

        $res = $this->captureApprove($controller);

        self::assertSame(409, $res['status']);
        self::assertFalse($res['body']['success']);
        self::assertSame('invalid', $res['body']['outcome']);
        self::assertSame('退款审核请求无效。', $res['body']['message']);
        self::assertSame('未发起新的退款渠道调用', $res['body']['funds_effect']);
        self::assertSame('刷新当前队列后再试', $res['body']['recommended_next_action']);
    }

    public function testApproveUnauthorizedCaseReturnsConflict409(): void
    {
        $db = new RecordingFakeDatabase(static function (): ?array {
            return null; // 锁定不到合法人工决定
        });
        $controller = $this->controller($db);
        $this->postSecure(['case_id' => 5]);
        $this->rateFilesCreated[] = $this->rateFile('admin_managed_refunds_' . AdminActor::current());

        $res = $this->captureApprove($controller);

        self::assertSame(409, $res['status']);
        self::assertSame('conflict', $res['body']['outcome']);
        self::assertSame('当前人工决定不能进入退款审核。', $res['body']['message']);
        self::assertContains('rollback', $db->calls, '冲突必须回滚事务');
    }

    public function testApproveAcceptedReturnsProcessingEnvelope(): void
    {
        $this->checkApprovalReceipt(null);
    }

    public function testApprovalReceiptReflectsKnownAndUncertainOutcomes(): void
    {
        $this->checkApprovalReceipt('completed');
        $this->checkApprovalReceipt('reconciliation_required');
    }

    private function checkApprovalReceipt(?string $existingStatus): void
    {
        EnvConfig::override('WECHAT_REFUND_MANUAL_REVIEW_REQUIRED', true);
        $case = [
            'id' => 5, 'delivery_id' => 81, 'version_number' => 1,
            'status' => 'resolved', 'resolution_code' => 'unable_to_deliver',
            'decision_by' => 'admin', 'decision_at' => '2026-08-14 10:00:00',
            'decision_note' => '无法交付',
        ];
        $delivery = [
            'id' => 81, 'payment_intent_id' => 91, 'out_trade_no' => 'PM2026X1',
            'owner_openid' => 'o_test', 'current_version' => 1, 'status' => 'delivered',
        ];
        $intent = [
            'id' => 91, 'out_trade_no' => 'PM2026X1', 'channel' => 'wechat_pay',
            'amount' => '138.00', 'status' => 'matched',
            'provider_transaction_id' => '4200-TX-1', 'payment_confirmed_at' => '2026-08-13 09:00:00',
        ];
        $db = new RecordingFakeDatabase(static function (string $sql) use ($case, $delivery, $intent, $existingStatus): ?array {
            if (strpos($sql, 'wx_pet_delivery_aftersales') !== false) {
                return $case;
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return $delivery;
            }
            if (strpos($sql, 'wx_payment_intents') !== false) {
                return $intent;
            }
            if (strpos($sql, 'WHERE payment_intent_id') !== false) {
                return $existingStatus === null ? null : ['status' => $existingStatus, 'refund_no' => 'PMR-TEST'];
            }
            if (strpos($sql, 'wx_pet_delivery_refunds') !== false) {
                // claimDispatch 行锁：approved 且未领取 dispatch
                return [
                    'id' => 1, 'delivery_id' => 81, 'version_number' => 1,
                    'out_trade_no' => 'PM2026X1', 'payment_channel' => 'wechat',
                    'provider_transaction_id' => '4200-TX-1', 'refund_amount' => '138.00',
                    'refund_no' => 'PMR-TEST', 'status' => 'approved',
                    'provider_refund_id' => null, 'provider_succeeded_at' => null,
                    'retry_count' => 0, 'dispatch_token' => null,
                    'dispatch_started_at' => null, 'approved_at' => '2026-08-14 10:00:00',
                ];
            }
            return null;
        });
        $controller = $this->controller($db);
        $this->postSecure(['case_id' => 5]);
        $this->rateFilesCreated[] = $this->rateFile('admin_managed_refunds_' . AdminActor::current());

        $res = $this->captureApprove($controller);

        if ($existingStatus !== null) {
            self::assertSame([], $db->inserts);
            if ($existingStatus === 'completed') {
                self::assertSame('completed', $res['body']['outcome']);
                self::assertSame('退款已完成', $res['body']['funds_effect']);
            } else {
                self::assertSame(409, $res['status']);
                self::assertStringContainsString('核对', $res['body']['funds_effect']);
                self::assertStringContainsString('不要重复', $res['body']['recommended_next_action']);
            }
            return;
        }
        self::assertSame(200, $res['status']);
        self::assertTrue($res['body']['success']);
        self::assertSame('processing', $res['body']['outcome']);
        self::assertSame('REFUND_PROCESSING', $res['body']['next_state']);
        self::assertSame('退款等待渠道人工复核。', $res['body']['message']);
        self::assertMatchesRegularExpression('/^PMR\d{14}[a-f0-9]{10}$/', (string) $res['body']['refund_no']);
        self::assertSame('managed-refund:1', $res['body']['audit_ref']);
        self::assertSame('退款处理中，尚未确认到账', $res['body']['funds_effect']);
        self::assertSame('刷新核对退款状态，不要重复发起退款', $res['body']['recommended_next_action']);

        $insert = $db->inserts[0];
        self::assertSame('wx_pet_delivery_refunds', $insert['table']);
        self::assertSame('138.00', $insert['data']['refund_amount'], '退款金额必须等于已核验付款');
        self::assertSame('approved', $insert['data']['status']);
        self::assertSame('wechat', $insert['data']['payment_channel']);
        self::assertSame('4200-TX-1', $insert['data']['provider_transaction_id']);
        self::assertSame(5, $insert['data']['aftersales_case_id']);
        self::assertSame(91, $insert['data']['payment_intent_id']);
        self::assertSame(0, $insert['data']['retry_count']);
        self::assertContains('commit', $db->calls);

        $claim = array_values(array_filter($db->updates, static function (array $u): bool {
            return isset($u['data']['dispatch_token']);
        }));
        self::assertCount(1, $claim, '批准后必须领取 dispatch 防重复发起');
        $blocked = array_values(array_filter($db->updates, static function (array $u): bool {
            return ($u['data']['status'] ?? '') === 'retry_pending';
        }));
        self::assertCount(1, $blocked, '人工复核阀门必须落 retry_pending 而非调渠道');
    }
}
