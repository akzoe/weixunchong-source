<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class RefundNotifySettlementTest extends TestCase
{
    public function testWechatSuccessReplaySettlesThroughSharedInterface(): void
    {
        self::assertTrue(
            class_exists('RefundNotifySettlement'),
            'RefundNotifySettlement deep module must exist'
        );

        $settlement = new RefundNotifySettlementHarness();
        $settlement->refundRow = $this->refundRow('ORDER_REPLAY_001', 'WX_TX_REPLAY_001');

        $result = $settlement->settle('wechat', [
            'refund_status' => 'SUCCESS',
            'out_refund_no' => 'RF_REPLAY_001',
            'out_trade_no' => 'ORDER_REPLAY_001',
            'transaction_id' => 'WX_TX_REPLAY_001',
            'refund_fee' => '13800',
        ], '<xml>sanitized replay</xml>');

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('notify_completed', $result->outcome());
        self::assertSame('RF_REPLAY_001', $settlement->completion['refundNo'] ?? null);
        self::assertTrue($settlement->completion['succeeded'] ?? false);
        self::assertSame('refund_status=SUCCESS', $settlement->completion['failureMessage'] ?? null);
    }

    public function testVoucherWechatRefundChecksOriginalPriceAndRefundSeparately(): void
    {
        $payload = [
            'out_refund_no' => 'RF_PARTIAL', 'refund_status' => 'SUCCESS',
            'out_trade_no' => 'ORDER_PARTIAL', 'transaction_id' => 'WX_PARTIAL',
            'refund_fee' => '2900', 'settlement_refund_fee' => '2900', 'total_fee' => '13800',
        ];
        foreach ([['refund_fee' => '2901'], ['settlement_refund_fee' => '2899'], ['total_fee' => '2900'], []] as $changes) {
            $settlement = new RefundNotifySettlementHarness();
            $settlement->refundRow = array_merge($this->refundRow('ORDER_PARTIAL', 'WX_PARTIAL'), [
                'price' => '138.00', 'refund_amount' => '29.00',
            ]);
            $result = $settlement->settle('wechat', $changes + $payload);
            self::assertSame($changes === [] ? 'notify_completed' : 'context_mismatch', $result->outcome());
            self::assertSame($changes === [], $result->shouldAcknowledge());
            self::assertSame($changes === [], $settlement->completion !== []);
            self::assertSame($changes === [], strpos(implode(' ', array_column($settlement->logs, 'message')), '退款成功') !== false);
        }
    }

    public function testAlipaySuccessReplayUsesTheSameSettlementInterface(): void
    {
        $settlement = new RefundNotifySettlementHarness();
        $settlement->refundRow = $this->refundRow('ORDER_REPLAY_002', 'ALI_TX_REPLAY_002');

        $result = $settlement->settle('alipay', [
            'trade_status' => 'TRADE_SUCCESS',
            'out_biz_no' => 'RF_REPLAY_002',
            'out_trade_no' => 'ORDER_REPLAY_002',
            'trade_no' => 'ALI_TX_REPLAY_002',
            'refund_fee' => '138.00',
        ]);

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('notify_completed', $result->outcome());
        self::assertSame('RF_REPLAY_002', $settlement->completion['refundNo'] ?? null);
        self::assertTrue($settlement->completion['succeeded'] ?? false);
        self::assertSame('trade_status=TRADE_SUCCESS', $settlement->completion['failureMessage'] ?? null);
    }

    public function testProviderReplaysRejectAnyExactContextMismatch(): void
    {
        $cases = [
            'wechat order mismatch' => [
                'provider' => 'wechat',
                'payload' => [
                    'refund_status' => 'SUCCESS',
                    'out_refund_no' => 'RF_MISMATCH_WX',
                    'out_trade_no' => 'ORDER_OTHER',
                    'transaction_id' => 'WX_TX_EXPECTED',
                    'refund_fee' => '13800',
                ],
                'order' => 'ORDER_EXPECTED',
                'transaction' => 'WX_TX_EXPECTED',
            ],
            'alipay amount mismatch' => [
                'provider' => 'alipay',
                'payload' => [
                    'trade_status' => 'TRADE_SUCCESS',
                    'out_biz_no' => 'RF_MISMATCH_ALI',
                    'out_trade_no' => 'ORDER_EXPECTED',
                    'trade_no' => 'ALI_TX_EXPECTED',
                    'refund_fee' => '137.99',
                ],
                'order' => 'ORDER_EXPECTED',
                'transaction' => 'ALI_TX_EXPECTED',
            ],
            'wechat non-numeric amount suffix' => [
                'provider' => 'wechat',
                'payload' => [
                    'refund_status' => 'SUCCESS',
                    'out_refund_no' => 'RF_MALFORMED_WX_AMOUNT',
                    'out_trade_no' => 'ORDER_EXPECTED',
                    'transaction_id' => 'WX_TX_EXPECTED',
                    'refund_fee' => '13800evil',
                ],
                'order' => 'ORDER_EXPECTED',
                'transaction' => 'WX_TX_EXPECTED',
            ],
        ];

        foreach ($cases as $label => $case) {
            $settlement = new RefundNotifySettlementHarness();
            $settlement->refundRow = $this->refundRow($case['order'], $case['transaction']);

            $result = $settlement->settle($case['provider'], $case['payload'], 'sanitized replay');

            self::assertFalse($result->shouldAcknowledge(), $label);
            self::assertSame('context_mismatch', $result->outcome(), $label);
            self::assertSame([], $settlement->completion, $label);
        }
    }

    public function testMissingRefundReplayIsAcknowledgedAsTerminalNoOpForBothProviders(): void
    {
        $cases = [
            ['wechat', [
                'refund_status' => 'SUCCESS',
                'out_refund_no' => 'RF_STALE_WX',
                'out_trade_no' => 'ORDER_STALE',
                'transaction_id' => 'WX_TX_STALE',
                'refund_fee' => '13800',
            ]],
            ['alipay', [
                'trade_status' => 'TRADE_SUCCESS',
                'out_biz_no' => 'RF_STALE_ALI',
                'out_trade_no' => 'ORDER_STALE',
                'trade_no' => 'ALI_TX_STALE',
                'refund_fee' => '138.00',
            ]],
        ];

        foreach ($cases as [$provider, $payload]) {
            $settlement = new RefundNotifySettlementHarness();

            $result = $settlement->settle($provider, $payload, 'sanitized replay');

            self::assertTrue($result->shouldAcknowledge(), $provider);
            self::assertSame('refund_missing', $result->outcome(), $provider);
            self::assertSame([], $settlement->completion, $provider);
            self::assertSame([], $settlement->managedCompletion, $provider);
            self::assertContains('warning', array_column($settlement->logs, 'level'), $provider);
            self::assertStringNotContainsString('退款成功', implode("\n", array_column($settlement->logs, 'message')), $provider);
        }
    }

    public function testDuplicateReplayIsAcknowledgedWithExplicitIdempotentOutcome(): void
    {
        $cases = [
            ['wechat', [
                'refund_status' => 'SUCCESS',
                'out_refund_no' => 'RF_DUP_WX',
                'out_trade_no' => 'ORDER_DUP',
                'transaction_id' => 'WX_TX_DUP',
                'refund_fee' => '13800',
            ], 'WX_TX_DUP'],
            ['alipay', [
                'trade_status' => 'TRADE_SUCCESS',
                'out_biz_no' => 'RF_DUP_ALI',
                'out_trade_no' => 'ORDER_DUP',
                'trade_no' => 'ALI_TX_DUP',
                'refund_fee' => '138.00',
            ], 'ALI_TX_DUP'],
        ];

        foreach ($cases as [$provider, $payload, $transactionId]) {
            $settlement = new RefundNotifySettlementHarness();
            $settlement->refundRow = $this->refundRow('ORDER_DUP', $transactionId);
            $settlement->executionOutcome = 'notify_idempotent';

            $result = $settlement->settle($provider, $payload, 'sanitized replay');

            self::assertTrue($result->shouldAcknowledge(), $provider);
            self::assertSame('notify_idempotent', $result->outcome(), $provider);
            self::assertSame('已处理', $result->message(), $provider);
        }
    }

    public function testTemporaryFailureAtOpenCircuitRecordsDeadLetterButStillRetries(): void
    {
        foreach (['wechat', 'alipay'] as $provider) {
            $settlement = new RefundNotifySettlementHarness();
            $settlement->breakerOpen = true;

            $result = $settlement->failed(
                $provider,
                new RuntimeException('Connection refused during refund settlement'),
                $provider === 'wechat' ? '<xml>sanitized temporary replay</xml>' : '',
                $provider === 'alipay' ? ['out_biz_no' => 'RF_TEMP_ALI'] : []
            );

            self::assertFalse($result->shouldAcknowledge(), $provider);
            self::assertSame('temporary_failure', $result->outcome(), $provider);
            self::assertSame([$provider . '_refund'], $settlement->temporaryScopes, $provider);
            self::assertSame([$provider . '_refund'], $settlement->breakChecks, $provider);
            self::assertCount(1, $settlement->deadLetters, $provider);
            self::assertSame($provider . '_refund', $settlement->deadLetters[0]['scope'] ?? null, $provider);
        }
    }

    public function testTerminalFailureRetriesWithoutMutatingCircuitOrDeadLetter(): void
    {
        foreach (['wechat', 'alipay'] as $provider) {
            $settlement = new RefundNotifySettlementHarness();
            $settlement->breakerOpen = true;

            $result = $settlement->failed(
                $provider,
                new DomainException('refund notify state is invalid'),
                'sanitized terminal replay'
            );

            self::assertFalse($result->shouldAcknowledge(), $provider);
            self::assertSame('terminal_failure', $result->outcome(), $provider);
            self::assertSame([], $settlement->temporaryScopes, $provider);
            self::assertSame([$provider . '_refund'], $settlement->breakChecks, $provider);
            self::assertSame([], $settlement->deadLetters, $provider);
        }
    }

    public function testAdapterRejectionAndMalformedTerminalNoOpsStayDistinct(): void
    {
        $settlement = new RefundNotifySettlementHarness();

        $invalidWechat = $settlement->settle('wechat', null, 'signed but undecryptable');
        $invalidAlipay = $settlement->settle('alipay', null);
        $emptyWechat = $settlement->settle('wechat', [], '');
        $missingWechat = $settlement->settle('wechat', [
            'out_refund_no' => 'RF_NO_STATUS',
        ], 'sanitized malformed replay');
        $missingAlipay = $settlement->settle('alipay', [
            'trade_status' => 'TRADE_SUCCESS',
        ]);

        foreach ([$invalidWechat, $invalidAlipay] as $invalid) {
            self::assertFalse($invalid->shouldAcknowledge());
            self::assertSame('invalid_signature', $invalid->outcome());
        }
        self::assertTrue($emptyWechat->shouldAcknowledge());
        self::assertSame('empty_body', $emptyWechat->outcome());
        foreach ([$missingWechat, $missingAlipay] as $missing) {
            self::assertTrue($missing->shouldAcknowledge());
            self::assertSame('missing_fields', $missing->outcome());
        }
    }

    public function testProviderReportedRefundFailureIsPersistedThenAcknowledged(): void
    {
        $cases = [
            ['wechat', [
                'refund_status' => 'CHANGE',
                'out_refund_no' => 'RF_FAILED_WX',
                'out_trade_no' => 'ORDER_FAILED',
                'transaction_id' => 'WX_TX_FAILED',
                'refund_fee' => '13800',
            ], 'WX_TX_FAILED', 'refund_status=CHANGE'],
            ['alipay', [
                'trade_status' => 'TRADE_CLOSED',
                'out_biz_no' => 'RF_FAILED_ALI',
                'out_trade_no' => 'ORDER_FAILED',
                'trade_no' => 'ALI_TX_FAILED',
                'refund_fee' => '138.00',
            ], 'ALI_TX_FAILED', 'trade_status=TRADE_CLOSED'],
        ];

        foreach ($cases as [$provider, $payload, $transactionId, $failureMessage]) {
            $settlement = new RefundNotifySettlementHarness();
            $settlement->refundRow = $this->refundRow('ORDER_FAILED', $transactionId);
            $settlement->executionOutcome = 'notify_failed';

            $result = $settlement->settle($provider, $payload, 'sanitized failed replay');

            self::assertTrue($result->shouldAcknowledge(), $provider);
            self::assertSame('notify_failed', $result->outcome(), $provider);
            self::assertFalse($settlement->completion['succeeded'] ?? true, $provider);
            self::assertSame($failureMessage, $settlement->completion['failureMessage'] ?? null, $provider);
        }
    }

    public function testSanitizedProviderReplayFixturesCoverTheConformanceMatrix(): void
    {
        foreach (['wechat', 'alipay'] as $provider) {
            $fixture = $this->replayFixture($provider);
            self::assertSame(
                ['success', 'mismatch', 'duplicate', 'temporary', 'terminal_failure'],
                array_keys($fixture['cases'])
            );

            foreach ($fixture['cases'] as $caseName => $case) {
                $settlement = new RefundNotifySettlementHarness();
                $settlement->breakerOpen = (bool) ($case['breaker_open'] ?? false);
                if (($case['kind'] ?? '') === 'settle') {
                    $settlement->refundRow = $case['refund_row'];
                    $settlement->executionOutcome = $case['execution_outcome'];
                    $result = $settlement->settle($provider, $case['payload'], 'sanitized replay');
                } else {
                    $result = $settlement->failed(
                        $provider,
                        new RuntimeException((string) $case['error']),
                        'sanitized replay'
                    );
                }

                $label = $provider . ':' . $caseName;
                self::assertSame((bool) $case['expected_ack'], $result->shouldAcknowledge(), $label);
                self::assertSame((string) $case['expected_outcome'], $result->outcome(), $label);
                self::assertSame(
                    (bool) $case['expected_dead_letter'],
                    count($settlement->deadLetters) === 1,
                    $label
                );
            }
        }
    }

    public function testOperationalLogsAreProviderAwareAndNeverContainRawPayload(): void
    {
        $settlement = new RefundNotifySettlementHarness();
        $settlement->refundRow = $this->refundRow('ORDER_LOG_EXPECTED', 'ALI_TX_LOG');

        $mismatch = $settlement->settle('alipay', [
            'trade_status' => 'TRADE_SUCCESS',
            'out_biz_no' => 'RF_LOG_ALI',
            'out_trade_no' => 'ORDER_LOG_TAMPERED',
            'trade_no' => 'ALI_TX_LOG',
            'refund_fee' => '138.00',
            'private_note' => 'must-never-enter-logs',
        ]);
        $invalid = $settlement->settle(
            'wechat',
            null,
            '<xml><private_note>raw-secret</private_note></xml>'
        );

        self::assertSame('context_mismatch', $mismatch->outcome());
        self::assertSame('invalid_signature', $invalid->outcome());
        self::assertCount(2, $settlement->logs);
        self::assertStringContainsString('上下文不匹配', $settlement->logs[0]['message']);
        self::assertSame('error', $settlement->logs[1]['level']);
        self::assertStringContainsString('签名/解密验证失败', $settlement->logs[1]['message']);
        self::assertSame('warning', $settlement->logs[0]['level'] ?? null);
        self::assertStringContainsString('[notifyAlipayRefund]', $settlement->logs[0]['message'] ?? '');
        self::assertStringContainsString('RF_LOG_ALI', $settlement->logs[0]['message'] ?? '');

        $serialized = json_encode($settlement->logs);
        self::assertStringNotContainsString('must-never-enter-logs', (string) $serialized);
        self::assertStringNotContainsString('raw-secret', (string) $serialized);
    }

    public function testOutcomeLogsExposeSanitizedLocalAndProviderStatuses(): void
    {
        $idempotentCases = [
            ['wechat', 'completed', [
                'refund_status' => 'SUCCESS',
                'out_refund_no' => 'RF_LOG_WX_DUP',
                'out_trade_no' => 'ORDER_LOG_DUP',
                'transaction_id' => 'WX_TX_LOG_DUP',
                'refund_fee' => '13800',
            ], 'WX_TX_LOG_DUP'],
            ['alipay', 'failed', [
                'trade_status' => 'TRADE_SUCCESS',
                'out_biz_no' => 'RF_LOG_ALI_DUP',
                'out_trade_no' => 'ORDER_LOG_DUP',
                'trade_no' => 'ALI_TX_LOG_DUP',
                'refund_fee' => '138.00',
            ], 'ALI_TX_LOG_DUP'],
        ];
        foreach ($idempotentCases as [$provider, $localStatus, $payload, $transactionId]) {
            $settlement = new RefundNotifySettlementHarness();
            $settlement->refundRow = $this->refundRow('ORDER_LOG_DUP', $transactionId);
            $settlement->refundRow['status'] = $localStatus;
            $settlement->executionOutcome = 'notify_idempotent';

            $settlement->settle($provider, $payload, 'sanitized replay');

            self::assertStringContainsString(
                'status=' . $localStatus,
                $settlement->logs[0]['message'] ?? '',
                $provider
            );
        }

        $failureCases = [
            ['wechat', 'CHANGE', [
                'refund_status' => 'CHANGE',
                'out_refund_no' => 'RF_LOG_WX_FAILED',
                'out_trade_no' => 'ORDER_LOG_FAILED',
                'transaction_id' => 'WX_TX_LOG_FAILED',
                'refund_fee' => '13800',
            ], 'WX_TX_LOG_FAILED'],
            ['alipay', 'TRADE_CLOSED', [
                'trade_status' => 'TRADE_CLOSED',
                'out_biz_no' => 'RF_LOG_ALI_FAILED',
                'out_trade_no' => 'ORDER_LOG_FAILED',
                'trade_no' => 'ALI_TX_LOG_FAILED',
                'refund_fee' => '138.00',
            ], 'ALI_TX_LOG_FAILED'],
        ];
        foreach ($failureCases as [$provider, $providerStatus, $payload, $transactionId]) {
            $settlement = new RefundNotifySettlementHarness();
            $settlement->refundRow = $this->refundRow('ORDER_LOG_FAILED', $transactionId);
            $settlement->executionOutcome = 'notify_failed';

            $settlement->settle($provider, $payload, 'sanitized replay');

            self::assertStringContainsString(
                'status=' . $providerStatus,
                $settlement->logs[0]['message'] ?? '',
                $provider
            );
        }
    }

    /** @return array<string,mixed> */
    private function refundRow(string $orderNo, string $transactionId): array
    {
        return [
            'id' => 17,
            'voucher_id' => 29,
            'status' => 'refunding',
            'refund_no' => '',
            'refund_amount' => 138.00,
            'out_trade_no' => $orderNo,
            'wx_transaction_id' => $transactionId,
        ];
    }

    /** @return array<string,mixed> */
    private function replayFixture(string $provider): array
    {
        $path = APP_ROOT . '/tests/fixtures/refund-notify/' . $provider . '.json';
        $decoded = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($decoded, $path . ' must contain valid JSON');
        return $decoded;
    }
    public function testManagedWechatRefundNotifyCompletesOnlyAfterStrictContextMatch(): void
    {
        $settlement = new RefundNotifySettlementHarness();
        $settlement->managedRefundRow = [
            'id' => 77, 'refund_no' => 'PMR20260813000000abcde12345', 'status' => 'refunding',
            'payment_channel' => 'wechat', 'out_trade_no' => 'PM202608130001',
            'provider_transaction_id' => '4200000000001', 'refund_amount' => '99.00',
            'payment_intent_id' => 31, 'delivery_payment_intent_id' => 31,
            'version_number' => 2, 'current_version' => 2,
            'intent_out_trade_no' => 'PM202608130001', 'intent_transaction_id' => '4200000000001',
            'intent_amount' => '99.00', 'payment_confirmed_at' => '2026-08-13 10:00:00',
        ];

        $result = $settlement->settle(RefundNotifySettlement::PROVIDER_WECHAT, [
            'out_refund_no' => 'PMR20260813000000abcde12345', 'out_trade_no' => 'PM202608130001',
            'transaction_id' => '4200000000001', 'refund_fee' => '9900', 'refund_status' => 'SUCCESS',
            'refund_id' => 'wx-refund-1',
        ]);

        self::assertTrue($result->shouldAcknowledge());
        self::assertSame('accepted', $result->outcome());
        self::assertSame('PMR20260813000000abcde12345', $settlement->managedCompletion['refundNo']);
        self::assertTrue($settlement->managedCompletion['succeeded']);
        self::assertSame('wx-refund-1', $settlement->managedCompletion['providerRefundId']);
        self::assertSame('退款已完成，素材访问已关闭。', $result->message());
    }

    public function testUnsupportedProviderIsRejectedAtBothEntrypoints(): void
    {
        $settlement = new RefundNotifySettlementHarness();

        $settleError = null;
        try {
            $settlement->settle('stripe', ['out_refund_no' => 'RF_X']);
        } catch (InvalidArgumentException $e) {
            $settleError = $e;
        }
        $failedError = null;
        try {
            $settlement->failed('stripe', new RuntimeException('boom'));
        } catch (InvalidArgumentException $e) {
            $failedError = $e;
        }

        self::assertInstanceOf(InvalidArgumentException::class, $settleError);
        self::assertInstanceOf(InvalidArgumentException::class, $failedError);
    }

    public function testDeadlockErrorIsClassifiedAsTemporary(): void
    {
        $settlement = new RefundNotifySettlementHarness();
        $settlement->breakerOpen = true;

        $result = $settlement->failed(
            'alipay',
            new RuntimeException('Deadlock found when trying to get lock; try restarting transaction'),
            'sanitized replay'
        );

        self::assertSame('temporary_failure', $result->outcome());
        self::assertSame(['alipay_refund'], $settlement->temporaryScopes);
        self::assertCount(1, $settlement->deadLetters);
    }

    public function testManagedWechatSettlementRejectsConflictingAmounts(): void
    {
        $settlement = new RefundNotifySettlementHarness();
        $settlement->managedRefundRow = $this->managedRow();

        $result = $settlement->settle('wechat', [
            'out_refund_no' => 'PMR20260813000000abcde12345', 'out_trade_no' => 'PM202608130001',
            'transaction_id' => '4200000000001', 'refund_status' => 'SUCCESS',
            'refund_fee' => '9999', 'settlement_refund_fee' => '9900',
            'refund_id' => 'wx-refund-1',
        ]);

        self::assertFalse($result->shouldAcknowledge());
        self::assertSame('context_mismatch', $result->outcome());
        self::assertSame([], $settlement->managedCompletion);
    }

    public function testConflictingManagedSettlementNeverLogsSuccess(): void
    {
        $settlement = new RefundNotifySettlementHarness();
        $settlement->managedRefundRow = $this->managedRow();
        $settlement->managedOutcome = 'conflict';
        $result = $settlement->settle('wechat', [
            'out_refund_no' => 'PMR20260813000000abcde12345', 'out_trade_no' => 'PM202608130001',
            'transaction_id' => '4200000000001', 'refund_status' => 'SUCCESS',
            'refund_fee' => '9900', 'refund_id' => 'wx-refund-1',
        ]);

        self::assertSame('conflict', $result->outcome());
        self::assertStringNotContainsString('退款成功', implode(' ', array_column($settlement->logs, 'message')));
        self::assertSame('warning', $settlement->logs[0]['level']);
    }

    public function testManagedContextMatrix(): void
    {
        $cases = [
            // [label, row 覆盖, payload 覆盖, 期望 outcome]
            'matching full refund' => [[], ['total_fee' => '9900', 'settlement_refund_fee' => '9900'], 'accepted'],
            'wrong original total' => [[], ['total_fee' => '9999'], 'context_mismatch'],
            'wrong settlement amount' => [[], ['settlement_refund_fee' => '9901'], 'context_mismatch'],
            'fractional fen' => [[], ['refund_fee' => '9900.5'], 'context_mismatch'],
            'approved status accepted' => [['status' => 'approved'], [], 'accepted'],
            'unknown status rejected' => [['status' => 'pending_review'], [], 'context_mismatch'],
            'wrong provider transaction rejected' => [['provider_transaction_id' => 'WRONG_TX'], [], 'context_mismatch'],
            'zero refund amount rejected' => [
                ['refund_amount' => '0.00', 'intent_amount' => '0.00'],
                ['refund_fee' => '0'],
                'context_mismatch',
            ],
            'missing intent ids consistent' => [
                ['payment_intent_id' => null, 'delivery_payment_intent_id' => null],
                [],
                'accepted',
            ],
            'string intent ids match' => [
                ['payment_intent_id' => '31', 'delivery_payment_intent_id' => '31'],
                [],
                'accepted',
            ],
            'missing versions consistent' => [
                ['version_number' => null, 'current_version' => null],
                [],
                'accepted',
            ],
            'string versions match' => [
                ['version_number' => '2', 'current_version' => '2'],
                [],
                'accepted',
            ],
            'refund matches 29 fen without truncation' => [
                ['refund_amount' => '0.29', 'intent_amount' => '0.29'],
                ['refund_fee' => '29'],
                'accepted',
            ],
            'refund one fen short is rejected' => [
                ['refund_amount' => '0.29', 'intent_amount' => '0.29'],
                ['refund_fee' => '28'],
                'context_mismatch',
            ],
            'half-cent refund rounds to fen' => [
                ['refund_amount' => '99.005', 'intent_amount' => '99.005'],
                ['refund_fee' => '9901'],
                'accepted',
            ],
            'half-cent intent rounds to fen' => [
                ['refund_amount' => '99.01', 'intent_amount' => '99.005'],
                ['refund_fee' => '9901'],
                'accepted',
            ],
            'missing intent amount rejected' => [
                ['refund_amount' => '1.00', 'intent_amount' => null],
                ['refund_fee' => '100'],
                'context_mismatch',
            ],
            'missing refund amount must not pass context' => [
                ['refund_amount' => null, 'intent_amount' => '1.00'],
                ['refund_fee' => '100'],
                'context_mismatch',
            ],
            'blank payment_confirmed_at rejected' => [
                ['payment_confirmed_at' => '   '],
                [],
                'context_mismatch',
            ],
        ];

        foreach ($cases as $label => [$rowOverride, $payloadOverride, $expected]) {
            $settlement = new RefundNotifySettlementHarness();
            $row = array_merge($this->managedRow(), $rowOverride);
            $settlement->managedRefundRow = $row;

            $payload = array_merge([
                'out_refund_no' => 'PMR20260813000000abcde12345', 'out_trade_no' => 'PM202608130001',
                'transaction_id' => '4200000000001', 'refund_status' => 'SUCCESS',
                'refund_fee' => '9900', 'refund_id' => 'wx-refund-1',
            ], $payloadOverride);

            $result = $settlement->settle('wechat', $payload);

            self::assertSame($expected, $result->outcome(), $label);
            self::assertSame($expected === 'accepted', $result->shouldAcknowledge(), $label);
        }
    }

    /** @return array<string,mixed> */
    private function managedRow(): array
    {
        return [
            'id' => 77, 'refund_no' => 'PMR20260813000000abcde12345', 'status' => 'refunding',
            'payment_channel' => 'wechat', 'out_trade_no' => 'PM202608130001',
            'provider_transaction_id' => '4200000000001', 'refund_amount' => '99.00',
            'payment_intent_id' => 31, 'delivery_payment_intent_id' => 31,
            'version_number' => 2, 'current_version' => 2,
            'intent_out_trade_no' => 'PM202608130001', 'intent_transaction_id' => '4200000000001',
            'intent_amount' => '99.00', 'payment_confirmed_at' => '2026-08-13 10:00:00',
        ];
    }

    public function testFloatingPointPrecisionBoundaryCases(): void
    {
        $boundaryCases = [
            'wechat exact 0.01' => [
                'provider' => 'wechat',
                'payload' => [
                    'refund_status' => 'SUCCESS',
                    'out_refund_no' => 'RF_PRECISE_001',
                    'out_trade_no' => 'ORDER_PRECISE_001',
                    'transaction_id' => 'WX_TX_PRECISE_001',
                    'refund_fee' => '1',
                ],
                'expected_amount_fen' => 1,
            ],
            'alipay exact 0.01' => [
                'provider' => 'alipay',
                'payload' => [
                    'trade_status' => 'TRADE_SUCCESS',
                    'out_biz_no' => 'RF_PRECISE_002',
                    'out_trade_no' => 'ORDER_PRECISE_002',
                    'trade_no' => 'ALI_TX_PRECISE_002',
                    'refund_fee' => '0.01',
                ],
                'expected_amount_fen' => 1,
            ],
            'alipay 29 fen' => [
                'provider' => 'alipay',
                'payload' => [
                    'trade_status' => 'TRADE_SUCCESS', 'out_biz_no' => 'RF_PRECISE_029',
                    'out_trade_no' => 'ORDER_PRECISE_029', 'trade_no' => 'ALI_TX_PRECISE_029',
                    'refund_fee' => '0.29',
                ],
                'expected_amount_fen' => 29,
            ],
            'wechat large amount' => [
                'provider' => 'wechat',
                'payload' => [
                    'refund_status' => 'SUCCESS',
                    'out_refund_no' => 'RF_LARGE_001',
                    'out_trade_no' => 'ORDER_LARGE_001',
                    'transaction_id' => 'WX_TX_LARGE_001',
                    'refund_fee' => '9999',
                ],
                'expected_amount_fen' => 9999,
            ],
            'alipay large amount' => [
                'provider' => 'alipay',
                'payload' => [
                    'trade_status' => 'TRADE_SUCCESS',
                    'out_biz_no' => 'RF_LARGE_002',
                    'out_trade_no' => 'ORDER_LARGE_002',
                    'trade_no' => 'ALI_TX_LARGE_002',
                    'refund_fee' => '9999.99',
                ],
                'expected_amount_fen' => 999999,
            ],

        ];

        foreach ($boundaryCases as $label => $case) {
            $settlement = new RefundNotifySettlementHarness();
            $result = $settlement->settle($case['provider'], $case['payload'], 'sanitized precision test');
            
            $facts = $settlement->getNormalizeFacts($case['provider'], $case['payload']);
            self::assertSame($case['expected_amount_fen'], $facts['amount_fen'], $label);
        }
    }

    public function testEmptyStringAndNullBoundaryConditions(): void
    {
        $boundaryCases = [
            'empty refund_no' => [
                'provider' => 'wechat',
                'payload' => [
                    'refund_status' => 'SUCCESS',
                    'out_refund_no' => '',
                    'out_trade_no' => 'ORDER_EMPTY',
                    'transaction_id' => 'WX_TX_EMPTY',
                    'refund_fee' => '13800',
                ],
                'expected_outcome' => 'missing_fields',
            ],
            'null refund_fee' => [
                'provider' => 'wechat',
                'payload' => [
                    'refund_status' => 'SUCCESS',
                    'out_refund_no' => 'RF_NULL',
                    'out_trade_no' => 'ORDER_NULL',
                    'transaction_id' => 'WX_TX_NULL',
                ],
                'expected_outcome' => 'refund_missing',
            ],
            'whitespace only refund_no' => [
                'provider' => 'alipay',
                'payload' => [
                    'trade_status' => 'TRADE_SUCCESS',
                    'out_biz_no' => '   ',
                    'out_trade_no' => 'ORDER_WS',
                    'trade_no' => 'ALI_TX_WS',
                    'refund_fee' => '138.00',
                ],
                'expected_outcome' => 'missing_fields',
            ],
        ];

        foreach ($boundaryCases as $label => $case) {
            $settlement = new RefundNotifySettlementHarness();
            $result = $settlement->settle($case['provider'], $case['payload'], 'sanitized boundary test');
            
            self::assertTrue($result->shouldAcknowledge(), $label);
            self::assertSame($case['expected_outcome'], $result->outcome(), $label);
        }
    }
}

final class RefundNotifySettlementHarness extends RefundNotifySettlement
{    /** @var array<string,mixed>|null */
    public ?array $refundRow = null;
    /** @var array<string,mixed>|null */
    public ?array $managedRefundRow = null;
    /** @var array<string,mixed> */
    public array $managedCompletion = [];
    /** @var array<string,mixed> */
    public array $completion = [];
    public string $managedOutcome = 'accepted';
    public string $executionOutcome = 'notify_completed';
    public bool $breakerOpen = false;
    /** @var array<int,string> */
    public array $temporaryScopes = [];
    /** @var array<int,string> */
    public array $breakChecks = [];
    /** @var array<int,array<string,mixed>> */
    public array $deadLetters = [];
    /** @var array<int,array{level:string,message:string}> */
    public array $logs = [];

    protected function loadRefundRequest(string $refundNo): ?array
    {
        if ($this->refundRow !== null) {
            $this->refundRow['refund_no'] = $refundNo;
        }
        return $this->refundRow;
    }

    protected function loadManagedRefund(string $refundNo): ?array
    {
        if ($this->managedRefundRow !== null) {
            $this->managedRefundRow['refund_no'] = $refundNo;
        }
        return $this->managedRefundRow;
    }

    protected function settleManagedRefund(
        array $refund,
        string $refundNo,
        bool $succeeded,
        string $providerRefundId
    ): array {
        $this->managedCompletion = compact('refund', 'refundNo', 'succeeded', 'providerRefundId');
        return ['kind' => $this->managedOutcome, 'message' => '退款已完成，素材访问已关闭。'];
    }

    protected function completeRefund(
        array $refund,
        string $refundNo,
        bool $succeeded,
        string $failureMessage
    ): RefundExecutionResult {
        $this->completion = compact('refund', 'refundNo', 'succeeded', 'failureMessage');
        return new RefundExecutionResult(
            true,
            'notify handled',
            $this->executionOutcome,
            $refundNo,
            false,
            true
        );
    }

    protected function recordTemporaryFailure(string $scope): void
    {
        $this->temporaryScopes[] = $scope;
    }

    protected function shouldBreak(string $scope): bool
    {
        $this->breakChecks[] = $scope;
        return $this->breakerOpen;
    }

    protected function recordStopRetryAudit(
        string $scope,
        string $gateway,
        Throwable $error,
        string $rawBody,
        array $payload
    ): void {
        $this->deadLetters[] = compact('scope', 'gateway', 'error', 'rawBody', 'payload');
    }

    protected function log(string $level, string $message): void
    {
        $this->logs[] = compact('level', 'message');
    }

    public function getNormalizeFacts(string $provider, array $payload): array
    {
        return $this->normalizeFacts($provider, $payload);
    }
}
