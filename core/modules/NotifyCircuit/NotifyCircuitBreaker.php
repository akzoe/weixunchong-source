<?php
/**
 * NotifyCircuitBreaker — 支付回调临时错误熔断器。
 *
 * 语义：时间窗口（5 分钟）内临时错误计数达到阈值（10 次）时触发熔断。
 * 熔断期间：ACK SUCCESS 停止支付网关重试，同时写死信审计供人工复核。
 *
 * Interface = 4 methods:
 *   recordTemporaryError($scope) → bool (是否触发)
 *   shouldBreak($scope)        → bool (是否应熔断)
 *   readState($scope)          → array (状态快照)
 *   reset($scope)             → void (副作用)
 *
 * 与 CircuitBreaker 的区别：
 * - CircuitBreaker: OPEN 时拒绝请求（防雪崩）
 * - NotifyCircuitBreaker: 熔断时仍 ACK SUCCESS（防网关死循环重试）
 *
 * @see core/payment/PaymentNotifyController.php 内联逻辑迁移来源
 */

require_once __DIR__ . '/CircuitStateStore.php';
require_once __DIR__ . '/Internal/FileCircuitStateStore.php';

final class NotifyCircuitBreaker
{
    /** 时间窗口（秒） */
    private const WINDOW_SECONDS = 300;

    /** 触发熔断的阈值 */
    private const THRESHOLD = 10;

    private CircuitStateStore $store;

    /**
     * @param CircuitStateStore|null $store 默认注入 FileCircuitStateStore
     */
    public function __construct(?CircuitStateStore $store = null)
    {
        $this->store = $store ?? new FileCircuitStateStore();
    }

    /**
     * 为隔离运行环境创建文件状态熔断器。
     *
     * @param string $root 状态目录的父目录
     */
    public static function forStateRoot(string $root): self
    {
        return new self(new FileCircuitStateStore($root));
    }

    /**
     * 记录一次临时错误。
     *
     * 时间窗口过期时自动重置计数器。
     *
     * @param string $scope 如 'wechat_pay' / 'alipay_refund'
     * @return bool 是否已达到熔断阈值（count >= 10）
     */
    public function recordTemporaryError(string $scope): bool
    {
        $now = time();
        $state = $this->store->update($scope, static function (array $state) use ($now): array {
            if ($now - $state['window_start'] > self::WINDOW_SECONDS) {
                return ['count' => 1, 'window_start' => $now];
            }
            $state['count']++;
            return $state;
        });
        return $state['count'] >= self::THRESHOLD;
    }

    /**
     * 判断是否应触发熔断（临时错误超过阈值）。
     *
     * 时间窗口过期时自动重置状态，返回 false。
     *
     * @param string $scope 如 'wechat_pay' / 'alipay_refund'
     * @return bool true = 熔断中，应 ACK SUCCESS
     */
    public function shouldBreak(string $scope): bool
    {
        $now = time();
        $state = $this->store->read($scope);
        if ($now - $state['window_start'] <= self::WINDOW_SECONDS) {
            return $state['count'] >= self::THRESHOLD;
        }

        $state = $this->store->update($scope, static function (array $current) use ($now): array {
            return $now - $current['window_start'] > self::WINDOW_SECONDS
                ? ['count' => 0, 'window_start' => $now]
                : $current;
        });
        return $state['count'] >= self::THRESHOLD;
    }

    /**
     * 读取当前状态快照。
     *
     * @param string $scope 如 'wechat_pay' / 'alipay_refund'
     * @return array{count: int, window_start: int}
     */
    public function readState(string $scope): array
    {
        return $this->store->read($scope);
    }

    /**
     * 重置指定 scope 的状态。
     *
     * @param string $scope 如 'wechat_pay' / 'alipay_refund'
     */
    public function reset(string $scope): void
    {
        $now = time();
        $this->store->update($scope, static function () use ($now): array {
            return ['count' => 0, 'window_start' => $now];
        });
    }
}
