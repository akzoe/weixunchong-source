<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/Csrf/CsrfProtection.php';

/**
 * CsrfProtection::verify 行为守护（变异测试补缺）。
 *
 * CsrfCoverageGuardTest 仅结构性保证 POST 路由调用了 verify/verifyOrDie，但不校验 verify
 * 是否真的拒绝坏 token。变异守护：若把 verify 末尾的 hash_equals 比对改成恒真（return true），
 * 下面"不匹配/空/伪造/缺失 token 必须拒绝"的断言会失败，从而抓住该越权变异。
 */
final class CsrfProtectionVerifyTest extends TestCase
{
    protected function setUp(): void
    {
        $_POST = [];
        unset($_SERVER['HTTP_X_CSRF_TOKEN']);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        unset($_SERVER['HTTP_X_CSRF_TOKEN']);
    }

    public function testVerifyAcceptsMatchingTokenAndRejectsForgery(): void
    {
        $valid = CsrfProtection::getToken();

        self::assertTrue(CsrfProtection::verify($valid), '匹配的 token 应通过');
        self::assertFalse(CsrfProtection::verify($valid . 'x'), '不匹配的 token 必须拒绝');
        self::assertFalse(CsrfProtection::verify(''), '空 token 必须拒绝');
        self::assertFalse(CsrfProtection::verify('deadbeefdeadbeefdeadbeefdeadbeef'), '伪造 token 必须拒绝');
    }

    public function testVerifyRejectsWhenNoTokenProvided(): void
    {
        CsrfProtection::getToken();
        self::assertFalse(CsrfProtection::verify(null), '无任何来源 token 时必须拒绝');
    }
}
