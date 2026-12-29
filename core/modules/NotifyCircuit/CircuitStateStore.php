<?php
/**
 * CircuitStateStore — 熔断状态存储接口（seam）。
 *
 * 生产环境使用模块内部的文件 adapter，测试环境注入测试自有 adapter。
 *
 * Two adapters = real seam（improve-codebase-architecture LANGUAGE.md）。
 * 引入此接口的唯一理由：两种 adapter 均已存在（生产文件 + 测试内存）。
 */

interface CircuitStateStore
{
    /**
     * 读取指定 scope 的熔断状态。
     *
     * @param string $scope 如 'wechat_pay' / 'alipay_refund'
     * @return array{count: int, window_start: int} count = 时间窗口内临时错误次数；window_start = 窗口起始 Unix 时间戳
     */
    public function read(string $scope): array;

    /**
     * Atomically read, transform, and persist one scope when its state changes.
     *
     * @param callable(array{count:int,window_start:int}):array{count:int,window_start:int} $mutator
     * @return array{count:int,window_start:int}
     */
    public function update(string $scope, callable $mutator): array;
}
