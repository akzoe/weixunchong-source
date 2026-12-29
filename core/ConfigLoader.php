<?php

class ConfigLoader
{
    private static array $cache = [];
    private static ?string $configPath = null;

    public static function init(?string $path = null): void
    {
        self::$configPath = $path ?? dirname(__DIR__) . '/config';
    }

    public static function clear(?string $name = null): void
    {
        if ($name === null) {
            self::$cache = [];
            return;
        }

        self::assertValidName($name);
        unset(self::$cache[$name]);
    }

    private static function getConfigPath(): string
    {
        // config/*.php 的直访保护依赖 APP_ROOT；网页入口漏定义时会被误判为直访（#569）
        if (!defined('APP_ROOT')) {
            define('APP_ROOT', dirname(__DIR__));
        }
        if (self::$configPath === null) {
            self::$configPath = dirname(__DIR__) . '/config';
        }
        return self::$configPath;
    }

    public static function load(string $name): array
    {
        if (isset(self::$cache[$name])) {
            return self::$cache[$name];
        }

        self::assertValidName($name);

        $file = self::getConfigPath() . '/' . $name . '.php';
        if (!file_exists($file)) {
            throw new RuntimeException("配置文件不存在: $file");
        }

        $config = require $file;
        if (!is_array($config)) {
            throw new RuntimeException("配置文件必须返回数组: $file");
        }

        return self::$cache[$name] = $config;
    }

    private static function assertValidName(string $name): void
    {
        if (preg_match('/[\/\\.]/', $name)) {
            throw new RuntimeException("无效的配置名称: $name");
        }
    }

    public static function getSpecies(?string $key = null): array
    {
        $species = self::load('species');
        return $key !== null ? ($species[strtoupper($key)] ?? []) : $species;
    }

    public static function getPlans(?string $key = null): array
    {
        $plans = self::load('plans');
        return $key !== null ? ($plans[$key] ?? []) : $plans;
    }

    public static function getPurchasePlans(): array
    {
        $plans = array_intersect_key(self::getPlans(), ['standard' => true, 'enhanced' => true]);
        foreach ($plans as $key => $plan) {
            $plans[$key]['features'] = array_values(array_filter($plan['features'], static function (array $feature): bool {
                return in_array($feature['name'], [
                    '专属网页', '手机海报', 'A4可打印海报', '寻宠指南电子书', '隐私保护', '进度状态',
                ], true);
            }));
        }
        return $plans;
    }

    public static function isValidPlan(string $planKey): bool
    {
        return isset(self::load('plans')[$planKey]);
    }

    /**
     * 获取超时配置值
     * @param string $key 配置键 (如 'payment.checkout_guard_ttl')
     * @param mixed $default 默认值
     * @return mixed
     */
    public static function getTimeout(string $key, $default = null)
    {
        $timeouts = self::load('timeouts');
        return $timeouts[$key] ?? $default;
    }
}
