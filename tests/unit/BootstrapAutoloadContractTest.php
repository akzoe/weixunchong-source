<?php

use PHPUnit\Framework\TestCase;

/**
 * 守护 tests/bootstrap.php 的核心类解析器 `wxc_test_resolve_core_class()`：
 * 顶层 `core/{class}.php` 与 `core/` 子目录类都能被定位，杜绝 contract 测试
 * 因缺 `require_once` 而靠执行顺序「搭便车」加载、在其它测试被删后突然 RED 的脆弱性
 * （turn-7 的 StatusEnumContractTest 即此类病根）。
 */
final class BootstrapAutoloadContractTest extends TestCase
{
    public function testResolverIsExposedByBootstrap(): void
    {
        self::assertTrue(
            function_exists('wxc_test_resolve_core_class'),
            'tests/bootstrap.php 必须暴露 wxc_test_resolve_core_class() 供 autoloader 与守护测试共用'
        );
    }

    public function testResolvesTopLevelCoreClass(): void
    {
        $path = wxc_test_resolve_core_class('Database');
        self::assertNotNull($path, '顶层 core/Database.php 必须可解析');
        self::assertSame('Database.php', basename((string) $path));
    }

    public function testResolvesNestedCoreSubdirectoryClass(): void
    {
        // OrderState 定义在 core/modules/OrderRecords/ 模块根，顶层 core/OrderState.php 不存在；
        // 旧 autoloader 只认顶层会找不到 —— 这正是「搭便车」脆弱性的根源。
        $path = wxc_test_resolve_core_class('OrderState');
        self::assertNotNull($path, 'core 子目录类必须可被解析，不依赖其它测试搭便车 require');
        self::assertStringEndsWith('/core/modules/OrderRecords/OrderState.php', str_replace('\\', '/', (string) $path));
    }

    public function testResolvesAccountAndRecordWaveAtCanonicalModuleRoots(): void
    {
        $paths = [
            'AccountActionProjection' => 'core/modules/AccountActions/AccountActionProjection.php',
            'AccountTerminationLifecycle' => 'core/modules/AccountTermination/AccountTerminationLifecycle.php',
            'AccountTerminationResult' => 'core/modules/AccountTermination/AccountTerminationResult.php',
            'AfterSalesIntake' => 'core/modules/AfterSalesIntake/AfterSalesIntake.php',
            'AfterSalesIntakeResult' => 'core/modules/AfterSalesIntake/AfterSalesIntakeResult.php',
            'AftersalesState' => 'core/modules/OrderRecords/AftersalesState.php',
            'OrderState' => 'core/modules/OrderRecords/OrderState.php',
            'OrderRepository' => 'core/modules/OrderRecords/OrderRepository.php',
            'VoucherStatus' => 'core/modules/VoucherRecords/VoucherStatus.php',
            'VoucherRepository' => 'core/modules/VoucherRecords/VoucherRepository.php',
            'RefundRequestRepository' => 'core/modules/RefundRecords/RefundRequestRepository.php',
        ];

        foreach ($paths as $class => $relativePath) {
            $path = wxc_test_resolve_core_class($class);
            self::assertNotNull($path, $class . ' must remain autoloadable through the public module interface');
            self::assertStringEndsWith('/' . $relativePath, str_replace('\\', '/', (string) $path));
        }
    }

    public function testResolvesEveryStatusEnumWithoutExplicitRequire(): void
    {
        foreach (['PendingVoucherStatus', 'PaymentIntentStatus'] as $class) {
            self::assertNotNull(
                wxc_test_resolve_core_class($class),
                $class . ' 必须能被 bootstrap 解析（根治 StatusEnumContractTest 历史 RED）'
            );
        }
    }

    public function testReturnsNullForUnknownClass(): void
    {
        self::assertNull(wxc_test_resolve_core_class('NoSuchClass_Zzz_' . uniqid()));
    }

    public function testRejectsPathTraversalAndIllegalNames(): void
    {
        self::assertNull(wxc_test_resolve_core_class('../../etc/passwd'));
        self::assertNull(wxc_test_resolve_core_class('..\\..\\evil'));
        self::assertNull(wxc_test_resolve_core_class('core/Database'));
        self::assertNull(wxc_test_resolve_core_class(''));
    }
}
