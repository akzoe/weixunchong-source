<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 组件零消费者守卫（Q-07，2026-07-03 热核审查——从 VoucherUsePageContractTest 上提泛化）。
 *
 * 项目先例（2026-07-02 交互审查）：无消费者死块必须删除，回填前先落地接线。
 * 此前只盖 components/voucher/，并行会话删 top-nav.php/disclosure.php 时无守卫兜底；
 * 现全量扫描：
 *   - PHP 组件（views/components/**）：函数式须有 renderXxx() 调用方；
 *     模板式须被 View::component() 或 require 引用。
 *   - JS 组件（assets/js/components/*.js）：须被 controllers 的 extraJs 声明，
 *     或由 public/ 静态页面以 script src 直接加载。
 * 测试文件不算生产消费者。
 */
final class ComponentConsumerContractTest extends TestCase
{
    private const ROOT = APP_ROOT;

    public function testEveryPhpComponentHasProductionConsumer(): void
    {
        $components = array_merge(
            glob(self::ROOT . '/views/components/*.php') ?: [],
            glob(self::ROOT . '/views/components/*/*.php') ?: []
        );
        self::assertNotEmpty($components);

        $haystack = '';
        foreach (array_merge(
            glob(self::ROOT . '/views/pages/*.php') ?: [],
            glob(self::ROOT . '/views/pages/*/*.php') ?: [],
            glob(self::ROOT . '/views/layouts/*.php') ?: [],
            glob(self::ROOT . '/controllers/*.php') ?: [],
            glob(self::ROOT . '/controllers/*/*.php') ?: []
        ) as $file) {
            $haystack .= (string) file_get_contents($file);
        }

        foreach ($components as $component) {
            $relative = substr($component, strlen(self::ROOT . '/views/components/'));
            $name = substr($relative, 0, -4); // 去 .php，View::component 命名（可含子目录）
            $source = (string) file_get_contents($component);

            if (preg_match('/^\s*function\s+(render[A-Za-z0-9_]+)\s*\(/m', $source, $m) === 1) {
                // 函数式组件：须有调用方
                self::assertStringContainsString(
                    $m[1] . '(',
                    $haystack,
                    "{$relative} 是零消费者死代码：{$m[1]}() 无任何页面/控制器调用，删除或先接线"
                );
                continue;
            }

            // 模板式组件：View::component 或 require 路径引用
            $consumed = strpos($haystack, "component('{$name}'") !== false
                || strpos($haystack, "include('{$name}'") !== false
                || strpos($haystack, "components/{$relative}") !== false;
            self::assertTrue(
                $consumed,
                "{$relative} 是零消费者死代码：无 View::component('{$name}')/require 引用，删除或先接线"
            );
        }
    }

    public function testEveryJsComponentIsDeclaredInControllers(): void
    {
        $components = glob(self::ROOT . '/assets/js/components/*.js') ?: [];
        self::assertNotEmpty($components);

        $controllerHaystack = '';
        foreach (glob(self::ROOT . '/controllers/*.php') ?: [] as $file) {
            $controllerHaystack .= (string) file_get_contents($file);
        }
        $publicHaystack = '';
        foreach (array_merge(
            glob(self::ROOT . '/public/*.html') ?: [],
            glob(self::ROOT . '/public/*/*.html') ?: [],
            glob(self::ROOT . '/public/*/*/*.html') ?: []
        ) as $file) {
            $publicHaystack .= (string) file_get_contents($file);
        }

        foreach ($components as $component) {
            $relative = 'js/components/' . basename($component);
            $publicAssetPath = '/app/assets/' . $relative;
            $consumed = strpos($controllerHaystack, $relative) !== false
                || strpos($publicHaystack, $publicAssetPath) !== false;
            self::assertTrue(
                $consumed,
                basename($component) . " 是零消费者死代码：无 controller extraJs 声明或 public script src 加载 {$relative}，删除或先接线"
            );
        }
    }

    public function testComponentDirsCarryNoEmptyShells(): void
    {
        $emptyDirs = [];
        foreach (glob(self::ROOT . '/views/components/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (empty(glob($dir . '/*.php'))) {
                $emptyDirs[] = basename($dir);
            }
        }
        self::assertSame([], $emptyDirs, '空目录壳（组件已删光），目录一并删除: ' . implode(', ', $emptyDirs));
    }
}
