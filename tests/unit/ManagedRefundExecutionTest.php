<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/ManagedRefundExecution.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundGateway.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/RefundIntent.php';

final class ManagedRefundExecutionTest extends TestCase
{
    /** @var array<string,mixed> */
    private array $previousEnv = [];

    protected function setUp(): void
    {
        $this->previousEnv = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($this->previousEnv, [
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => false,
            'ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED' => false,
        ]));
    }

    protected function tearDown(): void
    {
        EnvConfig::setForTesting($this->previousEnv);
    }

    public function testRetryDueClampsZeroAndOversizedBatchIntoSqlLimit(): void
    {
        $db = new RecordingFakeDatabase(null, static function (): array {
            return [];
        });

        (new ManagedRefundExecution($db, []))->retryDue(0);
        self::assertSame(1, $this->firstLimit($db));

        $db = new RecordingFakeDatabase(null, static function (): array {
            return [];
        });
        (new ManagedRefundExecution($db, []))->retryDue(51);
        self::assertSame(25, $this->firstLimit($db));
    }

    public function testRetryDueSkipsMalformedIdsAndBlankRefundNumbers(): void
    {
        $db = new RecordingFakeDatabase(null, static function (string $sql): array {
            if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                return [];
            }
            return [
                ['id' => 0, 'refund_no' => 'PMR-ok', 'status' => 'reconciliation_required', 'retry_count' => 0],
                ['id' => 71, 'refund_no' => '   ', 'status' => 'reconciliation_required', 'retry_count' => 0],
            ];
        });

        $stats = (new ManagedRefundExecution($db, []))->retryDue(10);

        self::assertSame(['processed' => 0, 'initiated' => 0, 'reconciled' => 0, 'blocked' => 0], $stats);
        self::assertSame([], $db->updates);
    }

    public function testRetryDueMarksFailedReviewAfterFifthRejectedDispatch(): void
    {
        $gateway = new ManagedRefundExecutionGatewayFake([
            'success' => false,
            'failure_type' => 'preflight_rejected',
            'message' => '渠道明确拒绝',
        ]);
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                    return null;
                }
                return [
                    'id' => 71, 'delivery_id' => 81, 'version_number' => 1,
                    'out_trade_no' => 'PM202608130001', 'payment_channel' => 'alipay',
                    'provider_transaction_id' => 'provider-payment-1', 'refund_amount' => '99.00',
                    'refund_no' => 'PMR20260813000000retry04', 'status' => 'approved',
                    'provider_refund_id' => null, 'provider_succeeded_at' => null,
                    'retry_count' => 4, 'dispatch_token' => null,
                    'dispatch_started_at' => null, 'approved_at' => '2026-08-14 10:00:00',
                ];
            },
            static function (string $sql, array $params = []): array {
                unset($params);
                if (strpos($sql, 'retry_pending') === false || strpos($sql, 'dispatch_token IS NULL') === false) {
                    return [];
                }
                return [[
                    'id' => 71, 'refund_no' => 'PMR20260813000000retry04', 'status' => 'approved',
                    'provider_refund_id' => null, 'provider_succeeded_at' => null,
                ]];
            }
        );

        $stats = (new ManagedRefundExecution($db, ['alipay' => $gateway]))->retryDue(10);

        self::assertSame(1, $stats['processed']);
        self::assertSame(1, $gateway->calls);
        $failed = array_values(array_filter($db->updates, static function (array $update): bool {
            return ($update['data']['status'] ?? '') === 'failed_review';
        }));
        self::assertCount(1, $failed);
        self::assertSame('渠道明确拒绝', $failed[0]['data']['last_error'] ?? null, '渠道拒绝原因必须原样入账');
    }

    public function testDispatchPassesRefundAmountThroughGatewayIntent(): void
    {
        $gateway = new ManagedRefundExecutionGatewayFake([
            'success' => false,
            'failure_type' => 'preflight_rejected',
            'message' => '渠道明确拒绝',
        ]);
        $db = new RecordingFakeDatabase(
            static function (): array {
                return [
                    'id' => 71, 'delivery_id' => 81, 'version_number' => 1,
                    'out_trade_no' => 'PM202608130001', 'payment_channel' => 'alipay',
                    'provider_transaction_id' => 'provider-payment-1', 'refund_amount' => '138.00',
                    'refund_no' => 'PMR20260813000000amt001', 'status' => 'approved',
                    'provider_refund_id' => null, 'provider_succeeded_at' => null,
                    'retry_count' => 0, 'dispatch_token' => null,
                    'dispatch_started_at' => null, 'approved_at' => '2026-08-14 10:00:00',
                ];
            },
            static function (string $sql, array $params = []): array {
                unset($params);
                if (strpos($sql, 'retry_pending') === false || strpos($sql, 'dispatch_token IS NULL') === false) {
                    return [];
                }
                return [[
                    'id' => 71, 'refund_no' => 'PMR20260813000000amt001', 'status' => 'approved',
                    'provider_refund_id' => null, 'provider_succeeded_at' => null,
                ]];
            }
        );

        (new ManagedRefundExecution($db, ['alipay' => $gateway]))->retryDue(10);

        self::assertNotNull($gateway->lastIntent);
        self::assertSame(138.0, $gateway->lastIntent->refundAmount());
    }

    public function testSettleFromNotifyRejectsNonPositiveRefundId(): void
    {
        $result = (new ManagedRefundExecution(new RecordingFakeDatabase(), []))->settleFromNotify(
            ['id' => 0, 'status' => 'approved'],
            'PMR-empty',
            true,
            'provider-1'
        );

        self::assertSame('conflict', $result['kind']);
        self::assertSame('REFUND_RECONCILING', $result['state']);
        self::assertSame('managed-refund:0', $result['audit_ref']);
    }

    public function testRetryDueSkipsMalformedRowButContinuesWithValidRow(): void
    {
        $db = new RecordingFakeDatabase(
            static function (): array {
                return ['id' => 71, 'status' => 'completed'];
            },
            static function (string $sql): array {
                if (strpos($sql, "status = 'reconciliation_required'") === false) {
                    return [];
                }
                return [
                    ['id' => 0, 'refund_no' => 'PMR-malformed', 'retry_count' => 0],
                    ['id' => 71, 'refund_no' => 'PMR-valid', 'retry_count' => 0],
                ];
            }
        );

        $stats = (new ManagedRefundExecution($db, []))->retryDue(10);

        self::assertSame(1, $stats['processed'], '畸形行必须跳过且不得截断后续有效行');
        self::assertSame(1, $stats['reconciled']);
    }

    public function testRetryDueContinuesAfterReconciledRow(): void
    {
        $db = new RecordingFakeDatabase(
            static function (): array {
                return ['id' => 71, 'status' => 'completed'];
            },
            static function (string $sql): array {
                if (strpos($sql, "status = 'reconciliation_required'") === false) {
                    return [];
                }
                return [
                    ['id' => 71, 'refund_no' => 'PMR-one', 'retry_count' => 0],
                    ['id' => 72, 'refund_no' => 'PMR-two', 'retry_count' => 0],
                ];
            }
        );

        $stats = (new ManagedRefundExecution($db, []))->retryDue(10);

        self::assertSame(2, $stats['processed']);
        self::assertSame(2, $stats['reconciled'], '已平账行之后不得 break 掉剩余闭账行');
    }

    public function testDispatchApprovedBlocksGatewayWhenWechatManualReviewRequired(): void
    {
        EnvConfig::setForTesting(array_merge(EnvConfig::all(), [
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => true,
        ]));
        $gateway = new ManagedRefundExecutionGatewayFake(['success' => true, 'refund_id' => 'prov-9']);
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                return null;
            }
            return self::refundRow(['payment_channel' => 'wechat']);
        });

        $result = (new ManagedRefundExecution($db, ['wechat' => $gateway]))->dispatchApproved(71, 'PMR-MR-1');

        self::assertSame('accepted', $result['kind']);
        self::assertSame('managed-refund:71', $result['audit_ref']);
        self::assertSame(0, $gateway->calls, '人工复核要求时不得触达渠道');
        $blocked = array_values(array_filter($db->updates, static function (array $u): bool {
            return ($u['data']['status'] ?? '') === 'retry_pending';
        }));
        self::assertCount(1, $blocked, '复核拦截必须落 retry_pending 并释放 dispatch_token');
        self::assertNull($blocked[0]['data']['dispatch_token']);
        self::assertSame('渠道当前要求人工复核', $blocked[0]['data']['last_error'] ?? null);
        self::assertGreaterThan(
            time(),
            strtotime((string) $blocked[0]['data']['next_retry_at']),
            '复核重试时间必须在将来'
        );
    }

    public function testDispatchApprovedDispatchesWechatWhenReviewNotRequired(): void
    {
        $gateway = new ManagedRefundExecutionGatewayFake(['success' => true, 'refund_id' => 'prov-9']);
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                return null;
            }
            return self::refundRow(['payment_channel' => 'wechat']);
        });

        $result = (new ManagedRefundExecution($db, ['wechat' => $gateway]))->dispatchApproved(71, 'PMR-W-1');

        self::assertSame('accepted', $result['kind']);
        self::assertSame(1, $gateway->calls, '复核未要求时微信渠道必须进入网关');
        $claim = array_values(array_filter($db->updates, static function (array $u): bool {
            return isset($u['data']['dispatch_token']);
        }));
        self::assertCount(1, $claim);
        self::assertSame('approved', $claim[0]['data']['status'] ?? null, 'claim 必须把状态归位 approved');
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} /',
            (string) ($claim[0]['data']['dispatch_started_at'] ?? ''),
            'claim 必须写 dispatch_started_at 时间戳供 stale 回收'
        );
        $refunding = array_values(array_filter($db->updates, static function (array $u): bool {
            return ($u['data']['status'] ?? '') === 'refunding';
        }));
        self::assertCount(1, $refunding);
    }

    public function testDispatchApprovedReconcilesUnsupportedChannel(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                return null;
            }
            return self::refundRow(['payment_channel' => 'stripe']);
        });

        $result = (new ManagedRefundExecution($db, []))->dispatchApproved(71, 'PMR-X-1');

        self::assertSame('conflict', $result['kind']);
        self::assertSame('REFUND_RECONCILING', $result['state']);
        $reconciled = array_values(array_filter($db->updates, static function (array $u): bool {
            return ($u['data']['status'] ?? '') === 'reconciliation_required';
        }));
        self::assertNotEmpty($reconciled, '不支持的渠道必须转人工核对');
        self::assertSame(
            'unsupported managed refund channel',
            $reconciled[0]['data']['last_error'] ?? null,
            '不支持渠道的核对原因必须精确入账'
        );
    }

    public function testDispatchApprovedRejectsRefundOutsideApprovedStates(): void
    {
        $gateway = new ManagedRefundExecutionGatewayFake(['success' => true, 'refund_id' => 'prov-9']);
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                return null;
            }
            return self::refundRow(['status' => 'refunding']);
        });

        $result = (new ManagedRefundExecution($db, ['alipay' => $gateway]))->dispatchApproved(71, 'PMR-STATE-1');

        self::assertSame('conflict', $result['kind']);
        self::assertSame('managed-refund:71', $result['audit_ref']);
        self::assertSame(0, $gateway->calls, '非 approved/retry_pending 状态不得发起渠道退款');
    }

    public function testSettleFromNotifyFallbackPreservesProviderRefundId(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function runInTransaction(callable $operation)
            {
                throw new RuntimeException('simulated tx failure');
            }
        };

        $result = (new ManagedRefundExecution($db, []))->settleFromNotify(
            ['id' => 71, 'status' => 'refunding'],
            'PMR-FB-1',
            true,
            'prov-fallback-1'
        );

        self::assertSame('conflict', $result['kind']);
        $fallback = array_values(array_filter($db->updates, static function (array $u): bool {
            return ($u['data']['last_error'] ?? '') === '[managed_external_success_pending_closure]';
        }));
        self::assertNotEmpty($fallback, '事务失败必须落兜底标记');
        self::assertSame('reconciliation_required', $fallback[0]['data']['status'] ?? null);
        self::assertSame(
            'prov-fallback-1',
            $fallback[0]['data']['provider_refund_id'] ?? null,
            '兜底标记必须保留 provider_refund_id'
        );
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} /',
            (string) ($fallback[0]['data']['provider_succeeded_at'] ?? ''),
            '兜底标记必须写 provider_succeeded_at 时间戳'
        );
    }

    public function testSettleFromNotifySkipsDeliveryClosureWithoutDeliveryId(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                return null;
            }
            return self::refundRow([
                'status' => 'refunding',
                'delivery_id' => 0,
                'version_number' => 5,
                'provider_succeeded_at' => '2026-08-14 10:00:00',
                'provider_refund_id' => 'prov-9',
            ]);
        });

        $result = (new ManagedRefundExecution($db, []))->settleFromNotify(
            ['id' => 71, 'status' => 'refunding'],
            'PMR-CL-1',
            true,
            'prov-9'
        );

        self::assertSame('accepted', $result['kind'], 'delivery_id 缺失时不得尝试关闭交付');
        self::assertSame('REFUNDED', $result['state']);
        self::assertSame('managed-refund:71', $result['audit_ref']);
        $marked = array_values(array_filter($db->updates, static function (array $u): bool {
            return ($u['data']['last_error'] ?? null) === '[managed_external_success_pending_closure]';
        }));
        self::assertCount(1, $marked, '闭账前必须落 provider 成功标记');
        self::assertSame('reconciliation_required', $marked[0]['data']['status'] ?? null);
        $completed = array_values(array_filter($db->updates, static function (array $u): bool {
            return ($u['data']['status'] ?? '') === 'completed';
        }));
        self::assertCount(1, $completed);
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} /',
            (string) ($completed[0]['data']['refund_time'] ?? ''),
            '完成必须写 refund_time 时间戳'
        );
    }

    public function testSettleFromNotifySkipsDeliveryClosureWithoutVersion(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                return null;
            }
            return self::refundRow([
                'status' => 'refunding',
                'delivery_id' => 81,
                'version_number' => 0,
                'provider_succeeded_at' => '2026-08-14 10:00:00',
                'provider_refund_id' => 'prov-9',
            ]);
        });

        $result = (new ManagedRefundExecution($db, []))->settleFromNotify(
            ['id' => 71, 'status' => 'refunding'],
            'PMR-CL-2',
            true,
            'prov-9'
        );

        self::assertSame('accepted', $result['kind'], 'version_number 缺失时不得尝试关闭交付');
        self::assertSame('REFUNDED', $result['state']);
    }

    public function testDispatchApprovedSchedulesExponentialBackoffForPreflightRejection(): void
    {
        $gateway = new ManagedRefundExecutionGatewayFake([
            'success' => false,
            'failure_type' => 'preflight_rejected',
            'message' => '渠道明确拒绝',
        ]);
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                return null;
            }
            return self::refundRow(['retry_count' => 1]);
        });

        $result = (new ManagedRefundExecution($db, ['alipay' => $gateway]))->dispatchApproved(71, 'PMR-BO-1');

        self::assertSame('accepted', $result['kind']);
        self::assertSame('managed-refund:71', $result['audit_ref']);
        $retried = array_values(array_filter($db->updates, static function (array $u): bool {
            return ($u['data']['status'] ?? '') === 'retry_pending';
        }));
        self::assertCount(1, $retried);
        self::assertSame('渠道明确拒绝', $retried[0]['data']['last_error'] ?? null, '渠道拒绝原因必须原样入账');
        self::assertSame(2, $retried[0]['data']['retry_count'] ?? null);
        $nextRetry = strtotime((string) $retried[0]['data']['next_retry_at']);
        self::assertGreaterThanOrEqual(time() + 120, $nextRetry, '第 2 次重试退避必须约 120 秒');
        self::assertLessThanOrEqual(time() + 121, $nextRetry);
    }

    public function testRetryDueDeferClosureRetryFailsAtFifthAndBacksOff(): void
    {
        $db = new RecordingFakeDatabase(
            static function (): ?array {
                return null; // provider 成功行已消失 → completeFromTrustedSuccess 不标账
            },
            static function (string $sql): array {
                if (strpos($sql, "status = 'reconciliation_required'") === false) {
                    return [];
                }
                return [
                    ['id' => 71, 'refund_no' => 'PMR-fifth', 'retry_count' => 4],
                    ['id' => 72, 'refund_no' => 'PMR-first', 'retry_count' => 0],
                    ['id' => 73, 'refund_no' => 'PMR-second', 'retry_count' => 1],
                ];
            }
        );

        $stats = (new ManagedRefundExecution($db, []))->retryDue(10);

        self::assertSame(3, $stats['blocked']);
        $failed = array_values(array_filter($db->updates, static function (array $u): bool {
            return ($u['data']['status'] ?? '') === 'failed_review';
        }));
        self::assertCount(1, $failed, '第 5 次闭账重试必须落 failed_review');
        self::assertSame(71, $failed[0]['params'][0] ?? null);
        self::assertSame(
            'managed delivery closure still pending',
            $failed[0]['data']['last_error'] ?? null,
            '闭账失败原因必须精确入账'
        );
        $retried = array_values(array_filter($db->updates, static function (array $u): bool {
            return isset($u['data']['next_retry_at']);
        }));
        self::assertCount(2, $retried, '未到上限的闭账行必须排程重试');
        $second = array_values(array_filter($retried, static function (array $u): bool {
            return ($u['params'][0] ?? 0) === 73;
        }));
        self::assertCount(1, $second);
        $nextRetry = strtotime((string) $second[0]['data']['next_retry_at']);
        self::assertGreaterThanOrEqual(time() + 120, $nextRetry, '第 2 次闭账重试退避必须约 120 秒');
        self::assertLessThanOrEqual(time() + 121, $nextRetry);
    }

    public function testRetryDueSkipsDispatchRowsWithMalformedIds(): void
    {
        $db = new RecordingFakeDatabase(
            null,
            static function (string $sql): array {
                if (strpos($sql, 'dispatch_token IS NULL') === false) {
                    return [];
                }
                return [
                    ['refund_no' => 'PMR-noid'],
                    ['id' => 0, 'refund_no' => 'PMR-zero'],
                    ['id' => 72, 'refund_no' => '   '],
                ];
            }
        );

        $stats = (new ManagedRefundExecution($db, []))->retryDue(10);

        self::assertSame(0, $stats['processed'], '缺失/非正 id 与空白退款号的派发行必须整行跳过');
        self::assertSame([], $db->updates);
    }

    public function testRetryDueSkipsClosureRowsMissingId(): void
    {
        $db = new RecordingFakeDatabase(
            null,
            static function (string $sql): array {
                if (strpos($sql, "status = 'reconciliation_required'") === false) {
                    return [];
                }
                return [['refund_no' => 'PMR-noid', 'retry_count' => 0]];
            }
        );

        $stats = (new ManagedRefundExecution($db, []))->retryDue(10);

        self::assertSame(0, $stats['processed'], '缺失 id 的闭账行不得派发');
    }

    public function testClosureRetryTrimsRefundNoBeforeLockQuery(): void
    {
        $db = new RecordingFakeDatabase(
            null,
            static function (string $sql): array {
                if (strpos($sql, "status = 'reconciliation_required'") === false) {
                    return [];
                }
                return [['id' => 71, 'refund_no' => '  PMR-pad  ', 'retry_count' => 0]];
            }
        );

        (new ManagedRefundExecution($db, []))->retryDue(10);

        $locks = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'FOR UPDATE') !== false;
        }));
        self::assertNotEmpty($locks);
        self::assertSame(
            'PMR-pad',
            $locks[0]['params'][1] ?? null,
            '闭账行退款号必须先 trim 再进入锁定查询'
        );
    }

    public function testDispatchApprovedPassesExactManagedIntentFacts(): void
    {
        $gateway = new ManagedRefundExecutionGatewayFake(['success' => true, 'refund_id' => 'prov-9']);
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                return null;
            }
            return self::refundRow();
        });

        (new ManagedRefundExecution($db, ['alipay' => $gateway]))->dispatchApproved(71, 'PMR-F-1');

        self::assertSame(1, $gateway->calls);
        $intent = $gateway->lastIntent;
        self::assertNotNull($intent);
        self::assertSame(RefundIntent::DIRECT_REFUND, $intent->name());
        self::assertSame('managed_delivery', $intent->subjectType());
        self::assertSame(0, $intent->requestId(), '托管退款 intent 不绑定前台 request id');
        self::assertSame(99.0, $intent->refundAmount());
        self::assertSame('PMR20260813000000x', $intent->refundNo(), 'intent 退款号必须取自台账行');
        $voucher = $intent->voucher();
        self::assertSame(0, $voucher['id'], '托管退款 facts.id 固定为 0');
        self::assertSame('PM202608130001', $voucher['out_trade_no']);
        self::assertSame('provider-payment-1', $voucher['wx_transaction_id']);
        self::assertSame(99.0, $voucher['price'], 'price 必须以 float 进入 intent');
        self::assertSame('alipay', $voucher['payment_channel']);
    }

    public function testDispatchApprovedRejectsClaimedDispatchToken(): void
    {
        $gateway = new ManagedRefundExecutionGatewayFake(['success' => true, 'refund_id' => 'p']);
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                return null;
            }
            return self::refundRow(['dispatch_token' => 'tok-1']);
        });

        $result = (new ManagedRefundExecution($db, ['alipay' => $gateway]))->dispatchApproved(71, 'PMR-T-1');

        self::assertSame('conflict', $result['kind']);
        self::assertSame('managed-refund:71', $result['audit_ref']);
        self::assertSame(0, $gateway->calls, '已有 dispatch_token 的单据不得重复发起渠道退款');
    }

    public function testDispatchApprovedTreatsWhitespaceDispatchTokenAsUnclaimed(): void
    {
        $gateway = new ManagedRefundExecutionGatewayFake(['success' => true, 'refund_id' => 'p']);
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                return null;
            }
            return self::refundRow(['dispatch_token' => '   ']);
        });

        (new ManagedRefundExecution($db, ['alipay' => $gateway]))->dispatchApproved(71, 'PMR-T-2');

        self::assertSame(1, $gateway->calls, '空白 dispatch_token 必须视为未认领并继续派发');
    }

    public function testClaimDispatchWritesThirtyTwoHexTokenAndSelectPrefix(): void
    {
        $gateway = new ManagedRefundExecutionGatewayFake([
            'success' => false,
            'failure_type' => 'preflight_rejected',
            'message' => '渠道明确拒绝',
        ]);
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                return null;
            }
            return self::refundRow();
        });

        (new ManagedRefundExecution($db, ['alipay' => $gateway]))->dispatchApproved(71, 'PMR-TK-1');

        $claim = array_values(array_filter($db->updates, static function (array $u): bool {
            return isset($u['data']['dispatch_token']) && $u['data']['dispatch_token'] !== null;
        }));
        self::assertCount(1, $claim);
        self::assertSame(
            32,
            strlen((string) $claim[0]['data']['dispatch_token']),
            'dispatch_token 必须是 16 字节随机数的 hex'
        );
        foreach ($db->queries as $q) {
            self::assertStringStartsWith('SELECT', $q['sql'], '锁定查询必须以 SELECT 开头');
        }
    }

    public function testSettleFromNotifyKeepsProviderSucceededAtFromLedger(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                return null;
            }
            return self::refundRow([
                'status' => 'refunding',
                'provider_succeeded_at' => '2026-08-14 10:00:00',
                'provider_refund_id' => 'prov-9',
            ]);
        });

        $result = (new ManagedRefundExecution($db, []))->settleFromNotify(
            ['id' => 71, 'status' => 'refunding'],
            'PMR-S-1',
            true,
            'prov-9'
        );

        self::assertSame('conflict', $result['kind'], '交付关闭失败必须转人工核对');
        $marked = array_values(array_filter($db->updates, static function (array $u): bool {
            return ($u['data']['last_error'] ?? null) === '[managed_external_success_pending_closure]';
        }));
        self::assertCount(1, $marked, '渠道成功事实已持久化，关闭失败不得重写证据或重置重试次数');
        self::assertArrayNotHasKey('retry_count', $marked[0]['data']);
        self::assertSame(
            '2026-08-14 10:00:00',
            $marked[0]['data']['provider_succeeded_at'] ?? null,
            'ledger 已记录 provider_succeeded_at 时不得重写时间戳'
        );
        foreach ($db->queries as $q) {
            self::assertStringStartsWith('SELECT', $q['sql'], '锁定查询必须以 SELECT 开头');
        }
    }

    public function testSettleFromNotifyCompletedShortCircuitsWithoutWrites(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                return null;
            }
            return self::refundRow(['status' => 'refunding']);
        });

        $result = (new ManagedRefundExecution($db, []))->settleFromNotify(
            ['id' => 71, 'status' => 'completed'],
            'PMR-C-1',
            true,
            'prov-9'
        );

        self::assertSame('accepted', $result['kind']);
        self::assertSame('REFUNDED', $result['state']);
        self::assertSame('managed-refund:71', $result['audit_ref']);
        self::assertSame([], $db->updates, 'completed 短路不得写库');
        self::assertSame([], $db->queries, 'completed 短路不得读库');
    }

    public function testSettleFromNotifyHonoursLockedCompletedRow(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                return null;
            }
            return self::refundRow(['status' => 'completed']);
        });

        $result = (new ManagedRefundExecution($db, []))->settleFromNotify(
            ['id' => 71, 'status' => 'refunding'],
            'PMR-CC-1',
            true,
            'prov-9'
        );

        self::assertSame('accepted', $result['kind'], '锁定行已 completed 必须幂等放行');
        self::assertSame('REFUNDED', $result['state']);
        self::assertSame([], $db->updates, '锁定行已 completed 不得重写台账');
    }

    public function testSettleFromNotifyRejectsMissingAndZeroIdVariants(): void
    {
        $result = (new ManagedRefundExecution(new RecordingFakeDatabase(), []))->settleFromNotify(
            ['status' => 'completed'],
            'PMR-E-1',
            true,
            'prov-9'
        );
        self::assertSame('conflict', $result['kind'], '缺失 id 不得落入 completed 短路');

        $result = (new ManagedRefundExecution(new RecordingFakeDatabase(), []))->settleFromNotify(
            ['id' => 0, 'status' => 'completed'],
            'PMR-E-2',
            true,
            'prov-9'
        );
        self::assertSame('conflict', $result['kind'], 'id=0 不得落入 completed 短路');
    }

    public function testSettleFromNotifySkipsClosureWhenDeliveryIdAbsent(): void
    {
        $row = self::refundRow([
            'status' => 'refunding',
            'provider_succeeded_at' => '2026-08-14 10:00:00',
            'provider_refund_id' => 'prov-9',
        ]);
        unset($row['delivery_id']);
        $db = new RecordingFakeDatabase(static function (string $sql) use ($row): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                return null;
            }
            return $row;
        });

        $result = (new ManagedRefundExecution($db, []))->settleFromNotify(
            ['id' => 71, 'status' => 'refunding'],
            'PMR-D-1',
            true,
            'prov-9'
        );

        self::assertSame('accepted', $result['kind'], 'delivery_id 缺失必须跳过交付关闭');
        $deliveries = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'wx_pet_deliveries') !== false;
        }));
        self::assertSame([], $deliveries, 'delivery_id 缺失不得查询 wx_pet_deliveries');
    }

    public function testSettleFromNotifySkipsClosureWhenVersionAbsent(): void
    {
        $row = self::refundRow([
            'status' => 'refunding',
            'provider_succeeded_at' => '2026-08-14 10:00:00',
            'provider_refund_id' => 'prov-9',
        ]);
        unset($row['version_number']);
        $db = new RecordingFakeDatabase(static function (string $sql) use ($row): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                return null;
            }
            return $row;
        });

        $result = (new ManagedRefundExecution($db, []))->settleFromNotify(
            ['id' => 71, 'status' => 'refunding'],
            'PMR-D-2',
            true,
            'prov-9'
        );

        self::assertSame('accepted', $result['kind'], 'version_number 缺失必须跳过交付关闭');
        $deliveries = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'wx_pet_deliveries') !== false;
        }));
        self::assertSame([], $deliveries, 'version_number 缺失不得查询 wx_pet_deliveries');
    }

    public function testDispatchApprovedDoesNotScheduleReviewRetryForZeroRefundId(): void
    {
        EnvConfig::setForTesting(array_merge(EnvConfig::all(), [
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => true,
        ]));
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                return null;
            }
            return self::refundRow(['payment_channel' => 'wechat']);
        });

        $result = (new ManagedRefundExecution($db, [
            'wechat' => new ManagedRefundExecutionGatewayFake(['success' => true]),
        ]))->dispatchApproved(0, 'PMR-Z-1');

        self::assertSame('accepted', $result['kind']);
        $blocked = array_values(array_filter($db->updates, static function (array $u): bool {
            return ($u['data']['status'] ?? '') === 'retry_pending';
        }));
        self::assertSame([], $blocked, 'refundId 非正不得写复核重试');
    }

    public function testManualReviewRetryScheduledThreeHundredSecondsOut(): void
    {
        EnvConfig::setForTesting(array_merge(EnvConfig::all(), [
            'WECHAT_REFUND_MANUAL_REVIEW_REQUIRED' => true,
        ]));
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') === false) {
                return null;
            }
            return self::refundRow(['payment_channel' => 'wechat']);
        });

        $before = time();
        (new ManagedRefundExecution($db, [
            'wechat' => new ManagedRefundExecutionGatewayFake(['success' => true]),
        ]))->dispatchApproved(71, 'PMR-RV-1');
        $after = time();

        $blocked = array_values(array_filter($db->updates, static function (array $u): bool {
            return ($u['data']['status'] ?? '') === 'retry_pending';
        }));
        self::assertCount(1, $blocked);
        $ts = strtotime((string) $blocked[0]['data']['next_retry_at']);
        self::assertGreaterThanOrEqual($before + 300, $ts, '复核重试必须排程在 300 秒后');
        self::assertLessThanOrEqual($after + 300, $ts, '复核重试必须排程在 300 秒后');
    }

    public function testMarkRetryPendingRejectsNonPositiveRefundId(): void
    {
        $db = new RecordingFakeDatabase();
        (new ManagedRefundExecutionSeam($db, []))->callMarkRetryPending(
            ['id' => 0, 'retry_count' => 0],
            '渠道明确拒绝'
        );

        self::assertSame([], $db->updates, 'refundId 非正不得写重试');
    }

    public function testMarkRetryPendingRejectsMissingRefundId(): void
    {
        $db = new RecordingFakeDatabase();
        (new ManagedRefundExecutionSeam($db, []))->callMarkRetryPending(
            ['retry_count' => 0],
            '渠道明确拒绝'
        );

        self::assertSame([], $db->updates, '缺失 id 不得写重试');
    }

    public function testMarkRetryPendingDefaultsRetryCountToOne(): void
    {
        $db = new RecordingFakeDatabase();
        $before = time();
        (new ManagedRefundExecutionSeam($db, []))->callMarkRetryPending(
            ['id' => 5],
            '渠道明确拒绝'
        );
        $after = time();

        $retried = array_values(array_filter($db->updates, static function (array $u): bool {
            return ($u['data']['status'] ?? '') === 'retry_pending';
        }));
        self::assertCount(1, $retried);
        self::assertSame(1, $retried[0]['data']['retry_count'] ?? null, '缺失 retry_count 必须从 0 起算');
        self::assertSame('渠道明确拒绝', $retried[0]['data']['last_error'] ?? null);
        $ts = strtotime((string) $retried[0]['data']['next_retry_at']);
        self::assertGreaterThanOrEqual($before + 60, $ts, '首次重试退避必须为 60 秒');
        self::assertLessThanOrEqual($after + 60, $ts, '首次重试退避必须为 60 秒');
    }

    public function testDeferClosureRetryDefaultsMissingRetryCountToOne(): void
    {
        $db = new RecordingFakeDatabase(
            null,
            static function (string $sql): array {
                if (strpos($sql, "status = 'reconciliation_required'") === false) {
                    return [];
                }
                return [['id' => 71, 'refund_no' => 'PMR-defer']];
            }
        );

        $stats = (new ManagedRefundExecution($db, []))->retryDue(10);

        self::assertSame(1, $stats['blocked']);
        $retried = array_values(array_filter($db->updates, static function (array $u): bool {
            return isset($u['data']['next_retry_at']);
        }));
        self::assertCount(1, $retried);
        self::assertSame(1, $retried[0]['data']['retry_count'] ?? null, '闭账重试缺失 retry_count 必须从 0 起算');
        self::assertSame(
            'managed delivery closure still pending',
            $retried[0]['data']['last_error'] ?? null
        );
    }

    /** @param array<string,mixed> $overrides @return array<string,mixed> */
    private static function refundRow(array $overrides = []): array
    {
        return array_merge([
            'id' => 71, 'delivery_id' => 81, 'version_number' => 1,
            'out_trade_no' => 'PM202608130001', 'payment_channel' => 'alipay',
            'provider_transaction_id' => 'provider-payment-1', 'refund_amount' => '99.00',
            'refund_no' => 'PMR20260813000000x', 'status' => 'approved',
            'provider_refund_id' => null, 'provider_succeeded_at' => null,
            'retry_count' => 0, 'dispatch_token' => null,
            'dispatch_started_at' => null, 'approved_at' => '2026-08-14 10:00:00',
        ], $overrides);
    }

    private function firstLimit(RecordingFakeDatabase $db): int
    {
        self::assertNotEmpty($db->queries);
        $params = $db->queries[0]['params'];
        self::assertNotEmpty($params);
        return (int) $params[0];
    }
}

/** 公开 seam：仅暴露受保护钩子供单测断言守卫与记账行为。 */
final class ManagedRefundExecutionSeam extends ManagedRefundExecution
{
    /** @param array<string,mixed> $refund */
    public function callMarkRetryPending(array $refund, string $message): void
    {
        $this->markRetryPending($refund, $message);
    }
}

final class ManagedRefundExecutionGatewayFake implements RefundGateway
{
    /** @var array<string,mixed> */
    private array $result;
    public int $calls = 0;
    public ?RefundIntent $lastIntent = null;

    /** @param array<string,mixed> $result */
    public function __construct(array $result)
    {
        $this->result = $result;
    }

    /** @return array<string,mixed> */
    public function refund(RefundIntent $intent): array
    {
        $this->calls++;
        $this->lastIntent = $intent;
        return $this->result;
    }
}
