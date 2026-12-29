<?php

declare(strict_types=1);

final class ServerErrorRecovery
{
    /**
     * @return array{retry:bool,url:string,label:string,hint:string}
     */
    public static function forRequest(string $method, string $requestUri): array
    {
        $method = strtoupper($method);
        $requestUri = self::safeRequestUri($requestUri);
        if (in_array($method, ['GET', 'HEAD'], true)) {
            return [
                'retry' => true,
                'url' => $requestUri,
                'label' => '再试一次',
                'hint' => '请稍等片刻再试一次；如果问题持续出现，可联系客服处理。',
            ];
        }

        foreach (self::postRoutes() as $pattern => $recovery) {
            if (preg_match($pattern, $requestUri) === 1) {
                return $recovery;
            }
        }

        return self::postRecovery(
            '/app/',
            '返回首页，重新进入',
            '无法确认刚才提交到了哪一步。'
        );
    }

    private static function safeRequestUri(string $requestUri): string
    {
        return preg_match('#^/app(?:/|$|\?)#', $requestUri) === 1 ? $requestUri : '/app/';
    }

    /** @return array<string,array{retry:bool,url:string,label:string,hint:string}> */
    private static function postRoutes(): array
    {
        return [
            '#^/app/user/(?:logout|delete)(?:[/?]|$)#' => self::postRecovery('/app/user', '返回我的', '请返回「我的」确认当前账户状态。'),
            '#^/app/user/materials(?:[/?]|$)#' => self::postRecovery('/app/user/materials', '返回我的物料', '请返回「我的物料」确认刚才是否已经生效。'),
            '#^/app/(?:buy(?:/claim-token)?|payment/(?:checkout|checkout/restart|checkout/abort-attempt))(?:[/?]|$)#' => self::postRecovery('/app/orders?status=todo', '返回待处理订单', '请从待处理订单重新进入支付；支付结果仍以支付平台异步通知为准。'),
            '#^/app/order/sync(?:[/?]|$)#' => self::postRecovery('/app/orders', '返回订单列表', '请返回订单列表查看最新状态。'),
            '#^/app/(?:aftersales|voucher/refund|delivery/aftersales)(?:[/?]|$)#' => self::postRecovery('/app/orders?status=aftersales', '查看售后与退款', '请先查看售后或退款状态，再决定是否重新提交。'),
            '#^/app/delivery/public/[a-f0-9]{32}/clue(?:[/?]|$)#' => self::postRecovery('/app/', '从原公开链接重新打开', '留言是否成功无法在这里确认。请用原来的公开页链接重新打开后再查看。'),
            '#^/app/voucher(?:[/?]|$)#' => self::postRecovery('/app/orders?status=pending_use', '返回待使用凭证', '请从待使用凭证重新进入。'),
            '#^/app/login(?:[/?]|$)#' => self::postRecovery('/app/login', '返回登录页', '请返回登录页重新确认当前登录状态。'),
        ];
    }

    /** @return array{retry:bool,url:string,label:string,hint:string} */
    private static function postRecovery(string $url, string $label, string $hint): array
    {
        return [
            'retry' => false,
            'url' => $url,
            'label' => $label,
            'hint' => $hint,
        ];
    }

    private function __construct()
    {
    }
}
