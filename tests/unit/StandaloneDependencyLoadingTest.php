<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class StandaloneDependencyLoadingTest extends TestCase
{
    public function testAdminLayoutRendersWithoutComposerAutoload(): void
    {
        $this->runWithoutAutoload(<<<'PHP'
$_SESSION = [];
$_GET = [];
ob_start();
require 'admin/views/layout/header.php';
require 'admin/views/layout/footer.php';
$html = ob_get_clean();
if (strpos($html, '</html>') === false || strpos($html, 'common.css?v=') === false) {
    throw new RuntimeException('后台降级布局未完整呈现');
}
PHP
        );
    }

    public function testRefundFailureClassificationWorksWithoutControllerLoading(): void
    {
        $this->runWithoutAutoload(<<<'PHP'
require 'core/modules/PaymentOperations/RefundNotifySettlement.php';
class StandaloneRefundSettlement extends RefundNotifySettlement
{
    protected function log(string $level, string $message): void {}
    protected function recordTemporaryFailure(string $scope): void {}
    protected function shouldBreak(string $scope): bool { return false; }
}
$result = (new StandaloneRefundSettlement())->failed('wechat', new RuntimeException('Deadlock'));
if ($result->shouldAcknowledge() || $result->outcome() !== 'temporary_failure') {
    throw new RuntimeException('退款临时故障分类错误');
}
PHP
        );
    }

    public function testHostVmRunnerRequiresNodeExplicitly(): void
    {
        $bin = APP_ROOT . '/tmp/no-node-' . bin2hex(random_bytes(6));
        mkdir($bin, 0700);
        try {
            self::assertTrue(symlink('/usr/bin/dirname', $bin . '/dirname'));
            $output = [];
            exec('WXC_SKIP_HOST_JS_VM=0 PATH=' . escapeshellarg($bin) . ' /bin/bash '
                . escapeshellarg(APP_ROOT . '/tools/run-phpunit.sh') . ' --testsuite unit 2>&1', $output, $exit);
            self::assertSame(1, $exit);
            self::assertStringContainsString('node is required', implode("\n", $output));
        } finally {
            @unlink($bin . '/dirname');
            @rmdir($bin);
        }
    }

    private function runWithoutAutoload(string $script): void
    {
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
    }
}
