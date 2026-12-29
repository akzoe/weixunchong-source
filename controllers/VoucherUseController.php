<?php
/**
 * 待使用凭证页（退款入口）。卡券发布已删除，此页不再核销。
 *
 * 路由：
 *   GET  /voucher                        → use()
 *   GET  /voucher/{code}                 → use()
 */

require_once APP_ROOT . '/core/controller/VoucherControllerTrait.php';

class VoucherUseController extends Controller
{
    use VoucherControllerTrait;

    public function use(array $params): Response
    {
        $pathCode = trim((string) ($params['code'] ?? ''));
        $queryCode = trim((string) ($this->request->query('code') ?? ''));
        $code = $pathCode !== '' ? $pathCode : $queryCode;

        if ($code === '') {
            return $this->redirect('/app/orders?status=pending_use');
        }
        if (!VoucherService::validateCodeFormat($code)) {
            return $this->entryErrorResponse(true);
        }

        $identity = $this->getUserIdentity();
        if (!$this->hasIdentity($identity)) {
            return $this->redirect(
                '/app/login?return=' . rawurlencode('/app/voucher/refund?voucher_code=' . $code)
            );
        }

        [$openid, $phone] = $identity;
        $voucher = VoucherService::getByCode((string) $code, $openid ?: null, $phone ?: null);

        if (!$voucher) {
            return $this->errorPage(404, '没找到这张凭证', '可能不属于当前账号，或链接有误。可在「我的订单」查看你的凭证。');
        }
        $pendingBlock = VoucherService::pendingBlockReason($voucher->toArray());
        if ($pendingBlock !== null) {
            return $this->voucherUnavailableResponse($pendingBlock);
        }

        return $this->redirect('/app/voucher/refund?voucher_code=' . rawurlencode($code));
    }

    private function voucherUnavailableResponse(string $reason): Response
    {
        $presentations = [
            VoucherService::PENDING_BLOCK_USED => [
                'title' => '凭证已经使用',
                'description' => '该凭证已用于发布寻宠信息，可在订单中查看进度。',
                'action_url' => '/app/orders?status=in_use',
                'action_label' => '查看进行中订单',
            ],
            VoucherService::PENDING_BLOCK_REFUNDING => [
                'title' => '凭证正在退款',
                'description' => '退款正在处理中，请勿重复使用或再次申请。',
                'action_url' => '/app/orders?status=aftersales',
                'action_label' => '查看退款与人工处理',
            ],
            VoucherService::PENDING_BLOCK_REFUNDED => [
                'title' => '凭证已经退款',
                'description' => '该凭证已失效，可在退款与人工处理里查看记录。',
                'action_url' => '/app/orders?status=aftersales',
                'action_label' => '查看退款与人工处理',
            ],
            VoucherService::PENDING_BLOCK_EXPIRED => [
                'title' => '凭证已经过期',
                'description' => '过期未用的凭证由客服核对付款和退款记录。请保留凭证码，核对期间无需重复申请。',
                'action_url' => '/app/user#account-menu-support',
                'action_label' => '联系客户支持',
            ],
        ];
        $presentation = $presentations[$reason] ?? [
            'title' => '凭证暂时无法使用',
            'description' => '请从我的订单重新选择凭证。',
            'action_url' => '/app/orders',
            'action_label' => '查看我的订单',
        ];

        return $this->view('pages/voucher/entry-error', [
            'pageTitle' => $presentation['title'] . ' - 微寻宠',
            'noindex' => true,
            'entryTitle' => $presentation['title'],
            'entryDescription' => $presentation['description'],
            'entryActionUrl' => $presentation['action_url'],
            'entryActionLabel' => $presentation['action_label'],
        ])->status(403);
    }

    private function entryErrorResponse(bool $invalid): Response
    {
        return $this->view('pages/voucher/entry-error', [
            'pageTitle' => ($invalid ? '凭证码无效' : '选择凭证') . ' - 微寻宠',
            'noindex' => true,
            'entryTitle' => $invalid ? '链接里的凭证码格式不正确' : '请先打开一张待使用凭证',
            'entryDescription' => $invalid
                ? '链接可能复制不完整。请从我的订单重新打开对应凭证。'
                : '这个链接缺少凭证码。请到“我的订单”选择待使用的凭证。',
        ])->status($invalid ? 400 : 200);
    }
}
