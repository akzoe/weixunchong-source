<?php

declare(strict_types=1);

require_once __DIR__ . '/../OrderRecords/OrderRepository.php';
require_once __DIR__ . '/../OrderRecords/OrderState.php';
require_once __DIR__ . '/../OrderRecords/AftersalesState.php';
require_once __DIR__ . '/../AccountActions/AccountActionProjection.php';
require_once __DIR__ . '/../PetMaterialDelivery/PetMaterialDelivery.php';

/** Subject-bound, cursor-paginated order and voucher workspace. */
final class OrderListProjection
{
    private const PAGE_SIZE = 20;

    /** 单轴 ?status= 合法值：四 tab + 深链细分。未知值不得静默当 all 却留在 URL 上。 */
    public const ACCEPTED_STATUSES = ['all', 'todo', 'pending_pay', 'in_use', 'finished', 'pending_use', 'aftersales'];

    private OrderRepository $orders;

    /** 托管交付行读取；为 null 时订单卡只渲染服务期主状态。 */
    private ?PetMaterialDelivery $deliveries;

    public function __construct(?OrderRepository $orders = null, ?PetMaterialDelivery $deliveries = null)
    {
        $this->orders = $orders ?? new OrderRepository();
        $this->deliveries = $deliveries;
    }

    public function ownerCanOpenDetail(string $openid, string $orderNumber): bool
    {
        return $this->orders->findDetailByOrderNumberAndOpenid($orderNumber, $openid) !== null;
    }

    /**
     * @return array{
     *   orders:array<int,array<string,mixed>>,
     *   active_status:string,
     *   pagination:array{has_next:bool,next_url:string,has_prev:bool,prev_url:string,page:int}
     * }
     */
    public function pageForOpenid(string $openid, string $requestedStatus, $cursor, ?int $now = null): array
    {
        $status = self::normalizeStatus($requestedStatus);
        $cursorValues = self::decodeCursor(is_string($cursor) ? $cursor : '');
        // #409：游标只定位翻页位置；生命周期判定（待支付/使用中/已完成/已取消）
        // 一律以本次请求时刻重算，不得被 cursor 内嵌历史时刻冻结。
        $asOf = $now ?? time();
        if ($openid === '') {
            return $this->page([], $status, null, false, $openid);
        }

        $orders = [];
        $lastScanned = null;
        $lastRendered = null;
        while (true) {
            $rows = $this->orders->findListPageByOpenid($openid, self::PAGE_SIZE + 1, $cursorValues);
            foreach ($rows as $row) {
                $lastScanned = self::cursorFromRow($row);
                $order = $this->project($row, $asOf);
                if (!$this->matches($order, $status, $asOf)) {
                    continue;
                }
                if (count($orders) === self::PAGE_SIZE) {
                    // Keep the cursor on the final rendered item. The first later
                    // matching row is only lookahead, so the next page cannot skip it.
                    return $this->page($orders, $status, $lastRendered, true, $openid);
                }
                $orders[] = $order;
                $lastRendered = $lastScanned;
            }
            if (count($rows) <= self::PAGE_SIZE) {
                return $this->page($orders, $status, $lastRendered, false, $openid);
            }
            if ($lastScanned === null) {
                return $this->page([], $status, null, false, $openid);
            }
            $cursorValues = $lastScanned;
        }
    }

    /** @param array<int,array<string,mixed>> $orders */
    private function page(array $orders, string $status, ?array $next, bool $hasNext, string $openid = ''): array
    {
        return [
            'orders' => $this->attachDeliveryStatusLabels($orders, $openid),
            'active_status' => $status,
            'pagination' => [
                'has_next' => $hasNext && $next !== null,
                'next_url' => $hasNext && $next !== null ? self::url($status, self::encodeCursor($next)) : '',
                'has_prev' => false,
                'prev_url' => '',
                'page' => 1,
            ],
        ];
    }

    /**
     * #476：托管订单卡在服务期主状态之外附真实交付行的次级状态文案。
     * 仅展示投影，不参与筛选语义；交付读取失败时订单列表照常渲染。
     *
     * @param array<int,array<string,mixed>> $orders
     * @return array<int,array<string,mixed>>
     */
    private function attachDeliveryStatusLabels(array $orders, string $openid): array
    {
        if ($openid === '' || $orders === [] || $this->deliveries === null) {
            return $orders;
        }
        $numbers = [];
        foreach ($orders as $order) {
            if (!empty($order['is_voucher'])) {
                continue;
            }
            $number = trim((string) ($order['order_number'] ?? ''));
            if ($number !== '') {
                $numbers[$number] = true;
            }
        }
        if ($numbers === []) {
            return $orders;
        }
        try {
            $labels = $this->deliveries->ownedDeliveryStatusLabels($openid, array_keys($numbers));
        } catch (Throwable $e) {
            Logger::channel('default')->warning('[OrderListProjection] delivery status lookup failed: ' . $e->getMessage());
            return $orders;
        }
        foreach ($orders as &$order) {
            $number = trim((string) ($order['order_number'] ?? ''));
            if (isset($labels[$number])) {
                $order['delivery_status_label'] = $labels[$number];
            }
        }
        unset($order);
        return $orders;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function project(array $row, ?int $now): array
    {
        if (($row['source_type'] ?? '') === 'material') {
            $row['is_voucher'] = false;
            return $row;
        }

        if (($row['source_type'] ?? '') === 'voucher') {
            $voucher = AccountActionProjection::projectVoucherState([
                'status' => $row['voucher_status'] ?? '',
                'refund_status' => $row['refund_status'] ?? '',
                'expire_time' => $row['expire_time'] ?? null,
            ], $now);
            return [
                'order_number' => (string) ($row['voucher_code'] ?? ''),
                'order_state' => $voucher['state'],
                'order_msg' => $voucher['msg'],
                'submit_time' => (string) ($row['sort_time'] ?? ''),
                'pay_time_stamp' => 0,
                'vip_days' => 0,
                'pay_plan' => (float) ($row['pay_plan'] ?? 0),
                'pay_name' => '',
                'pay_petname' => (string) ($row['plan_type'] ?? ''),
                'trade_state' => 'paid',
                'aftersales_state' => AftersalesState::LEGACY_NOT_APPLIED_CN,
                'is_voucher' => true,
                'voucher_code' => (string) ($row['voucher_code'] ?? ''),
                'source_type' => 'voucher',
                'sort_time' => (string) ($row['sort_time'] ?? ''),
                'sort_id' => (int) ($row['sort_id'] ?? 0),
            ];
        }

        $normalized = AccountActionProjection::normalizeOrderSnapshot($row, $now);
        $row['order_state'] = $normalized['order_state'];
        $row['order_msg'] = $normalized['order_msg'];
        $row['pay_time_stamp'] = $normalized['pay_time_stamp'];
        $row['is_voucher'] = false;
        $row['source_type'] = 'order';
        return $row;
    }

    /** @param array<string,mixed> $order */
    private function matches(array $order, string $status, int $now): bool
    {
        if ($status === 'all') {
            return true;
        }
        if (!empty($order['is_voucher'])) {
            $state = (string) $order['order_state'];
            $refund = in_array($state, [
                'VOUCHER_REFUND_REVIEW', 'VOUCHER_REFUNDING', 'VOUCHER_REFUNDED', 'VOUCHER_REFUND_FAILED',
            ], true);
            if ($status === 'pending_use' || $status === 'todo') {
                return !$refund && $state === 'PENDINGUSE';
            }
            if ($status === 'aftersales') {
                return $refund;
            }
            return $status === 'finished' && in_array($state, ['VOUCHER_USED', 'VOUCHER_EXPIRED'], true);
        }
        if ($status === 'todo') {
            return AccountActionProjection::isTodoOrder($order, $now);
        }
        if ($status === 'aftersales') {
            return AftersalesState::isApplied($order['aftersales_state'] ?? null);
        }
        $states = [
            'pending_pay' => OrderState::PENDINGPAY,
            'in_use' => OrderState::USING,
            'finished' => OrderState::FINISHED,
        ];
        return isset($states[$status]) && (string) $order['order_state'] === $states[$status];
    }

    public static function acceptsStatus(string $status): bool
    {
        return in_array($status, self::ACCEPTED_STATUSES, true);
    }

    private static function normalizeStatus(string $status): string
    {
        return self::acceptsStatus($status) ? $status : 'all';
    }

    /** @return array{sort_time:string,source_type:string,sort_id:int}|null */
    private static function decodeCursor(string $cursor): ?array
    {
        if ($cursor === '' || preg_match('/^[A-Za-z0-9_-]{1,180}$/', $cursor) !== 1) {
            return null;
        }
        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
        $value = $raw === false ? null : json_decode($raw, true);
        if (!is_array($value) || !isset($value['t'], $value['s'], $value['i'])
            || !is_string($value['t']) || !in_array($value['s'], ['order', 'voucher', 'material'], true)
            || !is_int($value['i']) || $value['i'] < 1) {
            return null;
        }
        return ['sort_time' => $value['t'], 'source_type' => $value['s'], 'sort_id' => $value['i']];
    }

    /** @param array<string,mixed> $row @return array{sort_time:string,source_type:string,sort_id:int} */
    private static function cursorFromRow(array $row): array
    {
        return [
            'sort_time' => (string) ($row['sort_time'] ?? $row['submit_time'] ?? ''),
            'source_type' => (string) ($row['source_type'] ?? 'order'),
            'sort_id' => max(1, (int) ($row['sort_id'] ?? 0)),
        ];
    }

    /** @param array{sort_time:string,source_type:string,sort_id:int} $cursor */
    private static function encodeCursor(array $cursor): string
    {
        return rtrim(strtr(base64_encode((string) json_encode([
            't' => $cursor['sort_time'], 's' => $cursor['source_type'], 'i' => $cursor['sort_id'],
        ])), '+/', '-_'), '=');
    }

    private static function url(string $status, string $cursor): string
    {
        return '/app/orders?status=' . rawurlencode($status) . '&cursor=' . rawurlencode($cursor);
    }
}
