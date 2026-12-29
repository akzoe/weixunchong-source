<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once __DIR__ . '/../../controllers/PaymentController.php';
require_once __DIR__ . '/../unit/support/checkout_window_lookup.php';

/** PaymentController::checkStatus 的 checkout_id 运行时边界。 */
final class PaymentControllerTest extends IntegrationTestCase
{
    /** @var string[] */
    private array $deliveryOrders = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!isset($this->db)) {
            return;
        }

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $this->resetRequestGlobals();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/payment/check-status';
        $_SERVER['REMOTE_ADDR'] = '10.254.' . random_int(1, 254) . '.' . random_int(1, 254);
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['SERVER_NAME'] = 'localhost';
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->deliveryOrders !== []) {
            $placeholders = rtrim(str_repeat('?,', count($this->deliveryOrders)), ',');
            $this->db->executeTestSql(
                "DELETE FROM wx_pet_delivery_jobs WHERE delivery_id IN (SELECT id FROM wx_pet_deliveries WHERE out_trade_no IN ({$placeholders}))",
                $this->deliveryOrders
            );
            $this->db->executeTestSql(
                "DELETE FROM wx_pet_delivery_versions WHERE delivery_id IN (SELECT id FROM wx_pet_deliveries WHERE out_trade_no IN ({$placeholders}))",
                $this->deliveryOrders
            );
            $this->db->executeTestSql(
                "DELETE FROM wx_pet_deliveries WHERE out_trade_no IN ({$placeholders})",
                $this->deliveryOrders
            );
            $this->db->executeTestSql(
                "DELETE FROM wx_payment_intents WHERE out_trade_no IN ({$placeholders})",
                $this->deliveryOrders
            );
        }

        $this->deliveryOrders = [];
        $this->resetRequestGlobals();
        parent::tearDown();
    }

    public function testManagedStatusUsesCheckoutOrderInsteadOfQueryOrderNumber(): void
    {
        $awaitingOrder = $this->seedManagedDelivery(PetMaterialDelivery::AWAITING_PAYMENT);
        $generatingOrder = $this->seedManagedDelivery(PetMaterialDelivery::GENERATING);
        $awaitingCheckoutId = $this->issueCheckout($awaitingOrder);
        $generatingCheckoutId = $this->issueCheckout($generatingOrder);

        $awaiting = $this->checkStatus([
            'checkout_id' => $awaitingCheckoutId,
            'order_number' => $generatingOrder,
        ]);
        self::assertSame(200, $awaiting['status']);
        self::assertSame('application/json; charset=utf-8', $awaiting['headers']['Content-Type'] ?? null);
        self::assertTrue($awaiting['json']['success'] ?? false);
        self::assertFalse($awaiting['json']['payment_confirmed'] ?? true);
        self::assertSame('pending', $awaiting['json']['status'] ?? null);
        self::assertArrayNotHasKey('order_number', $awaiting['json']);
        self::assertArrayNotHasKey('phone', $awaiting['json']);

        $generating = $this->checkStatus(['checkout_id' => $generatingCheckoutId]);
        self::assertSame(200, $generating['status']);
        self::assertTrue($generating['json']['success'] ?? false);
        self::assertTrue($generating['json']['payment_confirmed'] ?? false);
        self::assertSame(PetMaterialDelivery::GENERATING, $generating['json']['status'] ?? null);

        self::assertIsArray(wxc_test_live_checkout_row($awaitingCheckoutId));
        self::assertIsArray(wxc_test_live_checkout_row($generatingCheckoutId));

        $again = $this->checkStatus(['checkout_id' => $generatingCheckoutId]);
        self::assertSame(200, $again['status']);
        self::assertTrue($again['json']['payment_confirmed'] ?? false);
        self::assertSame(PetMaterialDelivery::GENERATING, $again['json']['status'] ?? null);
    }

    public function testManagedClosedRecoveredAndRefundedStatesKeepPaymentConfirmed(): void
    {
        foreach ([
            PetMaterialDelivery::CLOSED => '付款已确认，素材交付已关闭',
            PetMaterialDelivery::RECOVERED => '付款已确认，寻宠已找回',
            PetMaterialDelivery::REFUNDED => '付款已确认，退款已完成',
        ] as $status => $message) {
            $checkoutId = $this->issueCheckout($this->seedManagedDelivery($status));
            $result = $this->checkStatus(['checkout_id' => $checkoutId]);

            self::assertSame(200, $result['status']);
            self::assertTrue($result['json']['success'] ?? false);
            self::assertTrue($result['json']['payment_confirmed'] ?? false);
            self::assertSame($status, $result['json']['status'] ?? null);
            self::assertSame($message, $result['json']['msg'] ?? null);
        }
    }

    public function testExpiredCheckoutCanStillReadConfirmedManagedPayment(): void
    {
        $checkoutId = $this->issueCheckout($this->seedManagedDelivery(PetMaterialDelivery::READY_PRIVATE));
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - 1;

        $result = $this->checkStatus(['checkout_id' => $checkoutId]);

        self::assertSame(200, $result['status']);
        self::assertTrue($result['json']['success'] ?? false);
        self::assertTrue($result['json']['payment_confirmed'] ?? false);
        self::assertSame(PetMaterialDelivery::READY_PRIVATE, $result['json']['status'] ?? null);
        self::assertSame('付款已确认，寻宠素材已生成', $result['json']['msg'] ?? null);
    }

    public function testManagedStatusRejectsMissingInvalidAndCrossSessionCheckoutId(): void
    {
        $orderNumber = $this->seedManagedDelivery(PetMaterialDelivery::GENERATING);
        $checkoutId = $this->issueCheckout($orderNumber);

        foreach ([
            [],
            ['checkout_id' => bin2hex(random_bytes(16)), 'order_number' => $orderNumber],
        ] as $query) {
            $result = $this->checkStatus($query);
            self::assertSame(403, $result['status']);
            self::assertFalse($result['json']['success'] ?? true);
            self::assertArrayNotHasKey('payment_confirmed', $result['json']);
        }

        $this->resetRequestGlobals();
        $result = $this->checkStatus(['checkout_id' => $checkoutId]);
        self::assertSame(403, $result['status']);
        self::assertFalse($result['json']['success'] ?? true);
        self::assertArrayNotHasKey('payment_confirmed', $result['json']);
    }

    private function seedManagedDelivery(string $status): string
    {
        $orderNumber = date('YmdHis') . bin2hex(random_bytes(8));
        $this->deliveryOrders[] = $orderNumber;
        $paymentIntentId = $this->db->insert('wx_payment_intents', [
            'out_trade_no' => $orderNumber,
            'channel' => 'alipay',
            'amount' => 138.00,
            'plan_type' => 'standard',
            'phone' => '13900007890',
            'owner_openid' => null,
            'status' => 'matched',
        ]);
        $deliveryId = $this->db->insert('wx_pet_deliveries', [
            'payment_intent_id' => $paymentIntentId,
            'out_trade_no' => $orderNumber,
            'owner_openid' => null,
            'contact_phone' => '13900007890',
            'plan_type' => 'standard',
            'auto_public_authorized' => 0,
            'status' => $status,
            'current_version' => 1,
        ]);
        $this->db->insert('wx_pet_delivery_versions', [
            'delivery_id' => $deliveryId,
            'version_number' => 1,
            'snapshot_json' => '{"species":"DOG"}',
        ]);

        return $orderNumber;
    }

    private function issueCheckout(string $orderNumber): string
    {
        return CheckoutGuard::issueCheckout(
            $orderNumber,
            '13900007890',
            138.0,
            'standard'
        );
    }

    /** @return array{status:int,headers:array<string,string>,json:array<string,mixed>} */
    private function checkStatus(array $query): array
    {
        $GLOBALS['_GET'] = $query;
        $response = (new PaymentController(new Request()))->checkStatus();
        $reflection = new ReflectionClass($response);
        $content = (string) wxc_test_accessible($reflection->getProperty('content'))->getValue($response);
        $json = json_decode($content, true);
        self::assertIsArray($json);

        return [
            'status' => (int) wxc_test_accessible($reflection->getProperty('statusCode'))->getValue($response),
            'headers' => (array) wxc_test_accessible($reflection->getProperty('headers'))->getValue($response),
            'json' => $json,
        ];
    }

    private function resetRequestGlobals(): void
    {
        $GLOBALS['_GET'] = [];
        $GLOBALS['_POST'] = [];
        $GLOBALS['_SESSION'] = [];
    }
}
