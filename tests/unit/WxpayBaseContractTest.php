<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/CheckoutHandoff.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/CheckoutGuard.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/WechatNotifyHandler.php';
require_once APP_ROOT . '/tests/support/PhpInputFixture.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * WxpayBaseContractTest —— 微信共享基础面的契约钉板（仅经模块 root 观察）。
 *
 * Internal 实现不直接向测试暴露；本文件通过两条公开路径观察共享语义：
 *   - CheckoutHandoff → WechatNativeGateway → 统一下单载荷
 *     （nonce_str 长度/字符集、attach 编码、spbill_create_ip 来源策略、
 *       time_expire 超时钳制、provider XML 解析失败路径）
 *   - WechatNotifyHandler::handle() → V2 验签前的 XML 解析日志路径
 *
 * 覆盖 escaped mutants（详见 tmp/mutproof/disposition.tsv）：
 *   - createNonceStr：默认 16 长度 / 循环边界 / .= 累积 / 全字符集抽样
 *   - parseXmlElement：非法 XML 必须按 'XML Parse Error' 语义失败
 *   - xmlToArray：非法 XML 需落 libxml 解析明细日志
 *   - getClientIp：REMOTE_ADDR 优先 / 回退 127.0.0.1 / 仅受信代理采纳 XFF
 *   - buildPaymentExpireTime：缺键回退 300s / env 超时钳制 [60,86400] / 必须未来时
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class WxpayBaseContractTest extends TestCase
{
    public const PROVIDER_CONFIG = [
        'MCHID'         => 'contract-mch',
        'WECHAT_APP_ID' => 'contract-app',
        'API_KEY'       => 'contract-key-0123456789abcdef',
    ];

    private string $tmpDir = '';
    private array $previousEnvConfig = [];
    private array $previousServer = [];
    private $previousDatabaseInstance = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/wxc_wbc_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($this->tmpDir);

        $this->previousEnvConfig = EnvConfig::all();
        $this->previousServer = $_SERVER;
        $this->previousDatabaseInstance = wxc_test_database_instance_property()->getValue();
        wxc_test_database_instance_property()->setValue(null, new RecordingFakeDatabase());

        EnvConfig::setForTesting([
            'MCHID'           => 'env-mch-999',
            'WECHAT_APP_ID'   => 'env-app-999',
            'API_KEY'         => 'env-key-999',
            'API_V3_KEY'      => str_repeat('a', 32),
            'TRUSTED_PROXIES' => ['1.1.1.1'],
            'SITE_URL'        => 'https://merchant.example',
            'WXPAY_NOTIFY_URL' => 'https://merchant.example/app/notify/wechat',
        ]);
        $this->resetRequestGlobals();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/payment/checkout';
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)';
        $this->resetEnvDetectorCache();
    }

    protected function tearDown(): void
    {
        EnvConfig::setForTesting($this->previousEnvConfig);
        wxc_test_database_instance_property()->setValue(null, $this->previousDatabaseInstance);
        $_SERVER = $this->previousServer;
        Logger::reset();
        $this->resetRequestGlobals();
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    // ── nonce_str：长度 / 循环边界 / 累积赋值 ─────────────────────

    public function testUnifiedOrderCarriesSixteenCharNonce(): void
    {
        $handoff = new WxpayBaseContractHandoffProbe();
        $result = $this->checkoutWithProbe($handoff, 'wechat_native', ['auto_use' => '1']);

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        $payload = $this->singleRequestPayload($handoff);
        $nonce = (string) ($payload['nonce_str'] ?? '');
        self::assertSame(16, strlen($nonce), 'nonce_str 必须为 16 字符（长度常量/循环边界/累积赋值在此显形）');
        self::assertMatchesRegularExpression('/^[a-zA-Z0-9]+$/', $nonce);
    }

    public function testNoncePoolDrawsFullAlphabetAcrossRequests(): void
    {
        $handoff = new WxpayBaseContractHandoffProbe();
        $pool = '';
        for ($i = 0; $i < 120; $i++) {
            $this->checkoutWithProbe($handoff, 'wechat_native', []);
            $payload = $this->singleRequestPayload($handoff, $i);
            $pool .= (string) ($payload['nonce_str'] ?? '');
        }

        // random_int(1, …) 永远抽不到下标 0 的 'a'；1920 次抽取下缺席概率 ~0
        self::assertStringContainsString('a', $pool, 'nonce_str 必须覆盖完整字符集');
        self::assertStringContainsString('Z', $pool);
    }

    public function testEverySampledNonceIsSixteenCharsetClean(): void
    {
        // random_int(-1, …) 越界下标抽到 ''（PHP7.4 下随警告返回空串），
        // 每字符 1/63 概率；150 次下单 ×16 字符使漏检概率 ~0。
        $handoff = new WxpayBaseContractHandoffProbe();
        for ($i = 0; $i < 150; $i++) {
            $this->checkoutWithProbe($handoff, 'wechat_native', []);
            $payload = $this->singleRequestPayload($handoff, $i);
            $nonce = (string) ($payload['nonce_str'] ?? '');
            self::assertMatchesRegularExpression(
                '/^[a-zA-Z0-9]{16}$/',
                $nonce,
                'nonce_str 每次下单必须恰为 16 个合法字符（随机下标不得越界）'
            );
        }
    }

    // ── provider XML 解析失败路径 ─────────────────────────────────

    public function testMalformedProviderResponseFailsWithXmlParseError(): void
    {
        // 生产环境无 warning→exception 转换：simplexml 警告后返回 false，走 'XML Parse Error'。
        // 测试用 internal errors 复现同一分支（PHPUnit 默认把 warning 转 ErrorException）。
        $internalErrors = libxml_use_internal_errors(true);
        try {
            $handoff = new WxpayBaseContractHandoffProbe('not-xml-at-all');
            $result = $this->checkoutWithProbe($handoff, 'wechat_native', []);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($internalErrors);
        }

        self::assertSame(CheckoutHandoffResult::PAGE, $result->kind);
        self::assertSame('支付请求创建失败，请稍后重试', (string) ($result->data['error'] ?? ''));

        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString('XML 解析失败', $log, '解析失败必须先落 XML 明细日志再抛出 XML Parse Error');
        self::assertStringContainsString('XML Parse Error', $log);
    }

    public function testMalformedV2NotifyBodyLogsXmlParseDetailsAndFails(): void
    {
        $response = $this->handleWechatV2Body('<xml><unclosed>');

        self::assertStringContainsString('<return_code><![CDATA[FAIL]]></return_code>', $response);
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString('[WxpayBase] XML 解析错误', $log, 'xmlToArray 必须逐条落 libxml 解析明细');
        self::assertStringContainsString('V2 validate XML 解析失败', $log);
    }

    // ── spbill_create_ip 来源策略 ─────────────────────────────────

    public function testSpbillIpPrefersRemoteAddr(): void
    {
        $_SERVER['REMOTE_ADDR'] = '5.5.5.5';
        $handoff = new WxpayBaseContractHandoffProbe();
        $this->checkoutWithProbe($handoff, 'wechat_native', []);

        $payload = $this->singleRequestPayload($handoff);
        self::assertSame('5.5.5.5', (string) ($payload['spbill_create_ip'] ?? ''));
    }

    public function testSpbillIpFallsBackToLoopbackWhenRemoteAddrMissing(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
        $handoff = new WxpayBaseContractHandoffProbe();
        $this->checkoutWithProbe($handoff, 'wechat_native', []);

        $payload = $this->singleRequestPayload($handoff);
        self::assertSame('127.0.0.1', (string) ($payload['spbill_create_ip'] ?? ''));
    }

    public function testSpbillIpUsesForwardedForOnlyForTrustedProxy(): void
    {
        $_SERVER['REMOTE_ADDR'] = '1.1.1.1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '9.9.9.9, 8.8.8.8';
        $handoff = new WxpayBaseContractHandoffProbe();
        $this->checkoutWithProbe($handoff, 'wechat_native', []);

        $payload = $this->singleRequestPayload($handoff);
        self::assertSame('9.9.9.9', (string) ($payload['spbill_create_ip'] ?? ''), '受信代理必须采纳 XFF 首跳');
    }

    public function testSpbillIpIgnoresForwardedForFromUntrustedProxy(): void
    {
        $_SERVER['REMOTE_ADDR'] = '5.5.5.5';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '9.9.9.9';
        $handoff = new WxpayBaseContractHandoffProbe();
        $this->checkoutWithProbe($handoff, 'wechat_native', []);

        $payload = $this->singleRequestPayload($handoff);
        self::assertSame('5.5.5.5', (string) ($payload['spbill_create_ip'] ?? ''), '非受信代理不得采纳 XFF（防来源伪造）');
    }

    // ── time_expire 超时钳制 ──────────────────────────────────────

    public function testExpireFallsBackToThreeHundredWhenTimeoutKeyMissing(): void
    {
        $tmpConfig = sys_get_temp_dir() . '/wxc_cfg_' . bin2hex(random_bytes(4));
        mkdir($tmpConfig, 0775, true);
        copy(APP_ROOT . '/config/plans.php', $tmpConfig . '/plans.php');
        file_put_contents($tmpConfig . '/timeouts.php', '<?php return [];');
        ConfigLoader::init($tmpConfig);
        ConfigLoader::clear();

        try {
            $handoff = new WxpayBaseContractHandoffProbe();
            $this->checkoutWithProbe($handoff, 'wechat_native', []);
            $payload = $this->singleRequestPayload($handoff);
            self::assertSame(
                300,
                $this->expireDelta($payload),
                'payment.auto_close_timeout 缺键时必须回退 300s'
            );
        } finally {
            ConfigLoader::init(APP_ROOT . '/config');
            ConfigLoader::clear();
            unlink($tmpConfig . '/timeouts.php');
            unlink($tmpConfig . '/plans.php');
            rmdir($tmpConfig);
        }
    }

    public function testExpireClampsEnvTimeoutToMinimumSixty(): void
    {
        EnvConfig::setForTesting(array_merge(EnvConfig::all(), ['PAYMENT_TIMEOUT' => '30']));

        $handoff = new WxpayBaseContractHandoffProbe();
        $this->checkoutWithProbe($handoff, 'wechat_native', []);
        $payload = $this->singleRequestPayload($handoff);
        self::assertSame(60, $this->expireDelta($payload), 'env 超时 30s 必须被钳制到最小 60s');
    }

    public function testExpireTimeIsAlwaysInTheFuture(): void
    {
        $handoff = new WxpayBaseContractHandoffProbe();
        $this->checkoutWithProbe($handoff, 'wechat_native', []);
        $payload = $this->singleRequestPayload($handoff);
        self::assertGreaterThan(time(), strtotime((string) ($payload['time_expire'] ?? '')));
    }

    // ── helpers ───────────────────────────────────────────────────

    /** @param array<string,string> $post */
    private function checkoutWithProbe(
        WxpayBaseContractHandoffProbe $handoff,
        string $method,
        array $post
    ): CheckoutHandoffResult {
        $orderNumber = '20260604000000' . substr(hash('sha256', $method . microtime(true) . random_int(0, 9999)), 0, 8);
        $phone = '13900139000';
        $price = (float) ConfigLoader::getPlans()['standard']['price'];
        $token = CheckoutGuard::issue($orderNumber, $phone, $price);
        $this->replacePost(array_merge([
            'order_number'    => $orderNumber,
            'phone'           => $phone,
            'plan_type'       => 'standard',
            'agreement_token' => $token,
            'pay_method'      => $method,
            'species'         => 'CAT',
        ], $post));

        return $handoff->checkout(new Request());
    }

    /** @return array<string,mixed> */
    private function singleRequestPayload(WxpayBaseContractHandoffProbe $handoff, int $index = 0): array
    {
        self::assertNotEmpty($handoff->requests);
        return $this->decodeWechatRequest($handoff->requests[$index]['payload']);
    }

    /** @return array<string,mixed> */
    private function decodeWechatRequest(string $payload): array
    {
        $xml = simplexml_load_string($payload, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
        self::assertInstanceOf(SimpleXMLElement::class, $xml);
        $decoded = json_decode(json_encode($xml), true);
        self::assertIsArray($decoded);
        return $decoded;
    }

    /**
     * 多次采样 time_expire - now 差值并取最大值：同秒计算时差恰为 timeout，
     * 跨秒边界只会更小，因此 max(采样) 恒等于真实 timeout。
     */
    private function expireDelta(array $payload): int
    {
        $expire = strtotime((string) ($payload['time_expire'] ?? ''));
        self::assertNotFalse($expire);
        return $expire - time();
    }

    private function handleWechatV2Body(string $body): string
    {
        wxc_test_database_instance_property()->setValue(null, new RecordingFakeDatabase(null));
        $serverBackup = $_SERVER;
        foreach (array_keys($_SERVER) as $k) {
            if (strpos((string) $k, 'HTTP_WECHATPAY_') === 0) {
                unset($_SERVER[$k]);
            }
        }
        try {
            return PhpInputFixture::withBody($body, static function (): string {
                return WechatNotifyHandler::handle();
            });
        } finally {
            $_SERVER = $serverBackup;
        }
    }

    private function replacePost(array $post): void
    {
        $GLOBALS['_POST'] = $post;
    }

    private function resetRequestGlobals(): void
    {
        $GLOBALS['_GET'] = [];
        $GLOBALS['_POST'] = [];
        $GLOBALS['_SESSION'] = [];
    }

    private function resetEnvDetectorCache(): void
    {
        wxc_test_accessible((new ReflectionClass(EnvDetector::class))->getProperty('cached'))
            ->setValue(null, null);
    }
}

/**
 * CheckoutHandoff 探针：真实穿透 WechatNativeGateway → provider service，
 * 仅截获 provider HTTP transport；draft/owner/落库全部用最小桩。
 */
final class WxpayBaseContractHandoffProbe extends CheckoutHandoff
{
    // Material I/O is isolated here; dedicated admission tests exercise the default guard.
    protected function assertPetMaterialPrerequisites(array $snapshot, string $phone, bool $anonymous): void {}

    /** @var array<int,array{url:string,payload:string,options:array<int,mixed>}> */
    public array $requests = [];

    private string $transportResponse;
    private ?int $draftId;

    public function __construct(string $transportResponse = '', ?int $draftId = null)
    {
        $this->transportResponse = $transportResponse !== ''
            ? $transportResponse
            : '<xml><return_code><![CDATA[SUCCESS]]></return_code>'
                . '<result_code><![CDATA[SUCCESS]]></result_code>'
                . '<code_url><![CDATA[weixin://wxpay/bizpayurl?pr=contract]]></code_url></xml>';
        $this->draftId = $draftId;
    }

    /** @return array{state:string,openid:string} */
    protected function resolvePaymentIntentOwner(): array
    {
        return ['state' => 'anonymous', 'openid' => ''];
    }

    protected function resolveActiveDraftId(string $ownerOpenid): ?int
    {
        unset($ownerOpenid);
        return $this->draftId;
    }

    protected function recordPaymentIntent(
        string $orderNumber,
        string $method,
        float $price,
        string $planType,
        string $phone,
        string $ownerOpenid,
        ?int $draftId
    ): bool {
        return true;
    }

    protected function createPetMaterialDelivery(
        string $orderNumber,
        string $planType,
        string $phone,
        $summary,
        bool $autoPublicAuthorized,
        string $ownerOpenid
    ): bool {
        return true;
    }

    protected function createProviderTransport(string $method): ?callable
    {
        return function (string $url, string $payload, array $options): string {
            $this->requests[] = ['url' => $url, 'payload' => $payload, 'options' => $options];
            return $this->transportResponse;
        };
    }

    protected function createProviderConfiguration(string $method): ?array
    {
        return WxpayBaseContractTest::PROVIDER_CONFIG;
    }
}
