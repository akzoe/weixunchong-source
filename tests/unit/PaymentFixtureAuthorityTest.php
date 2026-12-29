<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;

final class PaymentFixtureAuthorityTest extends TestCase
{
    /** @dataProvider rejectedConfigurations */
    public function testHistoricalCallbackFixtureRefusesUnsafeScopes(?array $config, bool $managed, string $message): void
    {
        $root = sys_get_temp_dir() . '/wxc_fixture_authority_' . bin2hex(random_bytes(6));
        foreach (['tests/tools', 'tests/unit/support', 'core/modules/VoucherLifecycle', 'core/modules/PaymentOperations', 'vendor'] as $directory) {
            mkdir($root . '/' . $directory, 0700, true);
        }
        copy(APP_ROOT . '/tests/tools/simulate-callback.php', $root . '/tests/tools/simulate-callback.php');
        if ($config !== null) { file_put_contents($root . '/.env.php.test', '<?php return ' . var_export($config, true) . ';'); }
        file_put_contents($root . '/core/EnvConfig.php', '<?php class EnvConfig { public static function all(){return include getenv("APP_CONFIG_PATH");}}');
        file_put_contents($root . '/vendor/autoload.php', '<?php class PetMaterialDelivery {public function loadPaymentReturnProjection($order){return ["kind"=>"' . ($managed ? 'managed' : 'unmanaged') . '"];}}');
        file_put_contents($root . '/core/modules/VoucherLifecycle/VoucherService.php', '<?php class VoucherService { public static function createVoucher(...$args){file_put_contents(APP_ROOT . "/wrote-voucher", "bad");return ["success"=>true];}}');
        file_put_contents($root . '/core/modules/PaymentOperations/CheckoutGuard.php', '<?php');
        file_put_contents($root . '/tests/unit/support/checkout_window_lookup.php', '<?php');
        try {
            $pipes = [];
            $process = proc_open([PHP_BINARY, $root . '/tests/tools/simulate-callback.php', '--order=20261018000000abcdef12', '--amount=138'],
                [1=>['pipe','w'],2=>['pipe','w']], $pipes);
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            self::assertSame(3, proc_close($process), $output);
            self::assertStringContainsString($message, $output);
            self::assertFileDoesNotExist($root . '/wrote-voucher');
        } finally {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
            rmdir($root);
        }
    }

    public static function rejectedConfigurations(): array
    {
        return [
            'missing explicit test file'=>[null, false, 'without the explicit test configuration'],
            'production schema'=>[['ENV'=>'testing','DB_NAME'=>'weixunchong_com'], false, 'outside a testing *_test database'],
            'non-test runtime'=>[['ENV'=>'production','DB_NAME'=>'weixunchong_test'], false, 'outside a testing *_test database'],
            'managed never creates historical voucher'=>[['ENV'=>'testing','DB_NAME'=>'weixunchong_test'], true, 'for a managed delivery'],
        ];
    }
}
