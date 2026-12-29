<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/WechatNotifyHandler.php';
require_once APP_ROOT . '/tests/support/PhpInputFixture.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * WechatNotifyHandlerTest —— 微信回调编排层的幂等/日志/载荷契约。
 *
 * 覆盖 escaped mutants：
 *   - replay 短路 info 日志（MethodCallRemoval）
 *   - 托管交付确认失败的日志标签顺序（Concat/ConcatOperandRemoval）
 *   - buildVoucherPayload 标量 (string) 收敛（CastString）与 callback_data 键完整（ArrayItemRemoval）
 *   - handleCreateFailure 永久/临时分流（FalseValue）与死信日志（Concat/ConcatOperandRemoval/MethodCallRemoval）
 *   - successResponse 的 (string) ob_get_clean() 收敛（CastString）
 */
final class WechatNotifyHandlerTest extends TestCase
{
    private const API_KEY = 'unit-wechat-v2-key';

    private string $tmpDir = '';
    private $previousDatabaseInstance = null;
    private array $previousEnvConfig = [];
    /** @var array<int,string> */
    private array $fixtureFiles = [];

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/wxc_wnh_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($this->tmpDir);

        $this->previousDatabaseInstance = wxc_test_database_instance_property()->getValue();
        $this->previousEnvConfig = EnvConfig::all();
        EnvConfig::setForTesting([
            'MCHID' => 'unit-mch',
            'WECHAT_APP_ID' => 'unit-app',
            'API_KEY' => self::API_KEY,
            'API_V3_KEY' => str_repeat('a', 32),
            'WECHAT_PLATFORM_PUBLIC_KEY_PATH' => '',
        ]);
        $this->resetNotifyInstances();
    }

    protected function tearDown(): void
    {
        wxc_test_database_instance_property()->setValue(null, $this->previousDatabaseInstance);
        EnvConfig::setForTesting($this->previousEnvConfig);
        $this->resetNotifyInstances();
        Logger::reset();
        foreach ($this->fixtureFiles as $file) {
            @unlink($file);
        }
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
    }

    public function testReplayedV2CallbackLogsIdempotentAcceptanceWithoutBusinessReplay(): void
    {
        $db = new WechatNotifyAmountGuardStub(['amount' => '138.00']);
        wxc_test_database_instance_property()->setValue(null, $db);

        $fields = [
            'out_trade_no' => 'WXC_REPLAY_' . bin2hex(random_bytes(4)),
            'transaction_id' => 'WX_REPLAY_TXN',
            'openid' => 'oREPLAY',
            'total_fee' => '13800',
            'trade_state' => 'USERPAYING',
            'nonce_str' => 'fixednonce_replay_1',
        ];

        $first = $this->handleWechatV2($fields);
        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]>', $first);

        $baseline = count($this->wechatMetrics('success'));
        $second = $this->handleWechatV2($fields);
        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]>', $second);

        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString(
            'replay callback accepted without business replay',
            $log,
            '幂等回放必须留 info 级证据'
        );
        self::assertSame(
            [1],
            array_slice($this->wechatMetrics('success'), $baseline),
            '回放短路仍属成功回调，指标必须记 success=1'
        );
    }

    public function testManagedDeliveryConfirmationFailureLogsLabelBeforeMessage(): void
    {
        $db = new WechatNotifyManagedDeliveryStub(true);
        wxc_test_database_instance_property()->setValue(null, $db);

        $response = $this->handleWechatV2([
            'out_trade_no' => 'WXC_MANAGED_FAIL_' . bin2hex(random_bytes(4)),
            'transaction_id' => 'WX_MANAGED_FAIL_TXN',
            'openid' => 'oManaged',
            'total_fee' => '13800',
        ]);

        self::assertStringContainsString('<return_code><![CDATA[FAIL]]>', $response);
        self::assertStringContainsString('交付确认失败', $response);
        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString(
            'pet material delivery confirmation failed; requesting retry: simulated managed delivery transition failure',
            $log,
            '交付确认失败日志必须先标签后消息（Concat 换序/删操作数在此显形）'
        );
        self::assertStringContainsString(', order: ', $log);
    }

    public function testBuildVoucherPayloadCoercesScalarFieldsToString(): void
    {
        $payload = $this->invokePrivateStatic('buildVoucherPayload', [[
            'trade_state' => 'SUCCESS',
            'transaction_id' => 4200001234567,
            'out_trade_no' => 202607010001,
            'total_fee' => '13800',
            'openid' => 'oPAYLOAD',
            'attach' => 'p=13900139000&au=1&sp=cat&d=654',
        ]]);

        self::assertSame('4200001234567', $payload['transaction_id'], 'transaction_id 必须归一化为字符串');
        self::assertSame('202607010001', $payload['out_trade_no'], 'out_trade_no 必须归一化为字符串');
        self::assertEquals(138.0, $payload['amount']);
        self::assertSame('13900139000', $payload['user_phone']);
        self::assertSame(1, $payload['options']['auto_use']);
        self::assertSame('CAT', $payload['options']['species']);
        self::assertSame(654, $payload['options']['draft_id']);

        $callback = $payload['callback_data'];
        foreach (['transaction_id', 'out_trade_no', 'openid', 'amount', 'amount_total', 'trade_state', 'attach', 'attach_data'] as $key) {
            self::assertArrayHasKey($key, $callback, "callback_data 必须保留 {$key} 供补偿对账");
        }
        self::assertSame('4200001234567', $callback['transaction_id']);
        self::assertSame(13800, $callback['amount_total']);
        self::assertSame('SUCCESS', $callback['trade_state']);
    }

    public function testBuildVoucherPayloadReadsV3Shape(): void
    {
        $payload = $this->invokePrivateStatic('buildVoucherPayload', [[
            'trade_state' => 'SUCCESS',
            'transaction_id' => 'WX_V3_TXN',
            'out_trade_no' => 'WXC_V3_001',
            'amount' => ['total' => 9900],
            'payer' => ['openid' => 'oV3PAYER'],
        ]]);

        self::assertSame('WX_V3_TXN', $payload['transaction_id']);
        self::assertSame('oV3PAYER', $payload['openid']);
        self::assertEquals(99.0, $payload['amount']);
        self::assertSame(9900, $payload['callback_data']['amount_total']);
    }

    public function testHandleCreateFailureQueuesRetryForNonPermanentError(): void
    {
        $db = new RecordingFakeDatabase(null);
        wxc_test_database_instance_property()->setValue(null, $db);

        $this->invokePrivateStatic('handleCreateFailure', [
            ['success' => false, 'msg' => 'Deadlock found when trying to get lock'],
            $this->callbackCtx(),
        ]);

        self::assertNotEmpty($db->insertIgnores, '临时错误必须入补偿队列');
        $row = $db->insertIgnores[0];
        self::assertSame('wx_pending_vouchers', $row['table']);
        self::assertSame('wechat_pay', $row['data']['source']);
        self::assertSame('pending', $row['data']['status'], '非永久错误必须 pending 而非 failed');
    }

    public function testHandleCreateFailureDeadLettersPermanentErrorWithLabeledLog(): void
    {
        $db = new RecordingFakeDatabase(null);
        wxc_test_database_instance_property()->setValue(null, $db);

        $this->invokePrivateStatic('handleCreateFailure', [
            ['success' => false, 'msg' => '金额无效: amount must be positive'],
            $this->callbackCtx(),
        ]);

        self::assertNotEmpty($db->insertIgnores);
        $row = $db->insertIgnores[0];
        self::assertSame('wechat_pay_permanent_error', $row['data']['source']);
        self::assertSame('failed', $row['data']['status'], '永久错误必须 failed 死信而非 pending 重试');

        $log = (string) file_get_contents($this->tmpDir . '/payment.log');
        self::assertStringContainsString(
            'PERMANENT ERROR dead-lettered: 金额无效: amount must be positive txn=',
            $log,
            '死信日志必须含标签+消息+脱敏 txn（Concat/OperandRemoval/MethodCallRemoval 在此显形）'
        );
    }

    /** @return array<string,mixed> */
    private function callbackCtx(): array
    {
        return [
            'transaction_id' => 'WX_CTX_TXN',
            'out_trade_no' => 'WXC_CTX_001',
            'openid' => 'oCTX',
            'amount' => 138.0,
            'user_phone' => '13900139000',
            'callback_data' => [
                'transaction_id' => 'WX_CTX_TXN',
                'out_trade_no' => 'WXC_CTX_001',
                'openid' => 'oCTX',
                'amount' => 138.0,
            ],
        ];
    }

    /** @return mixed */
    private function invokePrivateStatic(string $method, array $args)
    {
        $ref = wxc_test_accessible(new ReflectionMethod(WechatNotifyHandler::class, $method));
        return $ref->invokeArgs(null, $args);
    }

    /** @param array<string,string> $fields */
    private function handleWechatV2(array $fields): string
    {
        $payload = array_merge([
            'return_code' => 'SUCCESS',
            'result_code' => 'SUCCESS',
            'trade_state' => 'SUCCESS',
            'nonce_str' => bin2hex(random_bytes(8)),
        ], $fields);
        $signing = $payload;
        ksort($signing);
        $parts = [];
        foreach ($signing as $k => $v) {
            if ($k !== 'sign' && $v !== '') {
                $parts[] = $k . '=' . $v;
            }
        }
        $payload['sign'] = strtoupper(md5(implode('&', $parts) . '&key=' . self::API_KEY));

        $replayFile = APP_ROOT . '/tmp/wxpay_notify_v2_replay/' . hash(
            'sha256',
            trim((string) $payload['transaction_id']) . "\n"
                . trim((string) $payload['out_trade_no']) . "\n"
                . trim((string) $payload['sign'])
        ) . '.seen';
        $this->fixtureFiles[] = $replayFile;

        $xml = '<xml>';
        foreach ($payload as $k => $v) {
            $xml .= '<' . $k . '><![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', (string) $v) . ']]></' . $k . '>';
        }
        $xml .= '</xml>';

        $serverBackup = $_SERVER;
        foreach (array_keys($_SERVER) as $k) {
            if (strpos((string) $k, 'HTTP_WECHATPAY_') === 0) {
                unset($_SERVER[$k]);
            }
        }
        try {
            return PhpInputFixture::withBody($xml, static function (): string {
                return WechatNotifyHandler::handle();
            });
        } finally {
            $_SERVER = $serverBackup;
        }
    }

    /** @return array<int,int|float> */
    private function wechatMetrics(string $type): array
    {
        $windowId = (int) (floor(time() / 60) * 60);
        $file = APP_ROOT . '/tmp/metrics/wechat_notify/' . $windowId . '.json';
        if (!is_file($file)) {
            return [];
        }
        $window = json_decode((string) file_get_contents($file), true);
        $values = $window['metrics'][$type] ?? [];
        return is_array($values) ? $values : [];
    }

    private function resetNotifyInstances(): void
    {
        wxc_test_accessible((new ReflectionClass(WxpayNotifyService::class))->getProperty('instances'))
            ->setValue(null, []);
        wxc_test_accessible((new ReflectionClass(WxpayBase::class))->getProperty('config'))
            ->setValue(null, null);
    }
}

/** 金额守卫桩：intent 命中 + 业务库无券路径 */
class WechatNotifyAmountGuardStub extends RecordingFakeDatabase
{
    /** @var array<string,mixed>|null */
    private ?array $intent;

    /** @param array<string,mixed>|null $intent */
    public function __construct(?array $intent)
    {
        $this->intent = $intent;
    }

    public function getRow($sql, $params = [])
    {
        $sql = (string) $sql;
        if (strpos($sql, 'FROM wx_users') !== false) {
            return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
        }
        if (strpos($sql, 'FROM wx_payment_intents') === false) {
            return null;
        }
        if ($this->intent === null) {
            return null;
        }
        return array_merge([
            'id' => 1,
            'out_trade_no' => $params[0] ?? '',
            'channel' => 'wechat_pay',
            'plan_type' => 'standard',
            'phone' => '13800138000',
            'status' => 'created',
        ], $this->intent);
    }
}

/** 托管交付桩：intent 命中 + delivery 行存在，update 阶段可注入失败 */
final class WechatNotifyManagedDeliveryStub extends RecordingFakeDatabase
{
    private bool $failOnDeliveryUpdate;

    public function __construct(bool $failOnDeliveryUpdate)
    {
        $this->failOnDeliveryUpdate = $failOnDeliveryUpdate;
    }

    public function getRow($sql, $params = [])
    {
        $sql = (string) $sql;
        if (strpos($sql, 'FROM wx_users') !== false) {
            return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
        }
        if (strpos($sql, 'FROM wx_payment_intents') !== false) {
            return [
                'id' => 701,
                'out_trade_no' => (string) ($params[0] ?? ''),
                'channel' => 'wechat_pay',
                'plan_type' => 'standard',
                'phone' => '13800138000',
                'status' => 'created',
                'amount' => '138.00',
            ];
        }
        if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
            return [
                'id' => 801,
                'out_trade_no' => (string) ($params[0] ?? ''),
                'status' => PetMaterialDelivery::AWAITING_PAYMENT,
                'auto_public_authorized' => 0,
                'current_version' => 1,
                'public_version' => null,
            ];
        }
        return null;
    }

    public function update($table, $data, $where, $whereParams = [])
    {
        if ($this->failOnDeliveryUpdate && (string) $table === 'wx_pet_deliveries') {
            throw new RuntimeException('simulated managed delivery transition failure');
        }
        return parent::update($table, $data, $where, $whereParams);
    }
}
