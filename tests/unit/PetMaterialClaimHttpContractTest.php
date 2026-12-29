<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PetMaterialClaimHttpContractTest extends TestCase
{
    public function testMaterialsRouteRequiresWechatIdentityAndUsesPostCsrfClaims(): void
    {
        $routes = (string) file_get_contents(APP_ROOT . '/config/routes/account.php');
        $controller = (string) file_get_contents(APP_ROOT . '/controllers/AccountController.php');

        self::assertStringContainsString("get('/user/materials', 'Account@materials'", $routes);
        self::assertStringContainsString("post('/user/materials/claim/request', 'Account@requestMaterialClaimOtp'", $routes);
        self::assertStringContainsString("post('/user/materials/claim/verify', 'Account@verifyMaterialClaimOtp'", $routes);
        self::assertStringContainsString("\$openid = \$this->requireAuthRedirect('/app/user/materials');", $this->method($controller, 'materials'));
        self::assertStringContainsString('redirectToLoginFixed($returnUrl)', (string) file_get_contents(APP_ROOT . '/core/Controller.php'));
        self::assertStringContainsString("preg_match('#^/app/user/materials", (string) file_get_contents(APP_ROOT . '/core/Controller.php'));
        foreach (['requestMaterialClaimOtp', 'verifyMaterialClaimOtp'] as $method) {
            $body = $this->method($controller, $method);
            self::assertStringContainsString('$openid = $this->requireMaterialsAuthJson();', $body);
            self::assertStringContainsString('CsrfProtection::verifyOrDie', $body);
            self::assertStringContainsString('$this->rateLimit(', $body);
            self::assertStringNotContainsString('Database::', $body);
        }
    }

    public function testOpaqueClaimPathDoesNotAcceptOrderOrPhoneFromBrowser(): void
    {
        $controller = (string) file_get_contents(APP_ROOT . '/controllers/AccountController.php');
        $view = (string) file_get_contents(APP_ROOT . '/views/pages/account/materials.php');
        $request = $this->method($controller, 'requestMaterialClaimOtp');
        $verify = $this->method($controller, 'verifyMaterialClaimOtp');

        self::assertStringContainsString("post('checkout_id'", $request);
        self::assertStringContainsString('requestOtpFromCheckout(', $request);
        self::assertStringContainsString("post('recovery_id'", $request);
        self::assertStringContainsString('requestOtpFromRecovery(', $request);
        self::assertStringContainsString("post('checkout_id'", $verify);
        self::assertStringContainsString('claimFromCheckout(', $verify);
        self::assertStringContainsString("post('recovery_id'", $verify);
        self::assertStringContainsString('claimFromRecovery(', $verify);
        self::assertStringNotContainsString("post('order_number'", $request);
        self::assertStringNotContainsString("post('phone'", $request);
        self::assertStringNotContainsString("post('order_number'", $verify);
        self::assertStringNotContainsString("post('phone'", $verify);
        self::assertStringContainsString('$claimProofName', $view);
        self::assertStringContainsString('$claimProofValue', $view);
        self::assertStringContainsString("'recovery_id'", $view);
        self::assertStringNotContainsString('name="order_number"', $view);
        self::assertStringNotContainsString('name="phone"', $view);
    }

    public function testMaterialsRecoveryResumesSameSessionProofAndPreventsProofCaching(): void
    {
        $controller = (string) file_get_contents(APP_ROOT . '/controllers/AccountController.php');
        $materials = $this->method($controller, 'materials');
        $claim = (string) file_get_contents(APP_ROOT . '/core/modules/PetMaterialClaim/PetMaterialClaim.php');

        self::assertStringContainsString('activeRecoveryId()', $materials);
        self::assertStringContainsString("header('Cache-Control', 'no-store')", $materials);
        self::assertStringContainsString("header('Referrer-Policy', 'no-referrer')", $materials);
        self::assertStringContainsString('public function activeRecoveryId(): string', $claim);
        self::assertStringNotContainsString('order_number', $this->method($claim, 'activeRecoveryId'));
        self::assertStringNotContainsString('phone', $this->method($claim, 'activeRecoveryId'));
    }

    public function testWorkspaceExpediteHasDedicatedPostActionAndOpaqueTokenBoundary(): void
    {
        $routes = (string) file_get_contents(APP_ROOT . '/config/routes/account.php');
        $controller = (string) file_get_contents(APP_ROOT . '/controllers/AccountController.php');
        $view = (string) file_get_contents(APP_ROOT . '/views/pages/account/materials.php');
        $js = (string) file_get_contents(APP_ROOT . '/assets/js/pages/account-materials.js');
        $body = $this->method($controller, 'requestMaterialExpedite');

        self::assertStringContainsString("post('/user/materials/expedite', 'Account@requestMaterialExpedite'", $routes);
        self::assertStringContainsString('$openid = $this->requireMaterialsAuthJson();', $body);
        self::assertStringContainsString('CsrfProtection::verifyOrDie', $body);
        self::assertStringContainsString("rateLimit('material_expedite'", $body);
        self::assertStringContainsString('redeemWorkspacePublicActionToken(', $body);
        self::assertStringContainsString('requestExpediteForOwner(', $body);
        self::assertStringNotContainsString('Database::', $body);
        self::assertStringNotContainsString("post('order_number'", $body);
        self::assertStringContainsString('data-material-expedite-form', $view);
        self::assertStringContainsString('action="/app/user/materials/expedite"', $view);
        self::assertStringContainsString('[data-material-expedite-form]', $js);
        self::assertStringContainsString('function feedbackFor(node)', $js);
        self::assertStringContainsString('node.closest', $js);
    }

    public function testMaterialsPageNeverRendersPrivateDeliveryFactsOrArtifactLinks(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/views/pages/account/materials.php');

        self::assertStringContainsString('我的素材', $view);
        self::assertStringContainsString('noindex', (string) file_get_contents(APP_ROOT . '/controllers/AccountController.php'));
        foreach (['contact_phone', 'contact_name', 'openid', 'artifact_ref', 'receipt_json', 'safe_error', 'snapshot_json', 'out_trade_no'] as $private) {
            self::assertStringNotContainsString($private, $view);
        }
        self::assertStringContainsString('action="/app/user/materials/claim/request"', $view);
        self::assertStringContainsString('action="/app/user/materials/claim/verify"', $view);
        self::assertStringNotContainsString('<style', $view);
        self::assertStringNotContainsString('style="', $view);
    }

    public function testWorkspaceRecoveryRendersSafeLocalFeedbackAndReloginReturn(): void
    {
        $controller = (string) file_get_contents(APP_ROOT . '/controllers/AccountController.php');
        $view = (string) file_get_contents(APP_ROOT . '/views/pages/account/materials.php');
        $js = (string) file_get_contents(APP_ROOT . '/assets/js/pages/account-materials.js');

        self::assertStringContainsString("'downloadFeedback' =>", $this->method($controller, 'materials'));
        self::assertStringContainsString("?download=failed", $this->method($controller, 'downloadMaterial'));
        self::assertStringContainsString("\$openid = \$this->requireAuthRedirect('/app/user/materials');", $this->method($controller, 'downloadMaterial'));
        self::assertStringContainsString('下载链接已失效', $view);

        self::assertStringContainsString("\$delivery['recovery']", $view);
        self::assertStringContainsString('data-material-card', $view);
        self::assertStringContainsString('data-material-feedback', $view);
        self::assertStringContainsString('empty($delivery[\'recovery\'])', $view);
        self::assertStringContainsString('role="status"', $view);
        self::assertStringContainsString('aria-live="polite"', $view);
        self::assertStringContainsString("\$delivery['recovery']['can_request']", $view);

        self::assertStringContainsString('login_url', $js);
        self::assertStringContainsString("payload.login_url !== '/app/login?return=%2Fapp%2Fuser%2Fmaterials'", $js);
        self::assertStringContainsString("window.location.assign", $js);
        self::assertStringContainsString('node.closest', $js);
        self::assertStringContainsString('data-material-feedback', $js);
        self::assertStringContainsString("status.scrollIntoView({ block: 'nearest', behavior: 'smooth' })", $js);
        self::assertStringNotContainsString("window.location.href = '/app/user/materials'", $js);
    }

    private function method(string $source, string $method): string
    {
        $start = strpos($source, 'function ' . $method . '(');
        self::assertNotFalse($start, $method . ' missing');
        $brace = strpos($source, '{', $start);
        self::assertNotFalse($brace, $method . ' body missing');
        $depth = 1;
        for ($i = $brace + 1, $length = strlen($source); $i < $length; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}' && --$depth === 0) {
                return substr($source, $brace + 1, $i - $brace - 1);
            }
        }
        self::fail($method . ' body is not closed');
    }
}
