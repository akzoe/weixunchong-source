<?php
/**
 * 熔断器 — 防止重试雪崩，基于 QXS 继电器伺服机制原理（#T.10.1）
 *
 * 状态机：
 *   CLOSED（闭合）→ 正常工作，记录失败次数
 *     ├─► 连续失败 >= FAILURE_THRESHOLD → OPEN（断开）
 *   OPEN（断开）→ 快速失败，拒绝所有请求
 *     ├─► 等待 TIMEOUT_SECONDS 后 → HALF_OPEN（半开）
 *   HALF_OPEN（半开）→ 允许少量探测请求
 *     ├─► 探测成功 >= SUCCESS_THRESHOLD → CLOSED（闭合）
 *     └─► 探测失败 → OPEN（断开）
 *
 * QXS 理论映射：
 *   - #T.10.1 继电器幅值依赖原理：熔断器响应依赖失败次数（幅值），而非时间（频率）
 *   - #T.10.2 描述函数原理：熔断器可近似为依赖失败幅值的复增益
 *   - #T.10.3 Kochenburger 稳定性准则：熔断器状态曲线与系统负载曲线的交点决定稳定性
 *
 * 使用示例：
 *   $result = CircuitBreaker::call('wxpay_api', function() {
 *       return WxpayService::queryOrder($orderNo);
 *   });
 *
 * 存储：使用文件系统存储状态（tmp/circuit_breaker/），避免引入 Redis 依赖
 */

class CircuitBreaker
{
    /** 连续失败阈值：连续失败 5 次触发熔断（#T.10.1 幅值依赖） */
    private const FAILURE_THRESHOLD = 5;

    /** 熔断超时：熔断持续 30 秒后进入半开状态（#T.08.1 时滞公理） */
    private const TIMEOUT_SECONDS = 30;

    /** 半开状态成功阈值：半开状态连续成功 3 次恢复闭合 */
    private const SUCCESS_THRESHOLD = 3;

    /** 半开状态最大探测次数：半开状态最多允许 5 次探测请求 */
    private const HALF_OPEN_MAX_REQUESTS = 5;

    private static array $manualPermits = [];

    /** 状态常量 */
    private const STATE_CLOSED = 'closed';
    private const STATE_OPEN = 'open';
    private const STATE_HALF_OPEN = 'half_open';

    /**
     * 执行受熔断器保护的调用
     *
     * @param string $service 服务名称（如 'wxpay_api', 'alipay_api'）
     * @param callable $fn 要执行的函数，返回 ['success' => bool, 'message' => string, ...]
     * @return array 执行结果，熔断时返回 ['success' => false, 'message' => 'Circuit breaker open', 'circuit_breaker' => true]
     */
    public static function call(string $service, callable $fn): array
    {
        $permit = self::reserveCallPermit($service);
        if (!$permit['allowed']) {
            return $permit['result'];
        }

        // 执行实际调用
        try {
            $result = $fn();

            // 判断成功/失败
            $success = !empty($result['success']);

            if ($success) {
                self::recordSuccessInternal($service, $permit);
            } else {
                $result['circuit_breaker_tripped'] = self::recordFailureInternal($service, $permit);
            }

            return $result;
        } catch (\Throwable $e) {
            // 异常视为失败
            $tripped = self::recordFailureInternal($service, $permit);
            Logger::channel('stability')->error("[CircuitBreaker] {$service} threw exception: " . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Service call failed: ' . $e->getMessage(),
                // 调用已跨越 provider I/O 边界，异常结果不能被调用方误当成可安全重试的业务拒绝。
                'failure_type' => 'exception',
                'exception' => get_class($e),
                'circuit_breaker_tripped' => $tripped,
            ];
        }
    }

    /**
     * 记录成功调用（内部实现）
     */
    private static function recordSuccessInternal(string $service, ?array $permit = null): void
    {
        self::withLockedState($service, function (array $state) use ($service, $permit): array {
            if (!self::permitIsCurrent($state, $permit)) {
                return ['state' => $state, 'write' => false, 'result' => null];
            }

            if ($state['status'] === self::STATE_HALF_OPEN) {
                $successCount = $state['half_open_success'] + 1;
                if ($successCount >= self::SUCCESS_THRESHOLD) {
                    Logger::channel('stability')->info("[CircuitBreaker] {$service} recovered to CLOSED (success={$successCount})");
                    return ['state' => self::closedState(), 'result' => null];
                }
                $state['half_open_success'] = $successCount;
                $state['updated_at'] = time();
                return ['state' => $state, 'result' => null];
            }

            if ($state['status'] === self::STATE_CLOSED && $state['failure_count'] > 0) {
                $state['failure_count'] = 0;
                $state['updated_at'] = time();
                return ['state' => $state, 'result' => null];
            }

            return ['state' => $state, 'write' => false, 'result' => null];
        });
    }

    /**
     * 记录失败调用（内部实现）
     *
     * @return bool 是否在本次调用中由 CLOSED/HALF_OPEN 转入 OPEN
     */
    private static function recordFailureInternal(string $service, ?array $permit = null): bool
    {
        return (bool) self::withLockedState($service, function (array $state) use ($service, $permit): array {
            if (!self::permitIsCurrent($state, $permit)) {
                return ['state' => $state, 'write' => false, 'result' => false];
            }

            if ($state['status'] === self::STATE_HALF_OPEN) {
                Logger::channel('stability')->warning("[CircuitBreaker] {$service} HALF_OPEN probe failed, back to OPEN");
                return ['state' => self::openState(), 'result' => true];
            }

            if ($state['status'] === self::STATE_CLOSED) {
                $failureCount = $state['failure_count'] + 1;
                if ($failureCount >= self::FAILURE_THRESHOLD) {
                    Logger::channel('stability')->error("[CircuitBreaker] {$service} tripped to OPEN (failures={$failureCount})");
                    return ['state' => self::openState(), 'result' => true];
                }
                $state['failure_count'] = $failureCount;
                $state['updated_at'] = time();
                return ['state' => $state, 'result' => false];
            }

            return ['state' => $state, 'write' => false, 'result' => false];
        });
    }

    /**
     * 状态转换：CLOSED
     */
    private static function transitionToClosed(string $service): void
    {
        self::replaceState($service, self::closedState());
    }

    /**
     * 获取服务状态
     */
    private static function getState(string $service): array
    {
        $file = self::getStateFile($service);
        $fp = self::openStateLock($file);
        if ($fp === false) {
            return self::readStateFile($file);
        }

        if (!flock($fp, LOCK_SH)) {
            fclose($fp);
            return self::readStateFile($file);
        }

        try {
            $state = self::readStateFile($file);
            flock($fp, LOCK_UN);
            fclose($fp);
            return $state;
        } catch (Throwable $e) {
            flock($fp, LOCK_UN);
            fclose($fp);
            throw $e;
        }
    }

    /** @return array{allowed:bool,result:array<string,mixed>,generation?:string|null} */
    private static function reserveCallPermit(string $service): array
    {
        return self::withLockedState($service, function (array $state) use ($service): array {
            if ($state['status'] === self::STATE_OPEN) {
                $elapsed = time() - $state['open_time'];
                if ($elapsed < self::TIMEOUT_SECONDS) {
                    Logger::channel('stability')->warning("[CircuitBreaker] {$service} is OPEN, fast-fail (elapsed={$elapsed}s)");
                    return [
                        'state' => $state,
                        'result' => [
                            'allowed' => false,
                            'result' => [
                                'success' => false,
                                'message' => 'Circuit breaker open, service temporarily unavailable',
                                'circuit_breaker' => true,
                            ],
                        ],
                        'write' => false,
                    ];
                }

                $state = self::halfOpenState();
                Logger::channel('stability')->info("[CircuitBreaker] {$service} transitioned to HALF_OPEN");
            }

            if ($state['status'] === self::STATE_HALF_OPEN) {
                if (self::halfOpenExpired($state)) {
                    $state = self::halfOpenState();
                } elseif (!isset($state['half_open_generation'])) {
                    $state['half_open_generation'] = bin2hex(random_bytes(16));
                    $state['half_open_started_at'] = $state['updated_at'];
                }
                if ($state['half_open_requests'] >= self::HALF_OPEN_MAX_REQUESTS) {
                    Logger::channel('stability')->warning("[CircuitBreaker] {$service} HALF_OPEN max requests reached, fast-fail");
                    return [
                        'state' => $state,
                        'result' => [
                            'allowed' => false,
                            'result' => [
                                'success' => false,
                                'message' => 'Circuit breaker half-open, max probe requests reached',
                                'circuit_breaker' => true,
                            ],
                        ],
                        'write' => false,
                    ];
                }
                $state['half_open_requests'] = $state['half_open_requests'] + 1;
                $state['updated_at'] = time();
            }

            return [
                'state' => $state,
                'result' => [
                    'allowed' => true,
                    'result' => [],
                    'generation' => $state['half_open_generation'] ?? null,
                ],
                'write' => $state['status'] === self::STATE_HALF_OPEN,
            ];
        });
    }

    /**
     * 获取状态文件路径
     */
    private static function getStateFile(string $service): string
    {
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 3);
        $safeService = preg_replace('/[^a-zA-Z0-9_-]/', '_', $service);
        return $root . '/tmp/circuit_breaker/' . $safeService . '.json';
    }

    /**
     * 获取默认状态
     */
    private static function getDefaultState(): array
    {
        return self::closedState();
    }

    private static function closedState(): array
    {
        return [
            'status' => self::STATE_CLOSED,
            'failure_count' => 0,
            'open_time' => 0,
            'half_open_requests' => 0,
            'half_open_success' => 0,
            'updated_at' => time(),
        ];
    }

    private static function openState(): array
    {
        return [
            'status' => self::STATE_OPEN,
            'failure_count' => 0,
            'open_time' => time(),
            'half_open_requests' => 0,
            'half_open_success' => 0,
            'updated_at' => time(),
        ];
    }

    private static function halfOpenState(): array
    {
        return [
            'status' => self::STATE_HALF_OPEN,
            'half_open_generation' => bin2hex(random_bytes(16)),
            'half_open_started_at' => time(),
            'failure_count' => 0,
            'open_time' => 0,
            'half_open_requests' => 0,
            'half_open_success' => 0,
            'updated_at' => time(),
        ];
    }

    private static function halfOpenExpired(array $state): bool
    {
        return time() - ($state['half_open_started_at'] ?? $state['updated_at']) >= self::TIMEOUT_SECONDS;
    }

    private static function permitIsCurrent(array $state, ?array $permit): bool
    {
        if ($permit === null) {
            return true;
        }
        if (($permit['generation'] ?? null) !== ($state['half_open_generation'] ?? null)) {
            return false;
        }
        return $state['status'] !== self::STATE_HALF_OPEN || !self::halfOpenExpired($state);
    }

    private static function replaceState(string $service, array $state): void
    {
        self::withLockedState($service, function () use ($state): array {
            return ['state' => $state, 'result' => null];
        });
    }

    /**
     * Run a state read-modify-write while holding the state file lock.
     *
     * @return mixed
     */
    private static function withLockedState(string $service, callable $callback)
    {
        $file = self::getStateFile($service);
        $fp = self::openStateLock($file);
        if ($fp === false) {
            $state = self::readStateFile($file);
            $mutation = $callback($state);
            return $mutation['result'] ?? null;
        }

        try {
            if (!flock($fp, LOCK_EX)) {
                fclose($fp);
                $state = self::readStateFile($file);
                $mutation = $callback($state);
                return $mutation['result'] ?? null;
            }

            $state = self::readStateFile($file);
            $mutation = $callback($state);
            $shouldWrite = $mutation['write'] ?? true;
            if ($shouldWrite && isset($mutation['state']) && is_array($mutation['state'])) {
                self::writeStateFile($file, $mutation['state']);
            }
            flock($fp, LOCK_UN);
            fclose($fp);
            return $mutation['result'] ?? null;
        } catch (Throwable $e) {
            flock($fp, LOCK_UN);
            fclose($fp);
            throw $e;
        }
    }

    private static function openStateLock(string $file)
    {
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        return @fopen($file . '.lock', 'c');
    }

    private static function readStateFile(string $file): array
    {
        if (!is_file($file)) {
            return self::getDefaultState();
        }

        $content = @file_get_contents($file);
        if ($content === false || $content === '') {
            return self::getDefaultState();
        }

        $state = json_decode($content, true);
        if (!is_array($state)) {
            return self::getDefaultState();
        }

        return array_merge(self::getDefaultState(), $state);
    }

    private static function writeStateFile(string $file, array $state): void
    {
        $content = json_encode($state, JSON_PRETTY_PRINT);
        if ($content === false) {
            return;
        }

        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $tmp = $file . '.' . getmypid() . '.' . str_replace('.', '', uniqid('', true)) . '.tmp';
        $bytes = @file_put_contents($tmp, $content, LOCK_EX);
        if ($bytes !== strlen($content)) {
            @unlink($tmp);
            return;
        }

        @chmod($tmp, 0644);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
        }
    }

    /**
     * 检查熔断器是否打开（用于手动熔断检查，如 PaymentAmountGuard）
     *
     * @param string $service 服务名称
     * @return bool 熔断器是否打开（OPEN 或 HALF_OPEN 且探测数达上限）
     */
    public static function isOpen(string $service): bool
    {
        $permit = self::reserveCallPermit($service);
        if ($permit['allowed']) {
            self::$manualPermits[$service] = $permit;
        }
        return !$permit['allowed'];
    }

    /**
     * 手动记录失败（用于手动熔断控制，如 PaymentAmountGuard）
     *
     * @param string $service 服务名称
     */
    public static function recordFailure(string $service): void
    {
        $permit = self::$manualPermits[$service] ?? null;
        unset(self::$manualPermits[$service]);
        self::recordFailureInternal($service, $permit);
    }

    /**
     * 手动记录成功（用于手动熔断控制，如 PaymentAmountGuard）
     *
     * @param string $service 服务名称
     */
    public static function recordSuccess(string $service): void
    {
        $permit = self::$manualPermits[$service] ?? null;
        unset(self::$manualPermits[$service]);
        self::recordSuccessInternal($service, $permit);
    }

    /**
     * 重置服务状态（用于测试或手动恢复）
     */
    public static function reset(string $service): void
    {
        unset(self::$manualPermits[$service]);
        self::transitionToClosed($service);
        Logger::channel('stability')->info("[CircuitBreaker] {$service} manually reset to CLOSED");
    }
}
