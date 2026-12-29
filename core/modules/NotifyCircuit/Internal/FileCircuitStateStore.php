<?php
/**
 * FileCircuitStateStore — 熔断状态文件系统 adapter（生产环境）。
 *
 * 存储路径：{APP_ROOT}/tmp/notify_circuit_breaker_{scope}.json
 * 原子写入：temp rename 模式（与 CircuitBreaker 一致）。
 * scope 消毒：仅允许 a-z0-9_-，非法字符替换为下划线。
 */

require_once dirname(__DIR__) . '/CircuitStateStore.php';

class FileCircuitStateStore implements CircuitStateStore
{
    private string $root;

    public function __construct(?string $root = null)
    {
        $this->root = $root ?? (defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 4));
    }

    public function read(string $scope): array
    {
        $state = $this->readPersistedState($scope);
        return $state ?? ['count' => 0, 'window_start' => time()];
    }

    private function write(string $scope, array $state): void
    {
        $file = $this->file($scope);
        $content = json_encode([
            'count' => (int) ($state['count'] ?? 0),
            'window_start' => (int) ($state['window_start'] ?? time()),
        ], JSON_PRETTY_PRINT);

        if ($content === false) {
            throw new RuntimeException('Notify circuit state persistence failed: encode');
        }

        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $tmp = $file . '.' . getmypid() . '.' . str_replace('.', '', uniqid('', true)) . '.tmp';
        $bytes = @file_put_contents($tmp, $content, LOCK_EX);
        if ($bytes !== strlen($content)) {
            @unlink($tmp);
            throw new RuntimeException('Notify circuit state persistence failed: write');
        }

        @chmod($tmp, 0644);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException('Notify circuit state persistence failed: rename');
        }
    }

    public function update(string $scope, callable $mutator): array
    {
        $file = $this->file($scope);
        $lock = @fopen($file . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RuntimeException('Notify circuit state lock unavailable');
        }

        try {
            $persisted = $this->readPersistedState($scope);
            $current = $persisted ?? ['count' => 0, 'window_start' => time()];
            $state = $this->normalize($mutator($current));
            if ($persisted === null || $state !== $current) {
                $this->write($scope, $state);
            }
            return $state;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{count:int,window_start:int}|null */
    private function readPersistedState(string $scope): ?array
    {
        $data = @file_get_contents($this->file($scope));
        if ($data === false || $data === '') {
            return null;
        }

        $state = json_decode($data, true);
        if (!is_array($state) || !isset($state['count'], $state['window_start'])) {
            return null;
        }

        return [
            'count' => (int) $state['count'],
            'window_start' => (int) $state['window_start'],
        ];
    }

    private function normalize(array $state): array
    {
        return [
            'count' => (int) ($state['count'] ?? 0),
            'window_start' => (int) ($state['window_start'] ?? time()),
        ];
    }

    private function file(string $scope): string
    {
        $safe = preg_replace('/[^a-z0-9_\-]/i', '_', $scope) ?: 'unknown';
        $dir = $this->root . '/tmp';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir . '/notify_circuit_breaker_' . $safe . '.json';
    }
}
