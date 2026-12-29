<?php
/**
 * 卡券退款控制器（待使用全额退款）
 *
 * 路由：ANY /voucher/refund → request()
 *   - GET  渲染退款页 + 历史申请列表
 *   - POST 提交退款申请（仅全额；部分退款走 /after-sales/apply）
 *
 * 拆分历史：Phase 3 自 VoucherController 拆出（2026-05-20）。
 *           Router 入口方法名从 refundRequest → request（去除 controller 名冗余）。
 */

require_once APP_ROOT . '/core/controller/VoucherControllerTrait.php';
require_once APP_ROOT . '/core/modules/VoucherRefundIntake/VoucherRefundIntake.php';

class VoucherRefundController extends Controller
{
    use VoucherControllerTrait;

    public function request(array $_params): Response
    {
        $identity = $this->getUserIdentity();
        if (!$this->hasIdentity($identity)) {
            if ($this->request->isPost()) {
                $returnUrl = '/app/voucher/refund';
                $voucherCode = trim((string) InputFilter::post('voucher_code'));
                if (VoucherService::validateCodeFormat($voucherCode)) {
                    $returnUrl .= '?voucher_code=' . rawurlencode($voucherCode);
                }
                return $this->authRequiredResponse($returnUrl, true);
            }
            return $this->redirectToLogin('/app/voucher/refund');
        }

        $db = Database::getInstance();

        if ($this->request->isPost()) {
            CsrfProtection::verifyOrDie('CSRF验证失败，请刷新页面重试', true);
            return $this->handleRefundPost($db, $identity);
        }

        return $this->showRefundPage($db, $identity);
    }

    private function handleRefundPost(Database $db, array $identity): Response
    {
        [$openid, $_phone] = $identity;

        if ($r = $this->rateLimit('voucher_refund', 5, ConfigLoader::getTimeout('rate_limit.voucher_refund', 60))) { return $r; }

        $voucherCode = InputFilter::post('voucher_code');
        $refundReason = InputFilter::post('refund_reason');
        $refundTypeRaw = (string) InputFilter::post('refund_type', 'full');

        $result = (new VoucherRefundIntake($db))->submitFullRefund(
            $voucherCode,
            (string) ($openid ?? ''),
            (string) ($identity[1] ?? ''),
            (string) $refundReason,
            $refundTypeRaw
        );

        if ($result->isAccepted()) {
            Logger::channel('voucher')->info('[VoucherRefundController::request] Refund request created: code=' . LogSanitizer::voucherCode($voucherCode) . ', openid=' . LogSanitizer::openid($openid) . ', type=full, amount=full');

            return $this->json([
                'success' => true,
                'message' => '退款申请已提交，请等待管理员审核（通常1-3个工作日）',
            ]);
        }

        $message = $result->publicMessage() ?? '操作失败，请稍后重试';
        if ($result->outcome() === VoucherRefundIntakeResult::INVALID_INPUT) {
            return $this->json(['success' => false, 'message' => $message]);
        }
        $status = $result->outcome() === VoucherRefundIntakeResult::UNAVAILABLE
            ? 503
            : 409;
        Logger::channel('voucher')->warning(
            '[VoucherRefundController::request] refund request rejected outcome=' . $result->outcome()
        );

        return $this->json([
            'success' => false,
            'message' => $message,
        ], $status);
    }

    private function showRefundPage(Database $db, array $identity): Response
    {
        [$openid, $phone] = $identity;
        $voucherRepo = new VoucherRepository($db);
        $refundRepo = new RefundRequestRepository($db);

        $voucherCode = $this->request->query('voucher_code', '');
        $voucher = null;
        $refundRequest = null;
        $canSubmit = false;
        $refundBlocked = false;
        $refundUnavailableMessage = '';

        if ($voucherCode && !VoucherService::validateCodeFormat($voucherCode)) {
            $voucherCode = '';
        }

        if ($voucherCode) {
            $voucher = $voucherRepo->findByCodeForRefundSubject($voucherCode, (string) ($openid ?? ''), (string) ($phone ?? ''));

            if ($voucher) {
                $refundRequest = $refundRepo->findLatestByVoucherId((int) $voucher['id']);
                $blockingRefund = $refundRepo->findBlockingByVoucherId((int) $voucher['id']);
                $refundBlocked = $blockingRefund !== null;
                if ($blockingRefund !== null) {
                    $refundRequest = $blockingRefund;
                }
                try {
                    VoucherService::assertPending($voucher, '申请退款');
                    $canSubmit = !$refundBlocked;
                } catch (Exception $e) {
                    $refundUnavailableMessage = $e->getMessage();
                }
            }
        }

        if ($openid) {
            $myRequests = $refundRepo->listRecentByOpenid((string) $openid, 10);
        } else {
            $myRequests = $refundRepo->listRecentByPhone((string) $phone, 10);
        }

        return $this->view('pages/voucher/refund', [
            'pageTitle' => '申请退款 - 微寻宠',
            'noindex' => true,
            'voucherCode' => $voucherCode,
            'voucher' => $voucher,
            'refundRequest' => $refundRequest,
            'canSubmit' => $canSubmit,
            'refundBlocked' => $refundBlocked,
            'refundUnavailableMessage' => $refundUnavailableMessage,
            'myRequests' => $myRequests,
            'planNames' => array_map(
                static function (array $plan): string {
                    return (string) ($plan['name_short'] ?? $plan['name'] ?? '');
                },
                ConfigLoader::getPlans()
            ),
            'extraJs' => ['js/components/textarea-counter.js', 'js/pages/voucher-refund.js']
        ]);
    }

}
