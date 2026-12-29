<?php
/**
 * Sentry 初始化引导
 *
 * 使用方式：在入口文件加载 Composer autoload 与 EnvConfig 之后调用：
 *   SentryBootstrap::init();
 *
 * 只有 SENTRY_DSN 非空时才会启用。PHP 错误/异常均走 Sentry SDK
 * 的默认集成，无需手动 set_error_handler。
 */
class SentryBootstrap
{
    private static bool $initialized = false;

    public static function init(): void
    {
        if (self::$initialized) {
            return;
        }
        self::$initialized = true;

        if (!class_exists('\\Sentry\\SentrySdk')) {
            return;
        }

        $dsn = EnvConfig::get('SENTRY_DSN');
        if (empty($dsn)) {
            return;
        }

        \Sentry\init([
            'dsn'                => $dsn,
            'environment'        => EnvConfig::get('APP_ENV', 'production'),
            'release'            => EnvConfig::get('APP_RELEASE'),
            'traces_sample_rate' => 0.0,
            'send_default_pii'   => false,
        ]);
    }

    public static function capture(\Throwable $e): void
    {
        if (!class_exists('\\Sentry\\SentrySdk')) {
            return;
        }
        \Sentry\captureException($e);
    }
}
