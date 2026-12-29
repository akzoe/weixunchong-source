<?php

/**
 * Logger — 单例工厂，按 channel 创建 `ChannelLogger` 并缓存。
 *
 * 用法：
 *   Logger::channel('payment')->error('XML 解析失败');
 *   Logger::channel('voucher')->info('createVoucher 成功: code={code}', ['code' => $v]);
 *
 * request_id 逻辑：同一 PHP 进程（即同一请求）首次调用 `requestId()` 时生成
 * 8 位 hex，后续所有 channel 共享此 id，便于 grep 关联同一请求的多行日志。
 *
 * 测试支持：`setLogDir()` 重定向日志目录，`reset()` 清实例和 request_id。
 */
class Logger
{
    /** @var array<string, \Psr\Log\LoggerInterface> */
    private static array $channels = [];

    private static ?string $requestId = null;

    private static ?string $logDir = null;

    public static function channel(string $name): \Psr\Log\LoggerInterface
    {
        if (!isset(self::$channels[$name])) {
            require_once __DIR__ . '/Internal/ChannelLogger.php';
            $dir = self::$logDir ?? (defined('APP_ROOT') ? APP_ROOT . '/logs' : __DIR__ . '/../../../logs');
            self::$channels[$name] = new ChannelLogger($name, $dir . '/' . $name . '.log');
        }
        return self::$channels[$name];
    }

    /** 返回当前请求的 8 位 hex request id，首次调用时生成 */
    public static function requestId(): string
    {
        if (self::$requestId === null) {
            try {
                self::$requestId = bin2hex(random_bytes(4));
            } catch (\Throwable $e) {
                // 极端回退（random_bytes 理论上不会失败）
                self::$requestId = substr(md5((string) microtime(true)), 0, 8);
            }
        }
        return self::$requestId;
    }

    /** 测试用：重定向日志目录（会清空已有 channel 缓存） */
    public static function setLogDir(string $dir): void
    {
        self::$logDir = $dir;
        self::$channels = [];
    }

    /** 测试用：清实例缓存 + request_id */
    public static function reset(): void
    {
        self::$channels = [];
        self::$requestId = null;
        self::$logDir = null;
    }
}
