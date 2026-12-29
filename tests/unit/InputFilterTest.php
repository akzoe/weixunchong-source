<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * InputFilter 单元测试
 *
 * 覆盖点：
 * - sanitizeString 边界（超长、非法 UTF-8、NUL 字节、HTML 标签）
 * - validatePhone / validateOrderNumber 正则
 * - isAllowedPhotoUrl 白名单
 */
final class InputFilterTest extends TestCase
{
    // ── sanitizeString ────────────────────────────────────────────

    public function testSanitizeStringStripsTags(): void
    {
        $this->assertSame('hello', InputFilter::sanitizeString('<script>hello</script>'));
        $this->assertSame('safe text', InputFilter::sanitizeString('<b>safe</b> text'));
    }

    public function testSanitizeStringRemovesNullByte(): void
    {
        $this->assertSame('abc', InputFilter::sanitizeString("abc\0"));
        $this->assertSame('ab', InputFilter::sanitizeString("a\0b"));
    }

    public function testSanitizeStringTrims(): void
    {
        $this->assertSame('abc', InputFilter::sanitizeString('  abc  '));
    }

    public function testSanitizeStringRespectsMaxLength(): void
    {
        $result = InputFilter::sanitizeString(str_repeat('a', 100), 10);
        $this->assertSame(10, mb_strlen($result));
    }

    public function testSanitizeStringRejectsArray(): void
    {
        $this->assertSame('', InputFilter::sanitizeString(['not', 'scalar']));
    }

    public function testSanitizeStringAcceptsInteger(): void
    {
        $this->assertSame('123', InputFilter::sanitizeString(123));
    }

    // ── validatePhone ─────────────────────────────────────────────

    public function testValidatePhoneAccepts(): void
    {
        $this->assertTrue(InputFilter::validatePhone('13812340001'));
        $this->assertTrue(InputFilter::validatePhone('18912345678'));
    }

    public function testValidatePhoneRejects(): void
    {
        $this->assertFalse(InputFilter::validatePhone('1234567890'));   // 10 位
        $this->assertFalse(InputFilter::validatePhone('138123400011')); // 12 位
        $this->assertFalse(InputFilter::validatePhone('12812340001'));  // 12 开头
        $this->assertFalse(InputFilter::validatePhone(''));
        $this->assertFalse(InputFilter::validatePhone('138abcd0001'));
    }

    // ── validateOrderNumber ───────────────────────────────────────

    public function testValidateOrderNumberAcceptsNewFormat(): void
    {
        $this->assertTrue(InputFilter::validateOrderNumber('20260416150813' . 'abcdef12'));
    }

    public function testValidateOrderNumberAcceptsWidened16HexSuffix(): void
    {
        // 2026-06 防枚举加宽：14位日期 + 16位hex（8字节随机），并保留历史 8hex 兼容
        $this->assertTrue(InputFilter::validateOrderNumber('20260416150813' . 'abcdef1234567890'));
        $this->assertTrue(InputFilter::validateOrderNumber('RF20260416150813abcdef1234567890'));
        $this->assertTrue(InputFilter::validateOrderNumber('RP20260416150813deadbeefdeadbeef'));
        // 12位 hex（非 8 非 16）应拒绝，避免任意长度滑入
        $this->assertFalse(InputFilter::validateOrderNumber('20260416150813' . 'abcdef123456'));
    }

    public function testValidateOrderNumberAcceptsRefundPrefix(): void
    {
        $this->assertTrue(InputFilter::validateOrderNumber('RF20260416150813abcdef12'));
    }

    public function testValidateOrderNumberAcceptsRedpacketPrefix(): void
    {
        // Phase 11 · 转发领红包：RP + 14位日期 + 8hex
        $this->assertTrue(InputFilter::validateOrderNumber('RP20260416150813abcdef12'));
        $this->assertTrue(InputFilter::validateOrderNumber('RP20260417000000deadbeef'));
    }

    public function testValidateOrderNumberAcceptsLegacy(): void
    {
        $this->assertTrue(InputFilter::validateOrderNumber(str_repeat('1', 18)));
    }

    public function testValidateOrderNumberRejects(): void
    {
        $this->assertFalse(InputFilter::validateOrderNumber(''));
        $this->assertFalse(InputFilter::validateOrderNumber('not-a-number'));
        $this->assertFalse(InputFilter::validateOrderNumber('20260416150813xyz'));
    }

    // ── isAllowedPhotoUrl ─────────────────────────────────────────

    public function testPhotoUrlAllowsWhitelistedHost(): void
    {
        $this->assertTrue(InputFilter::isAllowedPhotoUrl('https://img.weixunchong.com/foo.jpg'));
        $this->assertTrue(InputFilter::isAllowedPhotoUrl('https://www.weixunchong.com/bar.jpg'));
    }

    public function testPhotoUrlRejectsExternalHost(): void
    {
        $this->assertFalse(InputFilter::isAllowedPhotoUrl('https://evil.com/foo.jpg'));
        $this->assertFalse(InputFilter::isAllowedPhotoUrl('javascript:alert(1)'));
        $this->assertFalse(InputFilter::isAllowedPhotoUrl('data:image/png;base64,iVBOR'));
        $this->assertFalse(InputFilter::isAllowedPhotoUrl(''));
    }
}
