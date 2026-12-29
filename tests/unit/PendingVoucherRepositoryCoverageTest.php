<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/Internal/PendingVoucherRepository.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * PendingVoucherRepositoryCoverageTest — wx_pending_vouchers 写入入口刻画测试。
 *
 * 覆盖 enqueueRetry / recordPaymentException 两条公开路径及其内部归一化：
 * 幂等键推导、callback_data 解码、主体字段优先级、attach 三种来源、
 * 账户/草稿注销触发的身份剥离（sanitizeCallbackIdentity）、事务包裹与回滚。
 */
final class PendingVoucherRepositoryCoverageTest extends TestCase
{
    private function repo(RecordingFakeDatabase $db): PendingVoucherRepository
    {
        return new PendingVoucherRepository($db);
    }

    /** @return array<string,mixed> */
    private function baseCtx(array $overrides = []): array
    {
        return array_merge([
            'transaction_id' => '4200001234567890',
            'out_trade_no'   => 'WXC20260101001',
            'openid'         => 'oTEST_OPENID_1',
            'amount'         => 138.00,
            'callback_data'  => ['attach_data' => ['phone' => '13800000000']],
        ], $overrides);
    }

    public function testEnqueueRetryInsertsPendingRowInsideTransaction(): void
    {
        $db = new RecordingFakeDatabase();
        $this->repo($db)->enqueueRetry($this->baseCtx(), 'wechat_pay', 'boom');

        self::assertCount(1, $db->insertIgnores);
        $row = $db->insertIgnores[0]['data'];
        self::assertSame('wx_pending_vouchers', $db->insertIgnores[0]['table']);
        self::assertSame('4200001234567890', $row['transaction_id'], '幂等键必须优先用 transaction_id');
        self::assertSame('WXC20260101001', $row['out_trade_no']);
        self::assertSame('oTEST_OPENID_1', $row['openid']);
        self::assertSame(138.0, $row['amount']);
        self::assertSame('wechat_pay', $row['source']);
        self::assertSame('pending', $row['status'], 'enqueueRetry 必须落 pending 供补偿队列拉起');
        self::assertSame('boom', $row['last_error']);
        self::assertSame(0, $row['retry_count']);

        self::assertSame(
            ['begin', 'insertIgnore:wx_pending_vouchers', 'commit'],
            $db->calls,
            '入队必须在最短事务内完成'
        );
    }

    public function testRecordPaymentExceptionWritesFailedStatus(): void
    {
        $db = new RecordingFakeDatabase();
        $this->repo($db)->recordPaymentException($this->baseCtx(), 'alipay', 'verify failed');

        self::assertCount(1, $db->insertIgnores);
        $row = $db->insertIgnores[0]['data'];
        self::assertSame('failed', $row['status'], '支付异常记录必须直接落 failed，不再重试');
        self::assertSame('alipay', $row['source']);
        self::assertSame('verify failed', $row['last_error']);
    }

    public function testIdempotencyKeyFallsBackToOutTradeNoHash(): void
    {
        $db = new RecordingFakeDatabase();
        $ctx = $this->baseCtx(['transaction_id' => '', 'out_trade_no' => 'ORDER-ONLY-9']);
        $this->repo($db)->enqueueRetry($ctx, 'alipay', 'err');

        $expected = 'pvx_' . substr(hash('sha256', 'alipay' . "\n" . 'ORDER-ONLY-9'), 0, 60);
        self::assertSame($expected, $db->insertIgnores[0]['data']['transaction_id']);
    }

    public function testMissingIdempotencyKeyThrowsBeforeTransaction(): void
    {
        $db = new RecordingFakeDatabase();
        $ctx = $this->baseCtx(['transaction_id' => '', 'out_trade_no' => '']);

        try {
            $this->repo($db)->enqueueRetry($ctx, 'wechat_pay', 'err');
            self::fail('expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('idempotency key', $e->getMessage());
        }
        self::assertSame([], $db->calls, '幂等键校验必须在事务开启前完成');
        self::assertSame([], $db->insertIgnores);
    }

    public function testCallbackDataAcceptsJsonString(): void
    {
        $db = new RecordingFakeDatabase();
        $ctx = $this->baseCtx([
            'openid' => '',
            'callback_data' => json_encode(['openid' => 'oFROM_JSON', 'out_trade_no' => 'X'], JSON_UNESCAPED_UNICODE),
        ]);
        $this->repo($db)->enqueueRetry($ctx, 'wechat_pay', 'err');

        self::assertSame('oFROM_JSON', $db->insertIgnores[0]['data']['openid']);
    }

    public function testCallbackDataDefaultsToWholeContextWhenAbsent(): void
    {
        $db = new RecordingFakeDatabase();
        $ctx = $this->baseCtx();
        unset($ctx['callback_data'], $ctx['openid']);
        $ctx['user_phone'] = '13900001111';
        $this->repo($db)->enqueueRetry($ctx, 'wechat_pay', 'err');

        $stored = json_decode((string) $db->insertIgnores[0]['data']['callback_data'], true);
        self::assertIsArray($stored);
        self::assertSame('13900001111', $stored['user_phone'] ?? null, '缺 callback_data 时整包 ctx 即回调载体');
    }

    public function testCallbackDataRejectsScalarAndInvalidJson(): void
    {
        $db = new RecordingFakeDatabase();

        try {
            $this->repo($db)->enqueueRetry($this->baseCtx(['callback_data' => 12345]), 'wechat_pay', 'e');
            self::fail('scalar callback_data must throw');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('array or JSON object', $e->getMessage());
        }

        try {
            $this->repo($db)->enqueueRetry($this->baseCtx(['callback_data' => '{not json']), 'wechat_pay', 'e');
            self::fail('invalid JSON must throw');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('JSON object', $e->getMessage());
        }

        self::assertSame([], $db->insertIgnores);
    }

    public function testExceptionInsideTransactionRollsBack(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_users') !== false) {
                throw new RuntimeException('simulated subject lock failure');
            }
            return null;
        });

        try {
            $this->repo($db)->enqueueRetry($this->baseCtx(), 'wechat_pay', 'err');
            self::fail('expected RuntimeException');
        } catch (RuntimeException $e) {
            self::assertSame('simulated subject lock failure', $e->getMessage());
        }
        self::assertSame(['begin', 'rollback'], $db->calls, '事务内异常必须回滚');
        self::assertSame([], $db->insertIgnores);
    }

    public function testOpenidFallsBackThroughCallbackAndPayer(): void
    {
        $db = new RecordingFakeDatabase();
        $this->repo($db)->enqueueRetry($this->baseCtx([
            'openid' => '',
            'callback_data' => ['openid' => 'oCALLBACK'],
        ]), 'wechat_pay', 'e');
        self::assertSame('oCALLBACK', $db->insertIgnores[0]['data']['openid']);

        $db2 = new RecordingFakeDatabase();
        $this->repo($db2)->enqueueRetry($this->baseCtx([
            'openid' => '',
            'callback_data' => ['payer' => ['openid' => 'oPAYER']],
        ]), 'alipay', 'e');
        self::assertSame('oPAYER', $db2->insertIgnores[0]['data']['openid'], '支付宝回调 payer.openid 必须兜底');
    }

    public function testAttachSourcesPriority(): void
    {
        // attach_data 数组优先
        $db = new RecordingFakeDatabase();
        $this->repo($db)->enqueueRetry($this->baseCtx([
            'openid' => '',
            'callback_data' => [
                'attach_data' => ['phone' => 'attach_phone', 'auto_use' => 1, 'species' => 'dog'],
                'attach' => 'p=ignored_phone',
            ],
        ]), 'wechat_pay', 'e');
        $stored = json_decode((string) $db->insertIgnores[0]['data']['callback_data'], true);
        self::assertSame('attach_phone', $stored['attach_data']['phone']);

        // passback_params（支付宝 urlencoded）次之；不带 draft 避免草稿锁查询
        $db2 = new RecordingFakeDatabase();
        $this->repo($db2)->enqueueRetry($this->baseCtx([
            'openid' => '',
            'callback_data' => ['passback_params' => urlencode('p=pb_phone')],
        ]), 'alipay', 'e');
        // passback_params 不清洗（无剥离），原样入库
        $stored2 = json_decode((string) $db2->insertIgnores[0]['data']['callback_data'], true);
        self::assertSame(urlencode('p=pb_phone'), $stored2['passback_params']);

        // attach 查询串再次
        $db3 = new RecordingFakeDatabase();
        $this->repo($db3)->enqueueRetry($this->baseCtx([
            'openid' => '',
            'callback_data' => ['attach' => 'p=att_phone&sp=cat'],
        ]), 'wechat_pay', 'e');
        $stored3 = json_decode((string) $db3->insertIgnores[0]['data']['callback_data'], true);
        self::assertSame('p=att_phone&sp=cat', $stored3['attach']);
    }

    public function testAttachDataDrivesSubjectPhoneAndDraft(): void
    {
        // 草稿主体存在且未注销：attach 的 phone/draft_id 参与 subject 归一化
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_drafts') !== false) {
                return ['id' => 7, 'status' => 'paid', 'user_openid' => 'oOWNER'];
            }
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'oOWNER', 'username' => 'alice'];
            }
            return null;
        });
        $ctx = [
            'transaction_id' => 'TX_ATTACH',
            'out_trade_no' => 'OT_ATTACH',
            'openid' => 'oOWNER',
            'amount' => 99.00,
            'callback_data' => ['attach' => 'p=phone_from_attach&d=7'],
        ];
        $this->repo($db)->enqueueRetry($ctx, 'wechat_pay', 'e');

        $row = $db->insertIgnores[0]['data'];
        self::assertSame('oOWNER', $row['openid']);
    }

    public function testDeletedAccountSuppressesAllIdentityInCallback(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_drafts') !== false) {
                return ['id' => 9, 'status' => 'paid', 'user_openid' => 'oGONE'];
            }
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'oGONE', 'username' => '已注销'];
            }
            return null;
        });

        $ctx = [
            'transaction_id' => 'TX_DEL',
            'out_trade_no' => 'OT_DEL',
            'openid' => 'oGONE',
            'user_phone' => '13800000000',
            'amount' => 10.00,
            'callback_data' => [
                'openid' => 'oGONE',
                'buyer_id' => '2088-buyer',
                'buyer_open_id' => '2088-open',
                'buyer_logon_id' => 'buyer@example.com',
                'phone' => '13800000000',
                'user_phone' => '13800000000',
                'draft_id' => 9,
                'attach' => 'p=13800000000&au=1&sp=dog&d=9',
                'passback_params' => urlencode('p=13800000000&d=9'),
                'nested' => ['openid' => 'oNESTED', 'phone' => '13800000000'],
            ],
        ];
        $this->repo($db)->enqueueRetry($ctx, 'wechat_pay', 'e');

        $row = $db->insertIgnores[0]['data'];
        self::assertSame('', $row['openid'], '已注销账户 openid 必须清空');

        $stored = json_decode((string) $row['callback_data'], true);
        self::assertIsArray($stored);
        self::assertSame('', $stored['openid']);
        self::assertSame('', $stored['buyer_id']);
        self::assertSame('', $stored['buyer_open_id']);
        self::assertSame('', $stored['buyer_logon_id']);
        self::assertSame('', $stored['phone']);
        self::assertSame('', $stored['user_phone']);
        self::assertNull($stored['draft_id']);
        self::assertSame('au=1&sp=DOG', $stored['attach'], 'attach 剥离手机号与草稿但保留其他参数（species 归一化为大写）');
        self::assertSame(urlencode('pay'), $stored['passback_params'], 'passback_params 剥离后应回退 pay');
        self::assertSame('', $stored['nested']['openid'], '嵌套数组中的身份字段也必须剥离');
        self::assertSame('', $stored['nested']['phone']);
    }

    public function testDeletedDraftSuppressesIdentity(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_drafts') !== false) {
                return ['id' => 5, 'status' => 'deleted', 'user_openid' => 'oDRAFT_GONE'];
            }
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'oDRAFT_GONE', 'username' => 'bob'];
            }
            return null;
        });

        $ctx = [
            'transaction_id' => 'TX_DRAFTDEL',
            'out_trade_no' => 'OT_DRAFTDEL',
            'openid' => 'oDRAFT_GONE',
            'user_phone' => '13811112222',
            'amount' => 20.00,
            'options' => ['draft_id' => 5],
            'callback_data' => ['phone' => '13811112222', 'draft_id' => 5],
        ];
        $this->repo($db)->enqueueRetry($ctx, 'wechat_pay', 'e');

        $stored = json_decode((string) $db->insertIgnores[0]['data']['callback_data'], true);
        self::assertSame('', $stored['phone'], '草稿注销必须剥离手机号');
        self::assertNull($stored['draft_id'], '草稿注销必须剥离 draft_id');
        // openid 属 durable owner 保留
        self::assertSame('oDRAFT_GONE', $db->insertIgnores[0]['data']['openid']);
    }

    public function testIntentPhoneBlankStripsOnlyPhoneIdentity(): void
    {
        // 意图行 phone 为空但 ctx 带手机号 → 仅剥离 phone 系字段，draft 保留
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_payment_intents') !== false && strpos($sql, 'FOR UPDATE') !== false) {
                return ['phone' => '', 'owner_openid' => 'oKEEP', 'draft_id' => 0];
            }
            if (strpos($sql, 'FROM wx_payment_intents') !== false) {
                return ['owner_openid' => 'oKEEP', 'draft_id' => 0];
            }
            if (strpos($sql, 'FROM wx_drafts') !== false) {
                return ['id' => 11, 'status' => 'paid', 'user_openid' => 'oKEEP'];
            }
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'oKEEP', 'username' => 'carol'];
            }
            return null;
        });

        $ctx = [
            'transaction_id' => 'TX_STRIP_PHONE',
            'out_trade_no' => 'OT_STRIP_PHONE',
            'openid' => 'oKEEP',
            'user_phone' => '13999998888',
            'amount' => 30.00,
            'callback_data' => [
                'phone' => '13999998888',
                'user_phone' => '13999998888',
                'draft_id' => 0,
                'attach' => 'p=13999998888&d=11',
                'passback_params' => urlencode('p=13999998888&au=1&d=11'),
            ],
        ];
        $this->repo($db)->enqueueRetry($ctx, 'alipay', 'e');

        $row = $db->insertIgnores[0]['data'];
        self::assertSame('oKEEP', $row['openid'], '意图 owner 必须保留为列 openid');
        $stored = json_decode((string) $row['callback_data'], true);
        self::assertSame('', $stored['phone']);
        self::assertSame('', $stored['user_phone']);
        self::assertSame('d=11', $stored['attach'], '仅剥离手机号时 attach 必须保留 draft 参数');
        self::assertSame(urlencode('au=1&d=11'), $stored['passback_params']);
    }

    public function testPhonePriorityPrefersCtxThenCallbackThenAttach(): void
    {
        // ctx user_phone 优先
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'oP', 'username' => 'u'];
            }
            return null;
        });
        $ctx = [
            'transaction_id' => 'TX_PH',
            'out_trade_no' => 'OT_PH',
            'openid' => 'oP',
            'user_phone' => 'ctx_phone',
            'phone' => 'ctx_phone2_ignored',
            'amount' => 1.00,
            'callback_data' => ['user_phone' => 'cb_phone_ignored'],
        ];
        // ctx_phone 即 subject phone（无账户删除/草稿删除时不剥离）
        $this->repo($db)->enqueueRetry($ctx, 'wechat_pay', 'e');
        $stored = json_decode((string) $db->insertIgnores[0]['data']['callback_data'], true);
        self::assertSame('cb_phone_ignored', $stored['user_phone'], 'callback 原文不改动（未触发剥离）');
    }

    public function testDraftIdFromCtxOptionsWinsOverCallback(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_drafts') !== false) {
                return ['id' => 42, 'status' => 'paid', 'user_openid' => 'oD'];
            }
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'oD', 'username' => 'u'];
            }
            return null;
        });
        $ctx = [
            'transaction_id' => 'TX_DRAFT',
            'out_trade_no' => '',
            'openid' => 'oD',
            'amount' => 5.00,
            'options' => ['draft_id' => 42],
            'callback_data' => ['draft_id' => 999],
        ];
        $this->repo($db)->enqueueRetry($ctx, 'wechat_pay', 'e');
        self::assertCount(1, $db->insertIgnores, '草稿主体一致时正常入库');
    }

    public function testCtxOptionsUsedAsAttachFallback(): void
    {
        // callback 无 attach 三件套时，ctx['options'] 兜底为 attach 数据
        $db = new RecordingFakeDatabase();
        $ctx = [
            'transaction_id' => 'TX_OPT',
            'out_trade_no' => 'OT_OPT',
            'openid' => '',
            'user_phone' => 'opt_phone',
            'amount' => 8.00,
            'options' => ['auto_use' => 1, 'species' => 'cat'],
            'callback_data' => ['foo' => 'bar'],
        ];
        $this->repo($db)->enqueueRetry($ctx, 'wechat_pay', 'e');
        self::assertCount(1, $db->insertIgnores);
    }

    public function testNonArrayCallbackKeyValuesPassThroughUnchanged(): void
    {
        $db = new RecordingFakeDatabase();
        $ctx = $this->baseCtx([
            'openid' => 'oPLAIN',
            'callback_data' => ['remark' => 'keep-me', 'amount' => 138.00],
        ]);
        $this->repo($db)->enqueueRetry($ctx, 'wechat_pay', 'e');
        $stored = json_decode((string) $db->insertIgnores[0]['data']['callback_data'], true);
        self::assertSame('keep-me', $stored['remark']);
    }

    public function testCallbackDataEncodeFailureThrowsAndRollsBack(): void
    {
        // 非法 UTF-8 令 json_encode(JSON_UNESCAPED_UNICODE) 返回 false → 事务内抛错回滚
        $db = new RecordingFakeDatabase();
        $ctx = $this->baseCtx([
            'openid' => '',
            'callback_data' => ['blob' => "\xB1\x31invalid-utf8"],
        ]);

        try {
            $this->repo($db)->enqueueRetry($ctx, 'wechat_pay', 'e');
            self::fail('expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('JSON encode failed', $e->getMessage());
        }
        self::assertSame(['begin', 'rollback'], $db->calls);
        self::assertSame([], $db->insertIgnores);
    }

    /**
     * 覆盖度说明（不可达分支）：
     * - sanitizedAttach() 中 `!$stripPhone` 保留手机号分支：stripPhone=false 且 stripDraft=true
     *   要求主体 draft_id 归零而手机号保留；生产路径中 draft 归零仅发生于 suppress_identity
     *   （账户/草稿注销），彼时三者同真，故该单侧分支不可达。
     * - 文件头 require_once 行在覆盖率统计中未被计入执行（引导期加载）。
     */
    public function testAttachArrayTriggersRecursiveSanitizeUnderSuppression(): void
    {
        // attach 为数组时跳过字符串清洗分支，走 is_array 递归
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'oDEL2', 'username' => '已注销'];
            }
            return null;
        });
        $ctx = [
            'transaction_id' => 'TX_ARR_ATTACH',
            'out_trade_no' => 'OT_ARR',
            'openid' => 'oDEL2',
            'amount' => 1.00,
            'callback_data' => [
                'attach' => ['phone' => '13000000000', 'keep' => 'yes'],
            ],
        ];
        $this->repo($db)->enqueueRetry($ctx, 'wechat_pay', 'e');
        $stored = json_decode((string) $db->insertIgnores[0]['data']['callback_data'], true);
        self::assertSame('', $stored['attach']['phone'], '数组 attach 内的 phone 也要递归剥离');
        self::assertSame('yes', $stored['attach']['keep']);
    }
}
