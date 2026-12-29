<?php
/**
 * 卡券领取控制器（OAuth 绑定）
 *
 * 路由：GET /voucher/claim?code=...&token=... → 确认页；POST /voucher/claim → claim()
 *
 * 业务：匿名支付 voucher → 网页微信 OpenID 绑定。取代旧 /app/phone 手机短信绑定。
 * 安全模型：claim_token 由 BuyController 在匿名支付成功页签发并以 hash 入库；
 * 本入口校验 token 通过后把 voucher 与同订单的 wx_submitted_info 写入当前 OAuth openid。
 *
 * 拆分历史：Phase 3 自 VoucherController 拆出（2026-05-20）。
 */

class VoucherClaimController extends Controller
{
    public function claim(array $_params): Response
    {
        if ($this->request->isPost()) {
            if (!CsrfProtection::verify()) {
                CsrfProtection::reportFailure();
                $code = trim((string) ($this->request->post('code') ?? ''));
                $token = trim((string) ($this->request->post('token') ?? ''));
                return $this->claimFailureResponse(
                    '页面验证已过期，请返回领取确认页后重新提交。',
                    403,
                    '领取确认已过期',
                    $code,
                    $token
                );
            }
            return $this->submitClaim();
        }

        $code = trim((string) ($this->request->query('code') ?? ''));
        $token = trim((string) ($this->request->query('token') ?? ''));

        if (!$this->isValidClaimInput($code, $token)) {
            return $this->invalidLinkResponse('链接参数缺失或格式错误，无法完成绑定。', 400);
        }

        // 强制 OAuth：未登录 → 跳微信登录并 return 回本 URL
        $openid = $this->requireAuthRedirect();
        if ($openid instanceof Response) {
            return $openid;
        }

        require_once APP_ROOT . '/core/modules/VoucherLifecycle/VoucherClaimService.php';
        if (!VoucherClaimService::verifyClaimToken($code, $token)) {
            $ownedRecovery = $this->ownedRecoveryResponse($code, (string) $openid);
            if ($ownedRecovery !== null) {
                return $ownedRecovery;
            }
            return $this->invalidLinkResponse('链接已失效，请联系客服核实。', 403);
        }

        return $this->view('pages/voucher/claim', [
            'pageTitle' => '确认绑定凭证 - 微寻宠',
            'noindex' => true,
            'voucherCode' => $code,
            'claimToken' => $token,
            'extraJs' => ['js/pages/voucher-claim.js'],
        ]);
    }

    private function submitClaim(): Response
    {
        $code = trim((string) ($this->request->post('code') ?? ''));
        $token = trim((string) ($this->request->post('token') ?? ''));

        if (!$this->isValidClaimInput($code, $token)) {
            return $this->invalidLinkResponse('链接参数缺失或格式错误，无法完成绑定。', 400);
        }

        $openid = $this->requireAuthRedirect();
        if ($openid instanceof Response) {
            return $openid;
        }

        // 速率限制（IP + openid，避免被刷）
        $claimWindowSeconds = 60;
        if ($this->isRateLimitExceeded('voucher_claim', 20, $claimWindowSeconds)) {
            return $this->claimFailureResponse(
                '请求过于频繁，请稍后返回本页重试。',
                429,
                '操作过于频繁',
                $code,
                $token,
                $this->retryAfterSeconds('voucher_claim', $claimWindowSeconds)
            );
        }

        require_once APP_ROOT . '/core/modules/VoucherLifecycle/VoucherClaimService.php';
        $result = VoucherClaimService::claim($code, $token, (string) $openid);

        if ($result['success']) {
            $ownedRecovery = $this->ownedRecoveryResponse($code, (string) $openid);
            if ($ownedRecovery !== null) {
                return $ownedRecovery;
            }
            return $this->redirect('/app/voucher?code=' . urlencode($code));
        }

        $reasonMap = [
            VoucherClaimService::REASON_VOUCHER_NOT_FOUND => ['凭证不存在或链接已失效。', 404],
            VoucherClaimService::REASON_TOKEN_MISMATCH    => ['链接已失效，请联系客服核实。', 403],
            VoucherClaimService::REASON_NOT_PENDING       => ['凭证已失效或不可领取，请联系客服核实。', 403],
            VoucherClaimService::REASON_OWNED_BY_OTHER    => ['该凭证已被其他微信账号领取，如有疑问请联系客服。', 409],
            VoucherClaimService::REASON_DB_ERROR          => ['系统繁忙，请稍后重试。', 500],
            VoucherClaimService::REASON_INVALID_PARAMS    => ['链接参数缺失或格式错误，无法完成绑定。', 400],
        ];
        [$msg, $status] = $reasonMap[$result['reason']] ?? ['绑定失败，请稍后重试。', 400];

        return $this->claimFailureResponse($msg, $status, '绑定失败', $code, $token);
    }

    private function isValidClaimInput(string $code, string $token): bool
    {
        return $code !== '' && $token !== '' && VoucherService::validateCodeFormat($code);
    }

    private function ownedRecoveryResponse(string $code, string $openid): ?Response
    {
        $voucher = (new VoucherRepository())->findClaimPayloadByCodeForAnonymousClaim($code);
        $owner = is_array($voucher) ? (string) ($voucher['user_openid'] ?? '') : '';
        if ($owner === '' || !hash_equals($owner, $openid)) {
            return null;
        }

        $orderNumber = (string) ($voucher['out_trade_no'] ?? '');
        if ($orderNumber !== '' && (new OrderRepository())->findDetailByOrderNumberAndOpenid($orderNumber, $openid) !== null) {
            return $this->redirect('/app/order?n=' . urlencode($orderNumber));
        }

        if ((string) ($voucher['status'] ?? '') === VoucherStatus::PENDING) {
            return $this->redirect('/app/voucher?code=' . urlencode($code));
        }

        return $this->redirect('/app/orders');
    }

    private function invalidLinkResponse(string $message, int $status): Response
    {
        return $this->claimFailureResponse($message, $status, '链接无效');
    }

    private function retryAfterSeconds(string $key, int $window): int
    {
        $wait = RateLimiter::retryAfterSeconds($key . '_' . $this->request->ip(), $window);
        $openid = $this->getOpenId();
        if ($openid !== null) {
            $wait = max($wait, RateLimiter::retryAfterSeconds($key . '_uid_' . md5($openid), $window));
        }
        return $wait;
    }

    private function claimFailureResponse(
        string $message,
        int $status,
        string $title,
        string $code = '',
        string $token = '',
        int $retryAfterSeconds = 0
    ): Response {
        $retryUrl = '';
        if ($this->isValidClaimInput($code, $token)) {
            $retryUrl = '/app/voucher/claim?code=' . rawurlencode($code) . '&token=' . rawurlencode($token);
        }

        return $this->view('pages/voucher/claim-error', [
            'pageTitle' => $title . ' - 微寻宠',
            'noindex' => true,
            'statusCode' => $status,
            'errorTitle' => $title,
            'errorMessage' => $message,
            'retryUrl' => $retryUrl,
            'retryAfterSeconds' => $retryAfterSeconds,
            'extraJs' => ['js/pages/voucher-claim.js'],
        ])->status($status);
    }
}
