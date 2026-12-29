<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/PetMaterialRefund/PetMaterialRefund.php';

final class PetMaterialRefundTest extends TestCase
{
    public function testAuthorizedManagedCaseCreatesOneFullRefundFromPaymentIntentOnly(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_pet_delivery_refunds') !== false) {
                    return null;
                }
                if (strpos($sql, 'FROM wx_pet_delivery_aftersales') !== false) {
                    return [
                        'id' => 901, 'delivery_id' => 71, 'version_number' => 2,
                        'status' => 'resolved', 'resolution_code' => 'unable_to_deliver',
                        'decision_by' => 'admin-decider', 'decision_at' => '2026-08-13 10:00:00',
                        'decision_note' => '无法完成交付。',
                    ];
                }
                if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                    return [
                        'id' => 71, 'payment_intent_id' => 31, 'out_trade_no' => 'PM202608130001',
                        'owner_openid' => 'owner-a', 'current_version' => 2, 'status' => 'generation_failed',
                    ];
                }
                if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                    return [
                        'id' => 31, 'out_trade_no' => 'PM202608130001', 'channel' => 'wechat_pay',
                        'amount' => '99.00', 'status' => 'matched', 'provider_transaction_id' => '4200000000001',
                        'payment_confirmed_at' => '2026-08-13 09:00:00',
                    ];
                }
                return null;
            }
        );
        $result = (new PetMaterialRefund(
            $db,
            $this->execution($db),
            static function (int $refundId, string $refundNo): array {
                return [
                    'kind' => 'accepted', 'state' => 'REFUND_PROCESSING',
                    'message' => '退款已审核，将按原退款单处理。',
                    'refund_no' => $refundNo, 'audit_ref' => 'managed-refund:' . $refundId,
                ];
            }
        ))->approveAuthorizedCase(901, 'admin-approver');

        self::assertSame('accepted', $result['kind']);
        self::assertSame('REFUND_PROCESSING', $result['state']);
        self::assertSame('99.00', $db->inserts[0]['data']['refund_amount']);
        self::assertSame('wx_pet_delivery_refunds', $db->inserts[0]['table']);
        self::assertStringStartsWith('PMR', (string) $db->inserts[0]['data']['refund_no']);
        foreach ($db->inserts as $write) {
            self::assertNotContains($write['table'], ['wx_voucher', 'wx_refund_requests', 'wx_submitted_info']);
        }
    }

    public function testAuthorizedCaseWithoutLedgerRowAppearsAsOnePendingApproval(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'COUNT(*) AS total') !== false) {
                    return ['total' => 1];
                }
                return null;
            },
            [[
                'id' => 0, 'aftersales_case_id' => 901, 'delivery_id' => 71, 'version_number' => 2,
                'out_trade_no' => '20261021011234abcdef01',
                'refund_no' => '', 'refund_amount' => '99.00', 'status' => '', 'approved_at' => '',
                'refund_time' => '', 'snapshot_json' => json_encode(['pet_name' => '团团'], JSON_UNESCAPED_UNICODE),
            ]]
        );

        $collection = (new PetMaterialRefund($db, $this->execution($db)))->listForAdmin('pending_approval');

        self::assertSame(1, $collection['pagination']['total']);
        self::assertSame(901, $collection['cases'][0]['case_id']);
        self::assertSame('PENDING_APPROVAL', $collection['cases'][0]['state']);
        self::assertSame('cdef01', $collection['cases'][0]['order_tail']);
        self::assertTrue($collection['cases'][0]['can_approve']);
    }

    public function testCompletedManagedRefundRemainsVisibleToAdmin(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'COUNT(*) AS total') !== false) {
                    self::assertStringContainsString("(r.id IS NOT NULL OR d.status <> 'refunded')", $sql);
                    return ['total' => 1];
                }
                return null;
            },
            [[
                'id' => 71, 'aftersales_case_id' => 901, 'delivery_id' => 81, 'version_number' => 1,
                'refund_no' => 'PMR202608140001', 'refund_amount' => '99.00', 'status' => 'completed',
                'approved_at' => '2026-08-14 09:00:00', 'refund_time' => '2026-08-14 10:00:00',
                'snapshot_json' => json_encode(['pet_name' => '团团'], JSON_UNESCAPED_UNICODE),
            ]]
        );

        $collection = (new PetMaterialRefund($db, $this->execution($db)))->listForAdmin('completed');

        self::assertSame(1, $collection['pagination']['total']);
        self::assertSame('REFUNDED', $collection['cases'][0]['state']);
        self::assertSame('退款已完成', $collection['cases'][0]['label']);
        self::assertFalse($collection['cases'][0]['can_approve']);
    }

    public function testUnmatchedPaymentIntentCannotCreateManagedRefund(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_pet_delivery_refunds') !== false) {
                    return null;
                }
                if (strpos($sql, 'FROM wx_pet_delivery_aftersales') !== false) {
                    return [
                        'id' => 901, 'delivery_id' => 71, 'version_number' => 2,
                        'status' => 'resolved', 'resolution_code' => 'unable_to_deliver',
                        'decision_by' => 'admin-decider', 'decision_at' => '2026-08-13 10:00:00',
                        'decision_note' => '无法完成交付。',
                    ];
                }
                if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                    return [
                        'id' => 71, 'payment_intent_id' => 31, 'out_trade_no' => 'PM202608130001',
                        'owner_openid' => 'owner-a', 'current_version' => 2, 'status' => 'generation_failed',
                    ];
                }
                if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                    return [
                        'id' => 31, 'out_trade_no' => 'PM202608130001', 'channel' => 'wechat_pay',
                        'amount' => '99.00', 'status' => 'created', 'provider_transaction_id' => '4200000000001',
                        'payment_confirmed_at' => '2026-08-13 09:00:00',
                    ];
                }
                return null;
            }
        );

        $result = (new PetMaterialRefund($db, $this->execution($db)))->approveAuthorizedCase(901, 'admin-approver');

        self::assertSame('conflict', $result['kind']);
        self::assertSame([], $db->inserts);
    }

    public function testProviderSuccessClosureFailurePersistsSuccessFactForRecovery(): void
    {
        require_once APP_ROOT . '/core/modules/PaymentOperations/ManagedRefundExecution.php';
        $db = new class extends RecordingFakeDatabase {
            public function update($table, $data, $where, $whereParams = [])
            {
                parent::update($table, $data, $where, $whereParams);
                return $table === 'wx_pet_deliveries' ? 0 : 1;
            }
        };
        $db->setRowProvider(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') !== false) {
                return [
                    'id' => 71, 'delivery_id' => 81, 'version_number' => 1,
                    'status' => 'refunding', 'provider_refund_id' => null,
                    'provider_succeeded_at' => null,
                ];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => 81, 'current_version' => 1, 'status' => 'ready_private'];
            }
            return null;
        });

        $result = (new ManagedRefundExecution($db, []))->settleFromNotify(
            ['id' => 71],
            'PMR20260813000000abcde12345',
            true,
            'provider-refund-1'
        );

        self::assertSame('REFUND_RECONCILING', $result['state']);
        $reconciliation = array_values(array_filter(
            $db->updates,
            static function (array $update): bool {
                return $update['table'] === 'wx_pet_delivery_refunds'
                    && ($update['data']['status'] ?? '') === 'reconciliation_required';
            }
        ));
        self::assertNotEmpty($reconciliation);
        self::assertSame('provider-refund-1', $reconciliation[0]['data']['provider_refund_id']);
        self::assertNotEmpty($reconciliation[0]['data']['provider_succeeded_at']);
        self::assertLessThan(
            array_search('update:wx_pet_deliveries', $db->calls, true),
            array_search('update:wx_pet_delivery_refunds', $db->calls, true),
            '渠道成功事实必须在任何本地交付关闭前持久化。'
        );
    }

    public function testCompletedManagedRefundIgnoresLateProviderFailure(): void
    {
        require_once APP_ROOT . '/core/modules/PaymentOperations/ManagedRefundExecution.php';
        $db = new RecordingFakeDatabase();

        $result = (new ManagedRefundExecution($db, []))->settleFromNotify(
            ['id' => 71, 'status' => 'completed'],
            'PMR20260813000000latefail1',
            false,
            'provider-refund-1'
        );

        self::assertSame('accepted', $result['kind']);
        self::assertSame('REFUNDED', $result['state']);
        self::assertSame([], $db->updates, '迟到失败通知不得回退已完成退款终态');
    }

    public function testManagedRefundFailureTransitionCannotOverwriteCompletedState(): void
    {
        require_once APP_ROOT . '/core/modules/PaymentOperations/ManagedRefundExecution.php';
        $db = new RecordingFakeDatabase();

        (new ManagedRefundExecution($db, []))->settleFromNotify(
            ['id' => 71, 'status' => 'refunding'],
            'PMR20260813000000latefail2',
            false,
            'provider-refund-1'
        );

        self::assertCount(1, $db->updates);
        self::assertSame('id = ? AND status <> ? AND provider_succeeded_at IS NULL', $db->updates[0]['where']);
        self::assertSame([71, 'completed'], $db->updates[0]['params']);
    }

    public function testProviderSuccessClosureRecoveryOnlyRetriesLocalClosure(): void
    {
        require_once APP_ROOT . '/core/modules/PaymentOperations/ManagedRefundExecution.php';
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'wx_pet_delivery_refunds') !== false) {
                    return [
                        'id' => 71, 'delivery_id' => 81, 'version_number' => 1,
                        'refund_no' => 'PMR20260813000000abcde12345', 'status' => 'reconciliation_required',
                        'provider_refund_id' => 'provider-refund-1', 'provider_succeeded_at' => '2026-08-14 10:00:00',
                    ];
                }
                if (strpos($sql, 'wx_pet_deliveries') !== false) {
                    return ['id' => 81, 'current_version' => 1, 'status' => 'ready_private'];
                }
                return null;
            },
            static function (string $sql): array {
                return strpos($sql, "status = 'reconciliation_required'") !== false ? [[
                    'id' => 71, 'refund_no' => 'PMR20260813000000abcde12345', 'status' => 'reconciliation_required',
                    'provider_refund_id' => 'provider-refund-1', 'provider_succeeded_at' => '2026-08-14 10:00:00',
                ]] : [];
            }
        );

        $stats = (new ManagedRefundExecution($db, []))->retryDue(10);

        self::assertSame(['processed' => 1, 'initiated' => 0, 'reconciled' => 1, 'blocked' => 0], $stats);
        self::assertContains('update:wx_pet_deliveries', $db->calls);
        $completed = array_values(array_filter(
            $db->updates,
            static function (array $update): bool {
                return $update['table'] === 'wx_pet_delivery_refunds'
                    && ($update['data']['status'] ?? '') === 'completed';
            }
        ));
        self::assertCount(1, $completed);
        self::assertSame('provider-refund-1', $completed[0]['data']['provider_refund_id']);
    }

    public function testProviderSuccessClosureRecoveryStillRunsWhenBatchIsOne(): void
    {
        require_once APP_ROOT . '/core/modules/PaymentOperations/ManagedRefundExecution.php';
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'wx_pet_delivery_refunds') !== false) {
                    return [
                        'id' => 71, 'delivery_id' => 81, 'version_number' => 1,
                        'refund_no' => 'PMR20260813000000single001', 'status' => 'reconciliation_required',
                        'provider_refund_id' => 'provider-refund-1', 'provider_succeeded_at' => '2026-08-14 10:00:00',
                    ];
                }
                if (strpos($sql, 'wx_pet_deliveries') !== false) {
                    return ['id' => 81, 'current_version' => 1, 'status' => 'ready_private'];
                }
                return null;
            },
            static function (string $sql): array {
                return strpos($sql, "status = 'reconciliation_required'") !== false ? [[
                    'id' => 71, 'refund_no' => 'PMR20260813000000single001', 'status' => 'reconciliation_required',
                    'provider_refund_id' => 'provider-refund-1', 'provider_succeeded_at' => '2026-08-14 10:00:00',
                    'retry_count' => 0,
                ]] : [];
            }
        );

        $stats = (new ManagedRefundExecution($db, []))->retryDue(1);

        self::assertSame(['processed' => 1, 'initiated' => 0, 'reconciled' => 1, 'blocked' => 0], $stats);
        self::assertContains('update:wx_pet_deliveries', $db->calls);
        self::assertSame(1, count(array_filter($db->updates, static function (array $update): bool {
            return $update['table'] === 'wx_pet_delivery_refunds'
                && ($update['data']['status'] ?? '') === 'completed';
        })));
    }

    public function testManagedRefundExecutionRetriesOnlyExplicitlyRejectedDispatches(): void
    {
        require_once APP_ROOT . '/core/modules/PaymentOperations/ManagedRefundExecution.php';
        $db = new RecordingFakeDatabase(null, static function (string $sql): array {
            return strpos($sql, "status IN ('approved', 'retry_pending')") !== false ? [[
                'id' => 71, 'refund_no' => 'PMR20260813000000abcde12345', 'status' => 'retry_pending',
                'provider_refund_id' => null, 'provider_succeeded_at' => null,
            ]] : [];
        });
        $execution = new ManagedRefundExecution($db, []);

        $stats = $execution->retryDue(10);

        self::assertSame(1, $stats['processed']);
        self::assertSame(1, $stats['blocked']);
        self::assertSame([], $db->updates);
    }

    public function testManagedRetryReservesDispatchLaneWhenClosureIsBlocked(): void
    {
        require_once APP_ROOT . '/core/modules/PaymentOperations/ManagedRefundExecution.php';
        $gateway = new PetMaterialRefundGatewayFake([
            'success' => false,
            'failure_type' => 'preflight_rejected',
            'message' => '渠道明确拒绝',
        ]);
        $db = new class(
            static function (string $sql, array $params): ?array {
                $refundId = (int) ($params[0] ?? 0);
                if (strpos($sql, 'wx_pet_delivery_refunds') !== false && $refundId === 71) {
                    return [
                        'id' => 71, 'delivery_id' => 81, 'version_number' => 1,
                        'out_trade_no' => 'PM202608130001', 'payment_channel' => 'alipay',
                        'provider_transaction_id' => 'provider-payment-1', 'refund_amount' => '99.00',
                        'refund_no' => 'PMR20260813000000dispatch01', 'status' => 'approved',
                        'provider_refund_id' => null, 'provider_succeeded_at' => null,
                        'retry_count' => 0, 'dispatch_token' => null,
                    ];
                }
                if (strpos($sql, 'wx_pet_delivery_refunds') !== false && $refundId === 72) {
                    return [
                        'id' => 72, 'delivery_id' => 82, 'version_number' => 1,
                        'out_trade_no' => 'PM202608130002', 'payment_channel' => 'alipay',
                        'provider_transaction_id' => 'provider-payment-2', 'refund_amount' => '99.00',
                        'refund_no' => 'PMR20260813000000closure02', 'status' => 'reconciliation_required',
                        'provider_refund_id' => 'provider-refund-2', 'provider_succeeded_at' => '2026-08-14 10:00:00',
                        'retry_count' => 0, 'dispatch_token' => null,
                    ];
                }
                if (strpos($sql, 'wx_pet_deliveries') !== false) {
                    return ['id' => $refundId === 72 ? 82 : 81, 'current_version' => 1, 'status' => 'ready_private'];
                }
                return null;
            },
            static function (string $sql): array {
                if (strpos($sql, "status IN ('approved', 'retry_pending')") !== false) {
                    return [[
                        'id' => 71, 'refund_no' => 'PMR20260813000000dispatch01', 'status' => 'approved',
                        'provider_refund_id' => null, 'provider_succeeded_at' => null,
                    ]];
                }
                if (strpos($sql, "status = 'reconciliation_required'") !== false) {
                    return [[
                        'id' => 72, 'refund_no' => 'PMR20260813000000closure02', 'status' => 'reconciliation_required',
                        'provider_refund_id' => 'provider-refund-2', 'provider_succeeded_at' => '2026-08-14 10:00:00',
                        'retry_count' => 0,
                    ]];
                }
                return [];
            }
        ) extends RecordingFakeDatabase {
            public function update($table, $data, $where, $whereParams = [])
            {
                parent::update($table, $data, $where, $whereParams);
                return $table === 'wx_pet_deliveries' && (int) ($whereParams[0] ?? 0) === 82 ? 0 : 1;
            }
        };

        $previousEnv = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($previousEnv, [
            'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => true,
        ]));
        try {
            $stats = (new ManagedRefundExecution($db, ['alipay' => $gateway]))->retryDue(2);
        } finally {
            EnvConfig::setForTesting($previousEnv);
        }

        self::assertSame(['processed' => 2, 'initiated' => 1, 'reconciled' => 0, 'blocked' => 1], $stats);
        self::assertSame(0, $gateway->calls, 'closure lane must never call the provider; dispatch is paused by the alipay manual-review valve');
        $dispatchClaim = array_values(array_filter(
            $db->updates,
            static function (array $update): bool {
                return $update['table'] === 'wx_pet_delivery_refunds'
                    && ($update['params'][0] ?? null) === 71
                    && !empty($update['data']['dispatch_token']);
            }
        ));
        self::assertCount(1, $dispatchClaim, 'dispatch lane must run even when a closure record is blocked');
        $closureDeferral = array_values(array_filter(
            $db->updates,
            static function (array $update): bool {
                return $update['table'] === 'wx_pet_delivery_refunds'
                    && ($update['params'][0] ?? null) === 72
                    && array_key_exists('next_retry_at', $update['data']);
            }
        ));
        self::assertCount(1, $closureDeferral);
        self::assertSame(1, $closureDeferral[0]['data']['retry_count']);
        self::assertSame('reconciliation_required', $closureDeferral[0]['params'][1]);
    }

    public function testManagedClosureRetryIsNotEligibleBeforeBackoffExpires(): void
    {
        require_once APP_ROOT . '/core/modules/PaymentOperations/ManagedRefundExecution.php';
        $db = new RecordingFakeDatabase(null, static function (string $sql): array {
            if (strpos($sql, "status = 'reconciliation_required'") !== false) {
                self::assertStringContainsString('retry_count < 5', $sql);
                self::assertStringContainsString('next_retry_at IS NOT NULL AND next_retry_at <= NOW()', $sql);
            }
            return [];
        });

        $stats = (new ManagedRefundExecution($db, []))->retryDue(2);

        self::assertSame(['processed' => 0, 'initiated' => 0, 'reconciled' => 0, 'blocked' => 0], $stats);
    }

    public function testOrdinaryOrIncompleteResolutionCannotCreateManagedRefund(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_pet_delivery_aftersales') !== false) {
                    return ['id' => 901, 'status' => 'resolved', 'resolution_code' => 'handled'];
                }
                return null;
            }
        );

        $result = (new PetMaterialRefund($db, $this->execution($db)))->approveAuthorizedCase(901, 'admin-approver');

        self::assertSame('conflict', $result['kind']);
        self::assertSame([], $db->inserts);
    }

    /* ---- mutation-gap coverage: approval guards + ledger shape ---- */

    public function testApproveRejectsInvalidArgumentsBeforeTouchingState(): void
    {
        $db = new RecordingFakeDatabase();
        $service = new PetMaterialRefund($db, $this->execution($db), static function (): array {
            return ['kind' => 'accepted'];
        });

        self::assertSame('invalid', $service->approveAuthorizedCase(0, 'admin-approver')['kind']);
        self::assertSame('invalid', $service->approveAuthorizedCase(-1, 'admin-approver')['kind']);
        self::assertSame('invalid', $service->approveAuthorizedCase(901, '  ')['kind']);
        self::assertSame([], $db->calls);
    }

    public function testApproveWritesCompleteLedgerRowInsideTransaction(): void
    {
        $dispatched = [];
        $db = new class(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_refunds') !== false) {
                return null;
            }
            if (strpos($sql, 'FROM wx_pet_delivery_aftersales') !== false) {
                return [
                    'id' => '901', 'delivery_id' => '71', 'version_number' => '2',
                    'status' => 'resolved', 'resolution_code' => 'unable_to_deliver',
                    'decision_by' => 'admin-decider', 'decision_at' => '2026-08-13 10:00:00',
                    'decision_note' => '无法完成交付。',
                ];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return [
                    'id' => '71', 'payment_intent_id' => '31', 'out_trade_no' => 'PM202608130001',
                    'owner_openid' => 'owner-a', 'current_version' => 2, 'status' => 'generation_failed',
                ];
            }
            if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                return [
                    'id' => '31', 'out_trade_no' => 'PM202608130001', 'channel' => 'wechat_pay',
                    'amount' => '99.00', 'status' => 'matched', 'provider_transaction_id' => '4200000000001',
                    'payment_confirmed_at' => '2026-08-13 09:00:00',
                ];
            }
            return null;
        }) extends RecordingFakeDatabase {
            public function insert($table, $data)
            {
                parent::insert($table, $data);
                return '55';
            }
        };
        $auditFile = dirname(__DIR__, 2) . '/logs/admin_audit_' . date('Y-m-d') . '.log';
        $auditSizeBefore = file_exists($auditFile) ? (int) filesize($auditFile) : 0;

        $result = (new PetMaterialRefund(
            $db,
            $this->execution($db),
            static function (int $refundId, string $refundNo) use (&$dispatched): array {
                $dispatched = [$refundId, $refundNo];
                return ['kind' => 'accepted', 'state' => 'REFUND_PROCESSING', 'refund_no' => $refundNo];
            }
        ))->approveAuthorizedCase(901, ' admin-approver ');

        self::assertSame('accepted', $result['kind']);
        self::assertFileExists($auditFile);
        $auditTail = (string) file_get_contents($auditFile, false, null, $auditSizeBefore);
        self::assertStringContainsString('managed_refund_approved', $auditTail);
        self::assertStringContainsString('CASE:901', $auditTail);
        self::assertStringContainsString('DELIVERY:71', $auditTail);
        self::assertSame(['begin', 'insert:wx_pet_delivery_refunds', 'commit'], $db->calls);

        $insert = $db->inserts[0]['data'];
        self::assertSame(901, $insert['aftersales_case_id']);
        self::assertSame(71, $insert['delivery_id']);
        self::assertSame(2, $insert['version_number']);
        self::assertSame(31, $insert['payment_intent_id']);
        self::assertSame('PM202608130001', $insert['out_trade_no']);
        self::assertSame('wechat', $insert['payment_channel']);
        self::assertSame('4200000000001', $insert['provider_transaction_id']);
        self::assertSame('99.00', $insert['refund_amount']);
        self::assertMatchesRegularExpression('/^PMR\d{14}[0-9a-f]{10}$/', (string) $insert['refund_no']);
        self::assertSame('approved', $insert['status']);
        self::assertSame('admin-approver', $insert['approved_by']);
        self::assertArrayHasKey('approved_at', $insert);
        self::assertSame(0, $insert['retry_count']);
        self::assertGreaterThan(time(), strtotime((string) $insert['next_retry_at']));
        self::assertLessThan(time() + 120, strtotime((string) $insert['next_retry_at']));
        self::assertSame([55, $insert['refund_no']], $dispatched);

        $queriesByTable = [];
        foreach ($db->queries as $query) {
            $queriesByTable[] = [$query['sql'], $query['params']];
        }
        self::assertStringStartsWith(
            'SELECT id, delivery_id, version_number, status, resolution_code, decision_by, decision_at, decision_note',
            $db->queries[0]['sql']
        );
        self::assertStringContainsString('LIMIT 1 FOR UPDATE', $db->queries[0]['sql']);
        self::assertSame([901], $db->queries[0]['params']);
        self::assertStringStartsWith('SELECT payment_intent_id, out_trade_no FROM wx_pet_deliveries', $db->queries[1]['sql']);
        self::assertStringContainsString(
            "WHERE id = ? AND owner_openid IS NOT NULL",
            $db->queries[1]['sql']
        );
        self::assertStringNotContainsString('current_version = ?', $db->queries[1]['sql']);
        self::assertStringNotContainsString('FOR UPDATE', $db->queries[1]['sql']);
        self::assertSame([71], $db->queries[1]['params']);
        self::assertStringStartsWith('SELECT id, out_trade_no, channel, amount', $db->queries[2]['sql']);
        self::assertStringContainsString('FROM wx_payment_intents', $db->queries[2]['sql']);
        self::assertStringContainsString('LIMIT 1 FOR UPDATE', $db->queries[2]['sql']);
        self::assertSame([31, 'PM202608130001'], $db->queries[2]['params']);
        self::assertStringStartsWith('SELECT id, payment_intent_id, out_trade_no, owner_openid', $db->queries[3]['sql']);
        self::assertStringContainsString('FROM wx_pet_deliveries', $db->queries[3]['sql']);
        self::assertStringContainsString('LIMIT 1 FOR UPDATE', $db->queries[3]['sql']);
        self::assertStringNotContainsString('current_version = ?', $db->queries[3]['sql']);
        self::assertSame([71], $db->queries[3]['params']);
        self::assertSame([31], $db->queries[4]['params']);
        self::assertStringStartsWith('SELECT id, refund_no, status, dispatch_token', $db->queries[4]['sql']);
        self::assertStringContainsString('FROM wx_pet_delivery_refunds', $db->queries[4]['sql']);
    }

    public function testApproveLocksPaymentIntentBeforeDelivery(): void
    {
        $db = $this->approveDb();
        $result = (new PetMaterialRefund(
            $db,
            $this->execution($db),
            static function (int $refundId, string $refundNo): array {
                return ['kind' => 'accepted', 'state' => 'REFUND_PROCESSING', 'refund_no' => $refundNo];
            }
        ))->approveAuthorizedCase(901, 'admin-approver');

        self::assertSame('accepted', $result['kind']);
        $lockOrder = [];
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'FOR UPDATE') === false) {
                continue;
            }
            foreach (['wx_pet_delivery_aftersales', 'wx_payment_intents', 'wx_pet_deliveries', 'wx_pet_delivery_refunds'] as $table) {
                if (strpos($query['sql'], 'FROM ' . $table) !== false) {
                    $lockOrder[] = $table;
                }
            }
        }
        self::assertSame(
            ['wx_pet_delivery_aftersales', 'wx_payment_intents', 'wx_pet_deliveries', 'wx_pet_delivery_refunds'],
            $lockOrder,
            '退款审批必须与回调确认/立单保持 intent → delivery 锁序，避免与确认事务形成死锁环'
        );
    }

    public function testApproveRejectsEveryUnverifiedIntentFact(): void
    {
        $baseIntent = [
            'id' => 31, 'out_trade_no' => 'PM202608130001', 'channel' => 'wechat_pay',
            'amount' => '99.00', 'status' => 'matched', 'provider_transaction_id' => '4200000000001',
            'payment_confirmed_at' => '2026-08-13 09:00:00',
        ];
        $variants = [
            'missing' => null,
            'unmatched' => ['status' => 'created'],
            'unsupported_channel' => ['channel' => 'cash'],
            'blank_channel' => ['channel' => ''],
            'zero_amount' => ['amount' => '0'],
            'negative_amount' => ['amount' => '-5'],
            'non_numeric_amount' => ['amount' => 'abc'],
            'absent_amount' => ['amount' => null],
            'blank_provider_txn' => ['provider_transaction_id' => '  '],
            'blank_confirmed_at' => ['payment_confirmed_at' => ' '],
        ];
        foreach ($variants as $name => $override) {
            $intent = $override === null ? null : array_merge($baseIntent, $override);
            $db = $this->approveDb($intent);
            $result = (new PetMaterialRefund($db, $this->execution($db), static function (): array {
                return ['kind' => 'accepted'];
            }))->approveAuthorizedCase(901, 'admin-approver');
            self::assertSame('conflict', $result['kind'], $name);
            self::assertSame('缺少已核验的支付证据，不能发起退款。', $result['message'], $name);
            self::assertSame([], $db->inserts, $name);
            self::assertContains('rollback', $db->calls, $name);
        }

        $db = $this->approveDb('__default__', null, '__default__', null);
        $result = (new PetMaterialRefund($db, $this->execution($db)))->approveAuthorizedCase(901, 'admin-approver');
        self::assertSame('unavailable', $result['kind']);
        self::assertSame([], $db->inserts);

        $db = $this->approveDb('__default__', null, '__default__', [
            'id' => 71, 'payment_intent_id' => null, 'out_trade_no' => 'PM202608130001',
            'owner_openid' => 'owner-a', 'current_version' => 2, 'status' => 'generation_failed',
        ]);
        $result = (new PetMaterialRefund($db, $this->execution($db)))->approveAuthorizedCase(901, 'admin-approver');
        self::assertSame('unavailable', $result['kind'], 'null payment_intent_id must reject');
        self::assertSame([], $db->inserts);
    }

    public function testApproveRequiresCompleteDecisionEvidence(): void
    {
        $baseCase = [
            'id' => 901, 'delivery_id' => 71, 'version_number' => 2,
            'status' => 'resolved', 'resolution_code' => 'unable_to_deliver',
            'decision_by' => 'admin-decider', 'decision_at' => '2026-08-13 10:00:00',
            'decision_note' => '无法完成交付。',
        ];
        $variants = [
            'missing' => null,
            'processing' => ['status' => 'processing'],
            'blank_decision_by' => ['decision_by' => '  '],
            'blank_decision_at' => ['decision_at' => ' '],
            'blank_decision_note' => ['decision_note' => '  '],
        ];
        foreach ($variants as $name => $override) {
            $case = $override === null ? null : array_merge($baseCase, $override);
            $db = $this->approveDb(null, null, $case);
            $result = (new PetMaterialRefund($db, $this->execution($db)))->approveAuthorizedCase(901, 'admin-approver');
            self::assertSame('conflict', $result['kind'], $name);
            self::assertSame('当前人工决定不能进入退款审核。', $result['message'], $name);
            self::assertSame([], $db->inserts, $name);
            self::assertContains('rollback', $db->calls, $name);
        }
    }

    public function testApproveKeepsExistingRefundOutcome(): void
    {
        $outcomes = [
            'completed' => [
                ['id' => 44, 'refund_no' => 'PMR20260813000000done00001', 'status' => 'completed', 'dispatch_token' => null],
                ['kind' => 'accepted', 'state' => 'REFUNDED', 'refund_no' => 'PMR20260813000000done00001'],
            ],
            'dispatched' => [
                ['id' => 44, 'refund_no' => 'PMR20260813000000disp00001', 'status' => 'approved', 'dispatch_token' => 'tok-1'],
                ['kind' => 'conflict', 'state' => 'REFUND_RECONCILING'],
            ],
            'reconciling' => [
                ['id' => 44, 'refund_no' => 'PMR20260813000000recon0001', 'status' => 'reconciliation_required', 'dispatch_token' => null],
                ['kind' => 'conflict', 'state' => 'REFUND_RECONCILING'],
            ],
            'in_flight' => [
                ['id' => 44, 'refund_no' => 'PMR20260813000000prog00001', 'status' => 'refunding', 'dispatch_token' => null],
                ['kind' => 'accepted', 'state' => 'REFUND_PROCESSING', 'refund_no' => 'PMR20260813000000prog00001'],
            ],
        ];
        foreach ($outcomes as $name => [$existing, $expect]) {
            $db = $this->approveDb('__default__', $existing);
            $result = (new PetMaterialRefund($db, $this->execution($db), static function (): array {
                self::fail('dispatch must not run when a refund already exists');
            }))->approveAuthorizedCase(901, 'admin-approver');
            foreach ($expect as $key => $value) {
                self::assertSame($value, $result[$key], $name . ':' . $key);
            }
            self::assertSame([], $db->inserts, $name);
            self::assertContains('rollback', $db->calls, $name);
        }
    }

    public function testApproveInsertFailureRollsBackWithoutDispatch(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function insert($table, $data)
            {
                parent::insert($table, $data);
                return 0;
            }
        };
        $db->setRowProvider(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_refunds') !== false) {
                return null;
            }
            if (strpos($sql, 'FROM wx_pet_delivery_aftersales') !== false) {
                return [
                    'id' => 901, 'delivery_id' => 71, 'version_number' => 2,
                    'status' => 'resolved', 'resolution_code' => 'unable_to_deliver',
                    'decision_by' => 'admin-decider', 'decision_at' => '2026-08-13 10:00:00',
                    'decision_note' => '无法完成交付。',
                ];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return [
                    'id' => 71, 'payment_intent_id' => 31, 'out_trade_no' => 'PM202608130001',
                    'owner_openid' => 'owner-a', 'current_version' => 2, 'status' => 'generation_failed',
                ];
            }
            if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                return [
                    'id' => 31, 'out_trade_no' => 'PM202608130001', 'channel' => 'wechat_pay',
                    'amount' => '99.00', 'status' => 'matched', 'provider_transaction_id' => '4200000000001',
                    'payment_confirmed_at' => '2026-08-13 09:00:00',
                ];
            }
            return null;
        });
        $dispatched = false;
        $result = (new PetMaterialRefund($db, $this->execution($db), static function () use (&$dispatched): array {
            $dispatched = true;
            return ['kind' => 'accepted'];
        }))->approveAuthorizedCase(901, 'admin-approver');

        self::assertSame('unavailable', $result['kind']);
        self::assertFalse($dispatched);
        self::assertContains('rollback', $db->calls);
        self::assertNotContains('commit', $db->calls);
    }

    public function testApproveDispatchesThroughInjectedExecution(): void
    {
        require_once APP_ROOT . '/core/modules/PaymentOperations/ManagedRefundExecution.php';
        $db = $this->approveDb();
        $stub = new class($db, []) extends ManagedRefundExecution {
            public function dispatchApproved(int $refundId, string $refundNo): array
            {
                return ['kind' => 'accepted', 'state' => 'STUB_DISPATCH', 'refund_no' => $refundNo];
            }
        };
        $result = (new PetMaterialRefund($db, $stub, null))->approveAuthorizedCase(901, 'admin-approver');

        self::assertSame('accepted', $result['kind']);
        self::assertSame('STUB_DISPATCH', $result['state']);
    }

    /* ---- mutation-gap coverage: admin list ---- */

    public function testRefundListNormalizesStatusAndClampsBounds(): void
    {
        $queries = [];
        $makeDb = static function (int $total) use (&$queries): RecordingFakeDatabase {
            return new RecordingFakeDatabase(
                static function (string $sql) use ($total): ?array {
                    return strpos($sql, 'COUNT(*) AS total') !== false ? ['total' => $total] : null;
                },
                static function (string $sql, array $params) use (&$queries): array {
                    $queries[] = ['sql' => $sql, 'params' => $params];
                    return [];
                }
            );
        };

        $queries = [];
        $db = $makeDb(0);
        $result = (new PetMaterialRefund($db, $this->execution($db)))->listForAdmin('completed', 0, 500);
        self::assertSame(['page' => 1, 'page_size' => 100, 'total' => 0, 'total_pages' => 1], $result['pagination']);
        self::assertStringStartsWith(
            'SELECT COUNT(*) AS total FROM wx_pet_delivery_aftersales',
            $db->queries[0]['sql']
        );
        self::assertStringContainsString('AND r.status = ?', $db->queries[0]['sql']);
        self::assertSame(['completed'], $db->queries[0]['params']);
        self::assertStringStartsWith('SELECT r.id, a.id AS aftersales_case_id, d.id AS delivery_id', $queries[0]['sql']);
        self::assertStringContainsString(
            'FROM wx_pet_delivery_aftersales a INNER JOIN wx_pet_deliveries d',
            $queries[0]['sql']
        );
        self::assertStringContainsString(
            'INNER JOIN wx_pet_delivery_versions v ON v.delivery_id = a.delivery_id AND v.version_number = a.version_number',
            $queries[0]['sql']
        );
        self::assertStringContainsString('AND r.status = ?', $queries[0]['sql']);
        self::assertSame(['completed', 100, 0], $queries[0]['params']);

        $queries = [];
        (new PetMaterialRefund($makeDb(0), $this->execution($db)))->listForAdmin('bogus', 1, 30);
        self::assertStringContainsString('AND r.id IS NULL', $queries[0]['sql']);
        self::assertStringNotContainsString('AND r.status = ?', $queries[0]['sql']);
        self::assertSame([30, 0], $queries[0]['params']);

        $queries = [];
        (new PetMaterialRefund($makeDb(0), $this->execution($db)))->listForAdmin('all', 1, 30);
        self::assertStringNotContainsString('AND r.id IS NULL', $queries[0]['sql']);
        self::assertStringNotContainsString('AND r.status = ?', $queries[0]['sql']);
        self::assertSame([30, 0], $queries[0]['params']);

        $queries = [];
        $result = (new PetMaterialRefund($makeDb(31), $this->execution($db)))->listForAdmin('retry_pending', 5, 30);
        self::assertSame(['page' => 2, 'page_size' => 30, 'total' => 31, 'total_pages' => 2], $result['pagination']);
        self::assertSame(['retry_pending', 30, 30], $queries[0]['params']);

        $queries = [];
        $result = (new PetMaterialRefund($makeDb(50), $this->execution($db)))->listForAdmin('all');
        self::assertSame(1, $result['pagination']['page'], 'omitted page must default to the first page');
        self::assertSame([30, 0], $queries[0]['params']);

        $stringTotalDb = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                return strpos($sql, 'COUNT(*) AS total') !== false ? ['total' => '50'] : null;
            },
            static function (): array {
                return [];
            }
        );
        $result = (new PetMaterialRefund($stringTotalDb, $this->execution($db)))->listForAdmin('all', 1, 30);
        self::assertSame(50, $result['pagination']['total']);
    }

    public function testRefundListProjectsStableOwnerSafeFields(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                return strpos($sql, 'COUNT(*) AS total') !== false ? ['total' => 1] : null;
            },
            static function (): array {
                return [
                    [
                        'id' => '71', 'aftersales_case_id' => '901', 'delivery_id' => 81,
                        'version_number' => 1, 'refund_no' => 'PMR202608140001',
                        'refund_amount' => null, 'status' => 'reconciliation_required',
                        'approved_at' => '2026-08-14 09:00:00', 'refund_time' => '2026-08-14 12:00:00',
                        'candidate_amount' => '55.00',
                        'snapshot_json' => '{"pet_name":" 团团 "}',
                    ],
                    ['status' => 'completed'],
                ];
            }
        );
        $result = (new PetMaterialRefund($db, $this->execution($db)))->listForAdmin('reconciliation_required', 1, 30);

        $case = $result['cases'][0];
        self::assertSame(71, $case['id']);
        self::assertSame(901, $case['case_id']);
        self::assertSame('团团', $case['pet_name']);
        self::assertSame('55.00', $case['refund_amount']);
        self::assertSame('PMR202608140001', $case['refund_no']);
        self::assertSame('2026-08-14 12:00:00', $case['refund_time']);
        self::assertSame('REFUND_RECONCILING', $case['state']);
        self::assertSame('退款人工核对中', $case['label']);
        self::assertFalse($case['can_approve']);

        $fallback = $result['cases'][1];
        self::assertSame(0, $fallback['id']);
        self::assertSame(0, $fallback['case_id']);
        self::assertSame('', $fallback['pet_name']);
        self::assertSame('', $fallback['refund_no']);
        self::assertSame('', $fallback['refund_time']);
        self::assertSame('2026-08-14 09:00:00', $case['approved_at']);
    }

    public function testOwnerRefundProjectionIsOwnerBound(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            return strpos($sql, 'FROM wx_pet_delivery_refunds') !== false ? ['status' => 'completed'] : null;
        });
        $result = (new PetMaterialRefund($db, $this->execution($db)))->ownerProjection(71, 2, ' owner-a ');

        self::assertSame('refund', $result['kind']);
        self::assertSame('REFUNDED', $result['state']);
        self::assertSame('退款已完成', $result['label']);
        self::assertStringNotContainsString('r.version_number', $db->queries[0]['sql']);
        self::assertSame([71, 2, 'owner-a'], $db->queries[0]['params']);
    }

    /* ---- mutation-gap coverage round 2: non-scalar ledger facts + retry schedule ---- */

    public function testApproveRejectsNonScalarCaseStatusAndResolution(): void
    {
        foreach ([
            ['id' => 901, 'delivery_id' => 71, 'version_number' => 2,
                'status' => ['resolved'], 'resolution_code' => 'unable_to_deliver',
                'decision_by' => 'admin-decider', 'decision_at' => '2026-08-13 10:00:00',
                'decision_note' => '无法完成交付。'],
            ['id' => 901, 'delivery_id' => 71, 'version_number' => 2,
                'status' => 'resolved', 'resolution_code' => ['unable_to_deliver'],
                'decision_by' => 'admin-decider', 'decision_at' => '2026-08-13 10:00:00',
                'decision_note' => '无法完成交付。'],
        ] as $case) {
            $db = $this->approveDb('__default__', null, $case);
            $result = (new PetMaterialRefund($db, $this->execution($db)))->approveAuthorizedCase(901, 'admin-approver');
            self::assertSame('unavailable', $result['kind']);
            self::assertSame([], $db->inserts);
        }
    }

    public function testApproveRejectsNonScalarIntentAndDeliveryFacts(): void
    {
        $cases = [
            'intent out_trade_no' => [$this->approveDb([
                'id' => 31, 'out_trade_no' => [], 'channel' => 'wechat_pay',
                'amount' => '99.00', 'status' => 'matched', 'provider_transaction_id' => '4200000000001',
                'payment_confirmed_at' => '2026-08-13 09:00:00',
            ]), 'unavailable'],
            'intent status' => [$this->approveDb([
                'id' => 31, 'out_trade_no' => 'PM202608130001', 'channel' => 'wechat_pay',
                'amount' => '99.00', 'status' => ['matched'], 'provider_transaction_id' => '4200000000001',
                'payment_confirmed_at' => '2026-08-13 09:00:00',
            ]), 'unavailable'],
            'delivery out_trade_no' => [$this->approveDb('__default__', null, '__default__', [
                'id' => 71, 'payment_intent_id' => 31, 'out_trade_no' => [],
                'owner_openid' => 'owner-a', 'current_version' => 2, 'status' => 'generation_failed',
            ]), 'unavailable'],
            'delivery non-numeric payment_intent_id' => [$this->approveDb('__default__', null, '__default__', [
                'id' => 71, 'payment_intent_id' => 'x', 'out_trade_no' => 'PM202608130001',
                'owner_openid' => 'owner-a', 'current_version' => 2, 'status' => 'generation_failed',
            ]), 'unavailable'],
            'intent non-string channel' => [$this->approveDb([
                'id' => 31, 'out_trade_no' => 'PM202608130001', 'channel' => 123,
                'amount' => '99.00', 'status' => 'matched', 'provider_transaction_id' => '4200000000001',
                'payment_confirmed_at' => '2026-08-13 09:00:00',
            ]), 'conflict'],
        ];
        foreach ($cases as $label => $pair) {
            /** @var RecordingFakeDatabase $db */
            [$db, $expected] = $pair;
            $result = (new PetMaterialRefund($db, $this->execution($db)))->approveAuthorizedCase(901, 'admin-approver');
            self::assertSame($expected, $result['kind'], $label . ' must not reach the refund ledger');
            self::assertSame([], $db->inserts, $label);
        }
    }

    public function testApproveSchedulesFirstRetryExactlySixtySecondsOut(): void
    {
        $db = $this->approveDb();
        $lo = time();
        $result = (new PetMaterialRefund($db, $this->execution($db), static function (): array {
            return ['kind' => 'accepted'];
        }))->approveAuthorizedCase(901, 'admin-approver');
        $hi = time();
        self::assertSame('accepted', $result['kind']);
        self::assertCount(1, $db->inserts);
        $nextRetryTs = strtotime((string) $db->inserts[0]['data']['next_retry_at']);
        self::assertNotFalse($nextRetryTs);
        self::assertGreaterThanOrEqual($lo + 60, $nextRetryTs, 'next_retry_at must be insert-time + 60s');
        self::assertLessThanOrEqual($hi + 60, $nextRetryTs);
        self::assertSame(0, $db->inserts[0]['data']['retry_count']);
    }

    /** @param array<string,mixed>|string|null $intent @param array<string,mixed>|null $existing @param array<string,mixed>|string|null $case @param array<string,mixed>|null $delivery */
    private function execution(RecordingFakeDatabase $db): ManagedRefundExecution
    {
        return new ManagedRefundExecution($db, []);
    }

    private function approveDb($intent = '__default__', ?array $existing = null, $case = '__default__', $delivery = '__default__'): RecordingFakeDatabase
    {
        if ($delivery === '__default__') {
            $delivery = [
                'id' => 71, 'payment_intent_id' => 31, 'out_trade_no' => 'PM202608130001',
                'owner_openid' => 'owner-a', 'current_version' => 2, 'status' => 'generation_failed',
            ];
        }
        if ($case === '__default__') {
            $case = [
                'id' => 901, 'delivery_id' => 71, 'version_number' => 2,
                'status' => 'resolved', 'resolution_code' => 'unable_to_deliver',
                'decision_by' => 'admin-decider', 'decision_at' => '2026-08-13 10:00:00',
                'decision_note' => '无法完成交付。',
            ];
        }
        if ($intent === '__default__') {
            $intent = [
                'id' => 31, 'out_trade_no' => 'PM202608130001', 'channel' => 'wechat_pay',
                'amount' => '99.00', 'status' => 'matched', 'provider_transaction_id' => '4200000000001',
                'payment_confirmed_at' => '2026-08-13 09:00:00',
            ];
        }
        return new RecordingFakeDatabase(
            static function (string $sql) use ($case, $intent, $existing, $delivery): ?array {
                if (strpos($sql, 'FROM wx_pet_delivery_refunds') !== false) {
                    return $existing;
                }
                if (strpos($sql, 'FROM wx_pet_delivery_aftersales') !== false) {
                    return $case;
                }
                if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                    return $delivery;
                }
                if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                    return $intent;
                }
                return null;
            }
        );
    }
}

final class PetMaterialRefundGatewayFake implements RefundGateway
{
    /** @var array<string,mixed> */
    private array $result;
    public int $calls = 0;

    /** @param array<string,mixed> $result */
    public function __construct(array $result)
    {
        $this->result = $result;
    }

    /** @return array<string,mixed> */
    public function refund(RefundIntent $intent): array
    {
        unset($intent);
        $this->calls++;
        return $this->result;
    }
}
