<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * LogSanitizer 单元测试
 *
 * 覆盖点：
 * - openid / phone / voucherCode / transactionId / orderNumber 正常脱敏
 * - 空值 / null / 短字符串的健壮性
 * - mask() 类型分发
 */
final class LogSanitizerTest extends TestCase
{
    public function testOpenidMaskedNormally(): void
    {
        $openid = 'oX4a5bCdEfGhIjKl';
        $this->assertSame('openid#' . substr(hash('sha256', $openid), 0, 12), LogSanitizer::openid($openid));
        $this->assertStringNotContainsString(substr($openid, 0, 6), LogSanitizer::openid($openid));
    }

    public function testOpenidHashIsStableAndCorrelatable(): void
    {
        $openid = 'oX4a5bCdEfGhIjKl';

        $this->assertSame(LogSanitizer::openid($openid), LogSanitizer::openid($openid));
        $this->assertNotSame(LogSanitizer::openid($openid), LogSanitizer::openid($openid . '_other'));
    }

    public function testOpenidEmpty(): void
    {
        $this->assertSame('[empty]', LogSanitizer::openid(''));
        $this->assertSame('[empty]', LogSanitizer::openid(null));
    }

    public function testPhoneMaskedNormally(): void
    {
        $this->assertSame('138****0001', LogSanitizer::phone('13812340001'));
    }

    public function testPhoneTooShortIsEmpty(): void
    {
        $this->assertSame('[empty]', LogSanitizer::phone('138'));
        $this->assertSame('[empty]', LogSanitizer::phone(''));
        $this->assertSame('[empty]', LogSanitizer::phone(null));
    }

    /**
     * 长度边界契约（变异测试补缺）：`< 7` 判短——恰好 7 位的值
     * 走掩码输出而非 '[empty]'，`<=` 漂移会把 7 位短号静默吞掉。
     */
    public function testPhoneExactlySevenCharactersIsMasked(): void
    {
        $this->assertSame('138****1234', LogSanitizer::phone('1381234'));
        $this->assertSame('[empty]', LogSanitizer::phone('138123'));
    }

    public function testVoucherCodeMasked(): void
    {
        $this->assertSame('ABC*****', LogSanitizer::voucherCode('ABCD1234'));
        $this->assertSame('XC1*******', LogSanitizer::voucherCode('XC1ABCDE23'));
    }

    public function testVoucherCodeEmpty(): void
    {
        $this->assertSame('[empty]', LogSanitizer::voucherCode(''));
        $this->assertSame('[empty]', LogSanitizer::voucherCode(null));
    }

    public function testTransactionIdMasked(): void
    {
        $this->assertSame('420000***', LogSanitizer::transactionId('4200001234567890'));
    }

    public function testOrderNumberMasked(): void
    {
        $this->assertSame('WXC202***', LogSanitizer::orderNumber('WXC20260415123456'));
    }

    public function testRefundNoMasked(): void
    {
        $this->assertSame('RF2026***', LogSanitizer::refundNo('RF20260528123456'));
    }

    /** @dataProvider maskDispatchProvider */
    public function testMaskDispatchesByType(string $type, string $input, string $expected): void
    {
        $this->assertSame($expected, LogSanitizer::mask($input, $type));
    }

    public static function maskDispatchProvider(): array
    {
        return [
            'openid'      => ['openid',      'oX4a5bCdEfGhIjKl',   'openid#' . substr(hash('sha256', 'oX4a5bCdEfGhIjKl'), 0, 12)],
            'phone'       => ['phone',       '13812340001',         '138****0001'],
            'voucher'     => ['voucher',     'ABCD1234',            'ABC*****'],
            'transaction' => ['transaction', '4200001234567890',    '420000***'],
            'order'       => ['order',       'WXC20260415123456',   'WXC202***'],
            'refund'      => ['refund',      'RF20260528123456',    'RF2026***'],
            'unknown'     => ['unknown',     'oX4a5bCdEfGhIjKl',    'openid#' . substr(hash('sha256', 'oX4a5bCdEfGhIjKl'), 0, 12)], // fallback → openid
        ];
    }

    public function testMaskHandlesNull(): void
    {
        $this->assertSame('[empty]', LogSanitizer::mask(null, 'openid'));
        $this->assertSame('[empty]', LogSanitizer::mask(null, 'phone'));
        $this->assertSame('[empty]', LogSanitizer::mask(null, 'voucher'));
    }
}
