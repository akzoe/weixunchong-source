<?php

declare(strict_types=1);

require_once __DIR__ . '/../OrderRecords/AftersalesState.php';
require_once __DIR__ . '/../OrderRecords/OrderState.php';
require_once __DIR__ . '/../VoucherRecords/VoucherStatus.php';
require_once __DIR__ . '/../VoucherLifecycle/VoucherService.php';
require_once __DIR__ . '/../OrderRecords/OrderRepository.php';
require_once __DIR__ . '/../VoucherRecords/VoucherRepository.php';
require_once __DIR__ . '/../OrderRecords/OrderTimeline.php';

final class AccountActionProjection
{
    private const VOUCHER_REFUND_REVIEW = 'VOUCHER_REFUND_REVIEW';
    private const VOUCHER_REFUNDING = 'VOUCHER_REFUNDING';
    private const VOUCHER_REFUNDED = 'VOUCHER_REFUNDED';
    private const VOUCHER_REFUND_FAILED = 'VOUCHER_REFUND_FAILED';

    /**
     * @return array{
     *   summary: array{orders_total:int,todo_total:int,pending_vouchers:int,refund_total:int,service_total:int},
     *   counts: array{pending_pay:int,pending_use:int,aftersales:int,voucher_refund:int},
     *   primary_action: array{key:string,label:string,url:string,description:string,priority:int},
     *   voucher_states: array<int,array{code:string,state:string,msg:string,is_refund:bool,is_pending_use:bool}>
     * }
     */
    public static function buildForOpenid(string $openid, ?int $now = null): array
    {
        if ($openid === '') {
            return self::buildForRows([], [], $now);
        }

        $orders = (new OrderRepository())->findAccountProjectionRowsByOpenid($openid);
        $voucherRows = (new VoucherRepository())->findAccountProjectionRowsByOpenid($openid);

        return self::buildForRows($orders, $voucherRows, $now);
    }

    /**
     * @param array<int,array<string,mixed>> $orders
     * @param array<int,array<string,mixed>> $voucherRows
     * @return array{
     *   summary: array{orders_total:int,todo_total:int,pending_vouchers:int,refund_total:int,service_total:int},
     *   counts: array{pending_pay:int,pending_use:int,aftersales:int,voucher_refund:int},
     *   primary_action: array{key:string,label:string,url:string,description:string,priority:int},
     *   voucher_states: array<int,array{code:string,state:string,msg:string,is_refund:bool,is_pending_use:bool}>
     * }
     */
    public static function buildForRows(array $orders, array $voucherRows, ?int $now = null): array
    {
        $now = $now ?? time();
        $counts = [
            'pending_pay' => 0,
            'pending_use' => 0,
            'aftersales' => 0,
            'voucher_refund' => 0,
        ];

        $todoOrderTotal = 0;
        $hasNewClue = false;
        $generationFailed = false;
        foreach ($orders as $order) {
            $normalized = self::normalizeOrderSnapshot($order, $now);
            $isPendingPay = $normalized['order_state'] === OrderState::PENDINGPAY;
            $isAftersales = self::hasOpenAftersales($order);
            $hasNewClue = $hasNewClue || !empty($order['has_new_clue']);
            $generationFailed = $generationFailed || !empty($order['generation_failed']);
            if ($isPendingPay) {
                $counts['pending_pay']++;
            }
            if ($isAftersales) {
                $counts['aftersales']++;
            }
            if (self::needsAttention($order, $isPendingPay)) {
                $todoOrderTotal++;
            }
        }

        $voucherStates = [];
        foreach ($voucherRows as $row) {
            $voucher = self::projectVoucherState($row, $now);
            $voucherStates[] = $voucher;
            if ($voucher['is_refund']) {
                $counts['voucher_refund']++;
            } elseif ($voucher['is_pending_use']) {
                $counts['pending_use']++;
            }
        }

        // Prevent integer overflow by capping at PHP_INT_MAX
        $todoTotal = min($todoOrderTotal + $counts['pending_use'], PHP_INT_MAX);
        $ordersCount = count($orders);
        $serviceTotal = min($ordersCount + $counts['pending_use'] + $counts['voucher_refund'], PHP_INT_MAX);
        $summary = [
            'orders_total' => $ordersCount,
            'todo_total' => $todoTotal,
            'pending_vouchers' => $counts['pending_use'],
            'refund_total' => $counts['voucher_refund'],
            'service_total' => $serviceTotal,
        ];

        return [
            'summary' => $summary,
            'counts' => $counts,
            'primary_action' => self::primaryAction($counts, $hasNewClue, $generationFailed),
            'voucher_states' => $voucherStates,
        ];
    }

    /** @param array<string,mixed> $row */
    public static function isTodoOrder(array $row, ?int $now = null): bool
    {
        $normalized = self::normalizeOrderSnapshot($row, $now);
        return self::needsAttention($row, $normalized['order_state'] === OrderState::PENDINGPAY);
    }

    private static function needsAttention(array $row, bool $isPendingPay): bool
    {
        return $isPendingPay || self::hasOpenAftersales($row) || !empty($row['has_new_clue']) || !empty($row['generation_failed']);
    }

    private static function hasOpenAftersales(array $row): bool
    {
        return in_array((string)($row['aftersales_state'] ?? ''), [AftersalesState::APPLIED, AftersalesState::IN_PROCESS], true);
    }

    /** @param array<string,mixed> $row @return array{order_state:string,order_msg:string,pay_time_stamp:int} */
    public static function normalizeOrderSnapshot(array $row, ?int $now = null): array
    {
        if (($row['source_type'] ?? '') === 'material') {
            return [
                'order_state' => (string) $row['order_state'],
                'order_msg' => (string) $row['order_msg'],
                'pay_time_stamp' => (int) $row['pay_time_stamp'],
            ];
        }
        $snapshot = OrderTimeline::snapshot($row, $now);
        return [
            'order_state' => $snapshot['order_state'],
            'order_msg' => self::orderStateMessage($snapshot['order_state']),
            'pay_time_stamp' => $snapshot['pay_time_stamp'],
        ];
    }

    /** @param array<string,mixed> $row @return array{code:string,state:string,msg:string,is_refund:bool,is_pending_use:bool} */
    public static function projectVoucherState(array $row, ?int $now = null): array
    {
        $voucherStatus = (string)($row['status'] ?? VoucherStatus::PENDING);
        $refundStatus = (string)($row['refund_status'] ?? '');

        if ($voucherStatus === VoucherStatus::REFUNDED || $refundStatus === 'completed') {
            $state = self::VOUCHER_REFUNDED;
            $msg = '已退款';
        } elseif ($refundStatus === 'failed') {
            $state = self::VOUCHER_REFUND_FAILED;
            $msg = '退款失败，需人工核对';
        } elseif ($voucherStatus === VoucherStatus::REFUNDING || in_array($refundStatus, ['approved', 'refunding'], true)) {
            $state = self::VOUCHER_REFUNDING;
            $msg = '退款处理中';
        } elseif ($refundStatus === 'pending') {
            $state = self::VOUCHER_REFUND_REVIEW;
            $msg = '退款审核中';
        } elseif ($voucherStatus === VoucherStatus::USED) {
            $state = 'VOUCHER_USED';
            $msg = '已使用';
        } elseif (VoucherService::pendingBlockReason($row, $now) === VoucherService::PENDING_BLOCK_EXPIRED) {
            $state = 'VOUCHER_EXPIRED';
            $msg = '已过期';
        } else {
            $state = OrderState::PENDINGUSE;
            $msg = '待使用';
        }

        $voucherCode = (string)($row['voucher_code'] ?? '');
        // Prevent display issues with extremely long codes
        if (strlen($voucherCode) > 100) {
            $voucherCode = substr($voucherCode, 0, 100);
        }

        return [
            'code' => $voucherCode,
            'state' => $state,
            'msg' => $msg,
            'is_refund' => $state !== OrderState::PENDINGUSE
                && !in_array($state, ['VOUCHER_USED', 'VOUCHER_EXPIRED'], true),
            'is_pending_use' => $state === OrderState::PENDINGUSE,
        ];
    }

    /** @param array{pending_pay:int,pending_use:int,aftersales:int,voucher_refund:int} $counts @return array{key:string,label:string,url:string,description:string,priority:int} */
    private static function primaryAction(array $counts, bool $hasNewClue, bool $generationFailed): array
    {
        if ($counts['pending_pay'] > 0) {
            return self::action('continue_payment', '继续支付', '/app/orders?status=todo', '还有待付款订单，请先完成支付。', 10);
        }
        if ($hasNewClue) {
            return self::action('view_clues', '查看新线索', '/app/orders?status=todo', '有人留下了寻宠线索，请打开订单查看。', 15);
        }
        if ($generationFailed) {
            return self::action('view_failed_materials', '查看生成失败的素材', '/app/orders?status=todo', '请打开订单查看生成进度和处理方式。', 16);
        }
        if ($counts['pending_use'] > 0) {
            return self::action('fill_voucher', '处理待使用凭证', '/app/orders?status=pending_use', '待使用凭证可申请全额退款。', 20);
        }
        if ($counts['aftersales'] > 0 || $counts['voucher_refund'] > 0) {
            return self::action('view_aftersales', '查看售后与退款', '/app/orders?status=aftersales', '查看售后或退款处理进度。', 30);
        }
        return self::action('no_todo', '制作寻宠启事', '/app/', '当前没有待处理的订单或凭证。', 40);
    }

    /** @return array{key:string,label:string,url:string,description:string,priority:int} */
    private static function action(string $key, string $label, string $url, string $description, int $priority): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'url' => $url,
            'description' => $description,
            'priority' => $priority,
        ];
    }

    private static function orderStateMessage(string $state): string
    {
        $stateMessages = [
            OrderState::PENDINGPAY => '待付款',
            OrderState::CANCELED => '已关闭',
            OrderState::USING => '生效中',
            OrderState::FINISHED => '已完成',
        ];
        return $stateMessages[$state] ?? '处理中';
    }

    private function __construct()
    {
    }
}
