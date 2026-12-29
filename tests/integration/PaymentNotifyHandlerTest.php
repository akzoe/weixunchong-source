<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/WechatNotifyHandler.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/AlipayNotifyHandler.php';

final class PaymentNotifyHandlerTest extends IntegrationTestCase
{
    private const ALIPAY_APP_ID = 'payment_notify_integration_app';
    private const WECHAT_API_KEY = 'payment-notify-integration-v2-key';

    /** @var array<int,string> */
    private array $paymentIntentOrders = [];
    /** @var array<int,int> */
    private array $draftIds = [];
    /** @var array<int,string> */
    private array $userOpenids = [];
    /** @var array<int,string> */
    private array $wechatReplayFiles = [];
    private array $previousEnvConfig = [];
    private string $alipayPrivateKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnvConfig = EnvConfig::all();
        [$this->alipayPrivateKey, $alipayPublicKey] = $this->generateAlipayKeyPair();
        EnvConfig::setForTesting(array_merge($this->previousEnvConfig, [
            'MCHID' => 'payment-notify-integration-mch',
            'WECHAT_APP_ID' => 'payment-notify-integration-wechat',
            'API_KEY' => self::WECHAT_API_KEY,
            'API_V3_KEY' => str_repeat('a', 32),
            'WECHAT_PLATFORM_PUBLIC_KEY_PATH' => '',
            'ALIPAY_APP_ID' => self::ALIPAY_APP_ID,
            'ALIPAY_PUBLIC_KEY' => $alipayPublicKey,
        ]));
        $this->db->executeTestSql("DELETE FROM wx_pending_vouchers WHERE transaction_id LIKE 'TEST_NOTIFY_%'");
        $this->db->executeTestSql("DELETE FROM wx_voucher WHERE wx_transaction_id LIKE 'TEST_NOTIFY_%'");
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->paymentIntentOrders !== []) {
            foreach ($this->paymentIntentOrders as $orderNumber) {
                $this->db->executeTestSql('DELETE FROM wx_payment_intents WHERE out_trade_no = ?', [$orderNumber]);
            }
        }
        $this->db->executeTestSql("DELETE FROM wx_pending_vouchers WHERE transaction_id LIKE 'TEST_NOTIFY_%'");
        $this->db->executeTestSql("DELETE FROM wx_voucher WHERE wx_transaction_id LIKE 'TEST_NOTIFY_%'");
        foreach ($this->draftIds as $draftId) {
            $this->db->executeTestSql('DELETE FROM wx_drafts WHERE id = ?', [$draftId]);
        }
        foreach ($this->userOpenids as $openid) {
            $this->db->executeTestSql('DELETE FROM wx_users WHERE openid = ?', [$openid]);
        }
        $this->paymentIntentOrders = [];
        $this->draftIds = [];
        $this->userOpenids = [];
        foreach ($this->wechatReplayFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->wechatReplayFiles = [];
        EnvConfig::setForTesting($this->previousEnvConfig);
        parent::tearDown();
    }

    public function testWechatSignedCallbackKeepsAttachFieldsInVoucher(): void
    {
        $transactionId = 'TEST_NOTIFY_WX_' . bin2hex(random_bytes(6));
        $orderNumber = $this->newOrderNumber();
        $openid = 'oTEST_NOTIFY_WX_' . bin2hex(random_bytes(3));
        $draftId = $this->createActiveDraft($openid);
        $this->recordPaymentIntent($orderNumber, 'wechat_h5', 198.0, '13800138000', $openid, $draftId);

        $response = $this->handleWechatV2Notify($this->buildWechatV2Params([
            'out_trade_no' => $orderNumber,
            'transaction_id' => $transactionId,
            'openid' => $openid,
            'total_fee' => '19800',
            'attach' => 'p=13800138000&au=1&sp=dog&d=' . $draftId,
        ]));

        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]></return_code>', $response);
        $voucher = $this->db->getRow(
            'SELECT user_openid, user_phone, price, auto_use, auto_use_species, draft_id FROM wx_voucher WHERE wx_transaction_id = ?',
            [$transactionId]
        );
        self::assertSame($openid, $voucher['user_openid'] ?? null);
        self::assertSame('13800138000', $voucher['user_phone'] ?? null);
        self::assertSame(198.0, (float) ($voucher['price'] ?? 0));
        self::assertSame(1, (int) ($voucher['auto_use'] ?? 0));
        self::assertSame('DOG', $voucher['auto_use_species'] ?? null);
        self::assertSame($draftId, (int) ($voucher['draft_id'] ?? 0));
    }

    public function testWechatCreateFailureQueuesAttachFields(): void
    {
        $transactionId = 'TEST_NOTIFY_WX_' . bin2hex(random_bytes(6));
        $openid = 'oTEST_NOTIFY_QUEUE_' . bin2hex(random_bytes(3));
        $draftId = $this->createActiveDraft($openid);
        $orderNumber = $this->newOrderNumber();
        $this->recordPaymentIntent($orderNumber, 'wechat_h5', 197.0, '13800138000', $openid, $draftId);
        $response = $this->handleWechatV2Notify($this->buildWechatV2Params([
            'out_trade_no' => $orderNumber,
            'transaction_id' => $transactionId,
            'attach' => 'p=13800138000&au=1&sp=cat&d=' . $draftId,
            'openid' => $openid,
            'total_fee' => '19700',
        ]));

        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]></return_code>', $response);
        self::assertEmpty($this->db->getRow('SELECT id FROM wx_voucher WHERE wx_transaction_id = ?', [$transactionId]));
        $row = $this->db->getRow('SELECT source, callback_data FROM wx_pending_vouchers WHERE transaction_id = ?', [$transactionId]);
        self::assertSame('wechat_pay', $row['source'] ?? null);
        $callbackData = json_decode((string) ($row['callback_data'] ?? ''), true);
        self::assertIsArray($callbackData);
        self::assertSame('p=13800138000&au=1&sp=cat&d=' . $draftId, $callbackData['attach']);
        self::assertSame('13800138000', $callbackData['attach_data']['phone']);
        self::assertSame(1, (int) $callbackData['attach_data']['auto_use']);
        self::assertSame('CAT', $callbackData['attach_data']['species']);
        self::assertSame($draftId, (int) $callbackData['attach_data']['draft_id']);
    }

    public function testWechatV2SignedCallbackCreatesVoucher(): void
    {
        $transactionId = 'TEST_NOTIFY_V2_' . bin2hex(random_bytes(6));
        $orderNumber = $this->newOrderNumber();
        $openid = 'oTEST_NOTIFY_V2_' . bin2hex(random_bytes(3));
        $draftId = $this->createActiveDraft($openid);
        $this->recordPaymentIntent($orderNumber, 'wechat_h5', 138.0, '13800138000', $openid, $draftId);
        $params = $this->buildWechatV2Params([
            'out_trade_no' => $orderNumber,
            'transaction_id' => $transactionId,
            'openid' => $openid,
            'total_fee' => '13800',
            'attach' => 'p=13800138000&au=1&sp=dog&d=' . $draftId,
        ]);

        $response = $this->handleWechatV2Notify($params);

        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]></return_code>', $response);
        $voucher = $this->db->getRow(
            'SELECT user_openid, user_phone, price, source, payment_channel, auto_use, auto_use_species, draft_id FROM wx_voucher WHERE wx_transaction_id = ?',
            [$transactionId]
        );
        self::assertNotEmpty($voucher);
        self::assertSame($openid, $voucher['user_openid']);
        self::assertSame('13800138000', $voucher['user_phone']);
        self::assertSame(138.0, (float) $voucher['price']);
        self::assertSame('wechat_pay', $voucher['source']);
        self::assertSame('wechat', $voucher['payment_channel']);
        self::assertSame(1, (int) $voucher['auto_use']);
        self::assertSame('DOG', $voucher['auto_use_species']);
        self::assertSame($draftId, (int) $voucher['draft_id']);
        $intent = $this->db->getRow('SELECT status FROM wx_payment_intents WHERE out_trade_no = ?', [$orderNumber]);
        self::assertSame('matched', $intent['status'] ?? null);
    }

    public function testWechatV2BadSignatureDoesNotCreateVoucher(): void
    {
        $transactionId = 'TEST_NOTIFY_V2_BAD_' . bin2hex(random_bytes(6));
        $params = $this->buildWechatV2Params([
            'out_trade_no' => $this->newOrderNumber(),
            'transaction_id' => $transactionId,
            'openid' => 'oTEST_NOTIFY_V2_BAD',
            'total_fee' => '13800',
        ]);
        $params['sign'] = 'BAD_SIGNATURE';

        $response = $this->handleWechatV2Notify($params);

        self::assertStringContainsString('<return_code><![CDATA[FAIL]]></return_code>', $response);
        $voucher = $this->db->getRow('SELECT id FROM wx_voucher WHERE wx_transaction_id = ?', [$transactionId]);
        self::assertEmpty($voucher);
        $pending = $this->db->getRow('SELECT id FROM wx_pending_vouchers WHERE transaction_id = ?', [$transactionId]);
        self::assertEmpty($pending);
    }

    public function testWechatV2OutOfOrderAmountMismatchThenDuplicateValidCallbackCreatesOneVoucher(): void
    {
        $transactionId = 'TEST_NOTIFY_ORDERED_' . bin2hex(random_bytes(5));
        $orderNumber = $this->newOrderNumber();
        $this->recordPaymentIntent($orderNumber, 'wechat_h5', 138.0, '13800138000');

        $mismatch = $this->buildWechatV2Params([
            'out_trade_no' => $orderNumber,
            'transaction_id' => $transactionId,
            'openid' => 'oTEST_NOTIFY_ORDERED',
            'total_fee' => '13700',
            'attach' => 'p=13800138000&au=0',
        ]);
        $mismatchResponse = $this->handleWechatV2Notify($mismatch);

        self::assertStringContainsString('<return_code><![CDATA[FAIL]]></return_code>', $mismatchResponse);
        self::assertEmpty($this->db->getRow('SELECT id FROM wx_voucher WHERE wx_transaction_id = ?', [$transactionId]));
        self::assertSame(
            'mismatched',
            $this->db->getRow('SELECT status FROM wx_payment_intents WHERE out_trade_no = ?', [$orderNumber])['status'] ?? null
        );

        $valid = $this->buildWechatV2Params([
            'out_trade_no' => $orderNumber,
            'transaction_id' => $transactionId,
            'openid' => 'oTEST_NOTIFY_ORDERED',
            'total_fee' => '13800',
            'attach' => 'p=13800138000&au=0',
        ]);
        $firstValidResponse = $this->handleWechatV2Notify($valid);
        $duplicateResponse = $this->handleWechatV2Notify($valid);

        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]></return_code>', $firstValidResponse);
        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]></return_code>', $duplicateResponse);
        $voucher = $this->db->getRow(
            'SELECT COUNT(*) AS cnt, MAX(price) AS price FROM wx_voucher WHERE wx_transaction_id = ?',
            [$transactionId]
        );
        self::assertSame(1, (int) ($voucher['cnt'] ?? 0), 'duplicate callback must not issue a second voucher');
        self::assertSame(138.0, (float) ($voucher['price'] ?? 0));
        self::assertSame(
            'matched',
            $this->db->getRow('SELECT status FROM wx_payment_intents WHERE out_trade_no = ?', [$orderNumber])['status'] ?? null
        );
        $audit = $this->db->getRow(
            'SELECT COUNT(*) AS cnt, MAX(status) AS status FROM wx_pending_vouchers WHERE transaction_id = ?',
            [$transactionId]
        );
        self::assertSame(1, (int) ($audit['cnt'] ?? 0));
        self::assertSame('failed', $audit['status'] ?? null, 'the rejected out-of-order amount remains auditable');
    }

    public function testAlipaySignedCallbackKeepsPassbackFieldsInVoucher(): void
    {
        $transactionId = 'TEST_NOTIFY_ALI_' . bin2hex(random_bytes(6));
        $orderNumber = $this->newOrderNumber();
        $openid = 'oTEST_NOTIFY_ALI_' . bin2hex(random_bytes(3));
        $draftId = $this->createActiveDraft($openid);
        $this->recordPaymentIntent($orderNumber, 'alipay', 198.0, '13900139000', $openid, $draftId);

        $result = AlipayNotifyHandler::handle($this->buildSignedAlipayParams([
            'out_trade_no' => $orderNumber,
            'trade_no' => $transactionId,
            'total_amount' => '198.00',
            'passback_params' => urlencode('p=13900139000&au=1&sp=cat&d=' . $draftId),
        ]));

        self::assertSame('success', $result);
        $voucher = $this->db->getRow(
            'SELECT user_openid, user_phone, price, source, payment_channel, auto_use, auto_use_species, draft_id FROM wx_voucher WHERE wx_transaction_id = ?',
            [$transactionId]
        );
        self::assertSame($openid, $voucher['user_openid'] ?? null);
        self::assertSame('13900139000', $voucher['user_phone'] ?? null);
        self::assertSame(198.0, (float) ($voucher['price'] ?? 0));
        self::assertSame('alipay', $voucher['source'] ?? null);
        self::assertSame('alipay', $voucher['payment_channel'] ?? null);
        self::assertSame(1, (int) ($voucher['auto_use'] ?? 0));
        self::assertSame('CAT', $voucher['auto_use_species'] ?? null);
        self::assertSame($draftId, (int) ($voucher['draft_id'] ?? 0));
    }

    public function testAlipayCreateFailureQueuesPassbackFields(): void
    {
        $transactionId = 'TEST_NOTIFY_ALI_' . bin2hex(random_bytes(6));
        $openid = 'oTEST_NOTIFY_ALI_' . bin2hex(random_bytes(3));
        $draftId = $this->createActiveDraft($openid);
        $orderNumber = $this->newOrderNumber();
        $this->recordPaymentIntent($orderNumber, 'alipay', 197.0, '13900139000', $openid, $draftId);
        $result = AlipayNotifyHandler::handle($this->buildSignedAlipayParams([
            'out_trade_no' => $orderNumber,
            'trade_no' => $transactionId,
            'total_amount' => '197.00',
            'passback_params' => urlencode('p=13900139000&au=1&sp=dog&d=' . $draftId),
        ]));

        self::assertSame('success', $result);
        self::assertEmpty($this->db->getRow('SELECT id FROM wx_voucher WHERE wx_transaction_id = ?', [$transactionId]));
        $row = $this->db->getRow('SELECT source, openid, amount, callback_data FROM wx_pending_vouchers WHERE transaction_id = ?', [$transactionId]);
        self::assertSame('alipay', $row['source'] ?? null);
        self::assertSame($openid, $row['openid'] ?? null);
        self::assertSame(197.0, (float) ($row['amount'] ?? 0));
        $callbackData = json_decode((string) ($row['callback_data'] ?? ''), true);
        self::assertIsArray($callbackData);
        self::assertSame(urlencode('p=13900139000&au=1&sp=dog&d=' . $draftId), $callbackData['passback_params']);
        self::assertSame('13900139000', $callbackData['attach_data']['phone']);
        self::assertSame(1, (int) $callbackData['attach_data']['auto_use']);
        self::assertSame('DOG', $callbackData['attach_data']['species']);
        self::assertSame($draftId, (int) $callbackData['attach_data']['draft_id']);
    }

    private function buildWechatV2Params(array $overrides): array
    {
        $params = array_merge([
            'return_code' => 'SUCCESS',
            'result_code' => 'SUCCESS',
            'appid' => 'payment-notify-integration-wechat',
            'mch_id' => 'payment-notify-integration-mch',
            'nonce_str' => bin2hex(random_bytes(8)),
            'openid' => 'oTEST_NOTIFY_V2',
            'total_fee' => '13800',
            'transaction_id' => 'TEST_NOTIFY_V2_' . bin2hex(random_bytes(6)),
            'out_trade_no' => $this->newOrderNumber(),
        ], $overrides);
        $params['sign'] = $this->signWechatV2Params($params);
        return $params;
    }

    private function handleWechatV2Notify(array $params): string
    {
        $serverBackup = $_SERVER;
        foreach (array_keys($_SERVER) as $key) {
            if (strpos((string) $key, 'HTTP_WECHATPAY_') === 0) {
                unset($_SERVER[$key]);
            }
        }

        $replayFile = $this->wechatV2ReplayFile($params);
        if (!in_array($replayFile, $this->wechatReplayFiles, true)) {
            if (is_file($replayFile)) {
                @unlink($replayFile);
            }
            $this->wechatReplayFiles[] = $replayFile;
        }

        try {
            return $this->handleWechatInput($this->wechatV2Xml($params));
        } finally {
            $_SERVER = $serverBackup;
        }
    }

    private function handleWechatInput(string $body): string
    {
        $cgi = dirname(PHP_BINARY) . '/php-cgi';
        self::assertFileExists($cgi, 'payment callback integration requires php-cgi for real php://input requests');

        $command = [
            $cgi,
            '-q',
            APP_ROOT . '/tests/support/WechatNotifyHttpHarness.php',
        ];
        $environment = array_merge($_ENV, [
            'APP_CONFIG_PATH' => APP_ROOT . '/.env.php.test',
            'APP_ENV' => 'testing',
            'REDIRECT_STATUS' => '1',
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'text/xml; charset=utf-8',
            'CONTENT_LENGTH' => (string) strlen($body),
            'SCRIPT_FILENAME' => APP_ROOT . '/tests/support/WechatNotifyHttpHarness.php',
            'MCHID' => 'payment-notify-integration-mch',
            'WECHAT_APP_ID' => 'payment-notify-integration-wechat',
            'API_KEY' => self::WECHAT_API_KEY,
            'API_V3_KEY' => str_repeat('a', 32),
            'WECHAT_PLATFORM_PUBLIC_KEY_PATH' => '',
        ]);
        $process = proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, APP_ROOT, $environment);
        self::assertIsResource($process);

        fwrite($pipes[0], $body);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertSame(0, $exitCode, $stderr);
        return $stdout;
    }

    private function signWechatV2Params(array $params): string
    {
        unset($params['sign']);
        ksort($params);

        $pairs = [];
        foreach ($params as $key => $value) {
            if ($value !== '' && !is_array($value)) {
                $pairs[] = $key . '=' . $value;
            }
        }

        return strtoupper(md5(implode('&', $pairs) . '&key=' . self::WECHAT_API_KEY));
    }

    private function wechatV2Xml(array $params): string
    {
        $xml = '<xml>';
        foreach ($params as $key => $value) {
            $xml .= '<' . $key . '><![CDATA[' . (string) $value . ']]></' . $key . '>';
        }
        return $xml . '</xml>';
    }

    private function wechatV2ReplayFile(array $params): string
    {
        $fingerprint = (string) ($params['transaction_id'] ?? '') . "\n"
            . (string) ($params['out_trade_no'] ?? '') . "\n"
            . (string) ($params['sign'] ?? '');
        return APP_ROOT . '/tmp/wxpay_notify_v2_replay/' . hash('sha256', $fingerprint) . '.seen';
    }

    private function buildSignedAlipayParams(array $overrides): array
    {
        $params = array_merge([
            'app_id' => self::ALIPAY_APP_ID,
            'out_trade_no' => $this->newOrderNumber(),
            'trade_no' => 'TEST_NOTIFY_ALI_' . bin2hex(random_bytes(6)),
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => '138.00',
            'timestamp' => date('Y-m-d H:i:s'),
        ], $overrides);
        $params['sign'] = $this->signAlipayParams($params);
        $params['sign_type'] = 'RSA2';
        return $params;
    }

    private function signAlipayParams(array $params): string
    {
        unset($params['sign'], $params['sign_type']);
        ksort($params);

        $pairs = [];
        foreach ($params as $key => $value) {
            if ($value !== null && trim((string) $value) !== '' && substr((string) $value, 0, 1) !== '@') {
                $pairs[] = $key . '=' . $value;
            }
        }

        $signed = openssl_sign(
            implode('&', $pairs),
            $signature,
            $this->alipayPrivateKey,
            OPENSSL_ALGO_SHA256
        );
        self::assertTrue($signed);
        return base64_encode($signature);
    }

    /** @return array{0:string,1:string} */
    private function generateAlipayKeyPair(): array
    {
        $privateKey = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        self::assertNotFalse($privateKey);

        $details = openssl_pkey_get_details($privateKey);
        self::assertIsArray($details);
        $publicPem = (string) ($details['key'] ?? '');
        $exported = openssl_pkey_export($privateKey, $privatePem);
        self::assertTrue($exported);

        $publicBody = trim(str_replace(
            ['-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----', "\r", "\n"],
            '',
            $publicPem
        ));

        return [(string) $privatePem, $publicBody];
    }

    private function newOrderNumber(): string
    {
        return date('YmdHis') . bin2hex(random_bytes(4));
    }

    private function recordPaymentIntent(
        string $orderNumber,
        string $channel,
        float $amount,
        string $phone,
        string $ownerOpenid = '',
        ?int $draftId = null
    ): void
    {
        $this->paymentIntentOrders[] = $orderNumber;
        $this->db->insertIgnore('wx_payment_intents', [
            'out_trade_no' => $orderNumber,
            'channel' => $channel,
            'amount' => $amount,
            'plan_type' => 'standard',
            'phone' => $phone,
            'owner_openid' => $ownerOpenid !== '' ? $ownerOpenid : null,
            'draft_id' => $draftId,
            'status' => 'created',
        ]);
    }

    private function createActiveDraft(string $openid): int
    {
        $now = date('Y-m-d H:i:s');
        $this->db->insertIgnore('wx_users', [
            'openid' => $openid,
            'username' => '支付回调测试用户',
            'avatar_url' => '',
            'registration_time' => $now,
            'last_visit_time' => $now,
        ]);
        $this->userOpenids[$openid] = $openid;
        $draftId = (int) $this->db->insert('wx_drafts', [
            'user_openid' => $openid,
            'pet_type' => 'cat',
            'template_id' => 'default',
            'data' => '{}',
            'preview_image' => null,
            'status' => 'active',
        ]);
        $this->draftIds[$draftId] = $draftId;
        return $draftId;
    }
}
