<?php
/**
 * CLI Bootstrap — 复用 index.php 的启动逻辑（去掉 session/router）
 *
 * 所有 Command::execute 前被 bin/console 调用一次。幂等。
 */

class ConsoleKernel
{
    private static bool $booted = false;

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }

        if (!defined('APP_ROOT')) {
            define('APP_ROOT', dirname(__DIR__, 2));
        }

        date_default_timezone_set('Asia/Shanghai');

        // CLI：把错误显式带到 stderr，display_errors 可见于终端
        error_reporting(E_ALL);
        ini_set('display_errors', 'stderr');

        // 环境配置（懒加载：首次 EnvConfig::get/all 时自动读取 .env.php / 受管目录）
        require_once APP_ROOT . '/core/EnvConfig.php';
        require_once APP_ROOT . '/core/modules/Logging/Logger.php';

        // 业务配置加载器
        require_once APP_ROOT . '/core/ConfigLoader.php';
        ConfigLoader::init(APP_ROOT . '/config');

        // Sentry（未配置时会静默 no-op）
        if (is_file(APP_ROOT . '/core/modules/ErrorReporting/SentryBootstrap.php')) {
            require_once APP_ROOT . '/core/modules/ErrorReporting/SentryBootstrap.php';
            try {
                SentryBootstrap::init();
            } catch (\Throwable $e) {
                // Sentry 初始化失败不应阻断 CLI 执行
                Logger::channel('cli')->warning('[ConsoleKernel] Sentry init failed: ' . $e->getMessage());
            }
        }

        self::$booted = true;
    }
}
