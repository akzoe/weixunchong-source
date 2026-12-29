<?php
declare(strict_types=1);
require_once APP_ROOT . '/tests/integration/IntegrationTestCase.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/CheckoutHandoff.php';
require_once APP_ROOT . '/core/modules/AdminHealth/AdminHealthInterface.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/Internal/PaymentAmountGuard.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/ManagedPaymentConfirmation.php';
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php';

/**
 * 已确认支付事实的耐久性契约（D24/D25 回归）：
 *  - 迟到金额/渠道异常只留审计，不降级已确认意图；
 *  - 渠道证据、交付转换与订单投影共用一个原子提交点；
 *  - 故障解除后的重试只能落一份渠道事实与一组合法作业。
 * 失败路径用例不套测试事务——handler 的 runInTransaction 需要真实
 * commit/rollback 才能区分「已提交结果」与「连接内未提交写」。
 */
final class PaymentConfirmationDurabilityTest extends IntegrationTestCase
{
    private string $phone = '13800138000';

    private function snapshot(): array
    {
        return [
            'species' => 'CAT',
            'pet_name' => '可靠性合成测试',
            'description' => '故障注入，不调用外部支付',
            'contact_name' => '测试',
            'contact_phone' => $this->phone,
            'photos' => ['/app/assets/img/logo.png'],
        ];
    }

    private function invokeAlipayConfirm(array $payload): bool
    {
        return ManagedPaymentConfirmation::confirm($payload);
    }

    private function newIndependentConnection()
    {
        $config = EnvConfig::all();
        if (preg_match('/_test$/', (string) $config['DB_NAME']) !== 1) {
            throw new LogicException('Test DB required');
        }
        $connection = mysqli_init();
        $connection->options(MYSQLI_OPT_CONNECT_TIMEOUT, 2);
        if (!$connection->real_connect(
            $config['DB_HOST'],
            $config['DB_USERNAME'] ?? $config['DB_USER'],
            $config['DB_PASSWORD'] ?? $config['DB_PASS'],
            $config['DB_NAME'],
            (int) $config['DB_PORT']
        )) {
            throw new RuntimeException('Independent test connection unavailable');
        }
        return $connection;
    }

    private function intentRow(string $order): array
    {
        return (array) $this->db->getRowStrict(
            'SELECT status, provider_transaction_id, payment_confirmed_at FROM wx_payment_intents WHERE out_trade_no = ?',
            [$order]
        );
    }

    private function cleanupManagedOrder(string $order, int $deliveryId, string $transaction): void
    {
        if ($deliveryId > 0) {
            foreach (['wx_pet_delivery_jobs', 'wx_pet_delivery_versions'] as $table) {
                $this->db->delete($table, 'delivery_id = ?', [$deliveryId]);
            }
            $this->db->delete('wx_pet_deliveries', 'id = ?', [$deliveryId]);
        }
        $this->db->delete('wx_pending_vouchers', 'transaction_id = ?', [$transaction]);
        $this->db->delete('wx_payment_intents', 'out_trade_no = ?', [$order]);
        $this->db->delete('wx_submitted_info', 'order_number = ?', [$order]);
    }

    public function testCheckoutDeliveryFailureAllowsRetryAndLateSuccessAfterGatewayTimeout(): void
    {
        $order = date('YmdHis') . bin2hex(random_bytes(4));
        $transaction = 'TEST_RETRY_' . bin2hex(random_bytes(8));
        $trigger = 'wx_test_checkout_' . bin2hex(random_bytes(5));
        $connection = $this->newIndependentConnection();
        $handoff = new class extends CheckoutHandoff implements PaymentGateway {
            public int $requests = 0;

            protected function getAuthenticatedOpenId(): ?string
            {
                return null;
            }

            protected function createGateway(string $method): ?PaymentGateway
            {
                return $this;
            }

            public function build(CheckoutContext $ctx): array
            {
                if (Database::getInstance()->inTransaction()) {
                    throw new LogicException('结账事务必须先于渠道请求提交');
                }
                ++$this->requests;
                return ['error' => '模拟渠道超时', 'status' => 504];
            }
        };

        $id = CheckoutGuard::issueCheckout($order, $this->phone, 138.00, 'standard', ['summary' => $this->snapshot()]);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['checkout_id' => $id, 'pay_method' => 'wechat_native'];
        try {
            $connection->query(
                "CREATE TRIGGER `$trigger` BEFORE INSERT ON wx_pet_delivery_versions FOR EACH ROW "
                . "BEGIN IF EXISTS (SELECT 1 FROM wx_pet_deliveries WHERE id = NEW.delivery_id AND out_trade_no = '$order') "
                . "THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic checkout version failure'; END IF; END"
            );
            $failed = $handoff->checkout(new Request());
            self::assertSame(503, $failed->status);
            self::assertSame('寻宠资料保存失败，请稍后重试', $failed->message);
            self::assertSame(0, $handoff->requests);
            self::assertFalse($this->db->inTransaction());
            self::assertFalse($handoff->paymentInFlight($order), '交接前保存失败不能留下在途支付');
            self::assertSame([], $this->intentRow($order));
            self::assertNull($this->db->getRowStrict('SELECT id FROM wx_pet_deliveries WHERE out_trade_no = ?', [$order]));

            $connection->query("DROP TRIGGER `$trigger`");
            self::assertSame(504, $handoff->checkout(new Request())->status);
            self::assertSame('created', $this->intentRow($order)['status']);
            self::assertTrue($handoff->abortUnconfirmedAttempt(new Request()));
            self::assertTrue(CheckoutWindow::pendingForOrder($order));
            self::assertSame(409, $handoff->checkout(new Request())->status);
            self::assertSame(1, $handoff->requests);
            $_SESSION = [];
            self::assertTrue($handoff->paymentInFlight($order));

            $payload = ['out_trade_no' => $order, 'transaction_id' => $transaction, 'amount' => 138.00];
            self::assertFalse(PaymentAmountGuard::acceptsCallback(['amount' => 137.99] + $payload, 'wechat_pay'));
            self::assertSame('mismatched', $this->intentRow($order)['status']);
            self::assertTrue($handoff->paymentInFlight($order));
            self::assertTrue(PaymentAmountGuard::acceptsCallback($payload, 'wechat_pay'));
            self::assertTrue(ManagedPaymentConfirmation::confirm($payload));
            self::assertTrue(ManagedPaymentConfirmation::confirm($payload));
            self::assertSame($transaction, $this->intentRow($order)['provider_transaction_id']);
            $audit = $this->db->getRowStrict(
                'SELECT id, source FROM wx_pending_vouchers WHERE transaction_id = ?', [$transaction]
            );
            self::assertSame('wechat_pay_amount_mismatch', $audit['source']);
            $queue = AdminHealthInterface::reviewQueue($this->db, 'queue_failed', (int) $audit['id'] + 1);
            self::assertSame((int) $audit['id'], $queue['items'][0]['id']);
            self::assertSame('支付异常，需核对回执', $queue['items'][0]['category']);
            self::assertArrayNotHasKey('source', $queue['items'][0]);
            $delivery = $this->db->getRowStrict('SELECT id, status FROM wx_pet_deliveries WHERE out_trade_no = ?', [$order]);
            self::assertSame('generating', $delivery['status']);
            self::assertSame(3, (int) $this->db->getRowStrict(
                'SELECT COUNT(*) AS n FROM wx_pet_delivery_jobs WHERE delivery_id = ?', [$delivery['id']]
            )['n']);
        } finally {
            $_POST = [];
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $connection->query("DROP TRIGGER IF EXISTS `$trigger`");
            $connection->close();
            $delivery = $this->db->getRowStrict('SELECT id FROM wx_pet_deliveries WHERE out_trade_no = ?', [$order]);
            $this->cleanupManagedOrder($order, (int) ($delivery['id'] ?? 0), $transaction);
        }
    }

    public function testLateAmountMismatchPreservesConfirmedPayment(): void
    {
        $order = date('YmdHis') . bin2hex(random_bytes(4));
        $transaction = 'TEST_DURABLE_' . bin2hex(random_bytes(8));
        $this->beginTransaction();
        try {
            $this->db->insert('wx_payment_intents', [
                'out_trade_no' => $order, 'channel' => 'alipay', 'amount' => '138.00',
                'plan_type' => 'standard', 'phone' => $this->phone, 'status' => 'matched',
                'provider_transaction_id' => $transaction,
                'payment_confirmed_at' => date('Y-m-d H:i:s'),
            ]);
            $amount = null;
            self::assertFalse(PaymentAmountGuard::acceptsCallback([
                'out_trade_no' => $order, 'transaction_id' => $transaction, 'amount' => 137.99,
            ], 'alipay', $amount));
            $audit = $this->db->getRowStrict(
                'SELECT source, status FROM wx_pending_vouchers WHERE transaction_id = ?', [$transaction]
            );
            self::assertSame('alipay_amount_mismatch', $audit['source'] ?? null, 'Must reach real amount-mismatch branch, not fail on circuit/DB');
            self::assertSame('failed', $audit['status']);
            $intent = $this->intentRow($order);
            self::assertSame('matched', $intent['status']);
            self::assertSame($transaction, $intent['provider_transaction_id']);
        } finally {
            $this->rollbackTransaction();
        }
    }

    public function testLateChannelMismatchPreservesConfirmedPayment(): void
    {
        $order = date('YmdHis') . bin2hex(random_bytes(4));
        $transaction = 'TEST_DURABLE_' . bin2hex(random_bytes(8));
        $this->beginTransaction();
        try {
            $this->db->insert('wx_payment_intents', [
                'out_trade_no' => $order, 'channel' => 'alipay', 'amount' => '138.00',
                'plan_type' => 'standard', 'phone' => $this->phone, 'status' => 'matched',
                'provider_transaction_id' => $transaction,
                'payment_confirmed_at' => date('Y-m-d H:i:s'),
            ]);
            $amount = null;
            self::assertFalse(PaymentAmountGuard::acceptsCallback([
                'out_trade_no' => $order, 'transaction_id' => $transaction, 'amount' => 138.00,
            ], 'wechat_pay', $amount));
            $audit = $this->db->getRowStrict(
                'SELECT source, status FROM wx_pending_vouchers WHERE transaction_id = ?', [$transaction]
            );
            self::assertSame('wechat_pay_channel_mismatch', $audit['source'] ?? null);
            $intent = $this->intentRow($order);
            self::assertSame('matched', $intent['status'], 'Confirmed intent must not be downgraded by a late channel anomaly');
            self::assertSame($transaction, $intent['provider_transaction_id']);
        } finally {
            $this->rollbackTransaction();
        }
    }

    public function testAnomalyThenValidCallbackConfirmsManagedDelivery(): void
    {
        $order = date('YmdHis') . bin2hex(random_bytes(4));
        $transaction = 'TEST_DURABLE_' . bin2hex(random_bytes(8));
        $deliveryId = 0;
        $this->beginTransaction();
        try {
            $this->db->insert('wx_payment_intents', [
                'out_trade_no' => $order, 'channel' => 'alipay', 'amount' => '138.00',
                'plan_type' => 'standard', 'phone' => $this->phone, 'status' => 'created',
            ]);
            $this->db->insert('wx_submitted_info', [
                'order_number' => $order, 'openid' => '', 'trade_state' => 'NOTPAY',
                'order_state' => 'PENDING_PAY', 'pay_content' => 'anomaly ordering fixture',
                'pay_species' => 'CAT',
            ]);
            $created = (new PetMaterialDelivery($this->db))->createAwaitingPayment(
                $order, 'standard', $this->phone, $this->snapshot(), false
            );
            $deliveryId = (int) $created['delivery_id'];

            // 异常先到：未确认意图允许降级并留审计，在途保护保留。
            $amount = null;
            self::assertFalse(PaymentAmountGuard::acceptsCallback([
                'out_trade_no' => $order, 'transaction_id' => $transaction, 'amount' => 137.99,
            ], 'alipay', $amount));
            self::assertSame('mismatched', $this->intentRow($order)['status']);

            // 正确回调后到：金额对齐重新核验，证据与交付同一事务落地。
            self::assertTrue(PaymentAmountGuard::acceptsCallback([
                'out_trade_no' => $order, 'transaction_id' => $transaction, 'amount' => 138.00,
            ], 'alipay', $amount));
            self::assertTrue($this->invokeAlipayConfirm([
                'out_trade_no' => $order, 'transaction_id' => $transaction,
            ]));
            $intent = $this->intentRow($order);
            self::assertSame('matched', $intent['status']);
            self::assertSame($transaction, $intent['provider_transaction_id']);
            self::assertNotEmpty($intent['payment_confirmed_at']);
            self::assertSame('generating', $this->db->getRowStrict(
                'SELECT status FROM wx_pet_deliveries WHERE id = ?', [$deliveryId]
            )['status']);
            self::assertSame(3, (int) $this->db->getRowStrict(
                'SELECT COUNT(*) AS n FROM wx_pet_delivery_jobs WHERE delivery_id = ?', [$deliveryId]
            )['n']);
            self::assertSame('SUCCESS', $this->db->getRowStrict(
                'SELECT trade_state FROM wx_submitted_info WHERE order_number = ?', [$order]
            )['trade_state']);
        } finally {
            $this->rollbackTransaction();
        }
    }

    public function testProviderEvidenceFailureCannotCommitGenerationJobs(): void
    {
        $order = date('YmdHis') . bin2hex(random_bytes(4));
        $transaction = 'TEST_DURABLE_' . bin2hex(random_bytes(8));
        $trigger = 'wx_test_payment_proof_' . bin2hex(random_bytes(5));
        $deliveryId = 0;
        $connection = $this->newIndependentConnection();
        try {
            $this->db->insert('wx_payment_intents', [
                'out_trade_no' => $order, 'channel' => 'alipay', 'amount' => '138.00',
                'plan_type' => 'standard', 'phone' => $this->phone, 'status' => 'matched',
            ]);
            $this->db->insert('wx_submitted_info', [
                'order_number' => $order, 'openid' => '', 'trade_state' => 'NOTPAY',
                'order_state' => 'PENDING_PAY', 'pay_content' => 'synthetic durability fixture',
                'pay_species' => 'CAT',
            ]);
            $created = (new PetMaterialDelivery($this->db))->createAwaitingPayment(
                $order, 'standard', $this->phone, $this->snapshot(), false
            );
            $deliveryId = (int) $created['delivery_id'];
            // DDL only in guarded *_test DB, scoped to this random synthetic order.
            $connection->query(
                "CREATE TRIGGER `$trigger` BEFORE UPDATE ON wx_payment_intents FOR EACH ROW "
                . "BEGIN IF NEW.out_trade_no = '$order' AND NEW.provider_transaction_id IS NOT NULL "
                . "THEN SET @wxc_test_payment_proof_fault = 1; "
                . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic provider proof persistence failure'; "
                . 'END IF; END'
            );
            $failure = null;
            try {
                $this->invokeAlipayConfirm(['out_trade_no' => $order, 'transaction_id' => $transaction]);
            } catch (Throwable $e) {
                $failure = $e;
            }
            self::assertInstanceOf(Throwable::class, $failure);
            $property = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('conn'));
            $applicationConnection = $property->getValue($this->db);
            $fault = $applicationConnection->query('SELECT @wxc_test_payment_proof_fault AS fired')->fetch_assoc();
            self::assertSame('1', (string) ($fault['fired'] ?? ''), 'Must reach the synthetic persistence failure, not an earlier unrelated error');
            // 证据写入失败必须把交付转换与订单投影一起回滚。
            $intent = $this->intentRow($order);
            self::assertNull($intent['provider_transaction_id']);
            self::assertNull($intent['payment_confirmed_at']);
            self::assertSame('awaiting_payment', $this->db->getRowStrict(
                'SELECT status FROM wx_pet_deliveries WHERE id = ?', [$deliveryId]
            )['status']);
            self::assertSame(0, (int) $this->db->getRowStrict(
                'SELECT COUNT(*) AS n FROM wx_pet_delivery_jobs WHERE delivery_id = ?', [$deliveryId]
            )['n']);
            self::assertSame('NOTPAY', $this->db->getRowStrict(
                'SELECT trade_state FROM wx_submitted_info WHERE order_number = ?', [$order]
            )['trade_state']);

            // 故障解除后重试：只落一份渠道事实与一组合法作业。
            $connection->query("DROP TRIGGER IF EXISTS `$trigger`");
            self::assertTrue($this->invokeAlipayConfirm([
                'out_trade_no' => $order, 'transaction_id' => $transaction,
            ]));
            $intent = $this->intentRow($order);
            self::assertSame($transaction, $intent['provider_transaction_id']);
            self::assertNotEmpty($intent['payment_confirmed_at']);
            self::assertSame('generating', $this->db->getRowStrict(
                'SELECT status FROM wx_pet_deliveries WHERE id = ?', [$deliveryId]
            )['status']);
            self::assertSame(3, (int) $this->db->getRowStrict(
                'SELECT COUNT(*) AS n FROM wx_pet_delivery_jobs WHERE delivery_id = ?', [$deliveryId]
            )['n']);
            self::assertSame('SUCCESS', $this->db->getRowStrict(
                'SELECT trade_state FROM wx_submitted_info WHERE order_number = ?', [$order]
            )['trade_state']);

            // 幂等重放：仍恰好 3 条作业，不重复出交付事实。
            self::assertTrue($this->invokeAlipayConfirm([
                'out_trade_no' => $order, 'transaction_id' => $transaction,
            ]));
            self::assertSame(3, (int) $this->db->getRowStrict(
                'SELECT COUNT(*) AS n FROM wx_pet_delivery_jobs WHERE delivery_id = ?', [$deliveryId]
            )['n']);
        } finally {
            $connection->query("DROP TRIGGER IF EXISTS `$trigger`");
            $connection->close();
            $this->cleanupManagedOrder($order, $deliveryId, $transaction);
        }
    }

    public function testConflictingProviderTransactionCannotCommitGenerationJobs(): void
    {
        $order = date('YmdHis') . bin2hex(random_bytes(4));
        $transaction = 'TEST_DURABLE_' . bin2hex(random_bytes(8));
        $deliveryId = 0;
        try {
            $this->db->insert('wx_payment_intents', [
                'out_trade_no' => $order, 'channel' => 'alipay', 'amount' => '138.00',
                'plan_type' => 'standard', 'phone' => $this->phone, 'status' => 'matched',
                'provider_transaction_id' => 'EXISTING_PROVIDER_TXN',
                'payment_confirmed_at' => date('Y-m-d H:i:s'),
            ]);
            $this->db->insert('wx_submitted_info', [
                'order_number' => $order, 'openid' => '', 'trade_state' => 'NOTPAY',
                'order_state' => 'PENDING_PAY', 'pay_content' => 'conflict fixture',
                'pay_species' => 'CAT',
            ]);
            $created = (new PetMaterialDelivery($this->db))->createAwaitingPayment(
                $order, 'standard', $this->phone, $this->snapshot(), false
            );
            $deliveryId = (int) $created['delivery_id'];
            $failure = null;
            try {
                $this->invokeAlipayConfirm(['out_trade_no' => $order, 'transaction_id' => $transaction]);
            } catch (Throwable $e) {
                $failure = $e;
            }
            self::assertInstanceOf(Throwable::class, $failure);
            $intent = $this->intentRow($order);
            self::assertSame('EXISTING_PROVIDER_TXN', $intent['provider_transaction_id']);
            self::assertSame('awaiting_payment', $this->db->getRowStrict(
                'SELECT status FROM wx_pet_deliveries WHERE id = ?', [$deliveryId]
            )['status']);
            self::assertSame(0, (int) $this->db->getRowStrict(
                'SELECT COUNT(*) AS n FROM wx_pet_delivery_jobs WHERE delivery_id = ?', [$deliveryId]
            )['n']);
            self::assertSame('NOTPAY', $this->db->getRowStrict(
                'SELECT trade_state FROM wx_submitted_info WHERE order_number = ?', [$order]
            )['trade_state']);
        } finally {
            $this->cleanupManagedOrder($order, $deliveryId, $transaction);
        }
    }

    public function testConcurrentEvidenceWriteBlocksMismatchedDowngrade(): void
    {
        $order = date('YmdHis') . bin2hex(random_bytes(4));
        $transaction = 'TEST_DURABLE_' . bin2hex(random_bytes(8));
        $connection = $this->newIndependentConnection();
        try {
            $this->db->insert('wx_payment_intents', [
                'out_trade_no' => $order, 'channel' => 'alipay', 'amount' => '138.00',
                'plan_type' => 'standard', 'phone' => $this->phone, 'status' => 'created',
            ]);
            // 另一连接持有未提交的证据写；应用连接的降级 UPDATE 必须等锁而不抢先。
            $connection->query('BEGIN');
            $stmt = $connection->prepare(
                "UPDATE wx_payment_intents SET status = 'matched', provider_transaction_id = ?, "
                . 'payment_confirmed_at = NOW() WHERE out_trade_no = ?'
            );
            $stmt->bind_param('ss', $transaction, $order);
            self::assertTrue($stmt->execute());
            $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 2');
            $amount = null;
            self::assertFalse(PaymentAmountGuard::acceptsCallback([
                'out_trade_no' => $order, 'transaction_id' => $transaction, 'amount' => 137.99,
            ], 'alipay', $amount));
            $connection->query('COMMIT');

            // 锁解除后重试：守卫 WHERE 让降级写找不到行，已确认事实保持。
            self::assertFalse(PaymentAmountGuard::acceptsCallback([
                'out_trade_no' => $order, 'transaction_id' => $transaction, 'amount' => 137.99,
            ], 'alipay', $amount));
            $intent = $this->intentRow($order);
            self::assertSame('matched', $intent['status']);
            self::assertSame($transaction, $intent['provider_transaction_id']);
            self::assertNotEmpty($intent['payment_confirmed_at']);
        } finally {
            $connection->query('ROLLBACK');
            $connection->close();
            try {
                $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 50');
            } catch (Throwable $ignored) {
                unset($ignored);
            }
            $this->cleanupManagedOrder($order, 0, $transaction);
        }
    }
}
