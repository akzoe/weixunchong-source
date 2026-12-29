<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/WechatNotifyHandler.php';
require_once APP_ROOT . '/tests/support/PhpInputFixture.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class PaymentReplayProtectionTest extends TestCase
{
    private const API_KEY = 'payment-replay-v2-key';
    private const API_V3_KEY = 'payment_replay_v3_key_32_bytes_x';

    private $previousDatabaseInstance = null;
    private array $previousEnvConfig = [];
    private array $previousServer = [];

    /** @var array<int,string> */
    private array $replayFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousDatabaseInstance = wxc_test_database_instance_property()->getValue();
        $this->previousEnvConfig = EnvConfig::all();
        $this->previousServer = $_SERVER;
        EnvConfig::setForTesting(array_merge($this->previousEnvConfig, [
            'MCHID' => 'payment-replay-mch',
            'WECHAT_APP_ID' => 'payment-replay-app',
            'API_KEY' => self::API_KEY,
            'API_V3_KEY' => str_repeat('a', 32),
            'WECHAT_PLATFORM_PUBLIC_KEY_PATH' => '',
        ]));

        foreach (array_keys($_SERVER) as $key) {
            if (strpos((string) $key, 'HTTP_WECHATPAY') === 0) {
                unset($_SERVER[$key]);
            }
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->replayFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->replayFiles = [];
        wxc_test_database_instance_property()->setValue(null, $this->previousDatabaseInstance);
        EnvConfig::setForTesting($this->previousEnvConfig);
        $_SERVER = $this->previousServer;

        parent::tearDown();
    }

    public function testMissingPaymentIntentFailureDoesNotCreateReplayMarker(): void
    {
        $database = new PaymentReplayDatabaseStub(null);
        $params = $this->signedV2Params();
        $marker = $this->replayMarker($params);

        $response = $this->handleV2($database, $params);

        self::assertStringContainsString('<return_code><![CDATA[FAIL]]></return_code>', $response);
        self::assertFileDoesNotExist($marker, 'failed business processing must remain retryable');
        self::assertCount(0, $database->voucherRows);
    }

    public function testFreshReplayMarkerReturnsSuccessWithoutEnteringBusinessProcessing(): void
    {
        $database = new PaymentReplayDatabaseStub(null);
        $params = $this->signedV2Params();
        $marker = $this->replayMarker($params);
        $this->writeMarker($marker, time());

        $response = $this->handleV2($database, $params);

        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]></return_code>', $response);
        self::assertSame(0, $database->readCount, 'fresh replay must short-circuit before intent or voucher reads');
        self::assertCount(0, $database->voucherRows);
    }

    public function testStaleReplayMarkerDoesNotShortCircuitBusinessProcessing(): void
    {
        $database = new PaymentReplayDatabaseStub(null);
        $params = $this->signedV2Params();
        $marker = $this->replayMarker($params);
        $this->writeMarker($marker, time() - 301);

        $response = $this->handleV2($database, $params);

        self::assertStringContainsString('<return_code><![CDATA[FAIL]]></return_code>', $response);
        self::assertGreaterThan(0, $database->readCount, 'stale replay must continue into intent validation');
        self::assertFileDoesNotExist($marker, 'stale marker must be discarded without consuming the retry');
    }

    public function testSuccessfulCallbackCreatesMarkerAndDuplicateIssuesOneVoucher(): void
    {
        $orderNumber = 'WXC_REPLAY_' . bin2hex(random_bytes(5));
        $openid = 'oREPLAY_' . bin2hex(random_bytes(4));
        $database = new PaymentReplayDatabaseStub([
            'id' => 1,
            'out_trade_no' => $orderNumber,
            'channel' => 'wechat_h5',
            'amount' => 138.0,
            'plan_type' => 'standard',
            'phone' => '',
            'owner_openid' => $openid,
            'draft_id' => null,
            'status' => 'created',
        ]);
        $params = $this->signedV2Params([
            'out_trade_no' => $orderNumber,
            'openid' => $openid,
        ]);
        $marker = $this->replayMarker($params);

        $firstResponse = $this->handleV2($database, $params);
        $duplicateResponse = $this->handleV2($database, $params);

        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]></return_code>', $firstResponse);
        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]></return_code>', $duplicateResponse);
        self::assertFileExists($marker, 'business success must consume the signed callback replay key');
        self::assertCount(1, $database->voucherRows, 'duplicate callback must not issue a second voucher');
        self::assertSame((string) $params['transaction_id'], $database->voucherRows[0]['wx_transaction_id']);
    }

    public function testV3NonSuccessCallbackCreatesReplayMarkerThroughRoot(): void
    {
        [$body, $marker] = $this->signedV3Request([
            'trade_state' => 'NOTPAY',
            'transaction_id' => 'WX_V3_REPLAY_CREATE',
            'out_trade_no' => 'WXC_V3_REPLAY_CREATE',
        ]);

        $response = json_decode($this->handleWechatInput($body), true);

        self::assertSame(['code' => 'SUCCESS', 'message' => '成功'], $response);
        self::assertFileExists($marker, 'accepted V3 callback must consume its replay key through the root');
    }

    public function testV3StaleReplayMarkerIsPrunedAndReplacedThroughRoot(): void
    {
        [$body, $marker] = $this->signedV3Request([
            'trade_state' => 'NOTPAY',
            'transaction_id' => 'WX_V3_REPLAY_STALE',
            'out_trade_no' => 'WXC_V3_REPLAY_STALE',
        ]);
        $staleTime = time() - 301;
        $this->writeMarker($marker, $staleTime);
        $startedAt = time();

        $response = json_decode($this->handleWechatInput($body), true);

        self::assertSame(['code' => 'SUCCESS', 'message' => '成功'], $response);
        clearstatcache(true, $marker);
        $recordedAt = (int) file_get_contents($marker);
        self::assertGreaterThanOrEqual($startedAt, $recordedAt);
        self::assertLessThanOrEqual(time(), $recordedAt);
        self::assertGreaterThanOrEqual(time() - 300, (int) filemtime($marker));
    }

    /** @param array<string,string> $overrides @return array<string,string> */
    private function signedV2Params(array $overrides = []): array
    {
        $params = array_merge([
            'return_code' => 'SUCCESS',
            'result_code' => 'SUCCESS',
            'appid' => 'payment-replay-app',
            'mch_id' => 'payment-replay-mch',
            'nonce_str' => 'replay' . bin2hex(random_bytes(4)),
            'openid' => 'oREPLAY_DEFAULT',
            'total_fee' => '13800',
            'transaction_id' => 'WX_REPLAY_' . bin2hex(random_bytes(6)),
            'out_trade_no' => 'WXC_REPLAY_' . bin2hex(random_bytes(5)),
        ], $overrides);
        $params['sign'] = $this->signV2($params);
        return $params;
    }

    /** @param array<string,string> $params */
    private function signV2(array $params): string
    {
        unset($params['sign']);
        ksort($params);
        $parts = [];
        foreach ($params as $key => $value) {
            if ($value !== '' && !is_array($value)) {
                $parts[] = $key . '=' . $value;
            }
        }
        $parts[] = 'key=' . self::API_KEY;
        return strtoupper(md5(implode('&', $parts)));
    }

    /** @param array<string,string> $params */
    private function toXml(array $params): string
    {
        $xml = '<xml>';
        foreach ($params as $key => $value) {
            $xml .= '<' . $key . '><![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $value)
                . ']]></' . $key . '>';
        }
        return $xml . '</xml>';
    }

    /** @param array<string,string> $params */
    private function replayMarker(array $params): string
    {
        $file = APP_ROOT . '/tmp/wxpay_notify_v2_replay/' . hash(
            'sha256',
            $params['transaction_id'] . "\n" . $params['out_trade_no'] . "\n" . $params['sign']
        ) . '.seen';
        $this->replayFiles[] = $file;
        if (is_file($file)) {
            @unlink($file);
        }
        return $file;
    }

    private function writeMarker(string $file, int $mtime): void
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        file_put_contents($file, (string) $mtime);
        touch($file, $mtime);
    }

    /** @param array<string,string> $payload @return array{0:string,1:string} */
    private function signedV3Request(array $payload): array
    {
        $private = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        self::assertNotFalse($private);
        $csr = openssl_csr_new(['commonName' => 'payment-replay-v3-fixture'], $private, ['digest_alg' => 'sha256']);
        self::assertNotFalse($csr);
        $certificate = openssl_csr_sign($csr, null, $private, 1, ['digest_alg' => 'sha256'], 13579);
        self::assertNotFalse($certificate);
        openssl_pkey_export($private, $privateKey);
        openssl_x509_export($certificate, $certificatePem);

        $certificatePath = APP_ROOT . '/tmp/payment-replay-v3-' . bin2hex(random_bytes(4)) . '.pem';
        if (!is_dir(dirname($certificatePath))) {
            mkdir(dirname($certificatePath), 0755, true);
        }
        file_put_contents($certificatePath, $certificatePem);
        $this->replayFiles[] = $certificatePath;

        $certificateInfo = openssl_x509_parse($certificatePem);
        self::assertIsArray($certificateInfo);
        $serial = strtoupper((string) ($certificateInfo['serialNumberHex'] ?? ''));
        self::assertNotSame('', $serial);

        $associatedData = 'transaction';
        $resourceNonce = 'replaynonce1';
        $plain = json_encode($payload, JSON_UNESCAPED_SLASHES);
        self::assertIsString($plain);
        $ciphertext = openssl_encrypt(
            $plain,
            'aes-256-gcm',
            self::API_V3_KEY,
            OPENSSL_RAW_DATA,
            $resourceNonce,
            $tag,
            $associatedData
        );
        self::assertNotFalse($ciphertext);
        $body = json_encode([
            'id' => 'payment-replay-' . bin2hex(random_bytes(4)),
            'resource' => [
                'associated_data' => $associatedData,
                'nonce' => $resourceNonce,
                'ciphertext' => base64_encode($ciphertext . $tag),
            ],
        ], JSON_UNESCAPED_SLASHES);
        self::assertIsString($body);

        $timestamp = (string) time();
        $headerNonce = 'payment-header-' . bin2hex(random_bytes(4));
        $message = $timestamp . "\n" . $headerNonce . "\n" . $body . "\n";
        self::assertTrue(openssl_sign($message, $signature, $privateKey, OPENSSL_ALGO_SHA256));

        EnvConfig::setForTesting(array_merge($this->previousEnvConfig, [
            'MCHID' => 'payment-replay-mch',
            'WECHAT_APP_ID' => 'payment-replay-app',
            'API_KEY' => self::API_KEY,
            'API_V3_KEY' => self::API_V3_KEY,
            'WECHAT_PLATFORM_PUBLIC_KEY_PATH' => $certificatePath,
        ]));
        $_SERVER['HTTP_WECHATPAY_SERIAL'] = $serial;
        $_SERVER['HTTP_WECHATPAY_SIGNATURE'] = base64_encode($signature);
        $_SERVER['HTTP_WECHATPAY_TIMESTAMP'] = $timestamp;
        $_SERVER['HTTP_WECHATPAY_NONCE'] = $headerNonce;

        $marker = APP_ROOT . '/tmp/wxpay_notify_replay/' . hash('sha256', $headerNonce . "\n" . $body) . '.seen';
        $this->replayFiles[] = $marker;
        if (is_file($marker)) {
            @unlink($marker);
        }

        return [$body, $marker];
    }

    /** @param array<string,string> $params */
    private function handleV2(PaymentReplayDatabaseStub $database, array $params): string
    {
        wxc_test_database_instance_property()->setValue(null, $database);
        return $this->handleWechatInput($this->toXml($params));
    }

    private function handleWechatInput(string $body): string
    {
        return PhpInputFixture::withBody($body, static function (): string {
            return WechatNotifyHandler::handle();
        });
    }
}

final class PaymentReplayDatabaseStub extends RecordingFakeDatabase
{
    /** @var array<string,mixed>|null */
    private ?array $intent;

    /** @var array<int,array<string,mixed>> */
    public array $voucherRows = [];

    public int $readCount = 0;

    /** @param array<string,mixed>|null $intent */
    public function __construct(?array $intent)
    {
        parent::__construct(null);
        $this->intent = $intent;
    }

    public function getRow($sql, $params = [])
    {
        $this->readCount++;
        $sql = (string) $sql;

        if (strpos($sql, 'FROM wx_payment_intents') !== false) {
            return $this->intent;
        }
        if (strpos($sql, 'FROM wx_users') !== false) {
            return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
        }
        if (strpos($sql, 'FROM wx_drafts') !== false) {
            return null;
        }
        if (strpos($sql, 'FROM wx_voucher') !== false) {
            foreach ($this->voucherRows as $voucher) {
                if (strpos($sql, 'wx_transaction_id = ?') !== false
                    && (string) $voucher['wx_transaction_id'] === (string) ($params[0] ?? '')
                ) {
                    return ['voucher_code' => $voucher['voucher_code']];
                }
                if (strpos($sql, 'out_trade_no = ?') !== false
                    && (string) $voucher['out_trade_no'] === (string) ($params[0] ?? '')
                ) {
                    return ['voucher_code' => $voucher['voucher_code']];
                }
            }
        }

        return null;
    }

    public function insert($table, $data)
    {
        $result = parent::insert($table, $data);
        if ((string) $table === 'wx_voucher') {
            $this->voucherRows[] = $data;
        }
        return $result;
    }
}
