<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/tests/unit/support/MitmTlsAuthority.php';
require_once APP_ROOT . '/core/modules/SmsDelivery/Internal/SmsService.php';
require_once APP_ROOT . '/core/modules/SmsDelivery/SmsDelivery.php';
require_once APP_ROOT . '/tests/unit/support/subprocess.php';

/**
 * SmsService / SmsDelivery 刻画性覆盖测试。
 *
 * 两层策略：
 *  - 进程内：总开关、手机号格式、客户关系校验（fake DB）、频率限制（真实
 *    RateLimiter 落 core/rate_limit/，用例结束清理）、模板映射、腾讯凭证
 *    缺失矩阵、provider 分发、签名构造 + transport 失败（https_proxy 指向
 *    127.0.0.1:1 连接拒绝）。
 *  - 子进程 + MITM：SmsService::send 里 endpoint 硬编码 https://sms.tencentcloudapi.com，
 *    进程内无法给 libcurl 换 CA；故 spawn php -d openssl.cafile=<自签 CA> 的
 *    worker（tests/tools/sms-send-worker.php），经 https_proxy 指向本测试起的
 *    CONNECT→TLS 代理 fixture（tests/fixtures/https-connect-proxy.php），
 *    观察真实请求头/体并按 mode 文件返回受控 JSON —— 覆盖 HTTP 200 之后的
 *    解析/错误映射分支。
 *
 * 进程内覆盖说明：sendTencent 的 curl 往返仍走 transport / MITM；
 * HTTP 200 解析在 interpretTencentSendResponse，由本文件进程内矩阵覆盖。
 */
final class SmsServiceCoverageTest extends TestCase
{
    private const PHONE = '13800138000';

    /** @var mixed */
    private $previousDb;
    /** @var mixed */
    private $previousEnv;
    /** @var array<int,string> */
    private array $rateLimitFiles = [];
    private string $tmpDir = '';
    /** @var array<string,string|false> */
    private array $proxyBackup = [];

    /** @var resource|null */
    private $proxyProc = null;
    /** @var array<int,resource> */
    private array $proxyPipes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $prop = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        $this->previousDb = $prop->getValue();
        $this->previousEnv = EnvConfig::all();

        $this->tmpDir = sys_get_temp_dir() . '/wxc_sms_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
        Logger::setLogDir($this->tmpDir);
    }

    protected function tearDown(): void
    {
        $prop = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        $prop->setValue(null, $this->previousDb);
        if (is_array($this->previousEnv) && $this->previousEnv !== []) {
            EnvConfig::setForTesting($this->previousEnv);
        } else {
            EnvConfig::resetForTesting();
        }
        $this->restoreProxyEnv();
        $this->stopMitmProxy();
        ConfigLoader::init(APP_ROOT . '/config');
        ConfigLoader::clear('sms_templates');
        Logger::reset();
        foreach ($this->rateLimitFiles as $file) {
            @unlink($file);
        }
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        if (is_dir($this->tmpDir)) {
            @rmdir($this->tmpDir);
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    private function setEnv(array $overrides): void
    {
        EnvConfig::setForTesting(array_merge([
            'ENV' => 'testing',
            'SITE_URL' => 'https://example.test',
        ], $overrides));
    }

    private function injectDb(RecordingFakeDatabase $fake): void
    {
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))
            ->setValue(null, $fake);
    }

    private function rateLimitPathFor(string $phone): string
    {
        return wxc_test_rate_limit_dir() . md5('sms_send_' . md5($phone)) . '.txt';
    }

    private function seedRateLimit(string $phone): void
    {
        $file = $this->rateLimitPathFor($phone);
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0750, true);
        }
        // 固定窗口内 count=1 ≥ limit=1 → 下一次 check 拒绝
        file_put_contents($file, time() . '|1');
        $this->rateLimitFiles[] = $file;
    }

    private function trackRateLimitFile(string $phone): void
    {
        $file = $this->rateLimitPathFor($phone);
        if (!in_array($file, $this->rateLimitFiles, true)) {
            $this->rateLimitFiles[] = $file;
        }
    }

    // ------------------------------------------------------------------
    // 总开关 / 手机号格式
    // ------------------------------------------------------------------

    public function testSendSkipsSilentlyWhenProviderEmpty(): void
    {
        $this->setEnv(['SMS_PROVIDER' => '']);

        $result = SmsService::send(self::PHONE, 'whatever', []);

        self::assertSame(['skipped' => true, 'reason' => 'sms_disabled'], $result);
    }

    public function testSendSkipsSilentlyWhenProviderUnset(): void
    {
        $this->setEnv([]);

        self::assertSame('sms_disabled', SmsService::send(self::PHONE, 'x')['reason']);
    }

    /** @dataProvider invalidPhoneProvider */
    public function testSendRejectsMalformedPhoneBeforeCustomerLookup(string $phone): void
    {
        $this->setEnv(['SMS_PROVIDER' => 'tencent']);
        $fake = new RecordingFakeDatabase(['c' => 1]);
        $this->injectDb($fake);

        $result = SmsService::send($phone, 'x');

        self::assertFalse($result['skipped']);
        self::assertFalse($result['success']);
        self::assertSame('invalid_phone', $result['reason']);
        self::assertSame([], $fake->queries, '格式非法手机号不得触发客户校验查询');
        $log = (string) file_get_contents($this->tmpDir . '/sms.log');
        self::assertStringContainsString('invalid phone format', $log);
    }

    /** @return array<string,array{0:string}> */
    public static function invalidPhoneProvider(): array
    {
        return [
            'empty'       => [''],
            'too short'   => ['1380013800'],
            'bad prefix'  => ['23800138000'],
            'letters'     => ['1380013800a'],
            'intl format' => ['+8613800138000'],
        ];
    }

    // ------------------------------------------------------------------
    // 客户关系校验
    // ------------------------------------------------------------------

    public function testSendRefusesNonCustomerPhone(): void
    {
        $this->setEnv(['SMS_PROVIDER' => 'tencent']);
        $this->injectDb(new RecordingFakeDatabase(['c' => 0]));

        $result = SmsService::send(self::PHONE, 'x');

        self::assertSame('not_customer', $result['reason']);
        $log = (string) file_get_contents($this->tmpDir . '/sms.log');
        self::assertStringContainsString('not an existing customer', $log);
    }

    public function testIsCustomerMatchesVoucherOrSubmissionTable(): void
    {
        $this->setEnv(['SMS_PROVIDER' => 'tencent']);
        $fake = new RecordingFakeDatabase(['c' => 2]);
        $this->injectDb($fake);
        // 限流放行：新机号
        $phone = '13911112222';
        $this->trackRateLimitFile($phone);

        // 到模板阶段会因 unknown_template 停下，证明客户校验已放行
        $result = SmsService::send($phone, 'x');

        self::assertSame('unknown_template', $result['reason']);
        self::assertNotEmpty($fake->queries);
        self::assertStringContainsString('wx_voucher', $fake->queries[0]['sql']);
        self::assertStringContainsString('wx_submitted_info', $fake->queries[0]['sql']);
        self::assertSame([$phone, $phone], $fake->queries[0]['params']);
    }

    public function testIsCustomerQueryFailureFailsClosed(): void
    {
        $this->setEnv(['SMS_PROVIDER' => 'tencent']);
        $this->injectDb(new RecordingFakeDatabase(static function (): void {
            throw new RuntimeException('db down');
        }));

        $result = SmsService::send(self::PHONE, 'x');

        self::assertSame('not_customer', $result['reason'], '客户校验异常必须按非客户拒绝');
        $log = (string) file_get_contents($this->tmpDir . '/sms.log');
        self::assertStringContainsString('isCustomer query failed', $log);
    }

    public function testSkipUserCheckBypassesCustomerLookup(): void
    {
        $this->setEnv(['SMS_PROVIDER' => 'tencent']);
        $fake = new RecordingFakeDatabase(null);
        $this->injectDb($fake);
        $phone = '13922223333';
        $this->trackRateLimitFile($phone);

        $result = SmsService::send($phone, 'x', [], ['skip_user_check' => true]);

        self::assertSame('unknown_template', $result['reason']);
        self::assertSame([], $fake->queries, 'skip_user_check 不得触碰客户校验查询');
    }

    // ------------------------------------------------------------------
    // 频率限制
    // ------------------------------------------------------------------

    public function testSendIsRateLimitedPerPhone(): void
    {
        $this->setEnv(['SMS_PROVIDER' => 'tencent']);
        $this->injectDb(new RecordingFakeDatabase(['c' => 1]));
        $phone = '13733334444';
        $this->seedRateLimit($phone);

        $result = SmsService::send($phone, 'x', [], ['skip_user_check' => true]);

        self::assertFalse($result['skipped']);
        self::assertSame('rate_limited', $result['reason']);
    }

    public function testFirstSendPassesRateLimit(): void
    {
        $this->setEnv(['SMS_PROVIDER' => 'tencent']);
        $this->injectDb(new RecordingFakeDatabase(['c' => 1]));
        $phone = '13744445555';
        $this->trackRateLimitFile($phone);

        $result = SmsService::send($phone, 'x', [], ['skip_user_check' => true]);

        self::assertSame('unknown_template', $result['reason'], '首次发送应通过限流到达模板校验');
        self::assertFileExists($this->rateLimitPathFor($phone), '限流计数文件应已创建');
    }

    // ------------------------------------------------------------------
    // 模板映射
    // ------------------------------------------------------------------

    public function testMissingTemplatesConfigMapsToDedicatedReason(): void
    {
        $this->setEnv(['SMS_PROVIDER' => 'tencent']);
        $this->injectDb(new RecordingFakeDatabase(['c' => 1]));
        $phone = '13655556666';
        $this->trackRateLimitFile($phone);
        // 空配置目录 → ConfigLoader::load('sms_templates') 抛 RuntimeException
        $emptyDir = $this->tmpDir . '/empty_config';
        mkdir($emptyDir);
        ConfigLoader::init($emptyDir);
        ConfigLoader::clear('sms_templates');

        $result = SmsService::send($phone, 'x', [], ['skip_user_check' => true]);

        self::assertSame('templates_config_missing', $result['reason']);
        $log = (string) file_get_contents($this->tmpDir . '/sms.log');
        self::assertStringContainsString('sms_templates config load failed', $log);
    }

    public function testUnknownTemplateNameRejected(): void
    {
        $this->setEnv(['SMS_PROVIDER' => 'tencent']);
        $this->injectDb(new RecordingFakeDatabase(['c' => 1]));
        $phone = '13666667777';
        $this->trackRateLimitFile($phone);

        $result = SmsService::send($phone, 'no_such_template', [], ['skip_user_check' => true]);

        self::assertSame('unknown_template', $result['reason']);
    }

    public function testTemplateWithEmptyIdRejected(): void
    {
        $this->setEnv(['SMS_PROVIDER' => 'tencent']);
        $this->injectDb(new RecordingFakeDatabase(['c' => 1]));
        $phone = '13677778888';
        $this->trackRateLimitFile($phone);

        // 旧订单完成模板仍未配置 → template_not_configured
        $result = SmsService::send($phone, 'order_completed_notice', [], ['skip_user_check' => true]);

        self::assertSame('template_not_configured', $result['reason']);
    }

    public function testDeliveryClaimOtpTemplateIdPrefersEnvOverride(): void
    {
        $this->setEnv([
            'SMS_PROVIDER' => 'tencent',
            'SMS_TENCENT_TEMPLATE_DELIVERY_CLAIM_OTP' => '7770001',
            // 凭证缺失 → 走到 sendTencent 早期返回，证明 env override 生效
        ]);
        $this->injectDb(new RecordingFakeDatabase(null));
        $phone = '13688889999';
        $this->trackRateLimitFile($phone);

        $result = SmsService::send($phone, 'delivery_claim_otp', ['123456', '10'], ['skip_user_check' => true]);

        self::assertSame('tencent_credentials_missing', $result['reason']);
    }

    // ------------------------------------------------------------------
    // provider 分发 / 腾讯凭证
    // ------------------------------------------------------------------

    public function testTemplateCheckRunsBeforeProviderDispatch(): void
    {
        // provider 非 tencent 时也要先过模板校验：空 id 模板在此被拦下，
        // 证明模板守卫先于 provider 分发执行（顺序语义）。
        $this->setEnv(['SMS_PROVIDER' => 'aliyun']);
        $this->injectDb(new RecordingFakeDatabase(['c' => 1]));
        $phone = '13599990000';
        $this->trackRateLimitFile($phone);

        $result = SmsService::send($phone, 'order_completed_notice', [], ['skip_user_check' => true]);

        self::assertSame('template_not_configured', $result['reason']);
    }

    public function testUnsupportedProviderAfterTemplateOk(): void
    {
        $this->setEnv([
            'SMS_PROVIDER' => 'aliyun',
            'SMS_TENCENT_TEMPLATE_DELIVERY_CLAIM_OTP' => '7770001',
        ]);
        $this->injectDb(new RecordingFakeDatabase(['c' => 1]));
        $phone = '13599991111';
        $this->trackRateLimitFile($phone);

        $result = SmsService::send($phone, 'delivery_claim_otp', ['123456', '10'], ['skip_user_check' => true]);

        self::assertSame('provider_unsupported_aliyun', $result['reason']);
    }

    /** @dataProvider missingCredentialProvider */
    public function testTencentCredentialsMissingDetectedBeforeCurl(array $env): void
    {
        $this->setEnv($env);
        $this->injectDb(new RecordingFakeDatabase(['c' => 1]));
        $phone = '13512345678';
        $this->trackRateLimitFile($phone);

        $result = SmsService::send($phone, 'delivery_claim_otp', ['123456'], ['skip_user_check' => true]);

        self::assertTrue($result['skipped']);
        self::assertSame('tencent_credentials_missing', $result['reason']);
    }

    /** @return array<string,array{0:array<string,string>}> */
    public static function missingCredentialProvider(): array
    {
        $tpl = ['SMS_TENCENT_TEMPLATE_DELIVERY_CLAIM_OTP' => '7770001', 'SMS_PROVIDER' => 'tencent'];
        return [
            'missing secret id'   => [$tpl + ['SMS_TENCENT_SECRET_KEY' => 'k', 'SMS_TENCENT_SDK_APP_ID' => 'a', 'SMS_TENCENT_SIGN_NAME' => 's']],
            'missing secret key'  => [$tpl + ['SMS_TENCENT_SECRET_ID' => 'i', 'SMS_TENCENT_SDK_APP_ID' => 'a', 'SMS_TENCENT_SIGN_NAME' => 's']],
            'missing app id'      => [$tpl + ['SMS_TENCENT_SECRET_ID' => 'i', 'SMS_TENCENT_SECRET_KEY' => 'k', 'SMS_TENCENT_SIGN_NAME' => 's']],
            'missing sign name'   => [$tpl + ['SMS_TENCENT_SECRET_ID' => 'i', 'SMS_TENCENT_SECRET_KEY' => 'k', 'SMS_TENCENT_SDK_APP_ID' => 'a']],
        ];
    }

    // ------------------------------------------------------------------
    // transport 失败（进程内）：签名构造 + curl 错误映射
    // ------------------------------------------------------------------

    public function testTencentTransportFailureMapsToCurlOrHttpError(): void
    {
        $this->setEnv($this->tencentEnv());
        $this->injectDb(new RecordingFakeDatabase(['c' => 1]));
        $phone = '13566667777';
        $this->trackRateLimitFile($phone);
        $this->forceConnectionRefused();

        $result = SmsService::send($phone, 'delivery_claim_otp', ['123456', '10'], ['skip_user_check' => true]);

        self::assertFalse($result['skipped']);
        self::assertFalse($result['success']);
        self::assertSame('curl_or_http_error', $result['reason']);
        $log = (string) file_get_contents($this->tmpDir . '/sms.log');
        self::assertStringContainsString('transport_error', $log);
        self::assertStringNotContainsString($phone, $log, '手机号日志必须脱敏');
    }

    /**
     * 200 响应解析必须能在进程内杀掉（MITM worker 的 coverage 记不到父进程 clover）。
     *
     * @dataProvider tencentInterpretProvider
     * @param array<string,mixed> $expected
     */
    public function testInterpretTencentSendResponseMatrix(string $body, array $expected): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(SmsService::class, 'interpretTencentSendResponse'));
        $got = $method->invoke(null, $body, 200, '13800138000', 'tpl-1');
        self::assertSame($expected, $got);
    }

    /** @return array<string,array{0:string,1:array<string,mixed>}> */
    public static function tencentInterpretProvider(): array
    {
        return [
            'non json' => [
                'not-json',
                ['skipped' => false, 'success' => false, 'reason' => 'invalid_response'],
            ],
            'missing Response' => [
                '{}',
                ['skipped' => false, 'success' => false, 'reason' => 'invalid_response'],
            ],
            'ok status' => [
                json_encode(['Response' => ['SendStatusSet' => [['Code' => 'Ok']]]]),
                ['skipped' => false, 'success' => true, 'provider_code' => 'Ok'],
            ],
            'error object' => [
                json_encode(['Response' => ['Error' => ['Code' => 'InvalidParameterValue.IncorrectPhoneNumber']]]),
                [
                    'skipped' => false,
                    'success' => false,
                    'reason' => 'api_error',
                    'provider_code' => 'InvalidParameterValue.IncorrectPhoneNumber',
                ],
            ],
            'empty code' => [
                json_encode(['Response' => ['SendStatusSet' => [[]]]]),
                ['skipped' => false, 'success' => false, 'reason' => 'api_error', 'provider_code' => 'unknown'],
            ],
        ];
    }

    // ------------------------------------------------------------------
    // SmsDelivery 根模块
    // ------------------------------------------------------------------

    public function testSmsDeliverySendDelegatesVerbatim(): void
    {
        $this->setEnv([]);

        $result = SmsDelivery::send('not-a-phone', 'x', ['v']);

        self::assertSame('sms_disabled', $result['reason']);
    }

    public function testSendForVerifiedDeliveryClaimSkipsUserCheckAndHitsOtpTemplate(): void
    {
        $this->setEnv(['SMS_PROVIDER' => 'tencent']);
        $fake = new RecordingFakeDatabase(null);
        $this->injectDb($fake);
        $phone = '13955556666';
        $this->trackRateLimitFile($phone);

        $result = SmsDelivery::sendForVerifiedDeliveryClaim($phone, '482913');

        // 未配 template id（且无 env override）→ template_not_configured；
        // 若 skip_user_check 没透传，会先撞 not_customer。
        self::assertSame('template_not_configured', $result['reason']);
        self::assertSame([], $fake->queries, 'delivery claim 路径不得走客户查询');
    }

    public function testExpiryReminderTemplateReadsProcessEnvironment(): void
    {
        $key = 'SMS_TENCENT_TEMPLATE_DELIVERY_PUBLIC_EXPIRY_REMINDER';
        $previous = getenv($key);
        try {
            putenv($key . '=7770002');
            EnvConfig::reload();
            self::assertSame('7770002', EnvConfig::get($key));
        } finally {
            putenv($previous === false ? $key : $key . '=' . $previous);
        }
    }

    public function testExpiryReminderUsesItsOwnConfiguredTemplate(): void
    {
        $this->setEnv([
            'SMS_PROVIDER' => 'tencent',
            'SMS_TENCENT_TEMPLATE_DELIVERY_PUBLIC_EXPIRY_REMINDER' => '7770002',
        ]);
        $this->injectDb(new RecordingFakeDatabase());
        $phone = '13966667777';
        $this->trackRateLimitFile($phone);

        $result = SmsDelivery::sendForManagedDeliveryExpiryReminder($phone);

        self::assertSame('tencent_credentials_missing', $result['reason']);
    }

    public function testSendForManagedDeliveryExpiryReminderUsesReminderTemplate(): void
    {
        $this->setEnv(['SMS_PROVIDER' => 'tencent']);
        $fake = new RecordingFakeDatabase(null);
        $this->injectDb($fake);
        $phone = '13966667777';
        $this->trackRateLimitFile($phone);

        $result = SmsDelivery::sendForManagedDeliveryExpiryReminder($phone);

        self::assertSame('template_not_configured', $result['reason']);
        self::assertSame([], $fake->queries);
    }

    // ------------------------------------------------------------------
    // MITM 子进程：HTTP 200 之后的解析 / 签名 / 错误映射
    // ------------------------------------------------------------------

    public function testServiceNoticeRequiresDedicatedWorkerAndMatchingApp(): void
    {
        $this->setEnv(['SMS_PROVIDER' => 'tencent', 'SMS_TENCENT_SDK_APP_ID' => '1401240538']);
        self::assertSame(['disabled' => 1], SmsDelivery::processNotices(1));
        EnvConfig::override('SMS_SERVICE_NOTICES_ENABLED', true);
        $this->injectDb(new RecordingFakeDatabase(['c' => 1]));
        self::assertSame('service_notice_not_allowed', SmsDelivery::send('13800000001', 'refund_succeeded')['reason']);
        $options = ['service_notice' => true, 'skip_user_check' => true];
        self::assertSame('service_notice_not_allowed', SmsService::send('13800000002', 'delivery_new_clue', ['content'], $options)['reason']);
        EnvConfig::override('SMS_TENCENT_SDK_APP_ID', 'other');
        self::assertSame(['disabled' => 1], SmsDelivery::processNotices(1));
    }

    /** @dataProvider serviceTemplates */
    public function testServiceNoticeUsesApprovedTemplateWithoutUserContent(string $template, string $id): void
    {
        $out = $this->runSmsWorkerThroughMitm('ok', $template);
        self::assertSame('Ok', $out['result']['provider_code'] ?? $out['result']['reason'] ?? '');
        $body = json_decode($this->captureBody($out['capture']), true);
        self::assertSame($id, $body['TemplateId']);
        self::assertSame([], $body['TemplateParamSet']);
    }

    public static function serviceTemplates(): array
    {
        return [
            ['delivery_submitted', '2800092'], ['delivery_new_clue', '2800093'],
            ['refund_received', '2800094'], ['aftersales_result', '2800096'],
            ['delivery_closed', '2800097'], ['refund_succeeded', '2799934'],
        ];
    }

    public function testTencentSuccessResponseMapsToProviderOk(): void
    {
        $out = $this->runSmsWorkerThroughMitm('ok');

        self::assertFalse($out['result']['skipped']);
        self::assertTrue($out['result']['success']);
        self::assertSame('Ok', $out['result']['provider_code']);

        // 验证真实请求面：V3 签名头 + 载荷结构
        self::assertStringContainsString('POST / HTTP/1.1', $out['capture']);
        self::assertStringContainsString('Host: sms.tencentcloudapi.com', $out['capture']);
        self::assertStringContainsString('X-TC-Action: SendSms', $out['capture']);
        self::assertStringContainsString('X-TC-Version: 2021-01-11', $out['capture']);
        self::assertStringContainsString('X-TC-Region: ap-nanjing', $out['capture']);
        self::assertMatchesRegularExpression(
            '/Authorization: TC3-HMAC-SHA256 Credential=test-sms-id\/\d{4}-\d{2}-\d{2}\/sms\/tc3_request, SignedHeaders=content-type;host, Signature=[0-9a-f]{64}/',
            $out['capture'],
            'Authorization 必须是完整 TC3 签名'
        );
        $body = json_decode($this->captureBody($out['capture']), true);
        self::assertMatchesRegularExpression('/^\+86135\d{8}$/', $body['PhoneNumberSet'][0]);
        self::assertSame('sdk-app-1', $body['SmsSdkAppId']);
        self::assertSame('微寻宠测试', $body['SignName']);
        self::assertSame('7770001', $body['TemplateId']);
        self::assertSame(['482913', '10'], $body['TemplateParamSet'], '模板变量须按序透传且全部字符串化');
    }

    public function testTencentApiErrorMapsToApiErrorWithSanitizedCode(): void
    {
        $out = $this->runSmsWorkerThroughMitm('api_err');

        self::assertFalse($out['result']['skipped']);
        self::assertFalse($out['result']['success']);
        self::assertSame('api_error', $out['result']['reason']);
        self::assertSame('InvalidParameterValue.IncorrectPhoneNumber', $out['result']['provider_code']);
    }

    public function testTencentNonJsonResponseIsInvalidResponse(): void
    {
        $out = $this->runSmsWorkerThroughMitm('bad_json');

        self::assertSame('invalid_response', $out['result']['reason']);
    }

    public function testTencentMissingResponseKeyIsInvalidResponse(): void
    {
        $out = $this->runSmsWorkerThroughMitm('no_resp');

        self::assertSame('invalid_response', $out['result']['reason']);
    }

    public function testTencentHttp500MapsToCurlOrHttpError(): void
    {
        $out = $this->runSmsWorkerThroughMitm('http500');

        self::assertSame('curl_or_http_error', $out['result']['reason']);
    }

    // ------------------------------------------------------------------
    // MITM 基建
    // ------------------------------------------------------------------

    /** @return array<string,string> */
    private function tencentEnv(): array
    {
        return [
            'SMS_PROVIDER' => 'tencent',
            'SMS_TENCENT_SECRET_ID' => 'test-sms-id',
            'SMS_TENCENT_SECRET_KEY' => 'test-sms-key',
            'SMS_TENCENT_SDK_APP_ID' => 'sdk-app-1',
            'SMS_TENCENT_SIGN_NAME' => '微寻宠测试',
            'SMS_TENCENT_REGION' => 'ap-nanjing',
            'SMS_TENCENT_TEMPLATE_DELIVERY_CLAIM_OTP' => '7770001',
        ];
    }

    /**
     * @return array{result:array<string,mixed>,capture:string}
     */
    private function runSmsWorkerThroughMitm(string $mode, string $template = 'delivery_claim_otp'): array
    {
        if (!extension_loaded('openssl')) {
            self::markTestSkipped('openssl extension required for MITM fixture');
        }
        $cert = MitmTlsAuthority::issue($this->tmpDir, ['sms.tencentcloudapi.com']);
        $modeFile = $this->tmpDir . '/mitm_mode.txt';
        $capFile = $this->tmpDir . '/mitm_capture.txt';
        file_put_contents($modeFile, $mode);
        $port = $this->startMitmProxy($cert, $modeFile, $capFile);

        // worker 内真实 RateLimiter 在 core/rate_limit/ 落文件（容器与宿主同卷），
        // 每次运行换手机号，避免残留限流状态污染后续用例。
        $phone = '135' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        $this->rateLimitFiles[] = $this->rateLimitPathFor($phone);

        $workerConfig = $this->tmpDir . '/worker.json';
        file_put_contents($workerConfig, json_encode([
            'phone' => $phone,
            'template' => $template,
            'vars' => $template === 'delivery_claim_otp' ? ['482913', '10'] : [],
            'options' => ['skip_user_check' => true, 'service_notice' => true],
            'env' => ['ENV' => 'testing'] + ($template === 'delivery_claim_otp' ? [] : [
                'SMS_SERVICE_NOTICES_ENABLED' => '1', 'SMS_TENCENT_SDK_APP_ID' => '1401240538',
            ]) + $this->tencentEnv(),
        ], JSON_UNESCAPED_UNICODE));

        $process = proc_open(
            [
                wxc_test_php_cli(),
                '-d', 'openssl.cafile=' . $cert['ca'],
                APP_ROOT . '/tests/tools/sms-send-worker.php',
                $workerConfig,
            ],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            APP_ROOT,
            [
                'https_proxy' => 'http://127.0.0.1:' . $port,
                'HTTPS_PROXY' => 'http://127.0.0.1:' . $port,
                'no_proxy' => '',
                'NO_PROXY' => '',
                'APP_ENV' => 'testing',
                'PATH' => (string) getenv('PATH'),
                'HOME' => (string) getenv('HOME'),
            ]
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        self::assertSame(0, $code, 'worker stderr: ' . $stderr);

        $lines = array_values(array_filter(explode("\n", trim($stdout))));
        $result = json_decode((string) end($lines), true);
        self::assertIsArray($result, 'worker stdout: ' . $stdout . ' stderr: ' . $stderr);
        $capture = is_file($capFile) ? (string) file_get_contents($capFile) : '';

        return ['result' => $result, 'capture' => $capture];
    }

    /** @param array{ca:string,cert:string,key:string} $cert */
    private function startMitmProxy(array $cert, string $modeFile, string $capFile): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket, (string) $error);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr(strrchr($address, ':'), 1);

        $this->proxyProc = proc_open(
            [
                wxc_test_php_cli(),
                APP_ROOT . '/tests/fixtures/https-connect-proxy.php',
                (string) $port,
                $cert['cert'],
                $cert['key'],
                $modeFile,
                $capFile,
            ],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            APP_ROOT
        );
        self::assertIsResource($this->proxyProc, 'MITM proxy 启动失败');
        $this->proxyPipes = $pipes;

        $deadline = microtime(true) + 8.0;
        while (microtime(true) < $deadline) {
            if (is_file($capFile . '.ready')) {
                $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
                if (is_resource($conn)) {
                    fclose($conn);
                    return $port;
                }
            }
            usleep(50000);
        }
        self::fail('MITM proxy 未就绪');
    }

    private function stopMitmProxy(): void
    {
        if (is_resource($this->proxyProc)) {
            proc_terminate($this->proxyProc);
            proc_close($this->proxyProc);
            $this->proxyProc = null;
        }
        foreach ($this->proxyPipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->proxyPipes = [];
    }

    private function captureBody(string $capture): string
    {
        if (preg_match('/BODY:\n(.*)\n===/s', $capture, $m)) {
            return $m[1];
        }
        self::fail('capture 中没有 BODY 段: ' . $capture);
    }

    private function forceConnectionRefused(): void
    {
        foreach (['https_proxy', 'HTTPS_PROXY', 'http_proxy', 'HTTP_PROXY', 'all_proxy', 'ALL_PROXY'] as $name) {
            if (!array_key_exists($name, $this->proxyBackup)) {
                $this->proxyBackup[$name] = getenv($name);
            }
            putenv($name . '=http://127.0.0.1:1');
        }
        foreach (['no_proxy', 'NO_PROXY'] as $name) {
            if (!array_key_exists($name, $this->proxyBackup)) {
                $this->proxyBackup[$name] = getenv($name);
            }
            putenv($name);
        }
    }

    private function restoreProxyEnv(): void
    {
        foreach ($this->proxyBackup as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        $this->proxyBackup = [];
    }
}
