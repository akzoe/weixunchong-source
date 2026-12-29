<?php

declare(strict_types=1);

require_once __DIR__ . '/OrderState.php';
require_once __DIR__ . '/../../ConfigLoader.php';

final class OrderTimeline
{
    public static function benefitDays(int $days): int
    {
        return max(1, min(365, $days));
    }

    /**
     * @param array<string,mixed> $row
     * @return array{order_state:string,pay_time_stamp:int}
     */
    public static function snapshot(array $row, ?int $now = null): array
    {
        $now = $now ?? time();
        $paidAt = self::resolveEffectivePayTimestamp($row);
        if ($paidAt > 0) {
            $days = self::benefitDays((int) ($row['vip_days'] ?? 3));
            $state = ($now - $paidAt) < ($days * 86400) ? OrderState::USING : OrderState::FINISHED;
        } else {
            $state = self::canResumeUnpaidOrder($row, $now) ? OrderState::PENDINGPAY : OrderState::CANCELED;
        }
        return ['order_state' => $state, 'pay_time_stamp' => $paidAt];
    }

    /**
     * 「还能不能付」唯一判定源（#409）：订单列表/详情/续付 resolve 共用。
     *
     * 判定规则：未支付 + 存储态未关闭 + 有创建时间 + 在续付窗口内。
     * 窗口取自 payment.order_resume_window，禁止调用方另写秒数或
     * 用翻页游标时间冻结判定。
     *
     * @param array<string,mixed> $row
     */
    public static function isResumePayable(array $row, ?int $now = null): bool
    {
        return self::resolveEffectivePayTimestamp($row) <= 0
            && self::canResumeUnpaidOrder($row, $now ?? time());
    }

    /**
     * 从订单行解析有效支付时间戳（唯一真相源）
     *
     * @param array<string,mixed> $row
     */
    public static function resolveEffectivePayTimestamp(array $row): int
    {
        $payTimeStamp = isset($row['pay_time_stamp']) ? (int)$row['pay_time_stamp'] : 0;
        if ($payTimeStamp > 0) {
            return $payTimeStamp;
        }

        $tradeState = strtoupper(trim((string)($row['trade_state'] ?? '')));
        if ($tradeState !== 'SUCCESS') {
            return 0;
        }

        $createdTs = self::resolveCreatedTimestamp($row);
        return $createdTs > 0 ? $createdTs : 0;
    }

    /**
     * 从订单行解析创建时间戳（唯一真相源）
     *
     * @param array<string,mixed> $row
     */
    private static function resolveCreatedTimestamp(array $row): int
    {
        $createdTs = !empty($row['submit_time']) ? strtotime((string)$row['submit_time']) : 0;
        if ($createdTs === false || $createdTs <= 0) {
            // order_number 前缀为下单时刻 YmdHis（如 20260929173753xxxx）；
            // 纯数字强转会溢出成未来时刻，必须按日期前缀解析。
            $prefix = substr((string)($row['order_number'] ?? ''), 0, 14);
            $createdTs = preg_match('/^\d{14}$/', $prefix) === 1 ? strtotime($prefix) : 0;
        }
        return ($createdTs !== false && $createdTs > 0) ? $createdTs : 0;
    }

    /** @param array<string,mixed> $row */
    private static function canResumeUnpaidOrder(array $row, int $now): bool
    {
        $state = strtoupper(trim((string) ($row['order_state'] ?? '')));
        if ($state === OrderState::CANCELED) {
            return false;
        }

        $createdTs = self::resolveCreatedTimestamp($row);
        // 未来时刻（损坏数据/时钟漂移）不算在窗口内——未知年龄的未付订单按已关闭处理。
        if ($createdTs <= 0 || $createdTs > $now + 60) {
            return false;
        }

        return ($now - $createdTs) < (int) ConfigLoader::getTimeout('payment.order_resume_window', 1800);
    }
}
