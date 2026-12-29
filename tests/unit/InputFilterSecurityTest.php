<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class InputFilterSecurityTest extends TestCase
{
    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
    }

    public function testStringReadersSupportBusinessMaxLengthForScalarValues(): void
    {
        $_GET['amount'] = 123456;
        $_POST['name'] = '猫猫猫猫猫';

        $this->assertSame('123', InputFilter::get('amount', '', 3));
        $this->assertSame('猫猫猫', InputFilter::post('name', '', 3));
    }

    public function testGetAndPostAcceptOptionalMaxLengthWithoutChangingCallShape(): void
    {
        $_GET['q'] = 'abcdef';
        $_POST['note'] = 'abcdef';

        $this->assertSame('abc', InputFilter::get('q', '', 3));
        $this->assertSame('abcd', InputFilter::post('note', '', 4));
    }

    public function testKnownBusinessKeysHaveConservativeDefaultLimits(): void
    {
        $_POST['voucher_code'] = str_repeat('V', 80);
        $_POST['aftersales_description'] = str_repeat('D', 2500);

        $this->assertSame(64, mb_strlen(InputFilter::post('voucher_code'), 'UTF-8'));
        $this->assertSame(2000, mb_strlen(InputFilter::post('aftersales_description'), 'UTF-8'));
    }

    // ── 变异测试补缺（2026-09-22 ledger core_modules_InputSafety_InputFilter）──

    /**
     * get() 省略 maxLength 时必须落到业务键默认值（0 = 未指定），
     * 默认参数漂成 1 会把所有读取截成单字符。
     */
    public function testGetWithoutMaxLengthUsesBusinessKeyDefault(): void
    {
        $_GET['phone'] = '13800138000';
        $_GET['nickname'] = 'abc';

        $this->assertSame('13800138000', InputFilter::get('phone'), 'phone 默认上限 32 不得被默认参数覆盖');
        $this->assertSame('abc', InputFilter::get('nickname'));
    }

    /**
     * 全局 10000 字符上限必须按字符截断（mb_substr），按字节截断
     * 会把多字节字符串腰斩并产生残缺 UTF-8。
     */
    public function testGlobalCapTruncatesByCharactersNotBytes(): void
    {
        $input = str_repeat('测', 10001); // 10001 字符 / 30003 字节

        $clean = InputFilter::sanitizeString($input);
        $this->assertSame(10000, mb_strlen($clean, 'UTF-8'), '超过 10000 字符须按字符截断');
        $this->assertStringEndsWith('测', $clean, '截断不得产出残缺字节');
    }
}
