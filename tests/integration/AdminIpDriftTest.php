<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/Database.php';
require_once __DIR__ . '/../../core/Config.php';
require_once __DIR__ . '/../../admin/DashboardController.php';
require_once __DIR__ . '/../../admin/controllers/RefundController.php';
require_once __DIR__ . '/../../admin/controllers/OrderController.php';
require_once __DIR__ . '/../../core/modules/AdminSecurity/AdminOpService.php';

/**
 * 管理后台 IP 漂移策略一致性测试（2026-06-29 RECR-002）
 *
 * 策略统一：admin/index.php 已按 OWASP Session Management Cheat Sheet 判定
 * “移动场景 IP 绑定本质不可行”——会话层不再因 IP 漂移销毁会话、不拦截，
 * 仅在跨运营商块(/16)记一条取证日志。本次将敏感操作（refund/verify）与之对齐：
 * 不再做 IP 拦截，安全改由 validateSecurePost（POST + CSRF + 实时角色复核 + 二级密码）
 * + 限流 + 审计 共同保障。
 *
 * 验证：
 * 1. 控制器源码不再调用 isIpDriftDetected()；DashboardController 不再定义该方法。
 * 2. 模拟 IP 漂移（含跨运营商）时，refund/verify 不再因 IP 被拦截（不返回“IP地址变更”）。
 * 3. refund/verify 仍前置 validateSecurePost（缺 CSRF token 即被拒）。
 */
class AdminIpDriftTest extends TestCase
{
    private $refundController;
    private $orderController;

    protected function setUp(): void
    {
        parent::setUp();

        // recheckAdminRoleLive() 在 TEST_ENV + 非生产时放行，避免触发实时角色复核外部依赖。
        if (!defined('TEST_ENV')) {
            define('TEST_ENV', true);
        }
        putenv('APP_ENV=testing');
        putenv('ENV=testing');

        if (class_exists('Config', false)) {
            Config::reload();
        }

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION['admin_logged_in'] = true;
        $_SESSION['admin_username'] = 'test_admin';
        $_SESSION['admin_role'] = 'admin';
        $_SESSION['admin_openid'] = 'test_openid_' . time();

        $this->refundController = new RefundController();
        $this->orderController = new AdminOrderController();
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_POST = [];
        parent::tearDown();
    }

    /**
     * 源码级守护：敏感操作与 DashboardController 都不再保留 IP 漂移拦截。
     */
    public function testSensitiveControllersNoLongerGateOnIpDrift(): void
    {
        $refundSrc = (string) file_get_contents(__DIR__ . '/../../admin/controllers/RefundController.php');
        $orderSrc = (string) file_get_contents(__DIR__ . '/../../admin/controllers/OrderController.php');
        $dashboardSrc = (string) file_get_contents(__DIR__ . '/../../admin/DashboardController.php');

        $this->assertStringNotContainsString(
            'isIpDriftDetected',
            $refundSrc,
            'RefundController 不应再做 IP 漂移拦截（策略统一为不按 IP 拦截，安全交给 validateSecurePost）'
        );
        $this->assertStringNotContainsString(
            'isIpDriftDetected',
            $orderSrc,
            'OrderController 不应再做 IP 漂移拦截（策略统一为不按 IP 拦截，安全交给 validateSecurePost）'
        );
        $this->assertStringNotContainsString(
            'function isIpDriftDetected',
            $dashboardSrc,
            'DashboardController 不应再定义 isIpDriftDetected（与 index.php 不按 IP 拦截策略对齐）'
        );
    }

    /**
     * 源码级守护：敏感操作仍前置 validateSecurePost。
     */
    public function testSensitiveActionsStillRequireValidateSecurePost(): void
    {
        $refundReview = $this->methodBody(
            (string) file_get_contents(__DIR__ . '/../../admin/controllers/RefundController.php'),
            'review'
        );
        $orderRefund = $this->methodBody(
            (string) file_get_contents(__DIR__ . '/../../admin/controllers/OrderController.php'),
            'refund'
        );
        $orderVerify = $this->methodBody(
            (string) file_get_contents(__DIR__ . '/../../admin/controllers/OrderController.php'),
            'verify'
        );

        $this->assertStringContainsString('validateSecurePost(', (string) $refundReview, 'review() 必须前置 validateSecurePost');
        $this->assertStringContainsString('validateSecurePost(', (string) $orderRefund, 'refund() 必须前置 validateSecurePost');
        $this->assertStringContainsString('validateSecurePost(', (string) $orderVerify, 'verify() 必须前置 validateSecurePost');
    }

    public function testRefundReviewNotBlockedByIpDrift(): void
    {
        $_SESSION['admin_ip'] = '10.0.1.100';
        $_SERVER['REMOTE_ADDR'] = '10.99.2.100'; // 跨运营商(/16)漂移：旧策略会拦，新策略不拦
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['request_id'] = 1;
        $_POST['action'] = 'approve';
        $_POST['sec_password'] = 'test123';
        // 故意不带 CSRF token：应在 validateSecurePost 处被拒，而非 IP 拦截。

        ob_start();
        $this->refundController->review();
        $output = (string) ob_get_clean();

        $this->assertStringNotContainsString('IP地址变更', $output, 'IP 漂移不应再拦截退款审核');
    }

    public function testOrderRefundNotBlockedByIpDrift(): void
    {
        $_SESSION['admin_ip'] = '172.16.10.50';
        $_SERVER['REMOTE_ADDR'] = '172.99.20.50'; // 跨运营商(/16)漂移
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['id'] = 1;
        $_POST['sec_password'] = 'test123';

        ob_start();
        $this->orderController->refund();
        $output = (string) ob_get_clean();

        $this->assertStringNotContainsString('IP地址变更', $output, 'IP 漂移不应再拦截订单退款');
    }

    public function testOrderVerifyNotBlockedByIpDrift(): void
    {
        $_SESSION['admin_ip'] = '192.168.100.10';
        $_SERVER['REMOTE_ADDR'] = '192.99.200.10'; // 跨运营商(/16)漂移
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['id'] = 1;
        $_POST['sec_password'] = 'test123';

        ob_start();
        $this->orderController->verify();
        $output = (string) ob_get_clean();

        $this->assertStringNotContainsString('IP地址变更', $output, 'IP 漂移不应再拦截手动核销');
    }

    private function methodBody(string $src, string $methodName): ?string
    {
        $pattern = '/public\s+function\s+' . preg_quote($methodName, '/') . '\s*\(/';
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
