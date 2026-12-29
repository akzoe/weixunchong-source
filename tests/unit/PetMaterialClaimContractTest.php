<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once __DIR__ . '/support/checkout_window_lookup.php';
require_once APP_ROOT . '/core/modules/PetMaterialClaim/PetMaterialClaim.php';

final class PetMaterialClaimContractTest extends TestCase
{
    public function testRequestOtpWritesBoundCandidateOnlyAfterPaidAnonymousDeliveryMatches(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            return null;
        });
        $db->nextInsertId = 22;
        $sent = [];
        $claim = new PetMaterialClaim($db, static function (string $phone, string $otp) use (&$sent): array {
            $sent = [$phone, $otp];
            return ['skipped' => false, 'success' => true];
        }, 'test-claim-secret');

        $result = $claim->requestOtp(
            '20260810120000abcdef12',
            '13800138000',
            'openid-current',
            'session-current',
            '127.0.0.1'
        );

        self::assertSame(['kind' => 'otp_sent'], $result);
        self::assertSame('13800138000', $sent[0]);
        self::assertMatchesRegularExpression('/^\d{6}$/', $sent[1]);
        $candidateInsert = $this->firstInsertFor($db, 'wx_pet_delivery_binding_candidates');
        self::assertNotNull($candidateInsert);
        $candidate = $candidateInsert['data'];
        self::assertNull($candidate['sent_at']);
        self::assertSame(71, $candidate['delivery_id']);
        self::assertSame('managed_delivery_claim', $candidate['purpose']);
        self::assertSame(64, strlen((string) $candidate['otp_hash']));
        self::assertSame(64, strlen((string) $candidate['candidate_openid_hash']));
        self::assertSame(64, strlen((string) $candidate['token_hash']));
        self::assertSame(64, strlen((string) $candidate['session_hash']));
        self::assertSame(64, strlen((string) $candidate['request_ip_hash']));
        self::assertArrayNotHasKey('phone', $candidate);
        self::assertArrayNotHasKey('openid', $candidate);
        self::assertArrayNotHasKey('otp', $candidate);
    }

    public function testUnconfiguredOtpTemplateInvalidatesCandidateAndReportsUnavailableSms(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            return null;
        });
        $db->nextInsertId = 22;
        $claim = new PetMaterialClaim($db, static function (): array {
            return ['skipped' => false, 'success' => false, 'reason' => 'template_not_configured'];
        }, 'test-claim-secret');

        self::assertSame(['kind' => 'sms_unavailable'], $claim->requestOtp(
            '20260810120000abcdef12',
            '13800138000',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        $candidateInserts = array_values(array_filter(
            $db->inserts,
            static function (array $insert): bool {
                return $insert['table'] === 'wx_pet_delivery_binding_candidates';
            }
        ));
        self::assertCount(1, $candidateInserts);
        $invalidations = array_values(array_filter(
            $db->updates,
            static function (array $update): bool {
                return $update['table'] === 'wx_pet_delivery_binding_candidates'
                    && array_key_exists('invalidated_at', $update['data']);
            }
        ));
        self::assertCount(2, $invalidations, '模板未配置时，候选不得成为可用验证码。');
    }

    public function testCheckoutBoundRequestDerivesPrivateFactsWithoutBrowserOrderOrPhone(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef12',
            '13800138000',
            99.0,
            'standard'
        );
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            return null;
        });
        $db->nextInsertId = 22;
        $sent = [];
        $claim = new PetMaterialClaim($db, static function (string $phone) use (&$sent): array {
            $sent[] = $phone;
            return ['success' => true];
        }, 'test-claim-secret');

        self::assertSame(['kind' => 'otp_sent'], $claim->requestOtpFromCheckout(
            $checkoutId,
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertSame(['13800138000'], $sent);
        self::assertSame([
            '20260810120000abcdef12',
            '13800138000',
            PetMaterialDelivery::GENERATING,
            PetMaterialDelivery::READY_PRIVATE,
            PetMaterialDelivery::GENERATION_FAILED,
            PetMaterialDelivery::PUBLIC,
            PetMaterialDelivery::CONTACT_HIDDEN,
            PetMaterialDelivery::RECOVERED,
            PetMaterialDelivery::CLOSED,
            PetMaterialDelivery::EXPIRED,
        ], $db->queries[1]['params']);
        self::assertArrayNotHasKey('phone', $db->inserts[0]['data']);
        self::assertArrayNotHasKey('out_trade_no', $db->inserts[0]['data']);
    }

    public function testRecoveryProofReentersOtpAfterCheckoutProofExpires(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef14',
            '13800138002',
            99.0,
            'standard'
        );
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 73, 'owner_openid' => null];
            }
            return null;
        });
        $db->nextInsertId = 23;
        $claim = new PetMaterialClaim($db, static function (): array {
            return ['success' => true];
        }, 'test-claim-secret');

        $recoveryId = $claim->issueRecoveryFromCheckout($checkoutId);
        $_SESSION['wxc_checkout_entries'][$checkoutId]['expires_at'] = time() - 1;
        $_SESSION['wxc_checkout_entries'][$checkoutId]['managed_claim_expires_at'] = time() - 1;

        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $recoveryId);
        self::assertNotSame($checkoutId, $recoveryId);
        self::assertSame(['kind' => 'otp_sent'], $claim->requestOtpFromRecovery(
            $recoveryId,
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        $deliveryQuery = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'FROM wx_pet_deliveries') !== false) {
                $deliveryQuery = $query;
                break;
            }
        }
        self::assertNotNull($deliveryQuery);
        self::assertSame([
            '20260810120000abcdef14',
            '13800138002',
            PetMaterialDelivery::GENERATING,
            PetMaterialDelivery::READY_PRIVATE,
            PetMaterialDelivery::GENERATION_FAILED,
            PetMaterialDelivery::PUBLIC,
            PetMaterialDelivery::CONTACT_HIDDEN,
            PetMaterialDelivery::RECOVERED,
            PetMaterialDelivery::CLOSED,
            PetMaterialDelivery::EXPIRED,
        ], $deliveryQuery['params']);
        self::assertStringNotContainsString('13800138002', $recoveryId);
    }

    public function testCurrentSessionCanResumeItsActiveRecoveryProofWithoutSuccessPageUrl(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef19',
            '13800138007',
            99.0,
            'standard'
        );
        $_SESSION['wxc_managed_delivery_claim_recoveries'] = [];
        $claim = new PetMaterialClaim(new RecordingFakeDatabase(), null, 'test-claim-secret');
        $recoveryId = $claim->issueRecoveryFromCheckout($checkoutId);

        self::assertSame($recoveryId, $claim->activeRecoveryId());
        $_SESSION['wxc_managed_delivery_claim_recoveries'][$recoveryId]['expires_at'] = time() - 1;
        self::assertSame('', $claim->activeRecoveryId());
    }

    public function testRecoveryProofRejectsCrossSessionExpiredAndForgedUse(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef15',
            '13800138003',
            99.0,
            'standard'
        );
        $claim = new PetMaterialClaim(new RecordingFakeDatabase(), static function (): array {
            return ['success' => true];
        }, 'test-claim-secret');
        $recoveryId = $claim->issueRecoveryFromCheckout($checkoutId);

        $_SESSION = [];
        self::assertSame(['kind' => 'unavailable'], $claim->requestOtpFromRecovery(
            $recoveryId,
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertSame(['kind' => 'unavailable'], $claim->requestOtpFromRecovery(
            str_repeat('a', 32),
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));

        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef16',
            '13800138004',
            99.0,
            'standard'
        );
        $recoveryId = $claim->issueRecoveryFromCheckout($checkoutId);
        $_SESSION['wxc_managed_delivery_claim_recoveries'][$recoveryId]['expires_at'] = time() - 1;
        self::assertSame(['kind' => 'unavailable'], $claim->requestOtpFromRecovery(
            $recoveryId,
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
    }

    public function testRecoveryClaimConsumesOnlyRecoveryProofAfterOwnerCas(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef17',
            '13800138005',
            99.0,
            'standard'
        );
        $facts = [
            'out_trade_no' => '20260810120000abcdef17',
            'phone' => '13800138005',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];
        $otpHash = hash_hmac('sha256', implode('|', [
            'managed_delivery_claim', 74, $facts['out_trade_no'], $facts['phone'],
            $facts['openid'], $facts['session_id'], '123456',
        ]), 'test-claim-secret');
        $sessionHash = hash_hmac('sha256', 'session-current', 'test-claim-secret');
        $openidHash = hash_hmac('sha256', 'openid-current', 'test-claim-secret');
        $ipHash = hash_hmac('sha256', '127.0.0.1', 'test-claim-secret');
        $db = new RecordingFakeDatabase(static function (string $sql) use ($otpHash, $sessionHash, $openidHash, $ipHash): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 74, 'owner_openid' => null];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_binding_candidates') !== false) {
                return [
                    'id' => 24, 'otp_hash' => $otpHash, 'attempt_count' => 0,
                    'sent_at' => date('Y-m-d H:i:s'), 'expires_at' => date('Y-m-d H:i:s', time() + 600),
                    'consumed_at' => null, 'invalidated_at' => null,
                    'session_hash' => $sessionHash, 'candidate_openid_hash' => $openidHash,
                    'request_ip_hash' => $ipHash,
                ];
            }
            return null;
        });
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');
        $recoveryId = $claim->issueRecoveryFromCheckout($checkoutId);
        $otherCheckout = CheckoutGuard::issueCheckout(
            '20260810120000abcdef18',
            '13800138006',
            99.0,
            'standard'
        );

        self::assertSame(['kind' => 'claimed'], $claim->claimFromRecovery(
            $recoveryId, '123456', 'openid-current', 'session-current', '127.0.0.1'
        ));
        self::assertArrayNotHasKey($recoveryId, $_SESSION['wxc_managed_delivery_claim_recoveries']);
        self::assertIsArray(wxc_test_live_checkout_row($checkoutId));
        self::assertIsArray(wxc_test_live_checkout_row($otherCheckout));
    }

    public function testRecoveryClaimRejectsWrongWechatSubjectBeforeOwnerWrite(): void
    {
        $this->assertRecoveryClaimRejectsChangedFact('openid-other', 'session-owner', '127.0.0.1');
        $this->assertRecoveryClaimRejectsChangedFact('openid-owner', 'session-other', '127.0.0.1');
        $this->assertRecoveryClaimRejectsChangedFact('openid-owner', 'session-owner', '127.0.0.2');
    }

    private function assertRecoveryClaimRejectsChangedFact(string $openid, string $sessionId, string $requestIp): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef20',
            '13800138008',
            99.0,
            'standard'
        );
        $expectedFacts = [
            'out_trade_no' => '20260810120000abcdef20',
            'phone' => '13800138008',
            'openid' => 'openid-owner',
            'session_id' => 'session-owner',
            'request_ip' => '127.0.0.1',
        ];
        $db = new RecordingFakeDatabase(static function (string $sql) use ($expectedFacts): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 75, 'owner_openid' => null];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_binding_candidates') !== false) {
                return [
                    'id' => 25,
                    'otp_hash' => hash_hmac('sha256', implode('|', [
                        'managed_delivery_claim', 75, $expectedFacts['out_trade_no'], $expectedFacts['phone'],
                        $expectedFacts['openid'], $expectedFacts['session_id'], '123456',
                    ]), 'test-claim-secret'),
                    'attempt_count' => 0,
                    'sent_at' => date('Y-m-d H:i:s'),
                    'expires_at' => date('Y-m-d H:i:s', time() + 600),
                    'consumed_at' => null,
                    'invalidated_at' => null,
                    'session_hash' => hash_hmac('sha256', $expectedFacts['session_id'], 'test-claim-secret'),
                    'candidate_openid_hash' => hash_hmac('sha256', $expectedFacts['openid'], 'test-claim-secret'),
                    'request_ip_hash' => hash_hmac('sha256', $expectedFacts['request_ip'], 'test-claim-secret'),
                ];
            }
            return null;
        });
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');
        $recoveryId = $claim->issueRecoveryFromCheckout($checkoutId);

        self::assertSame(['kind' => 'unavailable'], $claim->claimFromRecovery(
            $recoveryId,
            '123456',
            $openid,
            $sessionId,
            $requestIp
        ));
        self::assertNotContains('update:wx_pet_deliveries', $db->calls);
    }

    public function testCheckoutBoundRequestKeepsServerFactsForOtpCompletionAfterCheckoutExpiry(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef13',
            '13800138001',
            99.0,
            'standard'
        );
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 72, 'owner_openid' => null];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_binding_candidates') !== false) {
                if (strpos($sql, 'sent_at >=') !== false) {
                    return null;
                }
                return [
                    'id' => 22,
                    'otp_hash' => str_repeat('a', 64),
                    'attempt_count' => 0,
                    'sent_at' => date('Y-m-d H:i:s'),
                    'expires_at' => date('Y-m-d H:i:s', time() + 600),
                    'consumed_at' => null,
                    'invalidated_at' => null,
                    'session_hash' => str_repeat('b', 64),
                    'candidate_openid_hash' => str_repeat('c', 64),
                    'request_ip_hash' => str_repeat('d', 64),
                ];
            }
            return null;
        });
        $claim = new PetMaterialClaim($db, static function (): array {
            return ['success' => true];
        }, 'test-claim-secret');

        self::assertSame(['kind' => 'otp_sent'], $claim->requestOtpFromCheckout(
            $checkoutId,
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        unset($_SESSION['wxc_checkout_entries'][$checkoutId]);
        self::assertSame(['kind' => 'unavailable'], $claim->claimFromCheckout(
            $checkoutId,
            '123456',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertNotEmpty($_SESSION['wxc_managed_delivery_claim_facts'][$checkoutId] ?? null);

        $paddedCheckout = bin2hex(random_bytes(16));
        $_SESSION['wxc_checkout_entries'][$paddedCheckout] = [
            'order_number' => ' 20260810120000abcdef13 ',
            'phone' => ' 13800138001 ',
            'expires_at' => time() + 600,
            'status_check_expires_at' => time() + 600,
            'managed_claim_expires_at' => time() + 600,
        ];
        self::assertSame(['kind' => 'otp_sent'], $claim->requestOtpFromCheckout(
            $paddedCheckout,
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        $remembered = $_SESSION['wxc_managed_delivery_claim_facts'][$paddedCheckout] ?? null;
        self::assertSame('20260810120000abcdef13', (string) ($remembered['order_number'] ?? ''));
        self::assertSame('13800138001', (string) ($remembered['phone'] ?? ''));
    }

    public function testRequestOtpRefusesUnavailableDeliveryWithoutSendingOrWriting(): void
    {
        $db = new RecordingFakeDatabase(null);
        $sent = false;
        $claim = new PetMaterialClaim($db, static function () use (&$sent): array {
            $sent = true;
            return ['skipped' => false, 'success' => true];
        }, 'test-claim-secret');

        self::assertSame(['kind' => 'unavailable'], $claim->requestOtp(
            '20260810120000abcdef12',
            '13800138000',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertFalse($sent);
        self::assertSame([], $db->inserts);
    }

    public function testRefundedDeliveryCannotIssueOrUseClaimRecovery(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef20',
            '13800138008',
            99.0,
            'standard'
        );
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return null;
            }
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            return null;
        });
        $sent = false;
        $claim = new PetMaterialClaim($db, static function () use (&$sent): array {
            $sent = true;
            return ['success' => true];
        }, 'test-claim-secret');

        self::assertSame('', $claim->issueRecoveryFromCheckout($checkoutId));
        self::assertSame(['kind' => 'unavailable'], $claim->requestOtp(
            '20260810120000abcdef20',
            '13800138008',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertFalse($sent);
        self::assertSame([], $db->inserts);
    }

    public function testFailedSmsInvalidatesCandidateAndNeverMakesOtpUsable(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            return null;
        });
        $db->nextInsertId = 22;
        $claim = new PetMaterialClaim($db, static function (): array {
            return ['skipped' => true, 'reason' => 'sms_disabled'];
        }, 'test-claim-secret');

        self::assertSame(['kind' => 'unavailable'], $claim->requestOtp(
            '20260810120000abcdef12',
            '13800138000',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertNotEmpty($db->inserts);
        self::assertNotNull($this->firstInsertFor($db, 'wx_pet_delivery_binding_candidates'));
        self::assertNotEmpty($db->updates);
        self::assertSame('wx_pet_delivery_binding_candidates', $db->updates[count($db->updates) - 1]['table']);
        self::assertArrayHasKey('invalidated_at', $db->updates[count($db->updates) - 1]['data']);
        self::assertSame([22], $db->updates[count($db->updates) - 1]['params']);
    }

    public function testUnconfiguredClaimTemplateInvalidatesCandidateAndReturnsSmsUnavailable(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            return null;
        });
        $db->nextInsertId = 23;
        $claim = new PetMaterialClaim($db, static function (): array {
            return ['skipped' => false, 'success' => false, 'reason' => 'template_not_configured'];
        }, 'test-claim-secret');

        self::assertSame(['kind' => 'sms_unavailable'], $claim->requestOtp(
            '20260810120000abcdef12',
            '13800138000',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertSame('wx_pet_delivery_binding_candidates', $db->updates[count($db->updates) - 1]['table']);
        self::assertArrayHasKey('invalidated_at', $db->updates[count($db->updates) - 1]['data']);

        $stringableReason = new class {
            public function __toString(): string
            {
                return 'template_not_configured';
            }
        };
        $db2 = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            return null;
        });
        $claim2 = new PetMaterialClaim($db2, static function () use ($stringableReason): array {
            return ['success' => false, 'reason' => $stringableReason];
        }, 'test-claim-secret');
        self::assertSame(['kind' => 'sms_unavailable'], $claim2->requestOtp(
            '20260810120000abcdef12',
            '13800138000',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
    }

    public function testClaimBindsOnlyCurrentWechatIdentityAndConsumesOtpOnce(): void
    {
        $db = new RecordingFakeDatabase();
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');
        $facts = [
            'out_trade_no' => '20260810120000abcdef12',
            'phone' => '13800138000',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];
        $otpHash = hash_hmac('sha256', implode('|', [
            'managed_delivery_claim', 71, $facts['out_trade_no'], $facts['phone'],
            $facts['openid'], $facts['session_id'], '123456',
        ]), 'test-claim-secret');
        $sessionHash = hash_hmac('sha256', 'session-current', 'test-claim-secret');
        $openidHash = hash_hmac('sha256', 'openid-current', 'test-claim-secret');
        $ipHash = hash_hmac('sha256', '127.0.0.1', 'test-claim-secret');
        $db->setRowProvider(static function (string $sql) use ($otpHash, $sessionHash, $openidHash, $ipHash): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_binding_candidates') !== false) {
                if (strpos($sql, 'sent_at >=') !== false) {
                    return null;
                }
                return [
                    'id' => 22,
                    'otp_hash' => $otpHash,
                    'attempt_count' => 0,
                    'sent_at' => date('Y-m-d H:i:s'),
                    'expires_at' => date('Y-m-d H:i:s', time() + 600),
                    'consumed_at' => null,
                    'invalidated_at' => null,
                    'session_hash' => $sessionHash,
                    'candidate_openid_hash' => $openidHash,
                    'request_ip_hash' => $ipHash,
                ];
            }
            return null;
        });

        self::assertSame(['kind' => 'claimed'], $claim->claim(
            $facts['out_trade_no'], $facts['phone'], '123456', $facts['openid'], $facts['session_id'], $facts['request_ip']
        ));
        self::assertSame('wx_pet_deliveries', $db->updates[0]['table']);
        self::assertSame(['owner_openid' => 'openid-current'], $db->updates[0]['data']);
        self::assertSame('id = ? AND owner_openid IS NULL', $db->updates[0]['where']);
        self::assertSame('wx_pet_delivery_binding_candidates', $db->updates[1]['table']);
        self::assertArrayHasKey('consumed_at', $db->updates[1]['data']);
        self::assertSame('commit', $db->calls[count($db->calls) - 1]);
    }

    public function testBadOtpRecordsFailureWithoutBindingOwner(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_binding_candidates') !== false) {
                if (strpos($sql, 'sent_at >=') !== false) {
                    return null;
                }
                return [
                    'id' => 22,
                    'otp_hash' => str_repeat('a', 64),
                    'attempt_count' => 0,
                    'sent_at' => date('Y-m-d H:i:s'),
                    'expires_at' => date('Y-m-d H:i:s', time() + 600),
                    'consumed_at' => null,
                    'invalidated_at' => null,
                    'session_hash' => str_repeat('b', 64),
                    'candidate_openid_hash' => str_repeat('c', 64),
                    'request_ip_hash' => str_repeat('d', 64),
                ];
            }
            return null;
        });
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');

        self::assertSame(['kind' => 'unavailable'], $claim->claim(
            '20260810120000abcdef12', '13800138000', '123456', 'openid-current', 'session-current', '127.0.0.1'
        ));
        self::assertCount(1, $db->updates);
        self::assertSame('wx_pet_delivery_binding_candidates', $db->updates[0]['table']);
        self::assertArrayHasKey('attempt_count', $db->updates[0]['data']);

        $nullIdDb = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_binding_candidates') !== false) {
                if (strpos($sql, 'sent_at >=') !== false) {
                    return null;
                }
                return [
                    'id' => null,
                    'otp_hash' => str_repeat('a', 64),
                    'attempt_count' => 0,
                    'sent_at' => date('Y-m-d H:i:s'),
                    'expires_at' => date('Y-m-d H:i:s', time() + 600),
                    'consumed_at' => null,
                    'invalidated_at' => null,
                    'session_hash' => str_repeat('b', 64),
                    'candidate_openid_hash' => str_repeat('c', 64),
                    'request_ip_hash' => str_repeat('d', 64),
                ];
            }
            return null;
        });
        self::assertSame(['kind' => 'unavailable'], (new PetMaterialClaim($nullIdDb, null, 'test-claim-secret'))->claim(
            '20260810120000abcdef12', '13800138000', '123456', 'openid-current', 'session-current', '127.0.0.1'
        ));
        self::assertSame([], $nullIdDb->updates, 'id-less candidate must not be written');
    }

    /** @return array{table:string,data:array}|null */
    private function firstInsertFor(RecordingFakeDatabase $db, string $table): ?array
    {
        foreach ($db->inserts as $insert) {
            if ($insert['table'] === $table) {
                return $insert;
            }
        }
        return null;
    }

    /* ---- mutation-gap coverage: recovery/checkout proof guards ---- */

    public function testBlankClaimSecretIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PetMaterialClaim(new RecordingFakeDatabase(), null, '   ');
    }

    public function testClaimFromCheckoutUsesLiveProofWithoutRememberedFacts(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef22',
            '13800138010',
            99.0,
            'standard'
        );
        $facts = [
            'out_trade_no' => '20260810120000abcdef22',
            'phone' => '13800138010',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];
        $db = new RecordingFakeDatabase(static function (string $sql) use ($facts): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 77, 'owner_openid' => null];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_binding_candidates') !== false) {
                return self::candidateRow(77, $facts, '123456');
            }
            return null;
        });
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');

        self::assertArrayNotHasKey($checkoutId, $_SESSION['wxc_managed_delivery_claim_facts'] ?? []);
        self::assertSame(['kind' => 'claimed'], $claim->claimFromCheckout(
            $checkoutId,
            '123456',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertNull(wxc_test_live_checkout_row($checkoutId));
    }

    public function testClaimFromCheckoutForgetsRememberedFactsOnlyAfterOwnerBound(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef23',
            '13800138011',
            99.0,
            'standard'
        );
        $sentOtp = null;
        $facts = [
            'out_trade_no' => '20260810120000abcdef23',
            'phone' => '13800138011',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];
        $db = new RecordingFakeDatabase(static function (string $sql) use (&$sentOtp, $facts): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 78, 'owner_openid' => null];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_binding_candidates') !== false) {
                if (strpos($sql, 'sent_at >=') !== false) {
                    return null;
                }
                return self::candidateRow(78, $facts, (string) $sentOtp);
            }
            return null;
        });
        $db->nextInsertId = 22;
        $claim = new PetMaterialClaim($db, static function (string $phone, string $otp) use (&$sentOtp): array {
            $sentOtp = $otp;
            return ['success' => true];
        }, 'test-claim-secret');

        self::assertSame(['kind' => 'otp_sent'], $claim->requestOtpFromCheckout(
            $checkoutId,
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertNotEmpty($_SESSION['wxc_managed_delivery_claim_facts'][$checkoutId] ?? null);
        self::assertSame(['kind' => 'claimed'], $claim->claimFromCheckout(
            $checkoutId,
            (string) $sentOtp,
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertArrayNotHasKey($checkoutId, $_SESSION['wxc_managed_delivery_claim_facts']);
        self::assertNull(wxc_test_live_checkout_row($checkoutId));
    }

    public function testClaimFromCheckoutSurvivesCheckoutExpiryThroughRememberedFacts(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef24',
            '13800138012',
            99.0,
            'standard'
        );
        $sentOtp = null;
        $facts = [
            'out_trade_no' => '20260810120000abcdef24',
            'phone' => '13800138012',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];
        $db = new RecordingFakeDatabase(static function (string $sql) use (&$sentOtp, $facts): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 79, 'owner_openid' => null];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_binding_candidates') !== false) {
                if (strpos($sql, 'sent_at >=') !== false) {
                    return null;
                }
                return self::candidateRow(79, $facts, (string) $sentOtp);
            }
            return null;
        });
        $db->nextInsertId = 22;
        $claim = new PetMaterialClaim($db, static function (string $phone, string $otp) use (&$sentOtp): array {
            $sentOtp = $otp;
            return ['success' => true];
        }, 'test-claim-secret');

        self::assertSame(['kind' => 'otp_sent'], $claim->requestOtpFromCheckout(
            $checkoutId,
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        unset($_SESSION['wxc_checkout_entries'][$checkoutId]);
        self::assertSame(['kind' => 'claimed'], $claim->claimFromCheckout(
            $checkoutId,
            (string) $sentOtp,
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
    }

    public function testRememberedCheckoutFactsWithUnusableExpiryAreForgotten(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef25',
            '13800138013',
            99.0,
            'standard'
        );
        unset($_SESSION['wxc_checkout_entries'][$checkoutId]);
        $_SESSION['wxc_managed_delivery_claim_facts'][$checkoutId] = [
            'order_number' => '20260810120000abcdef25',
            'phone' => '13800138013',
            'expires_at' => 'not-a-timestamp',
        ];
        $claim = new PetMaterialClaim(new RecordingFakeDatabase(), null, 'test-claim-secret');

        self::assertSame(['kind' => 'unavailable'], $claim->claimFromCheckout(
            $checkoutId,
            '123456',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertArrayNotHasKey($checkoutId, $_SESSION['wxc_managed_delivery_claim_facts']);
    }

    public function testIssueRecoveryRequiresNormalizedCheckoutFactsAndStoresProofMeta(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            return strpos($sql, 'FROM wx_pet_deliveries') !== false ? ['id' => 71] : null;
        });
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');

        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef26',
            '13800138014',
            99.0,
            'standard'
        );
        $recoveryId = $claim->issueRecoveryFromCheckout($checkoutId);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $recoveryId);
        $stored = $_SESSION['wxc_managed_delivery_claim_recoveries'][$recoveryId] ?? null;
        self::assertIsArray($stored);
        self::assertIsInt($stored['issued_at']);
        self::assertGreaterThan(time() - 5, $stored['issued_at']);
        self::assertGreaterThan(time(), (int) $stored['expires_at']);
        self::assertSame($stored['issued_at'] + 3600, $stored['expires_at'], 'recovery TTL must stay the configured default');

        $paddedOrder = bin2hex(random_bytes(16));
        $_SESSION['wxc_checkout_entries'][$paddedOrder] = [
            'order_number' => ' 20260810120000abcdef27 ',
            'phone' => '13800138015',
            'expires_at' => time() + 600,
            'status_check_expires_at' => time() + 600,
            'managed_claim_expires_at' => time() + 600,
        ];
        self::assertNotSame('', $claim->issueRecoveryFromCheckout($paddedOrder));
        $claimableQuery = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'FROM wx_pet_deliveries') !== false) {
                $claimableQuery = $query;
            }
        }
        self::assertNotNull($claimableQuery);
        self::assertStringStartsWith('SELECT id FROM wx_pet_deliveries', $claimableQuery['sql']);
        self::assertStringContainsString('AND owner_openid IS NULL AND status IN (', $claimableQuery['sql']);

        $paddedPhone = bin2hex(random_bytes(16));
        $_SESSION['wxc_checkout_entries'][$paddedPhone] = [
            'order_number' => '20260810120000abcdef27',
            'phone' => ' 13800138015 ',
            'expires_at' => time() + 600,
            'status_check_expires_at' => time() + 600,
            'managed_claim_expires_at' => time() + 600,
        ];
        self::assertNotSame('', $claim->issueRecoveryFromCheckout($paddedPhone));

        $badOrder = bin2hex(random_bytes(16));
        $_SESSION['wxc_checkout_entries'][$badOrder] = [
            'order_number' => 'not-an-order',
            'phone' => '13800138015',
            'expires_at' => time() + 600,
            'status_check_expires_at' => time() + 600,
            'managed_claim_expires_at' => time() + 600,
        ];
        self::assertSame('', $claim->issueRecoveryFromCheckout($badOrder));
    }

    public function testClaimableCheckRequiresUsableDeliveryId(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            return strpos($sql, 'FROM wx_pet_deliveries') !== false ? ['owner_openid' => null] : null;
        });
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef28',
            '13800138016',
            99.0,
            'standard'
        );

        self::assertSame('', $claim->issueRecoveryFromCheckout($checkoutId));
        self::assertEmpty($_SESSION['wxc_managed_delivery_claim_recoveries'][$checkoutId] ?? null);
        foreach ($_SESSION['wxc_managed_delivery_claim_recoveries'] ?? [] as $id => $facts) {
            self::assertNotSame('20260810120000abcdef28', (string) ($facts['order_number'] ?? ''));
        }

        $nonNumericIdDb = new RecordingFakeDatabase(static function (string $sql): ?array {
            return strpos($sql, 'FROM wx_pet_deliveries') !== false
                ? ['id' => 'x', 'owner_openid' => null]
                : null;
        });
        $claim2 = new PetMaterialClaim($nonNumericIdDb, null, 'test-claim-secret');
        self::assertSame('', $claim2->issueRecoveryFromCheckout($checkoutId));
    }

    public function testRecoveryRequestHonorsProofShapeAndExpiry(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            return null;
        });
        $db->nextInsertId = 22;
        $claim = new PetMaterialClaim($db, static function (): array {
            return ['success' => true];
        }, 'test-claim-secret');
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef29',
            '13800138017',
            99.0,
            'standard'
        );
        $recoveryId = $claim->issueRecoveryFromCheckout($checkoutId);
        self::assertNotSame('', $recoveryId);

        self::assertSame(['kind' => 'otp_sent'], $claim->requestOtpFromRecovery(
            '  ' . $recoveryId . '  ',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertSame(['kind' => 'unavailable'], $claim->requestOtpFromRecovery(
            'zz' . $recoveryId,
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertSame(['kind' => 'unavailable'], $claim->requestOtpFromRecovery(
            $recoveryId . 'zz',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));

        $expired = bin2hex(random_bytes(16));
        $_SESSION['wxc_managed_delivery_claim_recoveries'][$expired] = [
            'order_number' => '20260810120000abcdef29',
            'phone' => '13800138017',
            'issued_at' => time() - 10,
            'expires_at' => time() - 1,
        ];
        self::assertSame(['kind' => 'unavailable'], $claim->requestOtpFromRecovery(
            $expired,
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertArrayNotHasKey($expired, $_SESSION['wxc_managed_delivery_claim_recoveries']);

        $garbage = bin2hex(random_bytes(16));
        $_SESSION['wxc_managed_delivery_claim_recoveries'][$garbage] = [
            'order_number' => '20260810120000abcdef29',
            'phone' => '13800138017',
            'issued_at' => time() - 10,
            'expires_at' => 'not-a-timestamp',
        ];
        self::assertSame(['kind' => 'unavailable'], $claim->requestOtpFromRecovery(
            $garbage,
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
    }

    public function testClaimFromRecoveryConsumesExactProofKey(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef30',
            '13800138018',
            99.0,
            'standard'
        );
        $facts = [
            'out_trade_no' => '20260810120000abcdef30',
            'phone' => '13800138018',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];
        $db = new RecordingFakeDatabase(static function (string $sql) use ($facts): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 80, 'owner_openid' => null];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_binding_candidates') !== false) {
                return self::candidateRow(80, $facts, '123456');
            }
            return null;
        });
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');
        $recoveryId = $claim->issueRecoveryFromCheckout($checkoutId);
        self::assertNotSame('', $recoveryId);

        self::assertSame(['kind' => 'claimed'], $claim->claimFromRecovery(
            ' ' . $recoveryId . ' ',
            '123456',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertArrayNotHasKey($recoveryId, $_SESSION['wxc_managed_delivery_claim_recoveries']);
    }

    public function testActiveRecoveryIdSkipsMalformedEntriesAndTracksNewest(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            return strpos($sql, 'FROM wx_pet_deliveries') !== false ? ['id' => 71] : null;
        });
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef31',
            '13800138019',
            99.0,
            'standard'
        );
        $recoveryId = $claim->issueRecoveryFromCheckout($checkoutId);
        self::assertNotSame('', $recoveryId);
        $validFacts = static function (int $issuedAt, int $expiresAt): array {
            return [
                'order_number' => '20260810120000abcdef31',
                'phone' => '13800138019',
                'issued_at' => $issuedAt,
                'expires_at' => $expiresAt,
            ];
        };
        $_SESSION['wxc_managed_delivery_claim_recoveries'] = [
            123 => 'junk',
            456 => $validFacts(time() + 60, time() + 600),
            'not-a-proof' => 'also-junk',
            'x' . str_repeat('a', 32) => $validFacts(time() + 60, time() + 600),
            str_repeat('b', 32) . 'x' => $validFacts(time() + 60, time() + 600),
            str_repeat('c', 32) => $validFacts(time() + 60, time()),
            $recoveryId => $_SESSION['wxc_managed_delivery_claim_recoveries'][$recoveryId],
        ];

        self::assertSame($recoveryId, $claim->activeRecoveryId());
        self::assertSame($recoveryId, $claim->activeRecoveryId(), 'proof must survive repeated scans');
    }

    public function testActiveRecoveryIdSentinelTracksOnlyNonNegativeIssuedAt(): void
    {
        $claim = new PetMaterialClaim(new RecordingFakeDatabase(), null, 'test-claim-secret');
        $facts = static function (int $issuedAt): array {
            return [
                'order_number' => '20260810120000abcdef31',
                'phone' => '13800138019',
                'issued_at' => $issuedAt,
                'expires_at' => time() + 600,
            ];
        };

        $negativeOne = str_repeat('d', 32);
        $_SESSION['wxc_managed_delivery_claim_recoveries'] = [$negativeOne => $facts(-1)];
        self::assertSame($negativeOne, $claim->activeRecoveryId());

        $negativeTwo = str_repeat('e', 32);
        $_SESSION['wxc_managed_delivery_claim_recoveries'] = [$negativeTwo => $facts(-2)];
        self::assertSame('', $claim->activeRecoveryId());
    }

    public function testPublicSeamsRejectUnparseableCheckoutIds(): void
    {
        $claim = new PetMaterialClaim(new RecordingFakeDatabase(), null, 'test-claim-secret');

        self::assertSame('', $claim->issueRecoveryFromCheckout('not-a-checkout'));
        self::assertSame(
            ['kind' => 'unavailable'],
            $claim->requestOtpFromCheckout('not-a-checkout', 'openid-current', 'session-current', '127.0.0.1')
        );
        self::assertSame(
            ['kind' => 'unavailable'],
            $claim->claimFromCheckout('not-a-checkout', '123456', 'openid-current', 'session-current', '127.0.0.1')
        );
    }

    public function testPublicSeamsTolerateMalformedCheckoutSessionRows(): void
    {
        $claim = new PetMaterialClaim(new RecordingFakeDatabase(), null, 'test-claim-secret');
        $rowBase = [
            'expires_at' => time() + 600,
            'status_check_expires_at' => time() + 600,
            'managed_claim_expires_at' => time() + 600,
        ];

        $badOrder = bin2hex(random_bytes(16));
        $_SESSION['wxc_checkout_entries'][$badOrder] = $rowBase + [
            'order_number' => 12345,
            'phone' => '13800138000',
        ];
        self::assertSame('', $claim->issueRecoveryFromCheckout($badOrder));
        self::assertSame(
            ['kind' => 'unavailable'],
            $claim->requestOtpFromCheckout($badOrder, 'openid-current', 'session-current', '127.0.0.1')
        );
        self::assertSame(
            ['kind' => 'unavailable'],
            $claim->claimFromCheckout($badOrder, '123456', 'openid-current', 'session-current', '127.0.0.1')
        );

        $badPhone = bin2hex(random_bytes(16));
        $_SESSION['wxc_checkout_entries'][$badPhone] = $rowBase + [
            'order_number' => '20260810120000abcdef32',
            'phone' => 123,
        ];
        self::assertSame('', $claim->issueRecoveryFromCheckout($badPhone));
        self::assertSame(
            ['kind' => 'unavailable'],
            $claim->requestOtpFromCheckout($badPhone, 'openid-current', 'session-current', '127.0.0.1')
        );
        self::assertSame(
            ['kind' => 'unavailable'],
            $claim->claimFromCheckout($badPhone, '123456', 'openid-current', 'session-current', '127.0.0.1')
        );
    }

    public function testCheckoutIdTrimmingNormalizesRememberedFactKeys(): void
    {
        $facts = [
            'out_trade_no' => '20260810120000abcdef33',
            'phone' => '13800138021',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];
        $sentOtp = null;
        $db = $this->claimDb(self::candidateRow(71, $facts, ''));
        $claim = new PetMaterialClaim($db, static function (string $phone, string $otp) use (&$sentOtp): array {
            $sentOtp = $otp;
            return ['success' => true];
        }, 'test-claim-secret');
        $checkoutId = CheckoutGuard::issueCheckout(
            $facts['out_trade_no'],
            $facts['phone'],
            99.0,
            'standard'
        );

        self::assertSame(['kind' => 'otp_sent'], $claim->requestOtpFromCheckout(
            ' ' . $checkoutId . ' ',
            $facts['openid'],
            $facts['session_id'],
            $facts['request_ip']
        ));
        self::assertNotEmpty($_SESSION['wxc_managed_delivery_claim_facts'][$checkoutId] ?? null);
        self::assertArrayNotHasKey(' ' . $checkoutId . ' ', $_SESSION['wxc_managed_delivery_claim_facts']);
        self::assertNotNull($sentOtp);

        $db2 = $this->claimDb(self::candidateRow(71, $facts, (string) $sentOtp));
        $claim2 = new PetMaterialClaim($db2, null, 'test-claim-secret');
        self::assertSame(['kind' => 'claimed'], $claim2->claimFromCheckout(
            ' ' . $checkoutId . ' ',
            (string) $sentOtp,
            $facts['openid'],
            $facts['session_id'],
            $facts['request_ip']
        ));
        self::assertArrayNotHasKey($checkoutId, $_SESSION['wxc_managed_delivery_claim_facts']);
        self::assertArrayNotHasKey(' ' . $checkoutId . ' ', $_SESSION['wxc_managed_delivery_claim_facts']);
    }

    public function testRememberedCheckoutFactsRemainUsableWithinExpirySecond(): void
    {
        $facts = [
            'out_trade_no' => '20260810120000abcdef34',
            'phone' => '13800138022',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];
        $checkoutId = bin2hex(random_bytes(16));
        $_SESSION['wxc_managed_delivery_claim_facts'][$checkoutId] = [
            'order_number' => $facts['out_trade_no'],
            'phone' => $facts['phone'],
            'expires_at' => time(),
        ];
        $claim = new PetMaterialClaim(
            $this->claimDb(self::candidateRow(71, $facts, '123456')),
            null,
            'test-claim-secret'
        );

        self::assertSame(['kind' => 'claimed'], $claim->claimFromCheckout(
            $checkoutId,
            '123456',
            $facts['openid'],
            $facts['session_id'],
            $facts['request_ip']
        ));
    }

    public function testClaimHandlesMalformedCandidateRowsWithoutStrayWrites(): void
    {
        $facts = [
            'out_trade_no' => '20260810120000abcdef35',
            'phone' => '13800138023',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];
        $base = self::candidateRow(71, $facts, '123456');

        $unwritable = [
            'missing id' => static function (array $row): array {
                unset($row['id']);
                $row['otp_hash'] = 'bad';
                return $row;
            },
            'zero id' => static function (array $row): array {
                $row['id'] = 0;
                $row['otp_hash'] = 'bad';
                return $row;
            },
            'non-numeric id' => static function (array $row): array {
                $row['id'] = 'x';
                $row['otp_hash'] = 'bad';
                return $row;
            },
        ];
        foreach ($unwritable as $label => $mutate) {
            $db = $this->claimDb($mutate($base));
            $claim = new PetMaterialClaim($db, null, 'test-claim-secret');
            self::assertSame(['kind' => 'unavailable'], $claim->claim(
                $facts['out_trade_no'], $facts['phone'], '123456',
                $facts['openid'], $facts['session_id'], $facts['request_ip']
            ), $label);
            self::assertSame([], $db->updates, $label . ' must not write');
        }

        $attemptRecorded = [
            'non-numeric attempts' => static function (array $row): array {
                $row['attempt_count'] = 'x';
                $row['otp_hash'] = 'bad';
                return $row;
            },
            'int expiry' => static function (array $row): array {
                $row['expires_at'] = 12345;
                return $row;
            },
            'int session hash' => static function (array $row): array {
                $row['session_hash'] = 0;
                return $row;
            },
            'int openid hash' => static function (array $row): array {
                $row['candidate_openid_hash'] = 0;
                return $row;
            },
            'int ip hash' => static function (array $row): array {
                $row['request_ip_hash'] = 0;
                return $row;
            },
            'int otp hash' => static function (array $row): array {
                $row['otp_hash'] = 0;
                return $row;
            },
            'expiring now' => static function (array $row): array {
                $row['expires_at'] = date('Y-m-d H:i:s');
                return $row;
            },
        ];
        foreach ($attemptRecorded as $label => $mutate) {
            $db = $this->claimDb($mutate($base));
            $claim = new PetMaterialClaim($db, null, 'test-claim-secret');
            self::assertSame(['kind' => 'unavailable'], $claim->claim(
                $facts['out_trade_no'], $facts['phone'], '123456',
                $facts['openid'], $facts['session_id'], $facts['request_ip']
            ), $label);
            $attemptUpdates = array_filter($db->updates, static function (array $update): bool {
                return $update['table'] === 'wx_pet_delivery_binding_candidates'
                    && isset($update['data']['attempt_count']);
            });
            self::assertCount(1, $attemptUpdates, $label . ' must record the failed attempt');
        }
    }

    /* ---- mutation-gap coverage: request/claim guard chain ---- */

    public function testRequestOtpRejectsDeliveryRowsWithoutUsableId(): void
    {
        foreach ([['owner_openid' => null], ['id' => 0, 'owner_openid' => null], ['id' => 'x7', 'owner_openid' => null]] as $delivery) {
            $sent = false;
            $db = new RecordingFakeDatabase(static function (string $sql) use ($delivery): ?array {
                if (strpos($sql, 'FROM wx_users') !== false) {
                    return ['id' => 1];
                }
                if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                    return $delivery;
                }
                return null;
            });
            $claim = new PetMaterialClaim($db, static function () use (&$sent): array {
                $sent = true;
                return ['success' => true];
            }, 'test-claim-secret');

            self::assertSame(['kind' => 'unavailable'], $claim->requestOtp(
                '20260810120000abcdef12',
                '13800138000',
                'openid-current',
                'session-current',
                '127.0.0.1'
            ));
            self::assertFalse($sent);
            self::assertSame([], $db->inserts);
        }
    }

    public function testCandidateInsertFailureStopsBeforeSmsSend(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function insert($table, $data)
            {
                parent::insert($table, $data);
                return $table === 'wx_pet_delivery_binding_candidates' ? 0 : $this->nextInsertId;
            }
        };
        $db->setRowProvider(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            return null;
        });
        $sent = false;
        $claim = new PetMaterialClaim($db, static function () use (&$sent): array {
            $sent = true;
            return ['success' => true];
        }, 'test-claim-secret');

        self::assertSame(['kind' => 'unavailable'], $claim->requestOtp(
            '20260810120000abcdef12',
            '13800138000',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertFalse($sent);
    }

    public function testRequestOtpMetersDeliveryOpenidAndIpScopes(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            return null;
        });
        $db->nextInsertId = 22;
        $claim = new PetMaterialClaim($db, static function (): array {
            return ['success' => true];
        }, 'test-claim-secret');

        self::assertSame(['kind' => 'otp_sent'], $claim->requestOtp(
            '20260810120000abcdef12',
            '13800138000',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));

        $limitQueries = array_values(array_filter($db->queries, static function (array $query): bool {
            return strpos($query['sql'], 'FROM wx_pet_delivery_claim_limits') !== false;
        }));
        self::assertCount(3, $limitQueries);
        $expectedScopes = [
            hash_hmac('sha256', 'delivery:71', 'test-claim-secret'),
            hash_hmac('sha256', 'openid:openid-current', 'test-claim-secret'),
            hash_hmac('sha256', 'ip:127.0.0.1', 'test-claim-secret'),
        ];
        $expectedWindow = date('Y-m-d H:i:s', (int) (floor(time() / 600) * 600));
        foreach ($limitQueries as $index => $query) {
            self::assertStringStartsWith(
                'SELECT id, request_count FROM wx_pet_delivery_claim_limits',
                $query['sql']
            );
            self::assertSame($expectedScopes[$index], $query['params'][0]);
            self::assertSame($expectedWindow, $query['params'][1]);
            self::assertCount(2, $query['params']);
        }
        $limitInserts = array_values(array_filter($db->inserts, static function (array $insert): bool {
            return $insert['table'] === 'wx_pet_delivery_claim_limits';
        }));
        self::assertCount(3, $limitInserts);
        foreach ($limitInserts as $insert) {
            self::assertSame(1, $insert['data']['request_count']);
            self::assertArrayHasKey('scope_hash', $insert['data']);
            self::assertArrayHasKey('window_started_at', $insert['data']);
        }

        $deliveryQuery = null;
        $throttle = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'sent_at >=') !== false) {
                $throttle = $query;
            }
            if (strpos($query['sql'], 'FROM wx_pet_deliveries') !== false) {
                $deliveryQuery = $query;
            }
        }
        self::assertNotNull($throttle);
        self::assertStringStartsWith(
            'SELECT id FROM wx_pet_delivery_binding_candidates',
            $throttle['sql']
        );
        self::assertStringContainsString('AND sent_at >= DATE_SUB(?, INTERVAL 60 SECOND)', $throttle['sql']);
        self::assertSame([71, 'managed_delivery_claim'], array_slice($throttle['params'], 0, 2));
        self::assertNotNull($deliveryQuery);
        self::assertStringStartsWith('SELECT id, owner_openid FROM wx_pet_deliveries', $deliveryQuery['sql']);
        self::assertStringContainsString(
            'WHERE out_trade_no = ? AND contact_phone = ? AND owner_openid IS NULL',
            $deliveryQuery['sql']
        );
        self::assertStringContainsString('status IN (', $deliveryQuery['sql']);
        self::assertStringContainsString('FOR UPDATE', $deliveryQuery['sql']);

        $candidateInsert = $this->firstInsertFor($db, 'wx_pet_delivery_binding_candidates');
        self::assertNotNull($candidateInsert);
        self::assertSame(0, $candidateInsert['data']['attempt_count']);
        self::assertGreaterThan(time(), strtotime((string) $candidateInsert['data']['expires_at']));

        $invalidations = array_values(array_filter($db->updates, static function (array $update): bool {
            return $update['where'] === 'delivery_id = ? AND purpose = ? AND consumed_at IS NULL AND invalidated_at IS NULL';
        }));
        self::assertCount(1, $invalidations);
        self::assertSame([71, 'managed_delivery_claim'], $invalidations[0]['params']);

        $sentMark = $db->updates[count($db->updates) - 1];
        self::assertSame('wx_pet_delivery_binding_candidates', $sentMark['table']);
        self::assertArrayHasKey('sent_at', $sentMark['data']);
        self::assertSame([22], $sentMark['params']);
    }

    public function testRequestOtpStopsWhenAScopeBudgetIsExhausted(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_claim_limits') !== false) {
                return ['id' => 9, 'request_count' => 3];
            }
            return null;
        });
        $sent = false;
        $claim = new PetMaterialClaim($db, static function () use (&$sent): array {
            $sent = true;
            return ['success' => true];
        }, 'test-claim-secret');

        self::assertSame(['kind' => 'unavailable'], $claim->requestOtp(
            '20260810120000abcdef12',
            '13800138000',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertFalse($sent);
        self::assertSame([], $db->inserts);
    }

    public function testRequestOtpStopsWhenLimitLedgerInsertFails(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function insert($table, $data)
            {
                parent::insert($table, $data);
                return $table === 'wx_pet_delivery_claim_limits' ? 0 : $this->nextInsertId;
            }
        };
        $db->setRowProvider(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            return null;
        });
        $sent = false;
        $claim = new PetMaterialClaim($db, static function () use (&$sent): array {
            $sent = true;
            return ['success' => true];
        }, 'test-claim-secret');

        self::assertSame(['kind' => 'unavailable'], $claim->requestOtp(
            '20260810120000abcdef12',
            '13800138000',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertFalse($sent);
    }

    public function testClaimRejectsMalformedOtpBeforeOpeningTransaction(): void
    {
        foreach ([' 123456 ', 'x123456', '123456x', '1234567', '12345'] as $otp) {
            $db = new RecordingFakeDatabase();
            $claim = new PetMaterialClaim($db, null, 'test-claim-secret');
            $result = $claim->claim(
                '20260810120000abcdef12',
                '13800138000',
                $otp,
                'openid-current',
                'session-current',
                '127.0.0.1'
            );
            if ($otp === ' 123456 ') {
                self::assertSame(['kind' => 'unavailable'], $result);
                self::assertNotSame([], $db->calls, 'trimmed otp must reach the claim transaction');
            } else {
                self::assertSame(['kind' => 'unavailable'], $result);
                self::assertSame([], $db->calls, 'malformed otp must never reach the database: ' . $otp);
            }
        }
    }

    public function testClaimNormalizesPaddedIdentityFactsBeforeMatching(): void
    {
        $facts = [
            'out_trade_no' => '20260810120000abcdef12',
            'phone' => '13800138000',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];
        $db = new RecordingFakeDatabase(static function (string $sql) use ($facts): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_binding_candidates') !== false) {
                return self::candidateRow(71, $facts, '123456');
            }
            return null;
        });
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');

        self::assertSame(['kind' => 'claimed'], $claim->claim(
            ' 20260810120000abcdef12 ',
            ' 13800138000 ',
            '123456',
            ' openid-current ',
            ' session-current ',
            ' 127.0.0.1 '
        ));
        self::assertSame(['openid-current', '已注销'], $db->queries[0]['params']);
    }

    public function testClaimRejectsUnvalidatedOrderWithoutQuerying(): void
    {
        $db = new RecordingFakeDatabase();
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');

        self::assertSame(['kind' => 'unavailable'], $claim->claim(
            'NOT-AN-ORDER',
            '13800138000',
            '123456',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertSame([], $db->calls);
    }

    public function testClaimRequiresUsableAccountRow(): void
    {
        foreach ([['openid' => 'openid-current'], ['id' => 0], ['id' => 'x1'], []] as $account) {
            $db = new RecordingFakeDatabase(static function (string $sql) use ($account): ?array {
                if (strpos($sql, 'FROM wx_users') !== false) {
                    return $account;
                }
                if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                    return ['id' => 71, 'owner_openid' => null];
                }
                return null;
            });
            $claim = new PetMaterialClaim($db, null, 'test-claim-secret');

            self::assertSame(['kind' => 'unavailable'], $claim->claim(
                '20260810120000abcdef12',
                '13800138000',
                '123456',
                'openid-current',
                'session-current',
                '127.0.0.1'
            ));
            self::assertNotContains('update:wx_pet_deliveries', $db->calls);
            self::assertCount(1, $db->queries, 'unusable account must stop before delivery lookup');
        }
    }

    public function testClaimHonorsCandidateAttemptCapAndBindingConjunction(): void
    {
        $facts = [
            'out_trade_no' => '20260810120000abcdef12',
            'phone' => '13800138000',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];
        $correct = self::candidateRow(71, $facts, '123456');

        $atCap = $correct;
        $atCap['attempt_count'] = 5;
        self::assertSame(['kind' => 'unavailable'], $this->claimWithCandidate($atCap));

        $wrongSession = $correct;
        $wrongSession['session_hash'] = hash_hmac('sha256', 'session-other', 'test-claim-secret');
        self::assertSame(['kind' => 'unavailable'], $this->claimWithCandidate($wrongSession));

        $expiredNow = $correct;
        $expiredNow['expires_at'] = date('Y-m-d H:i:s', time() - 1);
        self::assertSame(['kind' => 'unavailable'], $this->claimWithCandidate($expiredNow));

        $oddCount = $correct;
        $oddCount['attempt_count'] = 'abc';
        self::assertSame(['kind' => 'claimed'], $this->claimWithCandidate($oddCount));
    }

    public function testFailedAttemptAccountingIsExact(): void
    {
        $facts = [
            'out_trade_no' => '20260810120000abcdef12',
            'phone' => '13800138000',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];

        $fourth = self::candidateRow(71, $facts, '123456');
        $fourth['attempt_count'] = 4;
        $db = $this->claimDb($fourth);
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');
        self::assertSame(['kind' => 'unavailable'], $claim->claim(
            $facts['out_trade_no'], $facts['phone'], '654321',
            $facts['openid'], $facts['session_id'], $facts['request_ip']
        ));
        self::assertCount(1, $db->updates);
        self::assertSame(5, $db->updates[0]['data']['attempt_count']);
        self::assertArrayHasKey('invalidated_at', $db->updates[0]['data']);
        self::assertSame([22], $db->updates[0]['params']);

        $first = self::candidateRow(71, $facts, '123456');
        $first['attempt_count'] = 0;
        $db = $this->claimDb($first);
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');
        self::assertSame(['kind' => 'unavailable'], $claim->claim(
            $facts['out_trade_no'], $facts['phone'], '654321',
            $facts['openid'], $facts['session_id'], $facts['request_ip']
        ));
        self::assertSame(['attempt_count' => 1], $db->updates[0]['data']);
        self::assertSame([22], $db->updates[0]['params']);

        $noId = self::candidateRow(71, $facts, '123456');
        unset($noId['id']);
        $db = $this->claimDb($noId);
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');
        self::assertSame(['kind' => 'unavailable'], $claim->claim(
            $facts['out_trade_no'], $facts['phone'], '654321',
            $facts['openid'], $facts['session_id'], $facts['request_ip']
        ));
        self::assertSame([], $db->updates, 'id-less candidate must not receive an attempt update');

        $noAttempts = self::candidateRow(71, $facts, '123456');
        unset($noAttempts['attempt_count']);
        $db = $this->claimDb($noAttempts);
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');
        self::assertSame(['kind' => 'unavailable'], $claim->claim(
            $facts['out_trade_no'], $facts['phone'], '654321',
            $facts['openid'], $facts['session_id'], $facts['request_ip']
        ));
        self::assertSame(['attempt_count' => 1], $db->updates[0]['data']);
        self::assertSame([22], $db->updates[0]['params']);
    }

    public function testClaimUsesLockedCandidateLookupAndExactWriteParams(): void
    {
        $facts = [
            'out_trade_no' => '20260810120000abcdef12',
            'phone' => '13800138000',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];
        $db = $this->claimDb(self::candidateRow(71, $facts, '123456'));
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');

        self::assertSame(['kind' => 'claimed'], $claim->claim(
            $facts['out_trade_no'], $facts['phone'], '123456',
            $facts['openid'], $facts['session_id'], $facts['request_ip']
        ));
        $candidateQuery = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'FROM wx_pet_delivery_binding_candidates') !== false) {
                $candidateQuery = $query;
            }
        }
        self::assertNotNull($candidateQuery);
        self::assertStringStartsWith('SELECT id, otp_hash, attempt_count, expires_at, consumed_at, invalidated_at', $candidateQuery['sql']);
        self::assertStringContainsString('FOR UPDATE', $candidateQuery['sql']);
        self::assertSame([71, 'managed_delivery_claim'], $candidateQuery['params']);
        self::assertSame([71], $db->updates[0]['params']);
        self::assertSame([22], $db->updates[1]['params']);

        $noIdDb = new RecordingFakeDatabase(static function (string $sql) use ($facts): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['owner_openid' => null];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_binding_candidates') !== false) {
                return self::candidateRow(71, $facts, '123456');
            }
            return null;
        });
        $noIdClaim = new PetMaterialClaim($noIdDb, null, 'test-claim-secret');
        self::assertSame(['kind' => 'unavailable'], $noIdClaim->claim(
            $facts['out_trade_no'], $facts['phone'], '123456',
            $facts['openid'], $facts['session_id'], $facts['request_ip']
        ));
        $noIdCandidateQuery = null;
        foreach ($noIdDb->queries as $query) {
            if (strpos($query['sql'], 'FROM wx_pet_delivery_binding_candidates') !== false) {
                $noIdCandidateQuery = $query;
            }
        }
        self::assertNotNull($noIdCandidateQuery);
        self::assertSame([0, 'managed_delivery_claim'], $noIdCandidateQuery['params']);
    }

    public function testCheckoutProofGatingUsesParsedObjects(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            return null;
        });
        $db->nextInsertId = 22;
        $claim = new PetMaterialClaim($db, static function (): array {
            return ['success' => true];
        }, 'test-claim-secret');
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef32',
            '13800138020',
            99.0,
            'standard'
        );
        self::assertNotSame('', $claim->issueRecoveryFromCheckout($checkoutId));

        $graceCheckout = CheckoutGuard::issueCheckout(
            '20260810120000abcdef33',
            '13800138021',
            99.0,
            'standard'
        );
        $_SESSION['wxc_checkout_entries'][$graceCheckout]['expires_at'] = time() - 1;
        self::assertSame(['kind' => 'otp_sent'], $claim->requestOtpFromCheckout(
            $graceCheckout,
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
    }

    /* ---- mutation-gap coverage round 2: proof shape, casts, boundaries ---- */

    public function testRecoveryFactsRejectsNonHexPaddedProofIds(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            return null;
        });
        $db->nextInsertId = 22;
        $claim = new PetMaterialClaim($db, static function (): array {
            return ['success' => true];
        }, 'test-claim-secret');

        foreach (['z' . str_repeat('a', 32), str_repeat('a', 32) . 'zz'] as $forgedId) {
            $_SESSION['wxc_managed_delivery_claim_recoveries'][$forgedId] = [
                'order_number' => '20260810120000abcdef40',
                'phone' => '13800138040',
                'issued_at' => time(),
                'expires_at' => time() + 600,
            ];
            self::assertSame(['kind' => 'unavailable'], $claim->requestOtpFromRecovery(
                $forgedId,
                'openid-current',
                'session-current',
                '127.0.0.1'
            ));
        }
    }

    public function testActiveRecoveryIdHonorsIssuedAtFloor(): void
    {
        $claim = new PetMaterialClaim(new RecordingFakeDatabase(), null, 'test-claim-secret');
        $facts = [
            'order_number' => '20260810120000abcdef41',
            'phone' => '13800138041',
            'expires_at' => time() + 600,
        ];
        $negTwo = str_repeat('b', 32);
        $negOne = str_repeat('c', 32);
        $_SESSION['wxc_managed_delivery_claim_recoveries'] = [
            $negTwo => $facts + ['issued_at' => -2],
        ];
        self::assertSame('', $claim->activeRecoveryId(), 'issued_at=-2 must stay below the newest-proof floor');
        $_SESSION['wxc_managed_delivery_claim_recoveries'][$negOne] = $facts + ['issued_at' => -1];
        self::assertSame($negOne, $claim->activeRecoveryId(), 'issued_at=-1 qualifies at the -1 floor');
    }

    public function testRecoveryRequestHonorsExactExpiryBoundary(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            return null;
        });
        $db->nextInsertId = 22;
        $claim = new PetMaterialClaim($db, static function (): array {
            return ['success' => true];
        }, 'test-claim-secret');
        $recoveryId = str_repeat('d', 32);
        $_SESSION['wxc_managed_delivery_claim_recoveries'][$recoveryId] = [
            'order_number' => '20260810120000abcdef42',
            'phone' => '13800138042',
            'issued_at' => time() - 5,
            'expires_at' => time(),
        ];

        self::assertSame(['kind' => 'unavailable'], $claim->requestOtpFromRecovery(
            $recoveryId,
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
    }

    public function testRequestOtpFromCheckoutStoresFactsUnderTrimmedId(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef43',
            '13800138043',
            99.0,
            'standard'
        );
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            return null;
        });
        $db->nextInsertId = 22;
        $claim = new PetMaterialClaim($db, static function (): array {
            return ['success' => true];
        }, 'test-claim-secret');

        self::assertSame(['kind' => 'otp_sent'], $claim->requestOtpFromCheckout(
            '  ' . $checkoutId . '  ',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        $facts = $_SESSION['wxc_managed_delivery_claim_facts'] ?? [];
        self::assertArrayHasKey($checkoutId, $facts, 'remembered facts must key on the trimmed proof id');
        self::assertArrayNotHasKey('  ' . $checkoutId . '  ', $facts);
    }

    public function testClaimFromCheckoutHonorsRememberedFactsUnderPaddedId(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef44',
            '13800138044',
            99.0,
            'standard'
        );
        $sentOtp = null;
        $facts = [
            'out_trade_no' => '20260810120000abcdef44',
            'phone' => '13800138044',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];
        $db = new RecordingFakeDatabase(static function (string $sql) use (&$sentOtp, $facts): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 81, 'owner_openid' => null];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_binding_candidates') !== false) {
                if (strpos($sql, 'sent_at >=') !== false) {
                    return null;
                }
                return self::candidateRow(81, $facts, (string) $sentOtp);
            }
            return null;
        });
        $db->nextInsertId = 22;
        $claim = new PetMaterialClaim($db, static function (string $phone, string $otp) use (&$sentOtp): array {
            $sentOtp = $otp;
            return ['success' => true];
        }, 'test-claim-secret');

        self::assertSame(['kind' => 'otp_sent'], $claim->requestOtpFromCheckout(
            '  ' . $checkoutId . '  ',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        unset($_SESSION['wxc_checkout_entries'][$checkoutId]);
        self::assertSame(['kind' => 'claimed'], $claim->claimFromCheckout(
            '  ' . $checkoutId . '  ',
            (string) $sentOtp,
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
    }

    public function testCheckoutBoundRequestsCastStoredFactsBeforeUse(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            return null;
        });
        $db->nextInsertId = 22;
        $claim = new PetMaterialClaim($db, static function (): array {
            return ['success' => true];
        }, 'test-claim-secret');

        foreach ([
            ['order_number' => 202608101200001234, 'phone' => '13800138045'],
            ['order_number' => '20260810120000abcdef46', 'phone' => 13800138046],
        ] as $row) {
            $checkoutId = bin2hex(random_bytes(16));
            $_SESSION['wxc_checkout_entries'][$checkoutId] = $row + [
                'expires_at' => time() + 600,
                'status_check_expires_at' => time() + 600,
                'managed_claim_expires_at' => time() + 600,
            ];
            self::assertSame(['kind' => 'otp_sent'], $claim->requestOtpFromCheckout(
                $checkoutId,
                'openid-current',
                'session-current',
                '127.0.0.1'
            ));
        }
    }

    public function testCheckoutBoundClaimCastsStoredFactsBeforeUse(): void
    {
        $facts = [
            'out_trade_no' => '202608101200001237',
            'phone' => '13800138048',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];
        $db = new RecordingFakeDatabase(static function (string $sql) use ($facts): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 83, 'owner_openid' => null];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_binding_candidates') !== false) {
                return self::candidateRow(83, $facts, '123456');
            }
            return null;
        });
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');

        foreach ([
            ['order_number' => 202608101200001237, 'phone' => '13800138048'],
            ['order_number' => '202608101200001237', 'phone' => 13800138048],
        ] as $row) {
            $checkoutId = bin2hex(random_bytes(16));
            $_SESSION['wxc_checkout_entries'][$checkoutId] = $row + [
                'expires_at' => time() + 600,
                'status_check_expires_at' => time() + 600,
                'managed_claim_expires_at' => time() + 600,
            ];
            self::assertSame(['kind' => 'claimed'], $claim->claimFromCheckout(
                $checkoutId,
                '123456',
                'openid-current',
                'session-current',
                '127.0.0.1'
            ));
        }
    }

    public function testRequestOtpFromCheckoutDoesNotRememberInvalidFacts(): void
    {
        $checkoutId = bin2hex(random_bytes(16));
        $_SESSION['wxc_checkout_entries'][$checkoutId] = [
            'order_number' => 'not-an-order',
            'phone' => '13800138047',
            'expires_at' => time() + 600,
            'status_check_expires_at' => time() + 600,
            'managed_claim_expires_at' => time() + 600,
        ];
        $claim = new PetMaterialClaim(new RecordingFakeDatabase(), null, 'test-claim-secret');

        self::assertSame(['kind' => 'unavailable'], $claim->requestOtpFromCheckout(
            $checkoutId,
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertArrayNotHasKey(
            $checkoutId,
            $_SESSION['wxc_managed_delivery_claim_facts'] ?? [],
            'facts failing order/phone validation must never reach the remembered-facts store'
        );
    }

    public function testClaimFromCheckoutToleratesUnknownProofSilently(): void
    {
        $claim = new PetMaterialClaim(new RecordingFakeDatabase(), null, 'test-claim-secret');

        self::assertSame(['kind' => 'unavailable'], $claim->claimFromCheckout(
            str_repeat('e', 32),
            '123456',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
    }

    public function testRememberedCheckoutFactsHonorExactExpiryBoundary(): void
    {
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef49',
            '13800138049',
            99.0,
            'standard'
        );
        unset($_SESSION['wxc_checkout_entries'][$checkoutId]);
        $facts = [
            'out_trade_no' => '20260810120000abcdef49',
            'phone' => '13800138049',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];
        $_SESSION['wxc_managed_delivery_claim_facts'][$checkoutId] = [
            'order_number' => $facts['out_trade_no'],
            'phone' => $facts['phone'],
            'expires_at' => time(),
        ];
        $db = new RecordingFakeDatabase(static function (string $sql) use ($facts): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 84, 'owner_openid' => null];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_binding_candidates') !== false) {
                return self::candidateRow(84, $facts, '123456');
            }
            return null;
        });
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');

        self::assertSame(['kind' => 'claimed'], $claim->claimFromCheckout(
            $checkoutId,
            '123456',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
    }

    public function testRequestOtpCastsDeliveryIdBeforeUse(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => '71', 'owner_openid' => null];
            }
            return null;
        });
        $db->nextInsertId = 22;
        $claim = new PetMaterialClaim($db, static function (): array {
            return ['success' => true];
        }, 'test-claim-secret');

        self::assertSame(['kind' => 'otp_sent'], $claim->requestOtp(
            '20260810120000abcdef50',
            '13800138050',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
    }

    public function testClaimCastsDeliveryIdBeforeMatching(): void
    {
        $facts = [
            'out_trade_no' => '20260810120000abcdef51',
            'phone' => '13800138051',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];
        $db = new RecordingFakeDatabase(static function (string $sql) use ($facts): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => '71', 'owner_openid' => null];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_binding_candidates') !== false) {
                return self::candidateRow(71, $facts, '123456');
            }
            return null;
        });
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');

        self::assertSame(['kind' => 'claimed'], $claim->claim(
            $facts['out_trade_no'],
            $facts['phone'],
            '123456',
            $facts['openid'],
            $facts['session_id'],
            $facts['request_ip']
        ));
    }

    public function testCandidateInsertIdMustBeUsableInteger(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function insert($table, $data)
            {
                parent::insert($table, $data);
                return $table === 'wx_pet_delivery_binding_candidates' ? 'x22' : $this->nextInsertId;
            }
        };
        $db->setRowProvider(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            return null;
        });
        $sent = false;
        $claim = new PetMaterialClaim($db, static function () use (&$sent): array {
            $sent = true;
            return ['success' => true];
        }, 'test-claim-secret');

        self::assertSame(['kind' => 'unavailable'], $claim->requestOtp(
            '20260810120000abcdef52',
            '13800138052',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertFalse($sent);
        self::assertContains('rollback', $db->calls, 'unusable candidate id must abort the transaction');
        self::assertNotContains('commit', $db->calls);
    }

    public function testClaimScopeInsertIdMustBeUsableInteger(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function insert($table, $data)
            {
                parent::insert($table, $data);
                return $table === 'wx_pet_delivery_claim_limits' ? 'x9' : $this->nextInsertId;
            }
        };
        $db->setRowProvider(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => null];
            }
            return null;
        });
        $sent = false;
        $claim = new PetMaterialClaim($db, static function () use (&$sent): array {
            $sent = true;
            return ['success' => true];
        }, 'test-claim-secret');

        self::assertSame(['kind' => 'unavailable'], $claim->requestOtp(
            '20260810120000abcdef53',
            '13800138053',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertFalse($sent, 'unusable limit-ledger id must stop the request before any SMS send');
    }

    public function testIssueRecoveryRejectsNonIntegerDeliveryId(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            return strpos($sql, 'FROM wx_pet_deliveries') !== false ? ['id' => 'x7'] : null;
        });
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');
        $checkoutId = CheckoutGuard::issueCheckout(
            '20260810120000abcdef54',
            '13800138054',
            99.0,
            'standard'
        );

        self::assertSame('', $claim->issueRecoveryFromCheckout($checkoutId));
    }

    public function testFailedAttemptIgnoresUnusableCandidateIds(): void
    {
        $facts = [
            'out_trade_no' => '20260810120000abcdef55',
            'phone' => '13800138055',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];

        $noId = self::candidateRow(71, $facts, '123456');
        unset($noId['id']);
        $db = $this->claimDb($noId);
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');
        self::assertSame(['kind' => 'unavailable'], $claim->claim(
            $facts['out_trade_no'], $facts['phone'], '654321',
            $facts['openid'], $facts['session_id'], $facts['request_ip']
        ));
        self::assertSame([], $db->updates);
        self::assertContains('commit', $db->calls, 'id-less candidate must return cleanly, not fault');

        foreach ([0, 'x22'] as $badId) {
            $candidate = self::candidateRow(71, $facts, '123456');
            $candidate['id'] = $badId;
            $db = $this->claimDb($candidate);
            $claim = new PetMaterialClaim($db, null, 'test-claim-secret');
            self::assertSame(['kind' => 'unavailable'], $claim->claim(
                $facts['out_trade_no'], $facts['phone'], '654321',
                $facts['openid'], $facts['session_id'], $facts['request_ip']
            ));
            self::assertSame([], $db->updates, 'unusable candidate id must not receive attempt writes');
        }
    }

    public function testFailedAttemptCountsNonNumericAttemptRowsDeterministically(): void
    {
        $facts = [
            'out_trade_no' => '20260810120000abcdef56',
            'phone' => '13800138056',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];
        $candidate = self::candidateRow(71, $facts, '123456');
        $candidate['attempt_count'] = 'x9';
        $db = $this->claimDb($candidate);
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');

        self::assertSame(['kind' => 'unavailable'], $claim->claim(
            $facts['out_trade_no'], $facts['phone'], '654321',
            $facts['openid'], $facts['session_id'], $facts['request_ip']
        ));
        self::assertCount(1, $db->updates);
        self::assertSame(['attempt_count' => 1], $db->updates[0]['data']);
    }

    public function testClaimHonorsExactCandidateExpiryBoundary(): void
    {
        $facts = [
            'out_trade_no' => '20260810120000abcdef57',
            'phone' => '13800138057',
            'openid' => 'openid-current',
            'session_id' => 'session-current',
            'request_ip' => '127.0.0.1',
        ];
        $candidate = self::candidateRow(71, $facts, '123456');
        $candidate['expires_at'] = date('Y-m-d H:i:s', time());
        $db = $this->claimDb($candidate);
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');

        self::assertSame(['kind' => 'unavailable'], $claim->claim(
            $facts['out_trade_no'], $facts['phone'], '123456',
            $facts['openid'], $facts['session_id'], $facts['request_ip']
        ));
    }

    public function testCheckoutProofGateRejectsUnparseableIds(): void
    {
        $claim = new PetMaterialClaim(new RecordingFakeDatabase(), null, 'test-claim-secret');

        self::assertSame(['kind' => 'unavailable'], $claim->requestOtpFromCheckout(
            'not-a-proof',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertSame(['kind' => 'unavailable'], $claim->claimFromCheckout(
            'not-a-proof',
            '123456',
            'openid-current',
            'session-current',
            '127.0.0.1'
        ));
        self::assertSame('', $claim->issueRecoveryFromCheckout('not-a-proof'));
    }

    /** @param array<string,mixed> $facts @return array<string,mixed> */
    private static function candidateRow(int $deliveryId, array $facts, string $otp): array
    {
        return [
            'id' => '22',
            'otp_hash' => hash_hmac('sha256', implode('|', [
                'managed_delivery_claim', $deliveryId, $facts['out_trade_no'], $facts['phone'],
                $facts['openid'], $facts['session_id'], $otp,
            ]), 'test-claim-secret'),
            'attempt_count' => 0,
            'sent_at' => date('Y-m-d H:i:s'),
            'expires_at' => date('Y-m-d H:i:s', time() + 600),
            'consumed_at' => null,
            'invalidated_at' => null,
            'session_hash' => hash_hmac('sha256', $facts['session_id'], 'test-claim-secret'),
            'candidate_openid_hash' => hash_hmac('sha256', $facts['openid'], 'test-claim-secret'),
            'request_ip_hash' => hash_hmac('sha256', $facts['request_ip'], 'test-claim-secret'),
        ];
    }

    /** @param array<string,mixed> $candidate */
    private function claimDb(array $candidate): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) use ($candidate): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => '71', 'owner_openid' => null];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_binding_candidates') !== false) {
                if (strpos($sql, 'sent_at >=') !== false) {
                    return null;
                }
                return $candidate;
            }
            return null;
        });
    }

    /** @param array<string,mixed> $candidate @return array{kind:string} */
    private function claimWithCandidate(array $candidate): array
    {
        $db = $this->claimDb($candidate);
        $claim = new PetMaterialClaim($db, null, 'test-claim-secret');

        return $claim->claim(
            '20260810120000abcdef12',
            '13800138000',
            '123456',
            'openid-current',
            'session-current',
            '127.0.0.1'
        );
    }
}
