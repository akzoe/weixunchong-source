<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RepoScanPathFilter.php';

final class BuyControllerSecurityContractTest extends TestCase
{
    public function testSuccessPageRequiresSessionSubjectForOpenidBoundVoucher(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/modules/PaymentOperations/PaymentReturn.php');

        self::assertStringContainsString("\$voucherOpenid !== '' && (\$sessionOpenid === '' || !hash_equals(\$voucherOpenid, \$sessionOpenid))", $source);
        self::assertStringContainsString('findSuccessPayloadByCodeForPaymentReturn', $source);
        self::assertStringContainsString('findSuccessPayloadByOutTradeNoForPaymentReturn', $source);
    }

    /**
     * claim-token 端点防护契约（2026-07-03 支付成功页整改）：
     * 主体绑定（订单匹配 + checkout phone proof + attachUserPhoneIfEmpty）、
     * 重放防护（每券一 token + proof 一次性消费 + session 幂等复用）、
     * 状态门（仅 pending 匿名券可签发领取 token，退款/过期券拒绝）。
     */
    public function testClaimTokenGuardsSubjectBindingReplayAndVoucherStatus(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/modules/PaymentOperations/PaymentReturn.php');

        // 状态门：非 pending（refunding/refunded/expired）匿名券不得签发领取 token
        self::assertStringContainsString(
            "(string) (\$voucher['status'] ?? '') !== VoucherStatus::PENDING",
            $source,
            'claimToken 须拒绝非 pending 状态券（退款中/已退款/过期券不可再领取）'
        );

        // 主体绑定：订单匹配 + phone proof 门 + 手机号回填
        self::assertStringContainsString('$this->canRevealAnonymousClaim($voucher, $orderNumber)', $source);
        self::assertStringContainsString('attachUserPhoneIfEmpty($voucherCode, $checkoutPhone)', $source);

        // 重放防护：session 幂等复用（先查已存 token）→ 每券只签一次 → proof 一次性消费
        self::assertStringContainsString('$stored = $this->storedAnonymousClaimToken($voucherCode, $orderNumber);', $source);
        self::assertStringContainsString('issueClaimTokenHashIfEmpty', (string) file_get_contents(APP_ROOT . '/core/modules/VoucherLifecycle/VoucherClaimService.php'));
        self::assertStringContainsString('CheckoutGuard::consume($orderNumber)', $source);

        // session 内 token 失效自动清理（与 DB hash 校验不过即丢弃）
        self::assertStringContainsString("unset(\$_SESSION[self::ANONYMOUS_CLAIM_SESSION_KEY][\$orderNumber][\$voucherCode]);", $source);
    }

    /**
     * 交付状态轮询契约（处理中页三态：pending/ready/failed）：
     * 端点须挂在与处理中页同款的 checkout proof 门后（只读、不泄露给无主体访问者），
     * failed 终态取值须与 wx_pending_vouchers 写入侧共用同一常量，
     * 视图带轮询钩子、JS 对三态各有 UI 反馈。
     */
    public function testClaimStatusPollEndpointIsProofGatedWithThreeStates(): void
    {
        $controller = (string) file_get_contents(APP_ROOT . '/controllers/BuyController.php');
        $routes = (string) file_get_contents(APP_ROOT . '/config/routes/buy.php');
        $js = (string) file_get_contents(APP_ROOT . '/assets/js/pages/buy-success.js');
        $view = (string) file_get_contents(APP_ROOT . '/views/pages/buy/success.php');

        self::assertStringContainsString('public function claimStatus(', $controller, '缺交付状态轮询端点');
        self::assertStringContainsString("\$router->get('/buy/claim-status', 'Buy@claimStatus');", $routes);

        // 与处理中页同款 proof 门（订单格式 + CheckoutGuard phone proof），无主体访问 403
        self::assertMatchesRegularExpression(
            '/function claimStatus\([^)]*\).*?canRenderProcessingSuccess\(\$orderNumber\)/s',
            $controller,
            'claimStatus 须复用 canRenderProcessingSuccess proof 门'
        );

        // 三态：ready（voucher 已落库）/ failed（队列终态，与写入侧同一常量）/ pending
        self::assertStringContainsString("'state' => 'ready'", $controller);
        self::assertStringContainsString('legacyClaimStatus', $controller);

        // 视图轮询钩子 + 状态播报元素（aria-live）
        self::assertStringContainsString('data-poll-endpoint=', $view);
        self::assertStringContainsString('data-checkout-id=', $view);
        self::assertStringNotContainsString('data-poll-endpoint="/app/buy/claim-status" data-order-number=', $view);
        self::assertStringContainsString('id="deliveryStatus"', $view);
        self::assertStringContainsString('aria-live="polite"', $view);

        // JS 三态 UI 反馈
        self::assertStringContainsString('data-poll-endpoint', $js);
        self::assertStringContainsString("'data-recovery-id'", $js);
        self::assertStringContainsString("'&recovery_id=' + encodeURIComponent(recoveryId)", $js);
        self::assertStringContainsString('data-recovery-id=', $view);
        self::assertStringContainsString("'/app/buy/payment-recovery?' . http_build_query", $view);
        self::assertStringContainsString('data-copy-target="#orderNo"', $view);
        self::assertStringContainsString('function initOrderNumberCopy()', $js);
        foreach (["'ready'", "'failed'", "'pending'"] as $state) {
            self::assertStringContainsString("state === {$state}", $js, "JS 缺 {$state} 态处理");
        }
    }

    /**
     * 成功页交付 UI 反馈契约：二维码降级链完整，异步领取链接会激活唯一主操作。
     */
    public function testSuccessPageQrCodeAndPrimaryActionHaveDegradationPaths(): void
    {
        $js = (string) file_get_contents(APP_ROOT . '/assets/js/pages/buy-success.js');

        self::assertStringContainsString("document.getElementById('successPrimaryAction')", $js);
        self::assertStringContainsString("action.textContent = '打开微信完成绑定'", $js);
        self::assertStringContainsString("action.removeAttribute('aria-disabled')", $js);
        self::assertStringContainsString('function activateRetryAction()', $js);
        self::assertStringContainsString("action.textContent = '刷新重试'", $js);
        self::assertStringContainsString('action.href = window.location.href;', $js);
        self::assertGreaterThanOrEqual(3, substr_count($js, 'activateRetryAction();'), '所有领取链接失败分支都应恢复唯一主操作');

        // 二维码降级链：qrcanvas 异常 → 文本链接；无 data-qr → requestClaimUrl；端点失败 → 状态文案
        self::assertStringContainsString('link.href = url;', $js);
        self::assertStringContainsString('requestClaimUrl(box)', $js);
        self::assertStringContainsString('领取入口生成失败，请刷新重试。', $js);
        self::assertStringContainsString('无法生成绑定链接，请刷新重试。', $js);
        self::assertStringContainsString('二维码不可用，请使用此链接完成微信绑定', $js);
        self::assertStringContainsString('claimReadyAnnounced', $js);
        self::assertStringNotContainsString('action.focus();', $js);
    }

    /** 成功页（匿名可达）不得输出 openid / 支付渠道明细（剥离注释后检查代码与标记输出面） */
    public function testSuccessPageViewExposesNoOpenidOrPaymentInternals(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/views/pages/buy/success.php');
        $code = '';
        foreach (token_get_all($view) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        foreach (['openid', 'user_openid', 'transaction_id', 'trade_state', 'pay_number', 'callback'] as $needle) {
            self::assertStringNotContainsStringIgnoringCase($needle, $code, "成功页视图不得出现 {$needle}");
        }
    }

    public function testVoucherIdentifierOnlyLookupsRemainBehindProofOrClaimFlows(): void
    {
        $root = APP_ROOT;
        $allowed = [
            'controllers/BuyController.php' => [
                'findSuccessPayloadByOutTradeNoForPaymentReturn',
            ],
            'core/modules/PaymentOperations/PaymentReturn.php' => [
                'findSuccessPayloadByCodeForPaymentReturn',
                'findSuccessPayloadByOutTradeNoForPaymentReturn',
                'findClaimPayloadByCodeForAnonymousClaim',
            ],
            'controllers/PaymentController.php' => [
                'findPaymentStatusByOutTradeNoForCheckoutPolling',
            ],
            'controllers/VoucherClaimController.php' => [
                'findClaimPayloadByCodeForAnonymousClaim',
            ],
            'core/modules/VoucherLifecycle/VoucherClaimService.php' => [
                'findClaimPayloadByCodeForAnonymousClaim',
                'findClaimTokenHashByCode',
                'findOwnerOpenidByCode',
            ],
            'tests/unit/VoucherRepositoryTest.php' => [
                'findSuccessPayloadByCodeForPaymentReturn',
                'findSuccessPayloadByOutTradeNoForPaymentReturn',
                'findClaimPayloadByCodeForAnonymousClaim',
                'findClaimTokenHashByCode',
                'findOwnerOpenidByCode',
                'findPaymentStatusByOutTradeNoForCheckoutPolling',
            ],
            'tests/unit/BuyControllerSecurityContractTest.php' => [
                'findSuccessPayloadByCodeForPaymentReturn',
                'findSuccessPayloadByOutTradeNoForPaymentReturn',
                'findClaimPayloadByCodeForAnonymousClaim',
                'findClaimTokenHashByCode',
                'findOwnerOpenidByCode',
                'findPaymentStatusByOutTradeNoForCheckoutPolling',
            ],
            'tests/unit/BuySuccessPageGateContractTest.php' => [
                'findSuccessPayloadByCodeForPaymentReturn',
                'findSuccessPayloadByOutTradeNoForPaymentReturn',
                'findClaimPayloadByCodeForAnonymousClaim',
            ],
            'tests/unit/VoucherServiceValidationTest.php' => [
                'findClaimTokenHashByCode',
            ],
        ];
        $methods = [
            'findSuccessPayloadByCodeForPaymentReturn',
            'findSuccessPayloadByOutTradeNoForPaymentReturn',
            'findClaimPayloadByCodeForAnonymousClaim',
            'findClaimTokenHashByCode',
            'findOwnerOpenidByCode',
            'findPaymentStatusByOutTradeNoForCheckoutPolling',
        ];
        $violations = [];

        $files = RepoScanPathFilter::phpFiles($root);
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $path = $file->getPathname();
            if (strpos($path, $root . '/vendor/') === 0 || strpos($path, $root . '/tmp/') === 0) {
                continue;
            }
            $relative = substr($path, strlen($root) + 1);
            $source = (string) file_get_contents($path);
            foreach ($methods as $method) {
                if (strpos($source, $method) === false) {
                    continue;
                }
                if ($relative === 'core/modules/VoucherRecords/VoucherRepository.php') {
                    continue;
                }
                if (!in_array($method, $allowed[$relative] ?? [], true)) {
                    $violations[] = $relative . ' calls ' . $method;
                }
            }
        }

        self::assertSame([], $violations);
        self::assertStringContainsString('canRevealAnonymousClaim', (string) file_get_contents($root . '/core/modules/PaymentOperations/PaymentReturn.php'));
        $paymentController = (string) file_get_contents($root . '/controllers/PaymentController.php');
        self::assertStringContainsString('CheckoutWindow::openForStatus($id)', $paymentController);
        self::assertStringContainsString('pollPaymentStatus($orderNumber)', $paymentController);
        self::assertStringContainsString('findPaymentStatusByOutTradeNoForCheckoutPolling($orderNumber)', $paymentController);
        self::assertLessThan(
            strpos($paymentController, 'findPaymentStatusByOutTradeNoForCheckoutPolling($orderNumber)'),
            strpos($paymentController, 'pollPaymentStatus($orderNumber)'),
            'managed 新交付必须在历史 voucher fallback 前返回'
        );
        self::assertStringContainsString('VoucherClaimService::verifyClaimToken', (string) file_get_contents($root . '/controllers/VoucherClaimController.php'));
        $claimController = (string) file_get_contents($root . '/controllers/VoucherClaimController.php');
        self::assertStringContainsString("\$owner === '' || !hash_equals(\$owner, \$openid)", $claimController);
    }
}
