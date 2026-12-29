<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/CheckoutHandoff.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/WechatNotifyHandler.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/AlipayNotifyHandler.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/PendingVoucherStatus.php';

final class PaymentPersistenceRootCharacterizationDatabase extends RecordingFakeDatabase
{
    public string $userName = 'active';
    public string $draftStatus = 'active';
    public ?string $intentPhone = null;
    public string $intentOwnerOpenid = '';
    public ?int $intentDraftId = null;
    public bool $failStrictRead = false;

    public function getRow($sql, $params = [])
    {
        $sql = (string) $sql;
        $this->calls[] = 'select:' . $sql;
        if ($this->failStrictRead) {
            throw new RuntimeException('strict subject read unavailable');
        }
        if (strpos($sql, 'FROM wx_users') !== false) {
            return ['openid' => (string) ($params[0] ?? ''), 'username' => $this->userName];
        }
        if (strpos($sql, 'FROM wx_drafts') !== false) {
            return [
                'id' => (int) ($params[0] ?? 91),
                'status' => $this->draftStatus,
                'user_openid' => 'subject-openid',
            ];
        }
        if (strpos($sql, 'FROM wx_payment_intents') !== false) {
            return $this->intentPhone === null ? null : [
                'phone' => $this->intentPhone,
                'owner_openid' => $this->intentOwnerOpenid,
                'draft_id' => $this->intentDraftId,
            ];
        }
        return null;
    }
}

final class PaymentPersistenceRootCharacterizationTest extends TestCase
{
    /** @var mixed */
    private $previousDatabase;

    protected function setUp(): void
    {
        $this->previousDatabase = wxc_test_database_instance_property()->getValue();
    }

    protected function tearDown(): void
    {
        wxc_test_database_instance_property()->setValue(null, $this->previousDatabase);
    }

    public function testCheckoutRootPersistsAuthenticatedIntentOwnerInsideTransaction(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql, array $params): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
            }
            return null;
        });

        self::assertTrue($this->persistIntent($db, 'OWNER_INTENT_001', 'alipay', 138.0, 'standard', '13900139000', 'owner-openid'));
        self::assertSame('owner-openid', $db->insertIgnores[0]['data']['owner_openid'] ?? null);
        self::assertSame('begin', $db->calls[0] ?? null);
        self::assertSame('commit', $db->calls[count($db->calls) - 1] ?? null);
    }

    public function testCheckoutRootLocksAndPersistsOwnedDraft(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function getRow($sql, $params = [])
            {
                $sql = (string) $sql;
                $this->calls[] = 'select:' . $sql;
                if (strpos($sql, 'FROM wx_users') !== false) {
                    return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
                }
                if (strpos($sql, 'FROM wx_drafts') !== false) {
                    return ['id' => 91, 'status' => 'active', 'user_openid' => 'owner-openid'];
                }
                return null;
            }
        };

        self::assertTrue($this->persistIntent($db, 'OWNER_INTENT_002', 'alipay', 198.0, 'premium', '13900139000', 'owner-openid', 91));
        self::assertSame(91, $db->insertIgnores[0]['data']['draft_id'] ?? null);
        $calls = implode("\n", $db->calls);
        self::assertStringContainsString('FROM wx_users', $calls);
        self::assertStringContainsString('FROM wx_drafts', $calls);
        self::assertLessThan(strpos($calls, 'FROM wx_drafts'), strpos($calls, 'FROM wx_users'));
    }

    public function testCheckoutRootRejectsDeletedOwnerAndRollsBack(): void
    {
        $db = new RecordingFakeDatabase(['openid' => 'owner-openid', 'username' => '已注销']);

        self::assertFalse($this->persistIntent($db, 'OWNER_INTENT_DELETED', 'alipay', 138.0, 'standard', '13900139000', 'owner-openid'));
        self::assertSame([], $db->insertIgnores);
        self::assertSame(['begin', 'rollback'], array_values(array_filter(
            $db->calls,
            static fn(string $call): bool => in_array($call, ['begin', 'commit', 'rollback'], true)
        )));
    }

    public function testCheckoutRootCompletesPreviouslyAnonymousIntentOwnership(): void
    {
        $db = new class extends RecordingFakeDatabase {
            /** @var array<string,mixed>|null */
            public ?array $intent = null;

            public function getRow($sql, $params = [])
            {
                $sql = (string) $sql;
                if (strpos($sql, 'FROM wx_users') !== false) {
                    return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
                }
                if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                    return $this->intent;
                }
                return null;
            }

            public function insertIgnore($table, $data)
            {
                if ((string) $table === 'wx_payment_intents') {
                    $this->intent = array_merge(['id' => 71], $data);
                }
                return parent::insertIgnore($table, $data);
            }

            public function update($table, $data, $where, $whereParams = [])
            {
                if ((string) $table === 'wx_payment_intents' && is_array($this->intent)) {
                    $this->intent = array_merge($this->intent, $data);
                }
                return parent::update($table, $data, $where, $whereParams);
            }
        };

        self::assertTrue($this->persistIntent($db, 'OAUTH_OWNER_001', 'wechat_jsapi', 138.0, 'standard', '13900139000'));
        self::assertTrue($this->persistIntent($db, 'OAUTH_OWNER_001', 'wechat_jsapi', 138.0, 'standard', '13900139000', 'oauth-owner'));
        self::assertCount(1, $db->insertIgnores);
        self::assertSame(['owner_openid' => 'oauth-owner'], $db->updates[0]['data'] ?? null);
    }

    /** @dataProvider conflictingIntentProvider */
    public function testCheckoutRootRejectsConflictingIntentFundsFacts(array $existing, array $requested): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql) use ($existing): ?array {
            if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                return array_merge([
                    'id' => 73,
                    'channel' => 'alipay',
                    'amount' => 138.0,
                    'plan_type' => 'standard',
                    'phone' => '13900139000',
                    'owner_openid' => null,
                    'draft_id' => null,
                ], $existing);
            }
            return null;
        });

        self::assertFalse($this->persistIntent(
            $db,
            'FUNDS_CONFLICT_001',
            $requested['channel'] ?? 'alipay',
            $requested['amount'] ?? 138.0,
            $requested['plan_type'] ?? 'standard',
            $requested['phone'] ?? '13900139000'
        ));
        self::assertContains('rollback', $db->calls);
    }

    public static function conflictingIntentProvider(): array
    {
        return [
            'channel' => [[], ['channel' => 'wechat_jsapi']],
            'cross-channel-family' => [['channel' => 'wechat_jsapi'], ['channel' => 'stripe']],
            'amount' => [[], ['amount' => 198.0]],
            'plan' => [[], ['plan_type' => 'premium']],
            'phone' => [[], ['phone' => '13800138000']],
        ];
    }

    public function testCheckoutRootAllowsWechatMethodsWithinOneChannelFamily(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                return [
                    'id' => 74,
                    'channel' => 'wechat_jsapi',
                    'amount' => 138.0,
                    'plan_type' => 'standard',
                    'phone' => '13900139000',
                    'owner_openid' => null,
                    'draft_id' => null,
                ];
            }
            return null;
        });

        self::assertTrue($this->persistIntent($db, 'WECHAT_FAMILY_001', 'wechat_h5', 138.0, 'standard', '13900139000'));
        self::assertSame([], $db->insertIgnores);
        self::assertContains('commit', $db->calls);
    }

    public function testCheckoutRootRejectsConcurrentInsertWinnerConflictAndRollsBack(): void
    {
        $db = new class extends RecordingFakeDatabase {
            private int $intentReads = 0;

            public function getRow($sql, $params = [])
            {
                $sql = (string) $sql;
                $this->calls[] = 'select:' . $sql;
                if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                    $this->intentReads++;
                    return $this->intentReads === 1 ? null : [
                        'id' => 75,
                        'channel' => 'alipay',
                        'amount' => 198.0,
                        'plan_type' => 'premium',
                        'phone' => '13900139000',
                        'owner_openid' => null,
                        'draft_id' => null,
                    ];
                }
                return null;
            }

            public function insertIgnore($table, $data)
            {
                parent::insertIgnore($table, $data);
                return 0;
            }
        };

        self::assertFalse($this->persistIntent($db, 'INSERT_RACE_001', 'alipay', 138.0, 'standard', '13900139000'));
        self::assertCount(1, $db->insertIgnores);
        self::assertSame([], $db->updates);
        self::assertContains('rollback', $db->calls);
        self::assertNotContains('commit', $db->calls);
    }

    public function testCheckoutRootAcceptsConcurrentInsertWinnerWhenFactsMatch(): void
    {
        // insert 竞态落败后必须按 out_trade_no 重读 winner；
        // winner 资金事实一致时应幂等放行，且重读查询必须带订单参数。
        $db = new class extends RecordingFakeDatabase {
            private int $intentReads = 0;

            public function getRow($sql, $params = [])
            {
                $sql = (string) $sql;
                $this->calls[] = 'select:' . $sql;
                $this->queries[] = ['sql' => $sql, 'params' => $params];
                if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                    $this->intentReads++;
                    return $this->intentReads === 1 ? null : [
                        'id' => 80,
                        'channel' => 'alipay',
                        'amount' => 138.0,
                        'plan_type' => 'standard',
                        'phone' => '13900139000',
                        'owner_openid' => null,
                        'draft_id' => null,
                    ];
                }
                return null;
            }

            public function insertIgnore($table, $data)
            {
                parent::insertIgnore($table, $data);
                return 0;
            }
        };

        self::assertTrue($this->persistIntent($db, 'INSERT_RACE_002', 'alipay', 138.0, 'standard', '13900139000'));
        self::assertCount(1, $db->insertIgnores);
        self::assertSame([], $db->updates);
        $intentQueries = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'FROM wx_payment_intents') !== false;
        }));
        self::assertCount(2, $intentQueries);
        foreach ($intentQueries as $q) {
            self::assertSame(['INSERT_RACE_002'], $q['params'], 'intent 重读必须按 out_trade_no 定位');
        }
        self::assertContains('commit', $db->calls);
    }

    public function testCheckoutRootRejectsDeletedDraftEvenWhenOwnerMatches(): void
    {
        // FOR UPDATE 读回的 draft 已删除，即使 owner 匹配也必须拒绝；
        // 否则删除态草稿仍可绑定新支付意图。
        $db = new RecordingFakeDatabase(static function (string $sql, array $params): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
            }
            if (strpos($sql, 'FROM wx_drafts') !== false) {
                return ['id' => (int) ($params[0] ?? 91), 'status' => 'deleted', 'user_openid' => 'draft-owner'];
            }
            return null;
        });

        self::assertFalse($this->persistIntent($db, 'DELETED_DRAFT_001', 'alipay', 138.0, 'standard', '13900139000', 'draft-owner', 91));
        self::assertSame([], $db->insertIgnores);
        self::assertContains('rollback', $db->calls);
        self::assertNotContains('commit', $db->calls);
    }

    public function testCheckoutRootRejectsDraftWithWhitespaceOwner(): void
    {
        // draft.user_openid 只有空白时，resolveOwnerFromDraft 必须 trim 后视为空并拒绝；
        // 否则空白 owner 会穿透锁读、user 校验并写入 intent。
        $db = new RecordingFakeDatabase(static function (string $sql, array $params): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
            }
            if (strpos($sql, 'FROM wx_drafts') !== false) {
                return ['id' => (int) ($params[0] ?? 91), 'status' => 'active', 'user_openid' => ' '];
            }
            return null;
        });

        self::assertFalse($this->persistIntent($db, 'WS_DRAFT_OWNER_001', 'alipay', 138.0, 'standard', '13900139000', '', 91));
        self::assertSame([], $db->insertIgnores);
    }

    public function testCheckoutRootRejectsPaddedDraftOwner(): void
    {
        // 草稿 user_openid 首尾带空白时：resolve trim 成 'draft-owner'，
        // 与 FOR UPDATE 读回的原始 ' draft-owner ' 不一致 → 拒绝绑定。
        // 缺了 resolve 的 trim，填充值会穿透校验并写进 intent.owner_openid。
        $db = new RecordingFakeDatabase(static function (string $sql, array $params): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
            }
            if (strpos($sql, 'FROM wx_drafts') !== false) {
                return ['id' => (int) ($params[0] ?? 91), 'status' => 'active', 'user_openid' => ' draft-owner '];
            }
            return null;
        });

        self::assertFalse($this->persistIntent($db, 'PAD_DRAFT_OWNER_001', 'alipay', 138.0, 'standard', '13900139000', '', 91));
        self::assertSame([], $db->insertIgnores);
        self::assertContains('rollback', $db->calls);
    }

    public function testCheckoutRootMatchesPaddedStoredOwnerWithoutRewrite(): void
    {
        // 既有 intent owner 带首尾空白时应 trim 后比较；
        // 同主 replay 不得触发 owner 重写或误判冲突。
        $db = new RecordingFakeDatabase(static function (string $sql, array $params): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
            }
            if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                return [
                    'id' => 81, 'channel' => 'alipay', 'amount' => 138.0,
                    'plan_type' => 'standard', 'phone' => '13900139000',
                    'owner_openid' => ' oauth-owner ', 'draft_id' => null,
                ];
            }
            return null;
        });

        self::assertTrue($this->persistIntent($db, 'PADDED_OWNER_001', 'alipay', 138.0, 'standard', '13900139000', 'oauth-owner'));
        self::assertSame([], $db->updates, 'owner 已匹配时不得重写');
        self::assertContains('commit', $db->calls);
    }

    public function testCheckoutRootAttachesDraftToUnboundExistingIntent(): void
    {
        // 既有 intent draft_id 为空且同主时，应 CAS 补绑新 draft。
        $db = new RecordingFakeDatabase(static function (string $sql, array $params): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
            }
            if (strpos($sql, 'FROM wx_drafts') !== false) {
                return ['id' => (int) ($params[0] ?? 0), 'status' => 'active', 'user_openid' => 'oauth-owner'];
            }
            if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                return [
                    'id' => 82, 'channel' => 'alipay', 'amount' => 138.0,
                    'plan_type' => 'standard', 'phone' => '13900139000',
                    'owner_openid' => 'oauth-owner', 'draft_id' => null,
                ];
            }
            return null;
        });

        self::assertTrue($this->persistIntent($db, 'DRAFT_ATTACH_001', 'alipay', 138.0, 'standard', '13900139000', 'oauth-owner', 91));
        self::assertCount(1, $db->updates);
        self::assertSame(['draft_id' => 91], $db->updates[0]['data']);
        self::assertSame('id = ?', $db->updates[0]['where']);
        self::assertSame([82], $db->updates[0]['params']);
    }

    public function testCheckoutRootKeepsBoundDraftWhenRequestOmitsDraft(): void
    {
        // 既有 intent 已绑 draft_id=5，新请求不带 draft → 保持现状放行，不得误判冲突。
        $db = new RecordingFakeDatabase(static function (string $sql, array $params): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
            }
            if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                return [
                    'id' => 83, 'channel' => 'alipay', 'amount' => 138.0,
                    'plan_type' => 'standard', 'phone' => '13900139000',
                    'owner_openid' => 'oauth-owner', 'draft_id' => 5,
                ];
            }
            return null;
        });

        self::assertTrue($this->persistIntent($db, 'DRAFT_KEEP_001', 'alipay', 138.0, 'standard', '13900139000', 'oauth-owner'));
        self::assertSame([], $db->updates, '请求未带 draft 时不得改动既有绑定');
        self::assertContains('commit', $db->calls);
    }

    public function testCheckoutRootRejectsConflictingAuthenticatedOwnerAndRollsBack(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql, array $params): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
            }
            if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                return [
                    'id' => 72,
                    'channel' => 'alipay',
                    'amount' => 138.0,
                    'plan_type' => 'standard',
                    'phone' => '13900139000',
                    'owner_openid' => 'first-owner',
                    'draft_id' => null,
                ];
            }
            return null;
        });

        self::assertFalse($this->persistIntent(
            $db,
            'OWNER_CONFLICT_001',
            'alipay',
            138.0,
            'standard',
            '13900139000',
            'second-owner'
        ));
        self::assertSame([], $db->updates);
        self::assertContains('rollback', $db->calls);
        self::assertNotContains('commit', $db->calls);
    }

    public function testCheckoutRootDerivesAnonymousSessionOwnerFromLockedDraft(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function getRow($sql, $params = [])
            {
                $sql = (string) $sql;
                $this->calls[] = 'select:' . $sql;
                if (strpos($sql, 'FROM wx_drafts') !== false) {
                    return ['id' => 91, 'status' => 'active', 'user_openid' => 'draft-owner'];
                }
                if (strpos($sql, 'FROM wx_users') !== false) {
                    return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
                }
                return null;
            }
        };

        self::assertTrue($this->persistIntent($db, 'DRAFT_OWNER_001', 'alipay', 198.0, 'premium', '13900139000', '', 91));
        self::assertSame('draft-owner', $db->insertIgnores[0]['data']['owner_openid'] ?? null);
        self::assertSame(91, $db->insertIgnores[0]['data']['draft_id'] ?? null);
        $calls = implode("\n", $db->calls);
        self::assertStringContainsString('SELECT status, user_openid FROM wx_drafts WHERE id = ? LIMIT 1', $calls);
        self::assertStringContainsString('SELECT openid, username FROM wx_users WHERE openid = ? LIMIT 1 FOR UPDATE', $calls);
        self::assertStringContainsString('SELECT id, status, user_openid FROM wx_drafts WHERE id = ? LIMIT 1 FOR UPDATE', $calls);
        self::assertContains('commit', $db->calls);
    }

    public function testCheckoutRootDoesNotUsePhoneWideOwnershipLookup(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function getRow($sql, $params = [])
            {
                $this->calls[] = 'select:' . (string) $sql;
                return null;
            }
        };

        self::assertTrue($this->persistIntent($db, 'PHONE_SCOPE_001', 'alipay', 138.0, 'standard', '13900139000'));
        $calls = implode("\n", $db->calls);
        self::assertDoesNotMatchRegularExpression('/FROM wx_(?:users|payment_intents).*WHERE\s+phone\s*=\s*\?/i', $calls);
        self::assertSame(null, $db->insertIgnores[0]['data']['owner_openid'] ?? null);
        self::assertContains('commit', $db->calls);
    }

    public function testAlipayAuditRootRejectsUnencodableCallbackAndRollsBack(): void
    {
        $db = new PaymentPersistenceRootCharacterizationDatabase();
        $this->setDatabase($db);
        $resource = fopen('php://memory', 'r');

        try {
            AlipayNotifyHandler::recordStopRetryAudit(
                'alipay_callback_json',
                new RuntimeException('callback failed'),
                ['trade_no' => 'txn_bad_json', 'callback_resource' => $resource]
            );
            self::fail('unencodable callback data must fail closed');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('JSON encode failed', $e->getMessage());
        } finally {
            if (is_resource($resource)) {
                fclose($resource);
            }
        }

        self::assertSame([], $db->insertIgnores);
        self::assertContains('rollback', $db->calls);
        self::assertNotContains('commit', $db->calls);
    }

    public function testWechatAuditRootStrictSubjectReadFailureRollsBackWithoutInsert(): void
    {
        $db = new PaymentPersistenceRootCharacterizationDatabase();
        $db->failStrictRead = true;
        $this->setDatabase($db);

        try {
            WechatNotifyHandler::recordStopRetryAudit(
                'wechat_subject_read',
                new RuntimeException('callback failed'),
                '<xml><transaction_id>txn_strict_failure</transaction_id><openid>subject-openid</openid></xml>'
            );
            self::fail('strict subject read failure must escape');
        } catch (RuntimeException $e) {
            self::assertSame('strict subject read unavailable', $e->getMessage());
        }

        self::assertSame([], $db->insertIgnores);
        self::assertContains('rollback', $db->calls);
        self::assertNotContains('commit', $db->calls);
    }

    public function testAlipayAuditRootDerivesDurableIdempotencyKeyFromOrder(): void
    {
        $db = new PaymentPersistenceRootCharacterizationDatabase();
        $this->setDatabase($db);

        AlipayNotifyHandler::recordStopRetryAudit(
            'alipay_amount_guard',
            new RuntimeException('amount check failed'),
            ['out_trade_no' => 'WXC202606060001', 'total_amount' => '138.00']
        );

        $row = $db->insertIgnores[0]['data'];
        self::assertStringStartsWith('pvx_', (string) ($row['transaction_id'] ?? ''));
        self::assertSame('WXC202606060001', $row['out_trade_no'] ?? null);
        self::assertSame(PendingVoucherStatus::FAILED, $row['status'] ?? null);
    }

    public function testAlipayAuditRootRejectsMissingIdempotencyFacts(): void
    {
        $db = new PaymentPersistenceRootCharacterizationDatabase();
        $this->setDatabase($db);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('idempotency key');
        AlipayNotifyHandler::recordStopRetryAudit(
            'alipay_amount_guard',
            new RuntimeException('amount check failed'),
            ['total_amount' => '138.00']
        );
    }

    public function testWechatAuditRootDoesNotCommitCallerOwnedTransaction(): void
    {
        $db = new PaymentPersistenceRootCharacterizationDatabase();
        $this->setDatabase($db);
        $db->beginTransaction();

        WechatNotifyHandler::recordStopRetryAudit(
            'wechat_pay',
            new RuntimeException('temporary failure'),
            '<xml><transaction_id>txn_outer</transaction_id><out_trade_no>ORDER_OUTER</out_trade_no></xml>'
        );

        self::assertTrue($db->inTransaction());
        self::assertNotContains('commit', $db->calls);
        $db->rollback();
    }

    public function testAlipayAuditRootDerivesDraftOwnerWhenIntentIsMissing(): void
    {
        $db = new PaymentPersistenceRootCharacterizationDatabase();
        $this->setDatabase($db);

        AlipayNotifyHandler::recordStopRetryAudit(
            'alipay_amount_intent_missing',
            new RuntimeException('intent missing'),
            [
                'trade_no' => 'txn_missing_intent_draft_owner',
                'out_trade_no' => 'MISSING_INTENT_DRAFT_OWNER_001',
                'total_amount' => '138.00',
                'passback_params' => urlencode('p=13900139000&d=91'),
            ]
        );

        self::assertSame('subject-openid', $db->insertIgnores[0]['data']['openid'] ?? null);
        $calls = implode("\n", $db->calls);
        self::assertStringContainsString('SELECT status, user_openid FROM wx_drafts WHERE id = ? LIMIT 1', $calls);
        self::assertStringContainsString('FOR UPDATE', $calls);
    }

    public function testCheckoutRootRejectsConflictingDraftBindingAndRollsBack(): void
    {
        // 既有 intent 已绑 draft_id=7，新请求 draft_id=5 → 必须拒绝，
        // 否则同一支付意图会被静默改绑到别的草稿主体。
        $db = new RecordingFakeDatabase(static function (string $sql, array $params): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
            }
            if (strpos($sql, 'FROM wx_drafts') !== false) {
                return ['id' => (int) ($params[0] ?? 0), 'status' => 'active', 'user_openid' => 'owner-openid'];
            }
            if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                return [
                    'id' => 76, 'channel' => 'alipay', 'amount' => 138.0,
                    'plan_type' => 'standard', 'phone' => '13900139000',
                    'owner_openid' => 'owner-openid', 'draft_id' => 7,
                ];
            }
            return null;
        });

        self::assertFalse($this->persistIntent($db, 'DRAFT_BIND_001', 'alipay', 138.0, 'standard', '13900139000', 'owner-openid', 5));
        self::assertSame([], $db->updates, '冲突草稿绑定不得写任何更新');
        self::assertContains('rollback', $db->calls);
        self::assertNotContains('commit', $db->calls);
    }

    public function testCheckoutRootBindsDraftWhenExistingRowIsUnbound(): void
    {
        // 既有 intent draft_id=0（未绑定），新请求带 draft_id=5 →
        // 应 CAS 更新绑定，并只用 id 定位行。
        $db = new RecordingFakeDatabase(static function (string $sql, array $params): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
            }
            if (strpos($sql, 'FROM wx_drafts') !== false) {
                return ['id' => (int) ($params[0] ?? 0), 'status' => 'active', 'user_openid' => 'owner-openid'];
            }
            if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                return [
                    'id' => 77, 'channel' => 'alipay', 'amount' => 138.0,
                    'plan_type' => 'standard', 'phone' => '13900139000',
                    'owner_openid' => 'owner-openid', 'draft_id' => 0,
                ];
            }
            return null;
        });

        self::assertTrue($this->persistIntent($db, 'DRAFT_BIND_002', 'alipay', 138.0, 'standard', '13900139000', 'owner-openid', 5));
        self::assertCount(1, $db->updates);
        self::assertSame('wx_payment_intents', $db->updates[0]['table']);
        self::assertSame(['draft_id' => 5], $db->updates[0]['data']);
        self::assertSame('id = ?', $db->updates[0]['where']);
        self::assertSame([77], $db->updates[0]['params']);
    }

    public function testCheckoutRootRejectsIntentRowWithoutUsableId(): void
    {
        // FOR UPDATE 读回的 intent 行 id<=0 → 不得继续完成 ownership 更新。
        foreach ([['id' => 0], ['id' => null]] as $brokenId) {
            $db = new RecordingFakeDatabase(static function (string $sql, array $params) use ($brokenId): ?array {
                if (strpos($sql, 'FROM wx_users') !== false) {
                    return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
                }
                if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                    return array_merge([
                        'id' => 78, 'channel' => 'alipay', 'amount' => 138.0,
                        'plan_type' => 'standard', 'phone' => '13900139000',
                        'owner_openid' => 'owner-openid', 'draft_id' => null,
                    ], $brokenId);
                }
                return null;
            });

            self::assertFalse(
                $this->persistIntent($db, 'BROKEN_ID_001', 'alipay', 138.0, 'standard', '13900139000', 'owner-openid'),
                'id 不可用的既有 intent 行不得完成 ownership 更新'
            );
            self::assertSame([], $db->updates);
            self::assertContains('rollback', $db->calls);
        }
    }

    public function testCheckoutRootMatchesAmountsByRoundedFen(): void
    {
        // 金额以分为单位按 round 对齐：0.295 与 0.30 相差不足一分时不算冲突，
        // 反向同样成立。floor 会产生一分漂移，必须被拒绝。
        foreach ([[0.295, 0.30], [0.30, 0.295]] as [$existingAmount, $requestedAmount]) {
            $db = new RecordingFakeDatabase(static function (string $sql) use ($existingAmount): ?array {
                if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                    return [
                        'id' => 79, 'channel' => 'alipay', 'amount' => $existingAmount,
                        'plan_type' => 'standard', 'phone' => '13900139000',
                        'owner_openid' => null, 'draft_id' => null,
                    ];
                }
                return null;
            });

            self::assertTrue(
                $this->persistIntent($db, 'FEN_MATCH_' . (int) round($requestedAmount * 1000), 'alipay', $requestedAmount, 'standard', '13900139000'),
                sprintf('既有 %.3f 与请求 %.3f 按四舍五入分位一致，应视为同一意图', $existingAmount, $requestedAmount)
            );
            self::assertContains('commit', $db->calls);
        }
    }

    public function testCheckoutRootRejectsIntentRowWithMissingAmount(): void
    {
        // 既有 intent 缺 amount 事实时必须 fail closed：
        // 请求金额 1.00 与缺失值不符，不得按默认分位放行。
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                return [
                    'id' => 84, 'channel' => 'alipay', 'amount' => null,
                    'plan_type' => 'standard', 'phone' => '13900139000',
                    'owner_openid' => null, 'draft_id' => null,
                ];
            }
            return null;
        });

        self::assertFalse($this->persistIntent($db, 'MISSING_AMOUNT_001', 'alipay', 1.0, 'standard', '13900139000'));
        self::assertSame([], $db->updates);
        self::assertContains('rollback', $db->calls);
    }

    public function testCheckoutRootAcceptsSameDraftBindingReadAsString(): void
    {
        // mysqli 按字符串返回整数列：draft_id '5' 与请求 5 是同一绑定，
        // 严格类型比较误判冲突会把合法复购 fail 掉。
        $db = new RecordingFakeDatabase(static function (string $sql, array $params): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
            }
            if (strpos($sql, 'FROM wx_drafts') !== false) {
                return ['id' => (int) ($params[0] ?? 0), 'status' => 'active', 'user_openid' => 'owner-openid'];
            }
            if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                return [
                    'id' => 85, 'channel' => 'alipay', 'amount' => 138.0,
                    'plan_type' => 'standard', 'phone' => '13900139000',
                    'owner_openid' => 'owner-openid', 'draft_id' => '5',
                ];
            }
            return null;
        });

        self::assertTrue($this->persistIntent($db, 'DRAFT_STR_001', 'alipay', 138.0, 'standard', '13900139000', 'owner-openid', 5));
        self::assertSame([], $db->updates, '同一绑定不得触发重写');
        self::assertContains('commit', $db->calls);
    }

    public function testCheckoutRootScopesLocksBySubjectAndIdentifier(): void
    {
        // draft owner 派生 / draft 锁 / intent 锁三处查询都必须带主体参数；
        // 参数丢失意味着锁错了行或锁了别的账号。
        $db = new RecordingFakeDatabase(static function (string $sql, array $params): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
            }
            if (strpos($sql, 'FROM wx_drafts') !== false) {
                return ['id' => (int) ($params[0] ?? 0), 'status' => 'active', 'user_openid' => 'draft-owner'];
            }
            return null;
        });

        self::assertTrue($this->persistIntent($db, 'SCOPE_001', 'alipay', 138.0, 'standard', '13900139000', '', 91));

        $draftQueries = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'FROM wx_drafts') !== false;
        }));
        self::assertCount(2, $draftQueries);
        foreach ($draftQueries as $q) {
            self::assertSame([91], $q['params'], 'wx_drafts 查询必须带 draftId 参数');
        }

        $intentQueries = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'FROM wx_payment_intents') !== false;
        }));
        self::assertCount(1, $intentQueries);
        self::assertSame(['SCOPE_001'], $intentQueries[0]['params'], 'intent 锁查询必须按 out_trade_no 定位');

        $insert = $db->insertIgnores[0]['data'];
        foreach (['out_trade_no', 'channel', 'amount', 'plan_type', 'phone', 'draft_id', 'status'] as $field) {
            self::assertArrayHasKey($field, $insert);
        }
        self::assertSame('SCOPE_001', $insert['out_trade_no']);
        self::assertSame('alipay', $insert['channel']);
        self::assertSame(138.0, $insert['amount']);
        self::assertSame('draft-owner', $insert['owner_openid']);
    }

    public function testResumeRootRejectsMissingOrderWithoutTypeError(): void
    {
        $db = new RecordingFakeDatabase(null);
        $this->setDatabase($db);

        self::assertNull((new PaymentPersistenceCheckoutRoot())->reusablePendingPayOrderNumber(
            '20260723120000beef0099',
            'subject-openid'
        ));
    }

    public function testResumeRootRejectsEmptyOpenid(): void
    {
        // openid 为空时必须在查询前就拒绝，不得落到 order lookup。
        $db = new RecordingFakeDatabase([
            'order_number' => 'RESUME_OPENID_001',
            'pay_number' => '13900139000',
            'pay_time_stamp' => 0,
            'submit_time' => date('Y-m-d H:i:s'),
            'order_state' => 'created',
        ]);
        $this->setDatabase($db);

        self::assertNull((new PaymentPersistenceCheckoutRoot())->reusablePendingPayOrderNumber(
            '20260723120000beef0002',
            ''
        ));
        self::assertSame([], $db->queries, '空 openid 不得触发订单查询');
    }

    public function testResumeRootRejectsUnusableStoredPhone(): void
    {
        foreach (['not-a-phone', '13900139', ''] as $storedPhone) {
            $db = new RecordingFakeDatabase([
                'order_number' => '20260723120000beef0003',
                'pay_number' => $storedPhone,
                'pay_time_stamp' => 0,
                'submit_time' => date('Y-m-d H:i:s'),
                'order_state' => 'created',
            ]);
            $this->setDatabase($db);

            self::assertNull(
                (new PaymentPersistenceCheckoutRoot())->reusablePendingPayOrderNumber(
                    '20260723120000beef0003',
                    'subject-openid'
                ),
                sprintf('不可用的存库手机号 %s 不得恢复续付', var_export($storedPhone, true))
            );
        }
    }

    public function testResumeRootTrimsStoredPhoneBeforeValidation(): void
    {
        // 存库手机号允许首尾空白；trim 后才进入手机号校验。
        $db = new RecordingFakeDatabase([
            'order_number' => '20260723120000beef0005',
            'pay_number' => ' 13900139000 ',
            'pay_time_stamp' => 0,
            'submit_time' => date('Y-m-d H:i:s'),
            'order_state' => 'created',
        ]);
        $this->setDatabase($db);

        self::assertSame(
            '20260723120000beef0005',
            (new PaymentPersistenceCheckoutRoot())->reusablePendingPayOrderNumber(
                '20260723120000beef0005',
                'subject-openid'
            ),
            'trim 后合法的手机号必须允许恢复续付'
        );
    }

    public function testResumeRootRejectsCanceledOrderWithPaddedMixedCaseState(): void
    {
        foreach (['Canceled', ' canceled ', 'CANCELED', 'canceled'] as $state) {
            $db = new RecordingFakeDatabase([
                'order_number' => '20260723120000beef0004',
                'pay_number' => '13900139000',
                'pay_time_stamp' => 0,
                'submit_time' => date('Y-m-d H:i:s'),
                'order_state' => $state,
            ]);
            $this->setDatabase($db);

            self::assertNull(
                (new PaymentPersistenceCheckoutRoot())->reusablePendingPayOrderNumber(
                    '20260723120000beef0004',
                    'subject-openid'
                ),
                sprintf('订单状态 %s 必须视为已取消，不得恢复续付', var_export($state, true))
            );
        }
    }

    public function testResumeRootIssuesCheckoutWithPlanAmountAndNormalizedSpecies(): void
    {
        $db = new RecordingFakeDatabase([
            'order_number' => '20260723120000beef0001',
            'pay_number' => '13900139000',
            'pay_plan' => (float) ConfigLoader::getPlans()['standard']['price'],
            'vip_days' => (int) (ConfigLoader::getPlans()['standard']['days'] ?? 0),
            'pay_time_stamp' => 0,
            'submit_time' => date('Y-m-d H:i:s'),
            'order_state' => 'created',
            'pay_species' => 'cat ',
            'pay_name' => '联系 人',
            'pay_petname' => 'momo',
            'pay_photos' => '["a.jpg"]',
        ]);
        $this->setDatabase($db);
        $GLOBALS['_SESSION'] = [];

        $outcome = (new PaymentPersistenceCheckoutRoot())->resumeOutcome(
            '20260723120000beef0001',
            'subject-openid',
            'nonexistent-plan',
            'alipay'
        );

        self::assertNotNull($outcome);
        self::assertNotSame('', $outcome->checkoutId);
        $entry = $_SESSION['wxc_checkout_entries'][$outcome->checkoutId] ?? null;
        self::assertIsArray($entry);
        self::assertSame(
            (float) ConfigLoader::getPlans()['standard']['price'],
            (float) ($entry['amount'] ?? 0.0),
            '续付金额必须来自订单匹配到的套餐价'
        );
        self::assertSame('CAT', $entry['species'] ?? null, 'species 必须归一化为大写');
        self::assertSame('联系 人', $entry['summary']['contact_name'] ?? null);
        self::assertSame('momo', $entry['summary']['pet_name'] ?? null);
        self::assertSame(['a.jpg'], $entry['summary']['photos'] ?? null);
    }

    public function testResumeSummaryCastsOrderFieldsToString(): void
    {
        // 订单字段可能以非字符串类型返回（如 int），summary 契约要求全部归一化为字符串。
        $db = new RecordingFakeDatabase([
            'order_number' => '20260723120000beef0007',
            'pay_plan' => '138.00',
            'pay_number' => '13900139000',
            'pay_time_stamp' => 0,
            'submit_time' => date('Y-m-d H:i:s'),
            'order_state' => 'created',
            'pay_name' => 1001,
            'pay_petname' => 1002,
            'pay_pettype' => 1003,
            'pay_petsex' => 1004,
            'pay_petsize' => 1005,
            'pay_furcolor' => 1006,
            'pay_losttime' => 1007,
            'pay_lostarea' => 1008,
            'pay_lostlocation' => 1009,
            'pay_content' => 1010,
            'pay_photos' => '[]',
        ]);
        $this->setDatabase($db);
        $GLOBALS['_SESSION'] = [];

        $outcome = (new PaymentPersistenceCheckoutRoot())->resumeOutcome(
            '20260723120000beef0007',
            'subject-openid',
            'standard',
            'alipay'
        );

        self::assertNotNull($outcome);
        $summary = $_SESSION['wxc_checkout_entries'][$outcome->checkoutId]['summary'] ?? null;
        self::assertIsArray($summary);
        $expected = [
            'contact_name' => '1001',
            'pet_name' => '1002',
            'breed' => '1003',
            'gender' => '1004',
            'size' => '1005',
            'color' => '1006',
            'lost_date' => '1007',
            'lost_area' => '1008',
            'lost_location' => '1009',
            'description' => '1010',
        ];
        foreach ($expected as $field => $value) {
            self::assertSame($value, $summary[$field] ?? null, "summary.{$field} 必须是字符串");
        }
    }

    public function testResumeOutcomeTrimsStoredPhoneBeforeIssuingCheckout(): void
    {
        // resolve() 路径同样先 trim 再校验手机号；签发的 checkout 记录规范化后的号码。
        $db = new RecordingFakeDatabase([
            'order_number' => '20260723120000beef0006',
            'pay_plan' => '138.00',
            'pay_number' => ' 13900139000 ',
            'pay_time_stamp' => 0,
            'submit_time' => date('Y-m-d H:i:s'),
            'order_state' => 'created',
        ]);
        $this->setDatabase($db);
        $GLOBALS['_SESSION'] = [];

        $outcome = (new PaymentPersistenceCheckoutRoot())->resumeOutcome(
            '20260723120000beef0006',
            'subject-openid',
            'standard',
            'alipay'
        );

        self::assertNotNull($outcome, 'trim 后合法的手机号必须允许签发续付 checkout');
        $entry = $_SESSION['wxc_checkout_entries'][$outcome->checkoutId] ?? null;
        self::assertSame('13900139000', $entry['phone'] ?? null);
    }

    public function testCheckoutRootReturnsNullDraftForBlankOpenid(): void
    {
        $db = new RecordingFakeDatabase(['id' => 55, 'status' => 'active', 'user_openid' => '']);
        $this->setDatabase($db);

        self::assertNull((new PaymentPersistenceCheckoutRoot())->activeDraftId(''));
        self::assertSame([], $db->queries, '空 openid 不得触发草稿查询');
    }

    private function persistIntent(
        RecordingFakeDatabase $db,
        string $orderNumber,
        string $method,
        float $price,
        string $planType,
        string $phone,
        string $ownerOpenid = '',
        ?int $draftId = null
    ): bool {
        $this->setDatabase($db);
        return (new PaymentPersistenceCheckoutRoot())->persist(
            $orderNumber,
            $method,
            $price,
            $planType,
            $phone,
            $ownerOpenid,
            $draftId
        );
    }

    private function setDatabase(RecordingFakeDatabase $db): void
    {
        wxc_test_database_instance_property()->setValue(null, $db);
    }
}

final class PaymentPersistenceCheckoutRoot extends CheckoutHandoff
{
    public function persist(
        string $orderNumber,
        string $method,
        float $price,
        string $planType,
        string $phone,
        string $ownerOpenid,
        ?int $draftId
    ): bool {
        return $this->recordPaymentIntent(
            $orderNumber,
            $method,
            $price,
            $planType,
            $phone,
            $ownerOpenid,
            $draftId
        );
    }

    public function resumeOutcome(
        string $orderNumber,
        string $openid,
        string $planType,
        string $method
    ) {
        // 无返回类型：CheckoutResumeOutcome 属 Internal/，测试不得直接引用类名
        return $this->resolveResumeOutcome($orderNumber, $openid, $planType, $method);
    }

    public function activeDraftId(string $openid): ?int
    {
        return $this->resolveActiveDraftId($openid);
    }
}
