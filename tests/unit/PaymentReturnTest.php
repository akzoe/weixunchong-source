<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/PaymentReturn.php';
require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';

final class PaymentReturnTest extends TestCase
{
    public const ORDER = '20260808063111abcdef12';

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
    }

    public function testExpiredCheckoutPhoneProofIsRejected(): void
    {
        CheckoutGuard::issue(self::ORDER, '13800008888');
        $_SESSION['wxc_checkout_agreements'][self::ORDER]['expires_at'] = time() - 1;

        self::assertSame('', CheckoutGuard::getPhone(self::ORDER));
    }

    public function testMissingVoucherFailsClosedWithoutCheckoutProof(): void
    {
        $result = (new PaymentReturn(new RecordingFakeDatabase(null)))->resolve('', self::ORDER, '');

        self::assertSame('recovery', $result['kind']);
        self::assertSame('missing_checkout_proof', $result['reason']);
        self::assertStringContainsString('请回到刚才付款的页面，稍后再查看结果', (string) ($result['description'] ?? ''));
        self::assertStringNotContainsString('微信', (string) ($result['description'] ?? ''));
    }

    public function testMissingVoucherCanOnlyRenderProcessingWithCheckoutProof(): void
    {
        CheckoutGuard::issue(self::ORDER, '13800008888');

        $result = (new PaymentReturn(new RecordingFakeDatabase(null)))->resolve('', self::ORDER, '');

        self::assertSame(['kind' => 'processing', 'order_number' => self::ORDER], $result);
    }

    public function testBoundVoucherRejectsAnotherSubject(): void
    {
        $db = new RecordingFakeDatabase([
            'voucher_code' => 'XCABC12345',
            'out_trade_no' => self::ORDER,
            'user_openid' => 'oOWNER',
            'status' => VoucherStatus::PENDING,
        ]);

        $result = (new PaymentReturn($db))->resolve('XCABC12345', self::ORDER, 'oOTHER');

        self::assertSame('recovery', $result['kind']);
        self::assertSame('subject_mismatch', $result['reason']);
        self::assertStringContainsString('请回到刚才付款的页面，稍后再查看结果', (string) ($result['description'] ?? ''));
        self::assertStringNotContainsString('微信', (string) ($result['description'] ?? ''));
    }

    public function testPendingAutoUseVoucherRoutesThroughTheRootInterface(): void
    {
        $db = new RecordingFakeDatabase([
            'voucher_code' => 'XCABC12345',
            'out_trade_no' => self::ORDER,
            'user_openid' => 'oOWNER',
            'status' => VoucherStatus::PENDING,
            'auto_use' => 1,
            'auto_use_species' => 'DOG',
        ]);

        $result = (new PaymentReturn($db))->resolve('XCABC12345', self::ORDER, 'oOWNER');

        self::assertSame('redirect', $result['kind']);
        self::assertSame('/app/orders?status=pending_use', $result['location']);
    }

    public function testUsedVoucherOrderLookupIsBoundToCurrentSubject(): void
    {
        $queries = [];
        $db = new class($queries) extends RecordingFakeDatabase {
            /** @var array<int,array{sql:string,params:array}> */
            public array $queries = [];

            public function getRow($sql, $params = [])
            {
                $this->queries[] = ['sql' => (string) $sql, 'params' => $params];
                if (strpos((string) $sql, 'FROM wx_voucher') !== false) {
                    return [
                        'voucher_code' => 'XCABC12345',
                        'out_trade_no' => PaymentReturnTest::ORDER,
                        'user_openid' => 'oOWNER',
                        'status' => VoucherStatus::USED,
                        'order_id' => 42,
                    ];
                }
                return ['order_number' => '20260808070000fedcba98'];
            }
        };

        $result = (new PaymentReturn($db))->resolve('XCABC12345', self::ORDER, 'oOWNER');

        self::assertSame('/app/order?n=20260808070000fedcba98', $result['location']);
        self::assertStringContainsString('WHERE id = ? AND openid = ?', $db->queries[1]['sql']);
        self::assertSame([42, 'oOWNER'], $db->queries[1]['params']);
    }

    public function testAnonymousGetDoesNotWriteOrIssueClaimToken(): void
    {
        $db = new RecordingFakeDatabase([
            'voucher_code' => 'XCABC12345',
            'out_trade_no' => self::ORDER,
            'user_openid' => null,
            'status' => VoucherStatus::PENDING,
        ]);
        CheckoutGuard::issue(self::ORDER, '13800008888');

        $result = (new PaymentReturn($db))->resolve('XCABC12345', self::ORDER, '');

        self::assertSame('anonymous', $result['kind']);
        self::assertSame('', $result['claim_token']);
        self::assertTrue($result['can_request_claim_token']);
        self::assertSame([], $db->updates);
    }

    public function testLegacyFailureRecoveryIsSessionBoundAndExposesOnlyOrderNumber(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(self::ORDER, '13800008888', 138.0, 'standard', []);
        $db = new RecordingFakeDatabase(static function (string $sql, array $params): ?array {
            if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_voucher') !== false) {
                return null;
            }
            if (strpos($sql, 'FROM wx_pending_vouchers') !== false) {
                return ['status' => PendingVoucherStatus::FAILED];
            }
            return null;
        });
        $paymentReturn = new PaymentReturn($db);

        $status = $paymentReturn->legacyClaimStatus($checkoutId);
        self::assertSame('failed', $status['kind'] ?? null);
        $recoveryId = (string) ($status['recovery_id'] ?? '');
        $result = $paymentReturn->legacyRecovery($recoveryId);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $recoveryId);
        self::assertNotSame($checkoutId, $recoveryId, 'recovery proof 必须与 checkout proof 分离');
        self::assertSame([
            'kind' => 'needs_manual_review',
            'order_number' => self::ORDER,
        ], $result);
        self::assertStringNotContainsString('phone', implode(' ', array_keys($result)));
        self::assertStringNotContainsString('voucher', implode(' ', array_keys($result)));

        $_SESSION = [];
        self::assertSame(['kind' => 'denied'], $paymentReturn->legacyRecovery($recoveryId));
    }

    public function testLegacyFailureRecoverySurvivesExpiredCheckoutProof(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(self::ORDER, '13800008888', 138.0, 'standard', []);
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_voucher') !== false) {
                return null;
            }
            if (strpos($sql, 'FROM wx_pending_vouchers') !== false) {
                return ['status' => PendingVoucherStatus::FAILED];
            }
            return null;
        });
        $paymentReturn = new PaymentReturn($db);

        $recoveryId = $paymentReturn->issueLegacyFailureRecoverySeed($checkoutId);
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - 1;
        $_SESSION['wxc_checkout_agreements'][self::ORDER]['expires_at'] = time() - 1;

        self::assertSame([
            'kind' => 'failed',
            'recovery_id' => $recoveryId,
        ], $paymentReturn->legacyClaimStatus('', $recoveryId));
        self::assertSame([
            'kind' => 'needs_manual_review',
            'order_number' => self::ORDER,
        ], $paymentReturn->legacyRecovery($recoveryId));
        self::assertSame('', CheckoutGuard::getPhone(self::ORDER));
    }

    public function testLegacyTerminalFailureRefreshesRecoveryProofFromTerminalTime(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(self::ORDER, '13800008888', 138.0, 'standard', []);
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_voucher') !== false) {
                return null;
            }
            if (strpos($sql, 'FROM wx_pending_vouchers') !== false) {
                return ['status' => PendingVoucherStatus::FAILED];
            }
            return null;
        });
        $paymentReturn = new PaymentReturn($db);
        $recoveryId = $paymentReturn->issueLegacyFailureRecoverySeed($checkoutId);
        $_SESSION['wxc_legacy_payment_recoveries'][$recoveryId]['expires_at'] = time() + 1;

        self::assertSame(['kind' => 'failed', 'recovery_id' => $recoveryId], $paymentReturn->legacyClaimStatus('', $recoveryId));
        $firstExpiry = (int) $_SESSION['wxc_legacy_payment_recoveries'][$recoveryId]['expires_at'];
        self::assertGreaterThan(time() + 7000, $firstExpiry);

        self::assertSame(['kind' => 'failed', 'recovery_id' => $recoveryId], $paymentReturn->legacyClaimStatus('', $recoveryId));
        self::assertSame($firstExpiry, (int) $_SESSION['wxc_legacy_payment_recoveries'][$recoveryId]['expires_at']);
    }

    public function testTerminalRecoveryOnlyAcceptsMatchedPaymentIntent(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(self::ORDER, '13800008888', 138.0, 'standard', []);
        $queries = [];
        $db = new class($queries) extends RecordingFakeDatabase {
            /** @var array<int,array{sql:string,params:array}> */
            public array $queries = [];

            public function getRow($sql, $params = [])
            {
                $this->queries[] = ['sql' => (string) $sql, 'params' => $params];
                if (strpos((string) $sql, 'FROM wx_payment_intents') !== false) {
                    return ['id' => 1];
                }
                if (strpos((string) $sql, 'FROM wx_pending_vouchers') !== false) {
                    return ['status' => PendingVoucherStatus::FAILED];
                }
                return null;
            }
        };

        $status = (new PaymentReturn($db))->legacyClaimStatus($checkoutId);
        self::assertSame('failed', $status['kind'] ?? null);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', (string) ($status['recovery_id'] ?? ''));
        $intentQuery = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'FROM wx_payment_intents') !== false) {
                $intentQuery = $query;
                break;
            }
        }
        self::assertNotNull($intentQuery);
        self::assertStringContainsString('status = ?', $intentQuery['sql']);
        self::assertSame([self::ORDER, PaymentIntentStatus::MATCHED], $intentQuery['params']);
    }

    public function testLegacyRecoveryHidesOrderNumberUntilTerminalFailure(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(self::ORDER, '13800008888', 138.0, 'standard', []);
        $paymentReturn = new PaymentReturn(new RecordingFakeDatabase(null));
        $recoveryId = $paymentReturn->issueLegacyFailureRecoverySeed($checkoutId);

        self::assertSame(['kind' => 'processing'], $paymentReturn->legacyRecovery($recoveryId));
    }

    public function testClaimIssuanceRejectsBlankOrMalformedOrder(): void
    {
        $db = new RecordingFakeDatabase(null);

        $blank = (new PaymentReturn($db))->issueClaim('', self::ORDER);
        $badOrder = (new PaymentReturn($db))->issueClaim('XCABC12345', 'not-an-order');

        self::assertSame(['kind' => 'error', 'status' => 400, 'message' => '参数无效'], $blank);
        self::assertSame(['kind' => 'error', 'status' => 400, 'message' => '参数无效'], $badOrder);
        self::assertSame([], $db->queries);
    }

    public function testClaimIssuanceRejectsOrderMismatchBeforeAnyWrite(): void
    {
        $db = new RecordingFakeDatabase([
            'voucher_code' => 'XCABC12345',
            'out_trade_no' => '20260808070000fedcba98',
            'user_openid' => null,
            'status' => VoucherStatus::PENDING,
        ]);

        $result = (new PaymentReturn($db))->issueClaim('XCABC12345', self::ORDER);

        self::assertSame('error', $result['kind']);
        self::assertSame(403, $result['status']);
        self::assertSame([], $db->updates);
    }

    public function testPaddedVoucherSubjectStillPassesOwnershipCheck(): void
    {
        // 卡券归属字段取库值后需 trim 再比对会话 openid
        $db = new RecordingFakeDatabase([
            'voucher_code' => 'XCABC12345',
            'out_trade_no' => self::ORDER,
            'user_openid' => ' oOWNER ',
            'status' => VoucherStatus::PENDING,
        ]);

        $result = (new PaymentReturn($db))->resolve('XCABC12345', self::ORDER, 'oOWNER');

        self::assertSame('redirect', $result['kind']);
        self::assertSame('/app/orders?status=pending_use', $result['location']);
    }

    public function testPendingVoucherWithOrderIdDoesNotEnterUsedVoucherLookup(): void
    {
        // status !== USED 时不得凭 order_id 跳转订单详情（&& 收紧为必须同时成立）
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_voucher') !== false) {
                return [
                    'voucher_code' => 'XCABC12345',
                    'out_trade_no' => PaymentReturnTest::ORDER,
                    'user_openid' => 'oOWNER',
                    'status' => VoucherStatus::PENDING,
                    'order_id' => 42,
                ];
            }
            return ['order_number' => '20260808070000fedcba98'];
        });

        $result = (new PaymentReturn($db))->resolve('XCABC12345', self::ORDER, 'oOWNER');

        self::assertSame('redirect', $result['kind']);
        self::assertSame('/app/orders?status=pending_use', $result['location']);
    }

    public function testLegacyRecoveryRejectsMalformedRecoveryId(): void
    {
        $result = (new PaymentReturn(new RecordingFakeDatabase(null)))->legacyRecovery('not-a-hex-id');

        self::assertSame(['kind' => 'denied'], $result);
    }

    public function testLegacyRecoveryRejectsHexIdWithPrefixOrSuffixJunk(): void
    {
        $inner = str_repeat('ab', 16);
        $_SESSION['wxc_legacy_payment_recoveries'][$inner] = [
            'order_number' => self::ORDER,
            'expires_at' => time() + 60,
        ];
        $db = new RecordingFakeDatabase(null);

        self::assertSame(['kind' => 'denied'], (new PaymentReturn($db))->legacyRecovery('x' . $inner));
        self::assertSame(['kind' => 'denied'], (new PaymentReturn($db))->legacyRecovery($inner . 'x'));
    }

    public function testLegacyRecoveryRejectsEntryExpiringAtCurrentSecond(): void
    {
        $recoveryId = str_repeat('a', 32);
        $_SESSION['wxc_legacy_payment_recoveries'][$recoveryId] = [
            'order_number' => self::ORDER,
            'expires_at' => time(),
        ];

        $result = (new PaymentReturn(new RecordingFakeDatabase(null)))->legacyRecovery($recoveryId);

        self::assertSame(['kind' => 'denied'], $result);
    }

    public function testLegacyClaimStatusDeniesExpiredRecoveryEntry(): void
    {
        $recoveryId = str_repeat('b', 32);
        $_SESSION['wxc_legacy_payment_recoveries'][$recoveryId] = [
            'order_number' => self::ORDER,
            'expires_at' => time() - 5,
        ];

        $result = (new PaymentReturn(new RecordingFakeDatabase(null)))->legacyClaimStatus('', $recoveryId);

        self::assertSame(['kind' => 'denied'], $result);
    }

    public function testLegacyClaimStatusTrimsStoredRecoveryOrderNumber(): void
    {
        $recoveryId = str_repeat('c', 32);
        $_SESSION['wxc_legacy_payment_recoveries'][$recoveryId] = [
            'order_number' => ' ' . self::ORDER . ' ',
            'expires_at' => time() + 600,
        ];

        $result = (new PaymentReturn(new RecordingFakeDatabase(null)))->legacyClaimStatus('', $recoveryId);

        self::assertSame('pending', $result['kind']);
    }

    public function testLegacyClaimStatusTrimsCheckoutSessionOrderNumber(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(self::ORDER, '13800008888', 138.0, 'standard', []);
        $_SESSION['wxc_checkout_entries'][$checkoutId]['order_number'] = ' ' . self::ORDER . ' ';

        $result = (new PaymentReturn(new RecordingFakeDatabase(null)))->legacyClaimStatus($checkoutId);

        self::assertSame('pending', $result['kind']);
    }

    public function testSeedRecoveryDoesNotRefreshTtlOrMarkTerminal(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(self::ORDER, '13800008888', 138.0, 'standard', []);
        $paymentReturn = new PaymentReturn(new RecordingFakeDatabase(null));

        $recoveryId = $paymentReturn->issueLegacyFailureRecoverySeed($checkoutId);
        $_SESSION['wxc_legacy_payment_recoveries'][$recoveryId]['expires_at'] = time() + 60;

        $again = $paymentReturn->issueLegacyFailureRecoverySeed($checkoutId);

        $entry = $_SESSION['wxc_legacy_payment_recoveries'][$recoveryId];
        self::assertSame($recoveryId, $again);
        self::assertSame(time() + 60, $entry['expires_at'], '非终态 seed 不得刷新 TTL');
        self::assertArrayNotHasKey('terminal_failure_seen_at', $entry, '非终态 seed 不得写入 terminal_failure_seen_at');
    }

    public function testIssueClaimTrimsVoucherCodeAndPersistsCheckoutPhone(): void
    {
        CheckoutGuard::issue(self::ORDER, '13800008888');
        $db = $this->claimFakeDb();

        $result = $this->withSingletonDb($db, static function () use ($db): array {
            return (new PaymentReturn($db))->issueClaim(' XCABC12345 ', self::ORDER);
        });

        self::assertSame('claim', $result['kind']);
        self::assertSame(200, $result['status']);
        self::assertIsString($result['claim_url']);
        self::assertStringContainsString('XCABC12345', $result['claim_url']);

        $phoneAttached = false;
        foreach ($db->updates as $update) {
            if (strpos($update['where'], 'user_phone') !== false) {
                $phoneAttached = true;
                self::assertSame('13800008888', $update['data']['user_phone']);
            }
        }
        self::assertTrue($phoneAttached, '领取成功需把 checkout 手机号补写到卡券');
    }

    public function testAnonymousClaimDeniesMismatchedOrderEvenWithPhoneProof(): void
    {
        // orderNumber 与凭证 out_trade_no 不一致时必须拒绝，不得仅凭另一订单的 phone proof 放行
        $otherOrder = '20260808070000fedcba98';
        CheckoutGuard::issue($otherOrder, '13800008888');
        $db = new RecordingFakeDatabase([
            'voucher_code' => 'XCABC12345',
            'out_trade_no' => self::ORDER,
            'user_openid' => null,
            'status' => VoucherStatus::PENDING,
        ]);

        $result = (new PaymentReturn($db))->resolve('XCABC12345', $otherOrder, '');

        self::assertSame('recovery', $result['kind']);
        self::assertSame('anonymous_proof_missing', $result['reason']);
    }

    public function testAnonymousClaimTokensAreScopedPerVoucherWithinOrder(): void
    {
        CheckoutGuard::issue(self::ORDER, '13800008888');
        $db = $this->claimFakeDb();

        [$first, $second] = $this->withSingletonDb($db, static function () use ($db): array {
            $paymentReturn = new PaymentReturn($db);
            $first = $paymentReturn->issueClaim('XCAAA11111', self::ORDER);
            CheckoutGuard::issue(self::ORDER, '13800008888'); // 每个凭证领取各需一次 phone proof
            $paymentReturn->issueClaim('XCBBB22222', self::ORDER);
            $second = $paymentReturn->issueClaim('XCAAA11111', self::ORDER);
            return [$first, $second];
        });

        self::assertSame('claim', $first['kind']);
        self::assertSame('claim', $second['kind']);
        self::assertSame($first['claim_url'], $second['claim_url'], '同订单另一凭证领取不得清空既有 token');
    }

    public function testLegacyClaimStatusDeniesMalformedCheckoutId(): void
    {
        $result = (new PaymentReturn(new RecordingFakeDatabase(null)))->legacyClaimStatus('not-a-checkout-id');

        self::assertSame(['kind' => 'denied'], $result);
    }

    public function testResolvePrefersVoucherCodeLookupWhenCodeAndOrderBothProvided(): void
    {
        // voucher_code 与 order_number 同时给出时必须按 voucher_code 查券；
        // 放宽为 || 会先走 out_trade_no 分支并改写 voucher_code。
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'WHERE voucher_code = ?') !== false) {
                return [
                    'voucher_code' => 'XCABC12345',
                    'out_trade_no' => PaymentReturnTest::ORDER,
                    'user_openid' => 'oOWNER',
                    'status' => VoucherStatus::PENDING,
                ];
            }
            return null;
        });

        $result = (new PaymentReturn($db))->resolve('XCABC12345', self::ORDER, 'oOWNER');

        self::assertSame('redirect', $result['kind']);
        self::assertSame('/app/orders?status=pending_use', $result['location']);
    }

    public function testZeroRecoveryTtlDeniesTerminalFailureSeed(): void
    {
        // payment.legacy_failure_recovery_ttl=0 表示禁用恢复入口；
        // <=0 放宽为 <0 会签出一个当即过期的 recoveryId（kind=failed 但立刻 denied）。
        $tmpConfig = sys_get_temp_dir() . '/wxc_cfg_' . bin2hex(random_bytes(4));
        mkdir($tmpConfig, 0775, true);
        file_put_contents(
            $tmpConfig . '/timeouts.php',
            '<?php return [\'payment.legacy_failure_recovery_ttl\' => 0, \'session.frontend_lifetime\' => 7200];'
        );
        ConfigLoader::init($tmpConfig);
        ConfigLoader::clear();

        try {
            $checkoutId = CheckoutGuard::issueCheckout(self::ORDER, '13800008888', 138.0, 'standard', []);
            $db = new RecordingFakeDatabase(static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                    return ['id' => 1];
                }
                if (strpos($sql, 'FROM wx_pending_vouchers') !== false) {
                    return ['status' => PendingVoucherStatus::FAILED];
                }
                return null;
            });

            $status = (new PaymentReturn($db))->legacyClaimStatus($checkoutId);

            self::assertSame(['kind' => 'denied'], $status, 'ttl=0 时不得签发 recovery 入口');
            self::assertSame(
                [],
                $_SESSION['wxc_legacy_payment_recoveries'] ?? [],
                'ttl=0 时不得写入恢复会话条目'
            );
        } finally {
            ConfigLoader::init(APP_ROOT . '/config');
            ConfigLoader::clear();
            unlink($tmpConfig . '/timeouts.php');
            rmdir($tmpConfig);
        }
    }

    public function testSeedRecoveryDoesNotRecycleEntryExpiringInCurrentSecond(): void
    {
        // 复用判定 > time() 放宽为 >= 会回收当秒即过期的条目，
        // 返回一个立即失效的 recoveryId；必须签发新 id。
        $checkoutId = CheckoutGuard::issueCheckout(self::ORDER, '13800008888', 138.0, 'standard', []);
        $paymentReturn = new PaymentReturn(new RecordingFakeDatabase(null));

        $expiringId = str_repeat('d', 32);
        $_SESSION['wxc_legacy_payment_recoveries'][$expiringId] = [
            'order_number' => self::ORDER,
            'expires_at' => time(),
        ];

        $again = $paymentReturn->issueLegacyFailureRecoverySeed($checkoutId);

        self::assertNotSame($expiringId, $again, '当秒过期条目不得被复用');
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $again);
    }

    private function claimFakeDb(): RecordingFakeDatabase
    {
        $db = new RecordingFakeDatabase(null);
        $db->setRowProvider(static function (string $sql, array $params) use ($db): ?array {
            if (strpos($sql, 'SELECT voucher_code, user_openid, out_trade_no, claim_token_hash, status, expire_time') !== false) {
                $code = (string) ($params[0] ?? '');
                if ($code !== 'XCABC12345' && $code !== 'XCAAA11111' && $code !== 'XCBBB22222') {
                    return null;
                }
                return [
                    'voucher_code' => $code,
                    'user_openid' => null,
                    'out_trade_no' => PaymentReturnTest::ORDER,
                    'claim_token_hash' => '',
                    'status' => VoucherStatus::PENDING,
                ];
            }
            if (strpos($sql, 'SELECT claim_token_hash FROM wx_voucher') !== false) {
                $code = (string) ($params[0] ?? '');
                foreach ($db->updates as $update) {
                    if (isset($update['data']['claim_token_hash']) && ($update['params'][0] ?? '') === $code) {
                        return ['claim_token_hash' => $update['data']['claim_token_hash']];
                    }
                }
                return null;
            }
            return null;
        });
        return $db;
    }

    /** @return mixed */
    private function withSingletonDb(RecordingFakeDatabase $fake, callable $run)
    {
        $prop = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        $previous = $prop->getValue();
        $prop->setValue(null, $fake);
        try {
            return $run();
        } finally {
            $prop->setValue(null, $previous);
        }
    }
}
