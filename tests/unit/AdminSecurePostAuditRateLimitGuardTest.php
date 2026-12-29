<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 守护：admin 二级密码失败链路必须同时具备 audit（AdminOpService::log）与
 * rate limit（RateLimiter::check），防止未来重构静默移除审计/限流，导致二级
 * 密码被无声爆破或风险动作不留痕。
 *
 * 背景：admin 风险动作五件套 = auth + live role recheck + 二级密码 + audit + rate limit。
 *   - 前四项已由 CsrfCoverageGuardTest / DashboardRecheckAdminRoleTest 钉死；
 *   - audit + rate limit 此前仅靠 admin/config/routes.php 契约注释 + 代码评审兜底，
 *     无静态守护。本测试补齐这一维度。
 *
 * 工作机制：读 admin/DashboardController.php 源码，按大括号配对提取方法体，
 * 断言关键安全调用存在于对应方法体内（与 CsrfCoverageGuardTest 同款静态守护风格）。
 */
final class AdminSecurePostAuditRateLimitGuardTest extends TestCase
{
    private string $source = '';

    protected function setUp(): void
    {
        $this->source = (string) file_get_contents(dirname(__DIR__, 2) . '/admin/DashboardController.php');
        $this->assertNotSame('', $this->source, 'DashboardController.php 必须可读');
    }

    public function testRecordFailureEmitsAuditAndRateLimit(): void
    {
        $body = $this->methodBody($this->source, 'recordSecondaryPasswordFailure');
        $this->assertNotNull($body, 'recordSecondaryPasswordFailure() 必须存在');

        $this->assertStringContainsString(
            'RateLimiter::check',
            (string) $body,
            'recordSecondaryPasswordFailure() 必须调用 RateLimiter::check（二级密码失败限流，防爆破）'
        );
        $this->assertStringContainsString(
            'AdminOpService::log',
            (string) $body,
            'recordSecondaryPasswordFailure() 必须调用 AdminOpService::log（admin 操作审计）'
        );
    }

    public function testRecordFailureHasGlobalAndPerIdentityRateLimit(): void
    {
        $body = (string) $this->methodBody($this->source, 'recordSecondaryPasswordFailure');
        $hits = (int) preg_match_all('/RateLimiter::check\s*\(/', $body);
        $this->assertGreaterThanOrEqual(
            2,
            $hits,
            '必须同时具备全局 IP 限流 + per-identity 限流（≥2 处 RateLimiter::check）'
        );
        $this->assertStringContainsString(
            'admin_sec_password_global_',
            $body,
            '必须存在全局 IP 限流键 admin_sec_password_global_（防多账号绕过同一 IP 爆破）'
        );
    }

    /**
     * @dataProvider secondaryPasswordCheckerProvider
     */
    public function testSecondaryPasswordCheckersRouteFailuresThroughGuard(string $methodName): void
    {
        $body = $this->methodBody($this->source, $methodName);
        $this->assertNotNull($body, $methodName . '() 必须存在');
        $this->assertStringContainsString(
            'recordSecondaryPasswordFailure',
            (string) $body,
            $methodName . '() 验证失败分支必须经 recordSecondaryPasswordFailure（带 audit + rate limit），不得直接返回'
        );
    }

    /** @return array<string, array{0:string}> */
    public static function secondaryPasswordCheckerProvider(): array
    {
        return [
            'json mode' => ['verifySecondaryPassword'],
            'form mode' => ['verifySecondaryPasswordForm'],
        ];
    }

    public function testSecurePostValidatorsChainRecheckAndSecondaryPassword(): void
    {
        foreach (['validateSecurePost', 'validateSecurePostForm'] as $method) {
            $body = (string) $this->methodBody($this->source, $method);
            $this->assertNotSame('', $body, $method . '() 必须存在');
            $this->assertStringContainsString(
                'recheckAdminRoleLive',
                $body,
                $method . '() 必须串联 recheckAdminRoleLive（实时角色复核）'
            );
            $this->assertStringContainsString(
                'verifySecondaryPassword',
                $body,
                $method . '() 必须串联二级密码校验'
            );
        }
    }

    /**
     * 自检：证明检测器能识别「缺 audit」的方法体，而非永远绿的废测试。
     */
    public function testDetectorRejectsMethodMissingAudit(): void
    {
        $fixture = "<?php\nclass X {\n"
            . "    private function recordSecondaryPasswordFailure(\$f): bool {\n"
            . "        return RateLimiter::check('k', 5, 300);\n"
            . "    }\n"
            . "}\n";

        $body = (string) $this->methodBody($fixture, 'recordSecondaryPasswordFailure');
        $this->assertStringContainsString('RateLimiter::check', $body, '自检 fixture 应含限流调用');
        $this->assertStringNotContainsString(
            'AdminOpService::log',
            $body,
            '自检：缺 audit 的 fixture 必须被识别（不含 AdminOpService::log），证明守护断言真实有效'
        );
    }

    private function methodBody(string $src, string $methodName): ?string
    {
        $pattern = '/(?:public|protected|private)\s+(?:static\s+)?function\s+'
            . preg_quote($methodName, '/') . '\s*\(/';
        if (!preg_match($pattern, $src, $mm, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $open = strpos($src, '{', $mm[0][1]);
        if ($open === false) {
            return null;
        }

        $depth = 0;
        $length = strlen($src);
        for ($i = $open; $i < $length; $i++) {
            if ($src[$i] === '{') {
                $depth++;
            } elseif ($src[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($src, $open, $i - $open + 1);
                }
            }
        }

        return null;
    }
}
