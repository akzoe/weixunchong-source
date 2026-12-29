<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/subprocess.php';

/**
 * verifyOrDie 的 CSRF 失败契约：JSON 端点必须输出 {"error_code":"CSRF_INVALID"}，
 * 所有端点默认 jsonResponse=true；两者都以 exit 终止，只能在子进程里观察真实输出形状。
 * 这些断言钉死两件事：① CSRF 校验必须存在（MethodCallRemoval）；
 * ② JSON 端点的 $jsonResponse 必须是 true（TrueValue→false 会把 API 响应降级成裸文本）。
 */
final class CsrfVerifyOrDieSubprocessTest extends TestCase
{
    /**
     * 建立真实已登录会话：必须在任何 session_start() 之前先启动会话再写 $_SESSION，
     * 否则 session_start() 会用空会话覆盖手工赋值；同时把 UA 换成微信浏览器，
     * 让 Controller::getOpenId() 的 isWechat 守卫放行，Auth 才能读到 OPENID。
     * 这样被测端点才会走到 verifyOrDie 而不是提前 401。
     */
    private const AUTH =
        "\$_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger/8.0';\n" .
        "session_save_path(sys_get_temp_dir());\n" .
        "if (session_status() === PHP_SESSION_NONE) { session_start(); }\n" .
        "\$_SESSION['OPENID'] = 'oUser';\n" .
        "\$_SESSION['user_phone'] = '13800138000';";

    /** @return array<string,array{0:string,1:string,2:string,3:string}> */
    public static function endpointProvider(): array
    {
        // [控制器文件, 调用表达式, 会话准备, 失败输出标记]
        return [
            'OrderController::syncStatus (json)' => [
                'controllers/OrderController.php',
                '(new OrderController(new Request()))->syncStatus()',
                '',
                'CSRF_INVALID',
            ],
            'ApiController::validate (json)' => [
                'controllers/ApiController.php',
                '(new ApiController(new Request()))->validate([])',
                '',
                'CSRF_INVALID',
            ],
            'BuyController::pay (json)' => [
                'controllers/BuyController.php',
                '(new BuyController(new Request()))->pay([])',
                '',
                'CSRF_INVALID',
            ],
            'BuyController::claimToken (json)' => [
                'controllers/BuyController.php',
                '(new BuyController(new Request()))->claimToken([])',
                '',
                'CSRF_INVALID',
            ],
            'VoucherRefundController::request (json)' => [
                'controllers/VoucherRefundController.php',
                '(new VoucherRefundController(new Request()))->request([])',
                self::AUTH,
                'CSRF_INVALID',
            ],
            'AccountController::publicMaterialAction (json)' => [
                'controllers/AccountController.php',
                '(new AccountController(new Request()))->publicMaterialAction()',
                self::AUTH,
                'CSRF_INVALID',
            ],
            'AccountController::requestMaterialExpedite (json)' => [
                'controllers/AccountController.php',
                '(new AccountController(new Request()))->requestMaterialExpedite()',
                self::AUTH,
                'CSRF_INVALID',
            ],
            'AccountController::requestMaterialUpdate (json)' => [
                'controllers/AccountController.php',
                '(new AccountController(new Request()))->requestMaterialUpdate()',
                self::AUTH,
                'CSRF_INVALID',
            ],
            'AccountController::requestMaterialClaimOtp (json)' => [
                'controllers/AccountController.php',
                '(new AccountController(new Request()))->requestMaterialClaimOtp()',
                self::AUTH,
                'CSRF_INVALID',
            ],
            'AccountController::verifyMaterialClaimOtp (json)' => [
                'controllers/AccountController.php',
                '(new AccountController(new Request()))->verifyMaterialClaimOtp()',
                self::AUTH,
                'CSRF_INVALID',
            ],
            'AccountController::submitDelete (json)' => [
                'controllers/AccountController.php',
                '(new AccountController(new Request()))->submitDelete()',
                self::AUTH,
                'CSRF_INVALID',
            ],
            'AccountController::logout (json)' => [
                'controllers/AccountController.php',
                '(new AccountController(new Request()))->logout()',
                self::AUTH,
                'CSRF_INVALID',
            ],
        ];
    }

    /**
     * @dataProvider endpointProvider
     */
    public function testVerifyOrDieDiesWithContractOutputWithoutCsrfToken(
        string $controllerPath,
        string $call,
        string $sessionSetup,
        string $marker
    ): void {
        // 不种 csrf_token → verifyOrDie 必须 die，输出契约标记
        $result = wxc_test_controller_subprocess($controllerPath, $call, $sessionSetup);

        self::assertStringContainsString(
            $marker,
            $result['stdout'],
            "{$call} 缺少 CSRF token 时必须 die 并输出 {$marker}。stdout={$result['stdout']} stderr={$result['stderr']}"
        );
        self::assertStringNotContainsString('NO-DIE:', $result['stdout'], "{$call} 在 CSRF 缺失时不得继续执行");
    }
}
