<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundExecutionService.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundGateway.php';

/**
 * 资金安全不变量回归测试。
 *
 * 钉死：任何主动网关退款（REVIEW_APPROVE / DIRECT_REFUND / BATCH_REFUND / CRON_RETRY）
 * 的退款单必须处于 admin 审批后的 status='approved'，否则在调用退款网关之前被拒绝，
 * 杜绝任何绕过 admin 审批的未授权退款触达资金通道。
 * （NOTIFY_COMPLETE 是网关回调后的状态同步，不在此约束内，由既有 PaymentNotify 测试覆盖。）
 */
final class RefundApprovalInvariantTest extends IntegrationTestCase
{
    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();
        EnvConfig::override('WECHAT_REFUND_MANUAL_REVIEW_REQUIRED', false);
        EnvConfig::override('ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED', false);
        $this->prefix = 'XCINV' . substr(bin2hex(random_bytes(2)), 0, 4);
        $this->db->executeTestSql("DELETE FROM wx_refund_requests WHERE voucher_code LIKE '{$this->prefix}%'");
        $this->db->executeTestSql("DELETE FROM wx_voucher WHERE voucher_code LIKE '{$this->prefix}%'");
    }

    protected function tearDown(): void
    {
        EnvConfig::reload();
        parent::tearDown();
    }

    /** 通过 RefundGateway seam 记录调用，不触达真实网关。 */
    private function makeService(array &$calls): RefundExecutionService
    {
        $gateway = new class($calls) implements RefundGateway {
            /** @var array<int,string> */
            private array $calls;

            public function __construct(array &$calls)
            {
                $this->calls = &$calls;
            }

            public function refund(RefundIntent $intent): array
            {
                $this->calls[] = $intent->refundNo();
                return [
                    'success' => true,
                    'refund_id' => 'WXREF_' . $intent->refundNo(),
                    'completion' => 'submitted',
                ];
            }
        };

        return new RefundExecutionService($this->db, [
            'alipay' => $gateway,
            'wechat' => $gateway,
        ]);
    }

    /** @return array{0:int,1:array<string,mixed>,2:string} [requestId, voucher, refundNo] */
    private function seed(string $status): array
    {
        $code = $this->prefix . substr(bin2hex(random_bytes(3)), 0, 6);
        $refundNo = 'RF' . bin2hex(random_bytes(8));
        $vid = (int) $this->db->insert('wx_voucher', [
            'voucher_code' => $code,
            'user_openid' => 'oINV_' . bin2hex(random_bytes(4)),
            'plan_type' => '39',
            'price' => 39.00,
            'status' => 'refunding',
            'wx_refund_id' => $refundNo,
            'wx_transaction_id' => 'TEST_INV_' . bin2hex(random_bytes(8)),
            'out_trade_no' => 'OUT' . bin2hex(random_bytes(6)),
            'source' => 'buy',
            'purchase_time' => date('Y-m-d H:i:s'),
            'expire_time' => date('Y-m-d H:i:s', time() + 30 * 86400),
            'payment_channel' => 'wechat',
        ]);
        $rid = (int) $this->db->insert('wx_refund_requests', [
            'voucher_id' => $vid,
            'voucher_code' => $code,
            'refund_amount' => 39.00,
            'status' => $status,
            'refund_no' => $refundNo,
            'retry_count' => 0,
        ]);
        $voucher = $this->db->getRow('SELECT * FROM wx_voucher WHERE id = ?', [$vid]);
        $voucher['voucher_id'] = $vid;
        return [$rid, $voucher, $refundNo];
    }

    public function testUnapprovedPendingRequestIsBlockedBeforeGateway(): void
    {
        [$rid, $voucher, $refundNo] = $this->seed('pending'); // 未经 admin 审批
        $calls = [];
        $result = $this->makeService($calls)->execute(new RefundIntent(
            RefundIntent::DIRECT_REFUND,
            $rid,
            $voucher,
            $refundNo,
            39.00,
            ['voucher_id' => (int) $voucher['id']]
        ));

        self::assertSame('invariant_precondition_mismatch', $result->outcome());
        self::assertFalse($result->success());
        self::assertSame([], $calls, '未经审批的退款绝不能触达退款网关');
    }

    public function testApprovedRequestReachesGateway(): void
    {
        [$rid, $voucher, $refundNo] = $this->seed('approved');
        $calls = [];
        $result = $this->makeService($calls)->execute(new RefundIntent(
            RefundIntent::DIRECT_REFUND,
            $rid,
            $voucher,
            $refundNo,
            39.00,
            ['voucher_id' => (int) $voucher['id']]
        ));

        self::assertNotSame('invariant_not_approved', $result->outcome(), '已审批退款不应被不变量守卫拦截');
        self::assertNotSame('invariant_no_request', $result->outcome());
        self::assertCount(1, $calls, '已审批退款应正常调用网关');
    }

    public function testMissingRequestIdIsBlocked(): void
    {
        [, $voucher] = $this->seed('approved');
        $calls = [];
        $result = $this->makeService($calls)->execute(new RefundIntent(
            RefundIntent::BATCH_REFUND,
            0,
            $voucher,
            'RF' . bin2hex(random_bytes(6)),
            39.00,
            ['voucher_id' => (int) $voucher['id']]
        ));

        self::assertSame('invariant_no_request', $result->outcome());
        self::assertFalse($result->success());
        self::assertSame([], $calls, '缺退款单ID的退款绝不能触达网关');
    }
}
