<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/Internal/WxpayBase.php';

/**
 * WxpayBase 探针 —— 模拟真实子类（WxpayNativeService/WxpayH5Service）对受保护方法的调用面。
 */
class WxpayBaseTestProbe extends WxpayBase
{
    public function probeAttach(): string
    {
        return $this->buildAttach();
    }

    public function probeExpire(): string
    {
        return $this->buildPaymentExpireTime();
    }

    public function probeParseXml(string $xml): SimpleXMLElement
    {
        return self::parseXmlElement($xml, 'WxpayBaseTestProbe');
    }
}

/**
 * WxpayBaseTest —— 微信基础工具类的共享语义契约。
 *
 * 覆盖 escaped mutants：
 *   - This ×4            链式 setter 必须返回 $this
 *   - CastInt ×2         setAutoUse/setDraftId 的 (int) 规整（attach 中 au/d 的可观察结果）
 *   - Decrement/Increment/LessThan/For_/Assignment  createNonceStr 长度钳制 [8,64]、循环边界与字符集
 *   - LogicalAnd        getSign 必须跳过 sign 键/空值/数组（&&→|| 会把 sign 混进 stringA）
 *   - PublicVisibility ×3  createNonceStr/arrayToXml/getClientIp 必须保持 public
 *   - LessThan(<=)      parseXmlElement/xmlToArray 的 PHP 版本守卫（7.4 上等价）
 *   - BitwiseOr         simplexml flag |→&（取值为 0，NOCDATA/NONET 仅影响节点类型与外部实体加载，
 *                       本类只做标量取值且实体加载器已禁用 —— 见 disposition）
 *   - FalseValue ×2     ===false→===true：parseXmlElement 对非法 XML 必须抛 'XML Parse Error'；
 *                       xmlToArray 仍返回 []（等价），但日志路径由 WxpayNotifyService 测试覆盖
 *   - Coalesce ×2       getClientIp 的 REMOTE_ADDR 默认与 TRUSTED_PROXIES 读取
 *   - LogicalNot/And    受信代理 X-Forwarded-For 语义（防伪造来源 IP）
 *   - CastString/Decrement/Increment/MBString/UnwrapStrToUpper  buildAttach 的 sp 编码
 *   - CastInt           buildAttach 的 d 编码（setDraftId 已规整 → 等价）
 *   - Decrement/Increment/CastInt/Max/Plus  buildPaymentExpireTime 超时读取与 [60,86400] 钳制
 */
final class WxpayBaseTest extends TestCase
{
    private array $previousEnvConfig = [];

    protected function setUp(): void
    {
        $this->previousEnvConfig = EnvConfig::all();
        EnvConfig::setForTesting([
            'MCHID'           => 'ENV_MCH_999',
            'WECHAT_APP_ID'   => 'ENV_APP_999',
            'API_KEY'         => 'ENV_KEY_999',
            'TRUSTED_PROXIES' => ['1.1.1.1'],
        ]);
        $this->resetWxpayConfigCache();
        unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR']);
    }

    protected function tearDown(): void
    {
        EnvConfig::setForTesting($this->previousEnvConfig);
        $this->resetWxpayConfigCache();
        unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR']);
    }

    public function testFluentSettersReturnThisAndReachAttach(): void
    {
        $probe = new WxpayBaseTestProbe();
        self::assertSame($probe, $probe->setPhone('13800000000'));
        self::assertSame($probe, $probe->setAutoUse('1'));
        self::assertSame($probe, $probe->setSpecies('cat'));
        self::assertSame($probe, $probe->setDraftId('123'));

        $attach = $probe->probeAttach();
        self::assertStringContainsString('au=1', $attach);
        self::assertStringContainsString('d=123', $attach);
    }

    public function testSetAutoUseCastsNonNumericToZero(): void
    {
        $probe = new WxpayBaseTestProbe();
        $probe->setAutoUse('nonnumeric');
        // (int)'nonnumeric' = 0 → empty → au 参数不得出现；失去 cast 时 'nonnumeric' 为真 → au=1
        self::assertStringNotContainsString('au=', $probe->probeAttach());
    }

    public function testSetDraftIdCastsToInt(): void
    {
        $probe = new WxpayBaseTestProbe();
        $probe->setDraftId('7x9');
        self::assertStringContainsString('d=7', $probe->probeAttach());
    }

    public function testCreateNonceStrDefaultsToSixteenChars(): void
    {
        $nonce = WxpayBase::createNonceStr();
        self::assertSame(16, strlen($nonce));
        self::assertMatchesRegularExpression('/^[a-zA-Z0-9]+$/', $nonce);
    }

    public function testCreateNonceStrClampsLengthToMinimumEight(): void
    {
        self::assertSame(8, strlen(WxpayBase::createNonceStr(1)));
    }

    public function testCreateNonceStrDrawsFromFullAlphabet(): void
    {
        $pool = '';
        for ($i = 0; $i < 200; $i++) {
            $pool .= WxpayBase::createNonceStr();
        }
        // random_int(1, ...) 会永远抽不到下标 0 的 'a'；3200 次抽取下不出现 'a' 的概率 ~0
        self::assertStringContainsString('a', $pool);
        self::assertStringContainsString('Z', $pool);
    }

    public function testGetSignSkipsSignKeyEmptyAndArrayValues(): void
    {
        $key = 'ENV_KEY_999';
        $clean = WxpayBase::getSign(['a' => '1', 'b' => '2'], $key);
        self::assertSame(
            $clean,
            WxpayBase::getSign(['a' => '1', 'b' => '2', 'sign' => 'OLDSIGN', 'empty' => '', 'arr' => ['x']], $key),
            'stringA 必须跳过 sign 键、空字符串与数组值'
        );
    }

    public function testArrayToXmlProducesXmlDocument(): void
    {
        $xml = WxpayBase::arrayToXml(['return_code' => 'SUCCESS', 'count' => 2]);
        self::assertStringContainsString('<xml>', $xml);
        self::assertStringContainsString('<return_code><![CDATA[SUCCESS]]></return_code>', $xml);
        self::assertStringContainsString('<count>2</count>', $xml);
    }

    public function testXmlToArrayParsesDocument(): void
    {
        $arr = WxpayBase::xmlToArray(
            '<xml><return_code><![CDATA[SUCCESS]]></return_code><out_trade_no><![CDATA[order-9]]></out_trade_no></xml>'
        );
        self::assertSame('SUCCESS', $arr['return_code']);
        self::assertSame('order-9', $arr['out_trade_no']);
    }

    public function testXmlToArrayReturnsEmptyOnMalformedXml(): void
    {
        self::assertSame([], WxpayBase::xmlToArray('<xml><unclosed>'));
    }

    public function testParseXmlElementThrowsOnMalformedXml(): void
    {
        $probe = new WxpayBaseTestProbe();
        $internalErrors = libxml_use_internal_errors(true);
        try {
            $this->expectException(Exception::class);
            $this->expectExceptionMessage('XML Parse Error');
            $probe->probeParseXml('<xml><unclosed>');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($internalErrors);
        }
    }

    public function testGetClientIpPrefersRemoteAddr(): void
    {
        $_SERVER['REMOTE_ADDR'] = '5.5.5.5';
        self::assertSame('5.5.5.5', WxpayBase::getClientIp());
    }

    public function testGetClientIpFallsBackToLoopback(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
        self::assertSame('127.0.0.1', WxpayBase::getClientIp());
    }

    public function testGetClientIpUsesForwardedForOnlyForTrustedProxy(): void
    {
        $_SERVER['REMOTE_ADDR'] = '1.1.1.1';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '9.9.9.9, 8.8.8.8';
        self::assertSame('9.9.9.9', WxpayBase::getClientIp());
    }

    public function testGetClientIpIgnoresForwardedForFromUntrustedProxy(): void
    {
        $_SERVER['REMOTE_ADDR'] = '5.5.5.5';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '9.9.9.9';
        self::assertSame('5.5.5.5', WxpayBase::getClientIp());
    }

    public function testBuildAttachUppercasesSpeciesAndTruncatesToTen(): void
    {
        $probe = new WxpayBaseTestProbe();
        $probe->setSpecies('abcdefghijk');
        self::assertStringContainsString('sp=ABCDEFGHIJ', $probe->probeAttach());
    }

    public function testBuildAttachTruncatesMultibyteSpeciesByCharacters(): void
    {
        $probe = new WxpayBaseTestProbe();
        $probe->setSpecies('一二三四五六七八九十甲乙');
        // mb_substr 按字符截断；substr 按字节会得到乱码前缀
        self::assertStringContainsString(
            'sp=' . rawurlencode('一二三四五六七八九十'),
            $probe->probeAttach()
        );
    }

    public function testBuildAttachDefaultsToPay(): void
    {
        self::assertSame('pay', (new WxpayBaseTestProbe())->probeAttach());
    }

    public function testBuildPaymentExpireTimeUsesConfiguredTimeout(): void
    {
        self::assertSame(300, $this->measuredExpireDelta(new WxpayBaseTestProbe()));
    }

    public function testBuildPaymentExpireTimeFallsBackTo300WhenConfigKeyMissing(): void
    {
        $tmpConfig = sys_get_temp_dir() . '/wxc_cfg_' . bin2hex(random_bytes(4));
        mkdir($tmpConfig, 0775, true);
        file_put_contents($tmpConfig . '/timeouts.php', '<?php return [];');
        ConfigLoader::init($tmpConfig);
        ConfigLoader::clear();

        try {
            self::assertSame(
                300,
                $this->measuredExpireDelta(new WxpayBaseTestProbe()),
                '配置缺键时默认超时必须为 300s'
            );
        } finally {
            ConfigLoader::init(APP_ROOT . '/config');
            ConfigLoader::clear();
            unlink($tmpConfig . '/timeouts.php');
            rmdir($tmpConfig);
        }
    }

    public function testBuildPaymentExpireTimeClampsEnvTimeoutToMinimumSixty(): void
    {
        EnvConfig::setForTesting([
            'MCHID'           => 'ENV_MCH_999',
            'WECHAT_APP_ID'   => 'ENV_APP_999',
            'API_KEY'         => 'ENV_KEY_999',
            'PAYMENT_TIMEOUT' => '30',
        ]);
        $this->resetWxpayConfigCache();

        self::assertSame(
            60,
            $this->measuredExpireDelta(new WxpayBaseTestProbe()),
            'env 超时 30s 必须被钳制到最小 60s'
        );
    }

    public function testBuildPaymentExpireTimeIsAlwaysInTheFuture(): void
    {
        $probe = new WxpayBaseTestProbe();
        self::assertGreaterThan(time(), strtotime($probe->probeExpire()));
    }

    /**
     * 多次采样 expire - now 差值并取最大值：同秒计算时差恰为 timeout，
     * 跨秒边界只会更小，因此 max(采样) 恒等于真实 timeout（±0）。
     */
    private function measuredExpireDelta(WxpayBaseTestProbe $probe): int
    {
        $max = 0;
        for ($i = 0; $i < 10; $i++) {
            $delta = strtotime($probe->probeExpire()) - time();
            if ($delta > $max) {
                $max = $delta;
            }
            if ($i < 9) {
                usleep(60000);
            }
        }
        return $max;
    }

    private function resetWxpayConfigCache(): void
    {
        wxc_test_accessible((new ReflectionClass(WxpayBase::class))->getProperty('config'))->setValue(null, null);
    }
}
