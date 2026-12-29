<?php
/**
 * InMemoryCircuitStateStore — 熔断状态内存 adapter（测试环境）。
 *
 * 纯内存实现，进程生命周期有效。
 * 专供 NotifyCircuitBreaker 单元测试，不用于生产。
 */

require_once dirname(__DIR__, 2) . '/core/modules/NotifyCircuit/CircuitStateStore.php';

class InMemoryCircuitStateStore implements CircuitStateStore
{
    /** @var array<string, array{count: int, window_start: int}> */
    private static array $states = [];

    public function read(string $scope): array
    {
        $now = time();
        if (!isset(self::$states[$scope])) {
            return ['count' => 0, 'window_start' => $now];
        }

        return [
            'count' => (int) (self::$states[$scope]['count'] ?? 0),
            'window_start' => (int) (self::$states[$scope]['window_start'] ?? $now),
        ];
    }

    public function update(string $scope, callable $mutator): array
    {
        $current = $this->read($scope);
        $state = $this->normalize($mutator($current));
        if ($state !== $current) {
            self::$states[$scope] = $state;
        }
        return $state;
    }

    private function normalize(array $state): array
    {
        return [
            'count' => (int) ($state['count'] ?? 0),
            'window_start' => (int) ($state['window_start'] ?? time()),
        ];
    }

    /**
     * 清除所有状态（测试隔离用）。
     */
    public static function resetAll(): void
    {
        self::$states = [];
    }
}
