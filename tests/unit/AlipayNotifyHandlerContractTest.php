<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/modules/PaymentOperations/AlipayNotifyHandler.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * AlipayNotifyHandlerContractTest —— 支付宝回调处理的契约钉板（经模块 root）。
 *
 * 观察路径：AlipayNotifyHandler::handle($signedParams)
 *   → verifyNotify → validateTimestamp → buildVoucherPayload → 金额守卫
 *   → confirmPetMaterialDeliveryIfManaged → VoucherService::createVoucher
 *   → reprintAmountCheck / handleCreateFailure / PendingVoucherRepository
 *
 * 覆盖 escaped mutants（详见 tmp/mutproof/disposition.tsv）：
 *   - 时间戳窗口边界：未来 300s（< -300 拒绝）与 24h（> 86400 拒绝）
 *   - 各拒绝/重试/死信路径的 payment.log 明细
 *   - 幂等缺券码 / 金额查询异常 / 金额不一致的记录消息文本
 *   - 回调缺 amount 时与 DB 0 价的比较语义
 *   - 交付确认冲突的 catch 日志
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class AlipayNotifyHandlerContractTest extends TestCase
{
    private const ALIPAY_APP_ID = 'contract_alipay_app';

    private string $tmpDir = '';
    private $previousDatabaseInstance = null;
    private array $previousEnvConfig = [];
    private string $privateKey = '';
    private string $publicKey = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/wxc_alipay_contract_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($this->tmpDir);

        $this->previousDatabaseInstance = wxc_test_database_instance_property()->getValue();
        $this->previousEnvConfig = EnvConfig::all();
        $this->generateAlipayKeyPair();
        EnvConfig::setForTesting([
            'ALIPAY_APP_ID' => self::ALIPAY_APP_ID,
            'ALIPAY_PUBLIC_KEY' => $this->pemBody($this->publicKey),
        ]);
    }

    protected function tearDown(): void
    {
        wxc_test_database_instance_property()->setValue(null, $this->previousDatabaseInstance);
        EnvConfig::setForTesting($this->previousEnvConfig);
        Logger::reset();

        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            foreach (glob($this->tmpDir . '/*') as $file) {
                @unlink($file);
            }
            @rmdir($this->tmpDir);
        }
    }

    // ── 时间戳窗口边界 ────────────────────────────────────────────

    public function testFutureTimestampAtFiveMinuteBoundaryIsAccepted(): void
    {
        $startedAt = time();
        $db = new AlipayContractDatabaseStub();
        $this->setDatabaseInstance($db);

        $result = AlipayNotifyHandler::handle($this->signedAlipayParams([
            'trade_status' => 'WAIT_BUYER_PAY',
            'timestamp' => date('Y-m-d H:i:s', $startedAt + 300),
        ]));
        $endedAt = time();

        if ($endedAt !== $startedAt && $result === 'fail') {
            self::markTestSkipped('跨秒边界漂移，重跑即可');
        }
        // age 恰为 -300 必须放行（< -300 才拒绝）；<= -300 突变体在此显形
        self::assertSame('success', $result);
    }

    public function testFutureTimestampRejectionLogsWindowDetail(): void
    {
        $db = new AlipayContractDatabaseStub();
        $this->setDatabaseInstance($db);

        $result = AlipayNotifyHandler::handle($this->signedAlipayParams([
            'timestamp' => date('Y-m-d H:i:s', time() + 400),
        ]));

        self::assertSame('fail', $result);
        $log = $this->paymentLog();
        self::assertStringContainsString('回调时间戳超出未来5分钟窗口', $log);
        self::assertStringContainsString('时间差:', $log);
        self::assertStringContainsString('s, 时间戳:', $log, '日志必须保留 时间差Ns + 原始时间戳 两个明细');
    }

    public function testTimestampAtTwentyFourHourBoundaryIsAccepted(): void
    {
        $startedAt = time();
        $db = new AlipayContractDatabaseStub();
        $this->setDatabaseInstance($db);

        $result = AlipayNotifyHandler::handle($this->signedAlipayParams([
            'trade_status' => 'WAIT_BUYER_PAY',
            'timestamp' => date('Y-m-d H:i:s', $startedAt - 86400),
        ]));
        $endedAt = time();

        if ($endedAt !== $startedAt && $result === 'fail') {
            self::markTestSkipped('跨秒边界漂移，重跑即可');
        }
        // age 恰为 86400 必须放行（> 86400 才拒绝）
        self::assertSame('success', $result);
    }

    public function testOldTimestampRejectionLogsWindowDetail(): void
    {
        $db = new AlipayContractDatabaseStub();
        $this->setDatabaseInstance($db);

        $result = AlipayNotifyHandler::handle($this->signedAlipayParams([
            'timestamp' => date('Y-m-d H:i:s', time() - 90000),
        ]));

        self::assertSame('fail', $result);
        $log = $this->paymentLog();
        self::assertStringContainsString('回调时间戳超出24小时窗口', $log);
        self::assertStringContainsString('时间差:', $log);
        self::assertStringContainsString('s, 时间戳:', $log);
    }

    // ── 幂等缺券码 ────────────────────────────────────────────────

    public function testReprintWithEmptyVoucherCodeLogsDetailAndRecordsException(): void
    {
        $db = new AlipayContractDatabaseStub([
            'reprint_voucher_code' => '',
            'intent_amount' => '138.00',
        ]);
        $this->setDatabaseInstance($db);

        $result = AlipayNotifyHandler::handle($this->signedAlipayParams());

        self::assertSame('fail', $result);
        $log = $this->paymentLog();
        self::assertStringContainsString('幂等场景但 voucher_code 为空，拒绝并请求重试', $log);
        self::assertStringContainsString(', order: WXC_CO***', $log, '缺券码日志必须携带非空 order 明细');

        $pending = $this->firstPendingInsert($db);
        self::assertSame('alipay_reprint_missing_voucher_code', (string) ($pending['source'] ?? ''));
        self::assertSame(
            'alipay reprint amount guard failed: missing voucher_code on idempotent replay',
            (string) ($pending['last_error'] ?? '')
        );
    }

    public function testReprintEmptyVoucherCodePendingInsertFailureIsLoggedAndSwallowed(): void
    {
        $db = new AlipayContractDatabaseStub([
            'reprint_voucher_code' => '',
            'intent_amount' => '138.00',
            'throw_on_pending_insert' => true,
        ]);
        $this->setDatabaseInstance($db);

        $result = AlipayNotifyHandler::handle($this->signedAlipayParams());

        // 持久化失败被吞掉仍返回 fail；catch 日志必须保留并含异常明细
        self::assertSame('fail', $result);
        $log = $this->paymentLog();
        self::assertStringContainsString('幂等缺券码异常持久化失败', $log);
        self::assertStringContainsString('simulated pending insert failure', $log);
    }

    // ── 金额守卫异常 / 不一致 ────────────────────────────────────

    public function testReprintAmountQueryExceptionLogsDetailAndRecordsReview(): void
    {
        $db = new AlipayContractDatabaseStub([
            'reprint_voucher_code' => 'XCALI_EXIST',
            'intent_amount' => '138.00',
            'throw_on_price_query' => true,
        ]);
        $this->setDatabaseInstance($db);

        $result = AlipayNotifyHandler::handle($this->signedAlipayParams());

        self::assertSame('fail', $result);
        $log = $this->paymentLog();
        self::assertStringContainsString('金额校验查询失败: simulated', $log);
        self::assertStringContainsString(', order: WXC_CO***', $log);

        $pending = $this->firstPendingInsert($db);
        self::assertSame('alipay_reprint_amount_guard_error', (string) ($pending['source'] ?? ''));
        self::assertStringStartsWith(
            'alipay reprint amount guard failed: ',
            (string) ($pending['last_error'] ?? ''),
            '记录消息必须保留 guard failed 前缀再拼异常明细'
        );
    }

    public function testReprintAmountMismatchRecordsCallbackThenDbAmount(): void
    {
        $db = new AlipayContractDatabaseStub([
            'reprint_voucher_code' => 'XCALI_EXIST',
            'existing_price' => '138.00',
            'intent_amount' => '128.00',
        ]);
        $this->setDatabaseInstance($db);

        $result = AlipayNotifyHandler::handle($this->signedAlipayParams(['total_amount' => '128.00']));

        self::assertSame('fail', $result);
        $log = $this->paymentLog();
        self::assertStringContainsString('金额不一致 - 回调: 128', $log);
        self::assertStringContainsString(', DB: 138', $log);

        $pending = $this->firstPendingInsert($db);
        self::assertSame(
            'alipay reprint amount mismatch: callback=128 db=138',
            (string) ($pending['last_error'] ?? ''),
            'mismatch 消息必须按 callback= 再 db= 的顺序拼装'
        );
    }

    public function testReprintMissingCallbackAmountComparesAsZero(): void
    {
        $db = new AlipayContractDatabaseStub([
            'reprint_voucher_code' => 'XCALI_EXIST',
            'existing_price' => '0.00',
            'intent_amount' => '0.00',
        ]);
        $this->setDatabaseInstance($db);

        // total_amount 缺省：signContent 跳过空值，payload.amount 缺失
        $params = $this->signedAlipayParams(['total_amount' => '']);
        $result = AlipayNotifyHandler::handle($params);

        // ?? 0 语义：缺省回调金额按 0 与 DB 0 价相等 → 放行；
        // ?? -1 / ?? 1 突变体在此显形为 mismatch
        self::assertSame('success', $result);
    }

    // ── 创建失败：死信 / 重试队列 ─────────────────────────────────

    public function testInvalidAmountDeadLettersWithDetailLogs(): void
    {
        $db = new AlipayContractDatabaseStub([
            'intent_amount' => '0.00',
        ]);
        $this->setDatabaseInstance($db);

        // intent 金额 0 → payload.amount=0 → createVoucher 返回 '金额无效'（PERMANENT）
        $result = AlipayNotifyHandler::handle($this->signedAlipayParams(['total_amount' => '0.00']));

        self::assertSame('success', $result, 'PERMANENT 死信必须吞掉并返回 success（防上游重试）');
        $log = $this->paymentLog();
        self::assertStringContainsString('[AlipayNotifyHandler] Error: 金额无效', $log);
        self::assertStringContainsString('PERMANENT ERROR dead-lettered: 金额无效', $log);
        self::assertStringContainsString(' txn=', $log);

        $pending = $this->firstPendingInsert($db);
        self::assertSame('alipay_permanent_error', (string) ($pending['source'] ?? ''));
        self::assertSame('金额无效', (string) ($pending['last_error'] ?? ''));
    }

    public function testTransientCreateFailureEnqueuesRetryAndLogs(): void
    {
        $db = new AlipayContractDatabaseStub([
            'intent_amount' => '138.00',
            'throw_on_voucher_insert' => true,
        ]);
        $this->setDatabaseInstance($db);

        // wx_voucher 插入抛普通异常 → attemptCreateVoucher 返回 '卡券创建失败，请稍后重试'
        $result = AlipayNotifyHandler::handle($this->signedAlipayParams());

        self::assertSame('success', $result);
        $log = $this->paymentLog();
        self::assertStringContainsString('[AlipayNotifyHandler] Error: 卡券创建失败，请稍后重试', $log);
        self::assertStringContainsString('Added to pending_vouchers queue', $log);

        $pending = $this->firstPendingInsert($db);
        self::assertSame('alipay', (string) ($pending['source'] ?? ''));
        self::assertSame('卡券创建失败，请稍后重试', (string) ($pending['last_error'] ?? ''));
    }

    // ── 交付确认冲突 ──────────────────────────────────────────────

    public function testManagedDeliveryConfirmationConflictLogsDetailAndFails(): void
    {
        $db = new AlipayContractDatabaseStub([
            'intent_amount' => '138.00',
            'pet_delivery' => [
                'id' => 9,
                'out_trade_no' => 'WXC_CONTRACT_ORDER',
                'status' => 'generating',
                'auto_public_authorized' => 0,
                'current_version' => 1,
                'public_version' => 0,
            ],
            'intent_provider_txn' => 'OTHER_PROVIDER_TXN',
        ]);
        $this->setDatabaseInstance($db);

        // managed 交付（有 pet_delivery）+ intent 的 provider_transaction_id 冲突
        // → recordVerifiedCallback 抛冲突 → catch 落明细日志并请求重试
        $result = AlipayNotifyHandler::handle($this->signedAlipayParams());

        self::assertSame('fail', $result);
        $log = $this->paymentLog();
        self::assertStringContainsString('pet material delivery confirmation failed', $log);
        self::assertStringContainsString('requesting retry', $log);
        self::assertStringContainsString(', order: ', $log);
    }

    // ── helpers ───────────────────────────────────────────────────

    /** @param array<string,string> $overrides */
    private function signedAlipayParams(array $overrides = []): array
    {
        $params = array_merge([
            'app_id' => self::ALIPAY_APP_ID,
            'out_trade_no' => 'WXC_CONTRACT_ORDER',
            'trade_no' => 'TEST_CONTRACT_TXN',
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => '138.00',
            'passback_params' => urlencode('p=13900139000&au=1&sp=cat&d=654'),
            'timestamp' => date('Y-m-d H:i:s'),
        ], $overrides);

        openssl_sign($this->signContent($params), $signature, $this->privateKey, OPENSSL_ALGO_SHA256);
        $params['sign'] = base64_encode($signature);
        $params['sign_type'] = 'RSA2';
        return $params;
    }

    private function signContent(array $params): string
    {
        ksort($params);
        $parts = [];
        foreach ($params as $key => $value) {
            if (trim((string) $value) === '' || substr((string) $value, 0, 1) === '@') {
                continue;
            }
            $parts[] = $key . '=' . $value;
        }
        return implode('&', $parts);
    }

    private function generateAlipayKeyPair(): void
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $privateKey);
        $details = openssl_pkey_get_details($key);
        $this->privateKey = (string) $privateKey;
        $this->publicKey = (string) ($details['key'] ?? '');
    }

    private function pemBody(string $pem): string
    {
        return str_replace(
            ['-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----', "\r", "\n", ' '],
            '',
            $pem
        );
    }

    private function paymentLog(): string
    {
        return (string) file_get_contents($this->tmpDir . '/payment.log');
    }

    /** @return array<string,mixed> */
    private function firstPendingInsert(AlipayContractDatabaseStub $db): array
    {
        self::assertNotEmpty($db->insertIgnores, '异常路径必须落 wx_pending_vouchers 记录');
        return $db->insertIgnores[0]['data'];
    }

    private function setDatabaseInstance($db): void
    {
        wxc_test_database_instance_property()->setValue(null, $db);
    }
}

/**
 * 契约测试 DB 桩：按 SQL 路由到可配置行；insert/insertIgnore 可定向抛错。
 *
 * @param array{
 *   intent_amount?: ?string,
 *   intent_provider_txn?: string,
 *   reprint_voucher_code?: ?string,
 *   existing_price?: string,
 *   pet_delivery?: ?array<string,mixed>,
 *   throw_on_price_query?: bool,
 *   throw_on_voucher_insert?: bool,
 *   throw_on_pending_insert?: bool,
 * } $options
 */
final class AlipayContractDatabaseStub extends RecordingFakeDatabase
{
    private array $options;

    public function __construct(array $options = [])
    {
        parent::__construct(null);
        $this->options = array_merge([
            'intent_amount' => null,
            'intent_provider_txn' => '',
            'reprint_voucher_code' => null,
            'existing_price' => '138.00',
            'pet_delivery' => null,
            'throw_on_price_query' => false,
            'throw_on_voucher_insert' => false,
            'throw_on_pending_insert' => false,
        ], $options);
    }

    public function getRow($sql, $params = [])
    {
        $sql = (string) $sql;
        if (strpos($sql, 'FROM wx_payment_intents WHERE out_trade_no = ?') !== false) {
            if ($this->options['intent_amount'] === null) {
                return null;
            }
            return [
                'id' => 1,
                'out_trade_no' => (string) ($params[0] ?? ''),
                'channel' => 'alipay',
                'amount' => $this->options['intent_amount'],
                'plan_type' => 'standard',
                'phone' => '13900139000',
                'owner_openid' => 'account-openid',
                'draft_id' => 654,
                'status' => 'created',
                'provider_transaction_id' => $this->options['intent_provider_txn'],
            ];
        }
        if (strpos($sql, 'FROM wx_users') !== false) {
            return ['openid' => 'account-openid', 'username' => 'active'];
        }
        if (strpos($sql, 'FROM wx_drafts') !== false) {
            return ['id' => 654, 'status' => 'active', 'user_openid' => 'account-openid'];
        }
        if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
            return $this->options['pet_delivery'];
        }
        if (strpos($sql, 'WHERE wx_transaction_id = ?') !== false) {
            return $this->options['reprint_voucher_code'] !== null
                ? ['voucher_code' => $this->options['reprint_voucher_code']]
                : null;
        }
        if (strpos($sql, 'SELECT price FROM wx_voucher WHERE voucher_code = ?') !== false) {
            if ($this->options['throw_on_price_query']) {
                throw new RuntimeException('simulated price lookup failure');
            }
            return ['price' => $this->options['existing_price']];
        }
        return null;
    }

    public function insert($table, $data)
    {
        if ($this->options['throw_on_voucher_insert'] && (string) $table === 'wx_voucher') {
            throw new RuntimeException('simulated voucher insert failure');
        }
        return parent::insert($table, $data);
    }

    public function insertIgnore($table, $data)
    {
        if ($this->options['throw_on_pending_insert'] && (string) $table === 'wx_pending_vouchers') {
            throw new RuntimeException('simulated pending insert failure');
        }
        return parent::insertIgnore($table, $data);
    }
}
