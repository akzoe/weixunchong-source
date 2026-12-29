<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/helper/ViewHelper.php';

/**
 * HIGH-02 修复：PII 遮蔽工具单元测试
 *
 * 验证 admin 列表视图的手机号/OpenID 遮蔽格式符合安全要求。
 */
class ViewHelperTest extends TestCase
{
    /**
     * @test
     */
    public function maskPhone_formats_11digit_correctly(): void
    {
        $result = ViewHelper::maskPhone('13812345678');

        $this->assertSame('138****5678', $result);
        $this->assertStringStartsWith('138', $result);
        $this->assertStringEndsWith('5678', $result);
        $this->assertStringContainsString('****', $result);
    }

    /**
     * @test
     */
    public function maskPhone_returns_short_phone_unchanged(): void
    {
        $this->assertSame('1381234', ViewHelper::maskPhone('1381234'));
        $this->assertSame('138', ViewHelper::maskPhone('138'));
        $this->assertSame('', ViewHelper::maskPhone(''));
    }

    /**
     * @test
     */
    public function maskPhone_handles_whitespace(): void
    {
        $result = ViewHelper::maskPhone(' 13812345678 ');
        $this->assertSame('138****5678', $result);
    }

    /**
     * @test
     */
    public function maskOpenid_formats_typical_28char_correctly(): void
    {
        $openid = 'oMbcT5wxAbCdEfGhIjKlMnOpQr3d';
        $result = ViewHelper::maskOpenid($openid);

        $this->assertSame('oMbcT5wx...Qr3d', $result);
        $this->assertStringStartsWith('oMbcT5wx', $result);
        $this->assertStringEndsWith('Qr3d', $result);
        $this->assertStringContainsString('...', $result);
        $this->assertLessThan(strlen($openid), strlen($result));
    }

    /**
     * @test
     */
    public function maskOpenid_handles_16char_boundary(): void
    {
        $openid = '1234567890123456'; // exactly 16 chars
        $result = ViewHelper::maskOpenid($openid);

        $this->assertSame('12345678...3456', $result);
        $this->assertStringStartsWith('12345678', $result);
        $this->assertStringEndsWith('3456', $result);
    }

    /**
     * @test
     */
    public function maskOpenid_handles_short_openid(): void
    {
        $result = ViewHelper::maskOpenid('oMbc5wx');
        $this->assertSame('oMbc5wx...', $result);

        $result = ViewHelper::maskOpenid('short');
        $this->assertSame('short...', $result);

        $result = ViewHelper::maskOpenid('ab');
        $this->assertSame('ab...', $result);
    }

    /**
     * @test
     */
    public function maskOpenid_handles_empty_string(): void
    {
        $this->assertSame('...', ViewHelper::maskOpenid(''));
    }

    /**
     * @test
     * 8~15 位 openid 必须恰好展示前 8 位（防越界/少位/原样泄露回归）
     */
    public function maskOpenid_shows_exactly_8_chars_for_9_to_15_length(): void
    {
        $this->assertSame('12345678...', ViewHelper::maskOpenid('123456789'));
        $this->assertSame('12345678...', ViewHelper::maskOpenid('123456789012'));
        $this->assertSame('12345678...', ViewHelper::maskOpenid('123456789012345'));
    }

    /**
     * @test
     */
    public function maskOpenid_handles_whitespace(): void
    {
        $openid = ' oMbcT5wxAbCdEfGhIjKlMnOpQr3d ';
        $result = ViewHelper::maskOpenid($openid);
        $this->assertSame('oMbcT5wx...Qr3d', $result);
    }

    /**
     * @test
     * @dataProvider shoulderSurfingScenarios
     */
    public function prevents_shoulder_surfing_in_list_views(string $original, string $masked, string $risk): void
    {
        // 验证遮蔽后无法完整识别原始值
        $this->assertNotSame($original, $masked, "Failed to mask: {$risk}");

        // 验证遮蔽保留足够信息用于客服识别
        $this->assertGreaterThan(5, strlen($masked), "Masked value too short for customer service: {$risk}");
    }

    public static function shoulderSurfingScenarios(): array
    {
        return [
            'phone_typical' => ['13812345678', ViewHelper::maskPhone('13812345678'), 'Typical phone'],
            'openid_wechat' => ['oMbcT5wxAbCdEfGhIjKlMnOpQr3d', ViewHelper::maskOpenid('oMbcT5wxAbCdEfGhIjKlMnOpQr3d'), 'WeChat OpenID'],
            'openid_alipay' => ['2088123456789012', ViewHelper::maskOpenid('2088123456789012'), 'Alipay OpenID'],
        ];
    }
}
