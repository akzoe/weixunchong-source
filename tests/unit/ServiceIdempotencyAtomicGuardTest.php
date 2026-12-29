<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 守护：资金 / 绑定 service 的「幂等 + 原子写 + 事务 fail-safe」契约必须保留，
 * 防止未来重构静默移除，导致重复退款 / 并发覆盖 / 越权绑定。
 *
 * 覆盖：
 *   - RefundExecutionService：notify 幂等（行锁 lockStatusById + completed/failed 终态短路）、
 *     防重复退款标记（EXTERNAL_SUCCESS_MARKER + hasExternalSuccessPendingLocalSync + reconcile）、
 *     同步方法事务 fail-safe（beginTransaction + inTransaction + rollback）。
 *   - VoucherClaimService：claim 在事务内委派 bindClaim，原子写防 race
 *     （bindClaimOpenidIfEmpty + affected!==1 重判）、token 时序安全比较（hash_equals）。
 *
 * 采用静态源码扫描（与 CsrfCoverageGuardTest / AdminSecurePostAuditRateLimitGuardTest 一致），
 * 不依赖类加载与 DB，毫秒级、稳定。
 */
final class ServiceIdempotencyAtomicGuardTest extends TestCase
{
    private string $refundSrc = '';
    private string $claimSrc = '';

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        $this->refundSrc = (string) file_get_contents($root . '/core/modules/PaymentOperations/RefundExecutionService.php');
        $this->claimSrc = (string) file_get_contents($root . '/core/modules/VoucherLifecycle/VoucherClaimService.php');
        $this->assertNotSame('', $this->refundSrc, 'RefundExecutionService.php 必须可读');
        $this->assertNotSame('', $this->claimSrc, 'VoucherClaimService.php 必须可读');
    }

    public function testNotifyCompletionIsIdempotentWithLockAndShortCircuit(): void
    {
        $body = $this->methodBody($this->refundSrc, 'completeFromNotify');
        $this->assertNotSame('', $body, 'completeFromNotify() 必须存在');
        $this->assertStringContainsString(
            'lockStatusById',
            $body,
            'completeFromNotify() 必须先行锁读取状态（lockStatusById），防并发重复处理'
        );
        $this->assertMatchesRegularExpression(
            "/'completed'.*'failed'|'failed'.*'completed'/s",
            $body,
            'completeFromNotify() 必须对 completed/failed 终态短路（幂等），避免重复退款 / 状态回滚'
        );
        $this->assertStringContainsString('beginTransaction', $body, 'completeFromNotify() 必须事务包裹');
        $this->assertStringContainsString('rollback', $body, 'completeFromNotify() 必须具备 rollback 回滚');
    }

    public function testRefundKeepsExternalSuccessPendingMarkerReconcile(): void
    {
        $this->assertStringContainsString(
            'EXTERNAL_SUCCESS_MARKER',
            $this->refundSrc,
            '必须保留 external-success-pending 标记常量（防"钱退了本地没同步"导致重复退款）'
        );
        $this->assertStringContainsString(
            'hasExternalSuccessPendingLocalSync',
            $this->refundSrc,
            '必须保留 reconcile 识别逻辑 hasExternalSuccessPendingLocalSync'
        );
        $this->assertStringContainsString(
            'reconcileExternalSuccessPendingLocalSync',
            $this->refundSrc,
            '必须保留 reconcile 处理逻辑 reconcileExternalSuccessPendingLocalSync'
        );
    }

    /**
     * @dataProvider transactionalSyncMethodProvider
     */
    public function testRefundSyncMethodsAreTransactionalFailSafe(string $methodName): void
    {
        $body = $this->methodBody($this->refundSrc, $methodName);
        $this->assertNotSame('', $body, $methodName . '() 必须存在');
        $this->assertStringContainsString('beginTransaction', $body, $methodName . ' 必须事务包裹');
        $this->assertStringContainsString('inTransaction', $body, $methodName . ' 回滚前必须判 inTransaction');
        $this->assertStringContainsString('rollback', $body, $methodName . ' 必须 rollback fail-safe');
    }

    /** @return array<string, array{0:string}> */
    public static function transactionalSyncMethodProvider(): array
    {
        return [
            'gateway success sync' => ['syncAfterGatewaySuccess'],
            'completed reconcile'  => ['syncCompletedExternalRefund'],
            'submitted reconcile'  => ['syncSubmittedExternalRefund'],
        ];
    }

    public function testVoucherClaimBindsAtomicallyAgainstRace(): void
    {
        $claimBody = $this->methodBody($this->claimSrc, 'claim');
        $bindBody = $this->methodBody($this->claimSrc, 'bindClaim');
        $this->assertNotSame('', $claimBody, 'claim() 必须存在');
        $this->assertNotSame('', $bindBody, 'bindClaim() 必须存在');
        $this->assertStringContainsString(
            'runInTransaction',
            $claimBody,
            'claim() 必须在事务内执行绑定写入'
        );
        $this->assertStringContainsString(
            'self::bindClaim',
            $claimBody,
            'claim() 必须把绑定写入委派给 bindClaim()'
        );
        $this->assertStringContainsString(
            'bindClaimOpenidIfEmpty',
            $bindBody,
            'bindClaim() 必须用 bindClaimOpenidIfEmpty 原子写（仅 user_openid IS NULL 时绑定），防并发覆盖'
        );
        $this->assertStringContainsString(
            '!== 1',
            $bindBody,
            'bindClaim() 必须检查受影响行数（affected !== 1）以识别并发竞态并重判 reason'
        );
        $this->assertStringContainsString(
            'hash_equals',
            $bindBody,
            'bindClaim() 必须用 hash_equals 做并发后的主体 / 幂等比较'
        );
    }

    public function testClaimTokenVerificationIsTimingSafe(): void
    {
        $body = $this->methodBody($this->claimSrc, 'verifyClaimToken');
        $this->assertNotSame('', $body, 'verifyClaimToken() 必须存在');
        $this->assertStringContainsString(
            'hash_equals',
            $body,
            'verifyClaimToken() 必须用 hash_equals 时序安全比较 token hash'
        );
    }

    /**
     * 自检：证明检测器能识别「非原子 claim」，而非永远绿的废测试。
     */
    public function testDetectorRejectsNonAtomicClaimFixture(): void
    {
        $fixture = "<?php\nclass X {\n"
            . "    public static function claim(\$c, \$t, \$o): array {\n"
            . "        \$repo->updateOpenid(\$c, \$o);\n"
            . "        return ['success' => true];\n"
            . "    }\n"
            . "}\n";
        $body = $this->methodBody($fixture, 'claim');
        $this->assertNotSame('', $body, '自检 fixture 方法体应可提取');
        $this->assertStringNotContainsString(
            'bindClaimOpenidIfEmpty',
            $body,
            '自检：非原子 claim fixture 必须被识别（无 bindClaimOpenidIfEmpty），证明守护断言真实有效'
        );
    }

    private function methodBody(string $src, string $methodName): string
    {
        $pattern = '/(?:public|protected|private)\s+(?:static\s+)?function\s+'
            . preg_quote($methodName, '/') . '\s*\(/';
        if (!preg_match($pattern, $src, $mm, PREG_OFFSET_CAPTURE)) {
            return '';
        }
        $open = strpos($src, '{', $mm[0][1]);
        if ($open === false) {
            return '';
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

        return '';
    }
}
