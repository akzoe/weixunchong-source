<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/modules/PaymentOperations/AlipayNotifyHandler.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

final class AlipayNotifyHandlerTest extends TestCase
{
    private const ALIPAY_APP_ID = 'unit_alipay_app';

    private string $tmpDir = '';
    private $previousDatabaseInstance = null;
    private array $previousEnvConfig = [];
    private string $privateKey = '';
    private string $publicKey = '';

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/wxc_alipay_notify_test_' . bin2hex(random_bytes(4));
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

    public function testHandleRepeatCallbackAmountMatch(): void
    {
        $db = new AlipayNotifyHandlerDatabaseStub('XCALI_MATCH', '138.00', false, '138.00');
        $this->setDatabaseInstance($db);

        $result = AlipayNotifyHandler::handle($this->signedAlipayParams('138.00', 'TEST_ALI_MATCH', 'WXC202605290001'));

        self::assertSame('success', $result);
        self::assertTrue($db->hasQuery('SELECT price FROM wx_voucher WHERE voucher_code = ?', ['XCALI_MATCH']));
        self::assertFileDoesNotExist($this->tmpDir . '/payment.log');
    }

    public function testHandleRepeatCallbackAmountMismatch(): void
    {
        $db = new AlipayNotifyHandlerDatabaseStub('XCALI_MISMATCH', '138.00', false, '128.00');
        $this->setDatabaseInstance($db);

        $result = AlipayNotifyHandler::handle($this->signedAlipayParams('128.00', 'TEST_ALI_MISMATCH', 'WXC20260529123456'));

        self::assertSame('fail', $result);
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString('[AlipayNotifyHandler] 金额不一致', $log);
        self::assertStringContainsString('回调: 128', $log);
        self::assertStringContainsString('DB: 138', $log);
        self::assertStringContainsString('order: WXC202***', $log);
        self::assertStringNotContainsString('WXC20260529123456', $log);
    }

    public function testHandleRepeatCallbackComparesIntegerCents(): void
    {
        $db = new AlipayNotifyHandlerDatabaseStub('XCALI_CENT_OK', '138.00', false, '138.004');
        $this->setDatabaseInstance($db);

        $sameCent = AlipayNotifyHandler::handle($this->signedAlipayParams('138.004', 'TEST_ALI_CENT_OK', 'WXC202605290002'));
        self::assertSame('success', $sameCent);

        $db = new AlipayNotifyHandlerDatabaseStub('XCALI_CENT_FAIL', '138.00', false, '138.01');
        $this->setDatabaseInstance($db);

        $differentCent = AlipayNotifyHandler::handle($this->signedAlipayParams('138.01', 'TEST_ALI_CENT_FAIL', 'WXC202605290003'));
        self::assertSame('fail', $differentCent);
    }

    public function testHandleFreshCallbackRejectsOneCentDifference(): void
    {
        $db = new AlipayNotifyHandlerDatabaseStub('', '138.00', false, '138.00', false);
        $this->setDatabaseInstance($db);

        $result = AlipayNotifyHandler::handle(
            $this->signedAlipayParams('138.01', 'TEST_ALI_FRESH_ONE_CENT', 'WXC202607230003')
        );

        self::assertSame('fail', $result);
        self::assertNull($db->voucherInsertAmount(), '差额 0.01 元不得发券');
        self::assertSame('alipay_amount_mismatch', $db->inserts[0]['data']['source'] ?? null);
    }

    public function testHandleFreshCallbackRejectsTwoCentDifferenceBeforeVoucherInsert(): void
    {
        $db = new AlipayNotifyHandlerDatabaseStub('', '138.00', false, '138.00', false);
        $this->setDatabaseInstance($db);

        $result = AlipayNotifyHandler::handle(
            $this->signedAlipayParams('138.02', 'TEST_ALI_FRESH_TWO_CENTS', 'WXC202607230004')
        );

        self::assertSame('fail', $result);
        self::assertNull($db->voucherInsertAmount(), '差额 0.02 元不得发券');
        self::assertSame('alipay_amount_mismatch', $db->inserts[0]['data']['source'] ?? null);
    }

    public function testHandleRepeatCallbackRejectsTwoCentDifference(): void
    {
        $db = new AlipayNotifyHandlerDatabaseStub('XCALI_TWO_CENTS', '1.00', false, '1.02');
        $this->setDatabaseInstance($db);

        $result = AlipayNotifyHandler::handle(
            $this->signedAlipayParams('1.02', 'TEST_ALI_TWO_CENTS', 'WXC202607230004')
        );

        self::assertSame('fail', $result, '金额不匹配必须拒绝确认并保留上游重试信号');
        self::assertSame('alipay_amount_mismatch', $db->inserts[0]['data']['source'] ?? null);
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString('[AlipayNotifyHandler] 金额不一致', $log);
    }

    public function testHandleRepeatCallbackWithEmptyVoucherCodeSkipsAmountQuery(): void
    {
        $db = new AlipayNotifyHandlerDatabaseStub('', '138.00', false, '138.00');
        $this->setDatabaseInstance($db);

        $result = AlipayNotifyHandler::handle($this->signedAlipayParams('138.00', 'TEST_ALI_EMPTY_CODE', 'WXC202605290004'));

        self::assertSame('fail', $result);
        foreach ($db->queries as $query) {
            self::assertNotSame('SELECT price FROM wx_voucher WHERE voucher_code = ?', $query['sql']);
        }
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString('voucher_code 为空', $log);
    }

    public function testHandleRepeatCallbackAmountQueryExceptionReturnsFailAndRecordsReview(): void
    {
        $db = new AlipayNotifyHandlerDatabaseStub('XCALI_DB_ERR', '138.00', true, '138.00');
        $this->setDatabaseInstance($db);

        $result = AlipayNotifyHandler::handle($this->signedAlipayParams('138.00', 'TEST_ALI_DB_ERR', 'WXC202605290005'));

        self::assertSame('fail', $result);
        self::assertSame(1, count($db->inserts));
        self::assertSame('alipay_reprint_amount_guard_error', $db->inserts[0]['data']['source']);
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString('金额校验查询失败', $log);
        self::assertStringContainsString('order: WXC202***', $log);
    }

    public function testHandleMissingPaymentIntentReturnsFailForRetry(): void
    {
        $db = new AlipayNotifyHandlerDatabaseStub('XCALI_MISSING_INTENT', '138.00', false, null);
        $this->setDatabaseInstance($db);

        $result = AlipayNotifyHandler::handle($this->signedAlipayParams('138.00', 'TEST_ALI_NO_INTENT', 'WXC202605290006'));

        self::assertSame('fail', $result);
        self::assertSame(1, count($db->inserts));
        self::assertSame('wx_pending_vouchers', $db->inserts[0]['table']);
        self::assertSame('alipay_amount_intent_missing', $db->inserts[0]['data']['source']);
        self::assertSame('failed', $db->inserts[0]['data']['status']);
    }

    public function testAcceptsProviderRetryTimestampFiveMinutesOld(): void
    {
        $db = new AlipayNotifyHandlerDatabaseStub('XCALI_OLD', '138.00', false, '138.00');
        $this->setDatabaseInstance($db);

        $oldTimestamp = date('Y-m-d H:i:s', time() - 300);
        $result = AlipayNotifyHandler::handle($this->signedAlipayParams('138.00', 'TEST_ALI_OLD', 'WXC202605290007', $oldTimestamp));

        self::assertSame('success', $result);
        self::assertFileDoesNotExist($this->tmpDir . '/payment.log');
    }

    public function testRejectsVeryOldTimestampBeyondProviderRetryWindow(): void
    {
        $db = new AlipayNotifyHandlerDatabaseStub('XCALI_TOO_OLD', '138.00', false, '138.00');
        $this->setDatabaseInstance($db);

        $oldTimestamp = date('Y-m-d H:i:s', time() - 90000);
        $result = AlipayNotifyHandler::handle($this->signedAlipayParams('138.00', 'TEST_ALI_TOO_OLD', 'WXC202605290010', $oldTimestamp));

        self::assertSame('fail', $result);
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString('回调时间戳超出24小时窗口', $log);
    }

    public function testRejectsFutureTimestamp(): void
    {
        $db = new AlipayNotifyHandlerDatabaseStub('XCALI_FUTURE', '138.00', false, '138.00');
        $this->setDatabaseInstance($db);

        $futureTimestamp = date('Y-m-d H:i:s', time() + 600);
        $result = AlipayNotifyHandler::handle($this->signedAlipayParams('138.00', 'TEST_ALI_FUTURE', 'WXC202605290008', $futureTimestamp));

        self::assertSame('fail', $result);
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString('回调时间戳超出未来5分钟窗口', $log);
        self::assertStringContainsString('时间差: 6', $log);
    }

    public function testAcceptsRecentTimestamp(): void
    {
        $db = new AlipayNotifyHandlerDatabaseStub('XCALI_RECENT', '138.00', false, '138.00');
        $this->setDatabaseInstance($db);

        $recentTimestamp = date('Y-m-d H:i:s', time() - 30);
        $result = AlipayNotifyHandler::handle($this->signedAlipayParams('138.00', 'TEST_ALI_RECENT', 'WXC202605290009', $recentTimestamp));

        self::assertSame('success', $result);
        self::assertFileDoesNotExist($this->tmpDir . '/payment.log');
    }

    public function testRejectsMissingTimestamp(): void
    {
        $db = new AlipayNotifyHandlerDatabaseStub('XCALI_NO_TS', '138.00', false, '138.00');
        $this->setDatabaseInstance($db);

        $params = [
            'app_id' => self::ALIPAY_APP_ID,
            'out_trade_no' => 'WXC202605290011',
            'trade_no' => 'TEST_ALI_NO_TS',
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => '138.00',
            'passback_params' => urlencode('p=13900139000&au=1&sp=cat&d=654'),
        ];
        openssl_sign($this->signContent($params), $signature, $this->privateKey, OPENSSL_ALGO_SHA256);
        $params['sign'] = base64_encode($signature);
        $params['sign_type'] = 'RSA2';

        $result = AlipayNotifyHandler::handle($params);

        self::assertSame('fail', $result);
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString('缺少时间戳', $log);
    }

    private function signedAlipayParams(string $amount, string $tradeNo, string $orderNo, ?string $timestamp = null): array
    {
        $params = [
            'app_id' => self::ALIPAY_APP_ID,
            'out_trade_no' => $orderNo,
            'trade_no' => $tradeNo,
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => $amount,
            'passback_params' => urlencode('p=13900139000&au=1&sp=cat&d=654'),
            'timestamp' => $timestamp ?? date('Y-m-d H:i:s'),
        ];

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
        if ($key === false) {
            $this->fail('Unable to generate RSA key pair for Alipay notify tests');
        }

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

    private function setDatabaseInstance($db): void
    {
        wxc_test_database_instance_property()->setValue(null, $db);
    }
}

final class AlipayNotifyHandlerDatabaseStub extends RecordingFakeDatabase
{
    /** @var array<int, array{sql:string, params:array}> */
    public array $queries = [];

    /** @var array<int,array{table:string,data:array}> */
    public array $inserts = [];

    private string $voucherCode;
    private string $price;
    private bool $throwOnPriceQuery;
    private ?string $intentAmount;
    private bool $returnReprint;
    private ?float $voucherInsertAmount = null;

    public function __construct(
        string $voucherCode,
        string $price,
        bool $throwOnPriceQuery = false,
        ?string $intentAmount = null,
        bool $returnReprint = true
    ) {
        parent::__construct();
        $this->voucherCode = $voucherCode;
        $this->price = $price;
        $this->throwOnPriceQuery = $throwOnPriceQuery;
        $this->intentAmount = $intentAmount;
        $this->returnReprint = $returnReprint;
    }

    public function getRow($sql, $params = [])
    {
        $this->queries[] = ['sql' => (string) $sql, 'params' => $params];
        if (strpos((string) $sql, 'FROM wx_payment_intents WHERE out_trade_no = ?') !== false) {
            return $this->intentAmount === null ? null : [
                'id' => 1,
                'out_trade_no' => $params[0] ?? '',
                'channel' => 'alipay',
                'amount' => $this->intentAmount,
                'plan_type' => 'standard',
                'phone' => '13900139000',
                'owner_openid' => 'account-openid',
                'draft_id' => 654,
                'status' => 'created',
            ];
        }
        if (strpos((string) $sql, 'FROM wx_users') !== false) {
            return ['openid' => 'account-openid', 'username' => 'active'];
        }
        if (strpos((string) $sql, 'FROM wx_drafts') !== false) {
            return ['id' => 654, 'status' => 'active', 'user_openid' => 'account-openid'];
        }
        if (strpos((string) $sql, 'WHERE wx_transaction_id = ?') !== false) {
            return $this->returnReprint ? ['voucher_code' => $this->voucherCode] : null;
        }
        if (strpos((string) $sql, 'WHERE out_trade_no = ?') !== false) {
            return null;
        }
        if (strpos((string) $sql, 'SELECT id FROM wx_voucher WHERE voucher_code = ?') !== false) {
            return null;
        }
        if (strpos((string) $sql, 'SELECT price FROM wx_voucher WHERE voucher_code = ?') !== false) {
            if ($this->throwOnPriceQuery) {
                throw new RuntimeException('simulated price lookup failure');
            }
            return ['price' => $this->price];
        }
        return null;
    }

    public function hasQuery(string $sql, array $params): bool
    {
        foreach ($this->queries as $query) {
            if ($query['sql'] === $sql && $query['params'] === $params) {
                return true;
            }
        }
        return false;
    }

    public function update($table, $data, $where = '', $whereParams = [])
    {
        $this->queries[] = ['sql' => 'UPDATE ' . (string) $table . ' SET status = ?', 'params' => [$data['status'] ?? null]];
        return 1;
    }

    public function insert($table, $data)
    {
        if ((string) $table === 'wx_voucher') {
            $this->voucherInsertAmount = (float) ($data['price'] ?? 0);
        }
        return 1;
    }

    public function voucherInsertAmount(): ?float
    {
        return $this->voucherInsertAmount;
    }

    public function insertIgnore($table, $data)
    {
        $this->inserts[] = ['table' => (string) $table, 'data' => $data];
        return 1;
    }
}
