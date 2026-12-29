<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/controllers/PaymentNotifyController.php';
require_once APP_ROOT . '/core/modules/VoucherRecords/VoucherStatus.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundExecutionService.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundNotifySettlement.php';

final class PaymentNotifyRefundStateTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if ($this->db !== null) {
            $this->db->executeTestSql("DELETE FROM wx_refund_requests WHERE voucher_code LIKE 'PN_RF_%'");
            $this->db->executeTestSql("DELETE FROM wx_voucher WHERE voucher_code LIKE 'PN_RF_%'");
        }
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            $this->db->executeTestSql("DELETE FROM wx_refund_requests WHERE voucher_code LIKE 'PN_RF_%'");
            $this->db->executeTestSql("DELETE FROM wx_voucher WHERE voucher_code LIKE 'PN_RF_%'");
        }
        parent::tearDown();
    }

    public function testRefundFailureRestoresExpiredVoucherToExpired(): void
    {
        $voucherId = $this->seedVoucher('EXPIRED_FAIL', VoucherStatus::REFUNDING, '-1 day');

        $this->restoreVoucherAfterRefundFailure($voucherId);

        $row = $this->db->getRow('SELECT status, wx_refund_id FROM wx_voucher WHERE id = ?', [$voucherId]);
        self::assertSame(VoucherStatus::EXPIRED, $row['status']);
        self::assertNull($row['wx_refund_id']);
    }

    public function testRefundFailureRestoresUnexpiredVoucherToPending(): void
    {
        $voucherId = $this->seedVoucher('PENDING_FAIL', VoucherStatus::REFUNDING, '+1 day');

        $this->restoreVoucherAfterRefundFailure($voucherId);

        $row = $this->db->getRow('SELECT status, wx_refund_id FROM wx_voucher WHERE id = ?', [$voucherId]);
        self::assertSame(VoucherStatus::PENDING, $row['status']);
        self::assertNull($row['wx_refund_id']);
    }

    public function testRefundSuccessRequiresRefundingVoucherTransition(): void
    {
        $voucherId = $this->seedVoucher('SUCCESS', VoucherStatus::REFUNDING, '+1 day');

        $this->markVoucherRefundSucceeded($voucherId, 'RF_NOTIFY_SUCCESS');

        $row = $this->db->getRow('SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?', [$voucherId]);
        self::assertSame(VoucherStatus::REFUNDED, $row['status']);
        self::assertSame('RF_NOTIFY_SUCCESS', $row['wx_refund_id']);
        self::assertNotEmpty($row['refund_time']);
    }

    public function testRefundSuccessCanSettleEarlyPendingVoucher(): void
    {
        $voucherId = $this->seedVoucher('EARLY_PENDING_SUCCESS', VoucherStatus::PENDING, '+1 day');

        $this->markVoucherRefundSucceeded($voucherId, 'RF_NOTIFY_EARLY');

        $row = $this->db->getRow('SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?', [$voucherId]);
        self::assertSame(VoucherStatus::REFUNDED, $row['status']);
        self::assertSame('RF_NOTIFY_EARLY', $row['wx_refund_id']);
        self::assertNotEmpty($row['refund_time']);
    }

    public function testRefundSuccessRejectsInvalidVoucherStatusWithoutMutation(): void
    {
        $voucherId = $this->seedVoucher('INVALID_SUCCESS_STATUS', VoucherStatus::REFUNDING, '+1 day');
        $this->db->update('wx_voucher', ['status' => 'cancelled'], 'id = ?', [$voucherId]);
        $before = $this->db->getRow('SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?', [$voucherId]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unexpected voucher status for refund success');

        try {
            $this->markVoucherRefundSucceeded($voucherId, 'RF_INVALID_SUCCESS');
        } finally {
            $row = $this->db->getRow('SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?', [$voucherId]);
            self::assertSame($before['status'], $row['status']);
            self::assertSame($before['wx_refund_id'], $row['wx_refund_id']);
            self::assertSame($before['refund_time'], $row['refund_time']);
        }
    }

    public function testRefundFailureClearsStaleRefundTime(): void
    {
        $voucherId = $this->seedVoucher('FAIL_CLEAR_TIME', VoucherStatus::REFUNDING, '+1 day');
        $this->db->update('wx_voucher', ['refund_time' => date('Y-m-d H:i:s')], 'id = ?', [$voucherId]);

        $this->restoreVoucherAfterRefundFailure($voucherId);

        $row = $this->db->getRow('SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?', [$voucherId]);
        self::assertSame(VoucherStatus::PENDING, $row['status']);
        self::assertNull($row['wx_refund_id']);
        self::assertNull($row['refund_time']);
    }

    public function testRefundFailureRejectsTerminalRefundedVoucherWithoutMutation(): void
    {
        $voucherId = $this->seedVoucher('INVALID_FAILURE_STATUS', VoucherStatus::REFUNDED, '+1 day');
        $this->db->update('wx_voucher', [
            'wx_refund_id' => 'RF_ALREADY_DONE',
            'refund_time' => '2026-05-28 12:00:00',
        ], 'id = ?', [$voucherId]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unexpected voucher status for refund failure');

        try {
            $this->restoreVoucherAfterRefundFailure($voucherId);
        } finally {
            $row = $this->db->getRow('SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?', [$voucherId]);
            self::assertSame(VoucherStatus::REFUNDED, $row['status']);
            self::assertSame('RF_ALREADY_DONE', $row['wx_refund_id']);
            self::assertSame('2026-05-28 12:00:00', $row['refund_time']);
        }
    }

    public function testWechatRefundV2ResponseUsesXml(): void
    {
        $_SERVER['REQUEST_URI'] = '/app/notify/wechat/refund';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $response = (new PaymentNotifyRefundResponseHarness(new Request()))
            ->notifyWechatRefund([]);

        self::assertSame('text/xml; charset=utf-8', $this->readResponseHeader($response, 'Content-Type'));
        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]></return_code>', $this->readResponseContent($response));
    }


    public function testRefundNotifyContextRejectsOrderMismatch(): void
    {
        $refund = $this->seedRefundRequestForNotify('CTX_ORDER_MISMATCH', 138.00);

        $result = $this->settleRefund('wechat', [
            'refund_status' => 'SUCCESS',
            'out_refund_no' => $refund['refund_no'],
            'out_trade_no' => 'OUT_OTHER_ORDER',
            'transaction_id' => $refund['wx_transaction_id'],
            'refund_fee' => '13800',
        ]);

        self::assertFalse($result->shouldAcknowledge());
        self::assertSame('context_mismatch', $result->outcome());
    }

    public function testRefundNotifyContextRejectsTransactionMismatch(): void
    {
        $refund = $this->seedRefundRequestForNotify('CTX_TXN_MISMATCH', 138.00);

        $result = $this->settleRefund('wechat', [
            'refund_status' => 'SUCCESS',
            'out_refund_no' => $refund['refund_no'],
            'out_trade_no' => $refund['out_trade_no'],
            'transaction_id' => 'WX_OTHER_TXN',
            'refund_fee' => '13800',
        ]);

        self::assertFalse($result->shouldAcknowledge());
        self::assertSame('context_mismatch', $result->outcome());
    }

    public function testRefundNotifyContextRejectsAmountMismatch(): void
    {
        $refund = $this->seedRefundRequestForNotify('CTX_AMOUNT_MISMATCH', 138.00);

        $wechat = $this->settleRefund('wechat', [
            'refund_status' => 'SUCCESS',
            'out_refund_no' => $refund['refund_no'],
            'out_trade_no' => $refund['out_trade_no'],
            'transaction_id' => $refund['wx_transaction_id'],
            'refund_fee' => '13700',
        ]);
        $alipay = $this->settleRefund('alipay', [
            'trade_status' => 'TRADE_SUCCESS',
            'out_request_no' => $refund['refund_no'],
            'out_trade_no' => $refund['out_trade_no'],
            'trade_no' => $refund['wx_transaction_id'],
            'refund_fee' => '137.00',
        ]);

        self::assertFalse($wechat->shouldAcknowledge());
        self::assertSame('context_mismatch', $wechat->outcome());
        self::assertFalse($alipay->shouldAcknowledge());
        self::assertSame('context_mismatch', $alipay->outcome());
    }

    public function testRefundNotifyContextRejectsMissingEvidence(): void
    {
        $refund = $this->seedRefundRequestForNotify('CTX_MISSING_EVIDENCE', 138.00);

        $payloads = [
            [
                'refund_status' => 'SUCCESS',
                'out_refund_no' => $refund['refund_no'],
                'transaction_id' => $refund['wx_transaction_id'],
                'refund_fee' => '13800',
            ],
            [
                'refund_status' => 'SUCCESS',
                'out_refund_no' => $refund['refund_no'],
                'out_trade_no' => $refund['out_trade_no'],
                'refund_fee' => '13800',
            ],
            [
                'refund_status' => 'SUCCESS',
                'out_refund_no' => $refund['refund_no'],
                'out_trade_no' => $refund['out_trade_no'],
                'transaction_id' => $refund['wx_transaction_id'],
            ],
        ];

        foreach ($payloads as $payload) {
            $result = $this->settleRefund('wechat', $payload);
            self::assertFalse($result->shouldAcknowledge());
            self::assertSame('context_mismatch', $result->outcome());
        }
    }

    public function testAlipayRefundSuccessRequiresExplicitRefundEvidence(): void
    {
        $refund = $this->seedRefundRequestForNotify('ALI_EVID1', 138.00);
        $missingAmount = $this->settleRefund('alipay', [
            'trade_status' => 'TRADE_SUCCESS',
            'out_request_no' => $refund['refund_no'],
            'out_trade_no' => $refund['out_trade_no'],
            'trade_no' => $refund['wx_transaction_id'],
        ]);
        $missingOrder = $this->settleRefund('alipay', [
            'gmt_refund' => '2026-05-28 12:00:00',
            'out_request_no' => $refund['refund_no'],
            'refund_fee' => '138.00',
            'trade_no' => $refund['wx_transaction_id'],
        ]);

        self::assertFalse($missingAmount->shouldAcknowledge());
        self::assertSame('context_mismatch', $missingAmount->outcome());
        self::assertFalse($missingOrder->shouldAcknowledge());
        self::assertSame('context_mismatch', $missingOrder->outcome());

        $validRefund = $this->seedRefundRequestForNotify('ALI_EVID2', 138.00);
        $valid = $this->settleRefund('alipay', [
            'trade_status' => 'TRADE_SUCCESS',
            'out_request_no' => $validRefund['refund_no'],
            'out_trade_no' => $validRefund['out_trade_no'],
            'trade_no' => $validRefund['wx_transaction_id'],
            'refund_fee' => '138.00',
        ]);

        self::assertTrue($valid->shouldAcknowledge());
        self::assertSame('notify_completed', $valid->outcome());
    }

    public function testWechatSuccessCallbackCompletesSubmittedRefund(): void
    {
        $refund = $this->seedRefundRequestForNotify('WX_CALLBACK_COMPLETE', 138.00);

        $result = $this->settleRefund('wechat', [
            'refund_status' => 'SUCCESS',
            'out_refund_no' => $refund['refund_no'],
            'out_trade_no' => $refund['out_trade_no'],
            'transaction_id' => $refund['wx_transaction_id'],
            'refund_fee' => '13800',
        ]);

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('notify_completed', $result->outcome());
        $request = $this->db->getRow(
            'SELECT status, refund_time, last_error, next_retry_at FROM wx_refund_requests WHERE id = ?',
            [(int) $refund['id']]
        );
        $voucher = $this->db->getRow(
            'SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?',
            [(int) $refund['voucher_id']]
        );
        self::assertSame('completed', $request['status']);
        self::assertNotEmpty($request['refund_time']);
        self::assertTrue($request['last_error'] === null || $request['last_error'] === '');
        self::assertNull($request['next_retry_at']);
        self::assertSame(VoucherStatus::REFUNDED, $voucher['status']);
        self::assertSame($refund['refund_no'], $voucher['wx_refund_id']);
        self::assertNotEmpty($voucher['refund_time']);
    }

    public function testWechatSuccessCallbackClearsActiveDispatchOwnership(): void
    {
        $refund = $this->seedRefundRequestForNotify('WX_CALLBACK_DISPATCH', 138.00);
        $token = bin2hex(random_bytes(16));
        $this->db->update('wx_refund_requests', [
            'dispatch_token' => $token,
            'dispatch_started_at' => date('Y-m-d H:i:s'),
            'last_error' => RefundExecutionService::DISPATCH_PENDING_MARKER
                . ' refund_no=' . $refund['refund_no'],
        ], 'id = ?', [(int) $refund['id']]);

        $result = $this->settleRefund('wechat', [
            'refund_status' => 'SUCCESS',
            'out_refund_no' => $refund['refund_no'],
            'out_trade_no' => $refund['out_trade_no'],
            'transaction_id' => $refund['wx_transaction_id'],
            'refund_fee' => '13800',
        ]);

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('notify_completed', $result->outcome());
        $request = $this->db->getRow(
            'SELECT status, dispatch_token, dispatch_started_at, last_error, next_retry_at FROM wx_refund_requests WHERE id = ?',
            [(int) $refund['id']]
        );
        self::assertSame('completed', $request['status']);
        self::assertNull($request['dispatch_token']);
        self::assertNull($request['dispatch_started_at']);
        self::assertTrue($request['last_error'] === null || $request['last_error'] === '');
        self::assertNull($request['next_retry_at']);
    }

    public function testWechatFailureCallbackKeepsInFlightDispatchOwnership(): void
    {
        $refund = $this->seedRefundRequestForNotify('WX_FAILURE_DISPATCH', 138.00);
        $token = bin2hex(random_bytes(16));
        $this->db->update('wx_refund_requests', [
            'dispatch_token' => $token,
            'dispatch_started_at' => date('Y-m-d H:i:s'),
            'last_error' => RefundExecutionService::DISPATCH_PENDING_MARKER
                . ' refund_no=' . $refund['refund_no'],
        ], 'id = ?', [(int) $refund['id']]);

        $result = $this->settleRefund('wechat', [
            'refund_status' => 'REFUNDCLOSE',
            'out_refund_no' => $refund['refund_no'],
            'out_trade_no' => $refund['out_trade_no'],
            'transaction_id' => $refund['wx_transaction_id'],
            'refund_fee' => '13800',
        ]);

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('notify_failure_deferred', $result->outcome());
        $request = $this->db->getRow(
            'SELECT status, refund_no, dispatch_token, dispatch_started_at, last_error FROM wx_refund_requests WHERE id = ?',
            [(int) $refund['id']]
        );
        $voucher = $this->db->getRow(
            'SELECT status, wx_refund_id FROM wx_voucher WHERE id = ?',
            [(int) $refund['voucher_id']]
        );
        self::assertSame('refunding', $request['status']);
        self::assertSame($refund['refund_no'], $request['refund_no']);
        self::assertSame($token, $request['dispatch_token']);
        self::assertNotEmpty($request['dispatch_started_at']);
        self::assertStringContainsString(RefundExecutionService::DISPATCH_PENDING_MARKER, (string) $request['last_error']);
        self::assertSame(VoucherStatus::REFUNDING, $voucher['status']);
        self::assertSame($refund['refund_no'], $voucher['wx_refund_id']);
    }

    public function testWechatSuccessCallbackMarkerRetainsCompletedFactForLocalReconciliation(): void
    {
        $refund = $this->seedRefundRequestForNotify('WX_CALLBACK_MARKER', 138.00);
        $this->db->update('wx_voucher', ['payment_channel' => 'wechat'], 'id = ?', [(int) $refund['voucher_id']]);
        $refund['payment_channel'] = 'wechat';
        $intent = new RefundIntent(
            RefundIntent::NOTIFY_COMPLETE,
            (int) $refund['id'],
            $refund,
            (string) $refund['refund_no'],
            138.00
        );
        $method = wxc_test_accessible(new ReflectionMethod(RefundExecutionService::class, 'markNotifySuccessPendingLocalSync'));
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $marker = $method->invoke(
            new RefundExecutionService($this->db),
            $intent,
            '2026-07-26 00:00:00'
        );

        self::assertStringContainsString('channel=wechat', $marker);
        self::assertStringContainsString('completion=completed', $marker);

        $markerIntent = new RefundIntent(
            RefundIntent::CRON_RETRY,
            (int) $refund['id'],
            $refund,
            (string) $refund['refund_no'],
            138.00,
            ['last_error' => $marker]
        );
        $parser = wxc_test_accessible(new ReflectionMethod(RefundExecutionService::class, 'gatewayResultFromPendingMarker'));
        if (PHP_VERSION_ID < 80100) {
            $parser->setAccessible(true);
        }
        $gatewayResult = $parser->invoke(new RefundExecutionService($this->db), $markerIntent);
        self::assertSame('completed', $gatewayResult['completion']);
    }

    public function testProviderDuplicateReplaysUseRealTerminalLockWithoutMutation(): void
    {
        $cases = [
            ['wechat', 'DUP_WX1', 'completed'],
            ['alipay', 'DUP_ALI1', 'failed'],
        ];

        foreach ($cases as [$provider, $suffix, $terminalStatus]) {
            $refund = $this->seedRefundRequestForNotify($suffix, 138.00);
            $voucherId = (int) $refund['voucher_id'];
            $this->db->update('wx_refund_requests', [
                'status' => $terminalStatus,
                'refund_time' => '2026-07-21 00:00:00',
                'last_error' => $terminalStatus === 'failed' ? 'terminal fixture' : null,
            ], 'id = ?', [(int) $refund['id']]);
            $this->db->update('wx_voucher', [
                'status' => $terminalStatus === 'completed' ? VoucherStatus::REFUNDED : VoucherStatus::PENDING,
                'wx_refund_id' => 'RF_TERMINAL_' . strtoupper($provider),
                'refund_time' => '2026-07-21 00:00:00',
            ], 'id = ?', [$voucherId]);

            $beforeRefund = $this->db->getRow(
                'SELECT status, refund_no, refund_time, last_error FROM wx_refund_requests WHERE id = ?',
                [(int) $refund['id']]
            );
            $beforeVoucher = $this->db->getRow(
                'SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?',
                [$voucherId]
            );
            $payload = $provider === 'wechat'
                ? [
                    'refund_status' => 'SUCCESS',
                    'out_refund_no' => $refund['refund_no'],
                    'out_trade_no' => $refund['out_trade_no'],
                    'transaction_id' => $refund['wx_transaction_id'],
                    'refund_fee' => '13800',
                ]
                : [
                    'trade_status' => 'TRADE_SUCCESS',
                    'out_request_no' => $refund['refund_no'],
                    'out_trade_no' => $refund['out_trade_no'],
                    'trade_no' => $refund['wx_transaction_id'],
                    'refund_fee' => '138.00',
                ];

            $result = $this->settleRefund($provider, $payload);

            self::assertTrue($result->shouldAcknowledge(), $provider);
            self::assertSame('notify_idempotent', $result->outcome(), $provider);
            self::assertSame($beforeRefund, $this->db->getRow(
                'SELECT status, refund_no, refund_time, last_error FROM wx_refund_requests WHERE id = ?',
                [(int) $refund['id']]
            ), $provider . ' refund row');
            self::assertSame($beforeVoucher, $this->db->getRow(
                'SELECT status, wx_refund_id, refund_time FROM wx_voucher WHERE id = ?',
                [$voucherId]
            ), $provider . ' voucher row');
        }
    }

    private function markVoucherRefundSucceeded(int $voucherId, string $refundNo): void
    {
        $this->runInTransaction(function () use ($voucherId, $refundNo): void {
            (new RefundExecutionService($this->db))->syncVoucherRefundSucceeded(
                $voucherId,
                $refundNo,
                date('Y-m-d H:i:s')
            );
        });
    }

    private function restoreVoucherAfterRefundFailure(int $voucherId): void
    {
        $this->runInTransaction(function () use ($voucherId): void {
            (new RefundExecutionService($this->db))->restoreVoucherAfterRefundFailure($voucherId);
        });
    }

    private function runInTransaction(callable $operation): void
    {
        $this->db->beginTransaction();
        try {
            $operation();
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            throw $error;
        }
    }

    /** @param array<string,mixed> $payload */
    private function settleRefund(string $provider, array $payload): RefundNotifySettlementResult
    {
        return (new RefundNotifySettlement())->settle(
            $provider,
            $payload,
            'sanitized integration replay'
        );
    }

    private function seedVoucher(string $suffix, string $status, string $expireRelative): int
    {
        return (int) $this->db->insert('wx_voucher', [
            'voucher_code'      => 'PN_RF_' . $suffix,
            'user_openid'       => 'oNotifyRefund_' . $suffix,
            'user_phone'        => '13900139000',
            'plan_type'         => 'standard',
            'price'             => 138.00,
            'status'            => $status,
            'wx_transaction_id' => 'WX_PN_RF_' . $suffix,
            'out_trade_no'      => 'OUT_PN_RF_' . $suffix,
            'wx_refund_id'      => 'RF_PN_' . $suffix,
            'purchase_time'     => date('Y-m-d H:i:s', strtotime('-1 day')),
            'expire_time'       => date('Y-m-d H:i:s', strtotime($expireRelative)),
        ]);
    }

    private function seedRefundRequestForNotify(string $suffix, float $amount): array
    {
        $voucherId = $this->seedVoucher($suffix, VoucherStatus::REFUNDING, '+1 day');
        $refundNo = 'RF_PN_' . $suffix;
        $this->db->insert('wx_refund_requests', [
            'voucher_id' => $voucherId,
            'voucher_code' => 'PN_RF_' . $suffix,
            'user_openid' => 'oNotifyRefund_' . $suffix,
            'refund_amount' => $amount,
            'status' => VoucherStatus::REFUNDING,
            'refund_no' => $refundNo,
        ]);

        $refund = (new RefundRequestRepository($this->db))
            ->findNotifyPayloadByRefundNo($refundNo);
        self::assertNotNull($refund);
        return $refund;
    }

    private function readResponseHeader(Response $response, string $name): ?string
    {
        $prop = wxc_test_accessible(new ReflectionProperty(Response::class, 'headers'));
        $headers = $prop->getValue($response);
        return is_array($headers) ? ($headers[$name] ?? null) : null;
    }

    private function readResponseContent(Response $response): string
    {
        $prop = wxc_test_accessible(new ReflectionProperty(Response::class, 'content'));
        return (string) $prop->getValue($response);
    }
}

final class PaymentNotifyRefundResponseHarness extends PaymentNotifyController
{
    protected function readNotifyRequestBody(): string
    {
        return '';
    }
}
