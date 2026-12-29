<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;

final class HttpRuntimeIsolationTest extends TestCase
{
    public function testHttpAndCliFixtureStateCannotTouchPersistentRateBuckets(): void
    {
        $root = sys_get_temp_dir() . '/wxc_http_scope_' . bin2hex(random_bytes(6));
        $runtime = $root . '/tmp/20261018_000000_verify-runtime_8766_123_ABCDEF';
        foreach (['tests/fixtures', 'core/modules/RateLimit', 'core/modules/AdminTicket', 'core/rate_limit', substr($runtime, strlen($root)+1)] as $directory) {
            mkdir($root . '/' . $directory, 0700, true);
        }
        copy(APP_ROOT . '/tests/fixtures/http-runtime.php', $root . '/tests/fixtures/http-runtime.php');
        copy(APP_ROOT . '/core/modules/RateLimit/RateLimiter.php', $root . '/core/modules/RateLimit/RateLimiter.php');
        copy(APP_ROOT . '/core/modules/AdminTicket/DashboardTicket.php', $root . '/core/modules/AdminTicket/DashboardTicket.php');
        file_put_contents($root . '/core/EnvConfig.php', '<?php class EnvConfig { public static function all(){return ["ENV"=>"testing","DB_NAME"=>"weixunchong_test"]; } public static function get($key,$default=""){return $key==="DASHBOARD_TICKET_SECRET"?"fixture-secret":$default;}}');
        file_put_contents($root . '/core/rate_limit/preserve.txt', 'preserve-existing-rate-state');
        $code = 'putenv("WXC_VERIFY_RUNTIME_DIR=".$argv[1]);require $argv[2];$first=RateLimiter::check("scope",1,900);$second=RateLimiter::check("scope",1,900);session_start();$_SESSION["proof"]="test-only";session_write_close();parse_str(DashboardTicket::sign("fixture-admin"),$ticket);$owner=DashboardTicket::verifyTicket($ticket["dt_k"],$ticket["dt_t"],$ticket["dt_s"]);echo json_encode([$first,$second,session_save_path(),$owner]);';
        try {
            $pipes = [];
            $process = proc_open([PHP_BINARY, '-r', $code, $runtime, $root . '/tests/fixtures/http-runtime.php'], [1=>['pipe','w'],2=>['pipe','w']], $pipes);
            self::assertIsResource($process);
            $output=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $error);
            self::assertSame([true,false,$runtime.'/sessions','fixture-admin'], json_decode($output,true));
            self::assertSame(['preserve.txt'], array_map('basename',glob($root.'/core/rate_limit/*')));
            self::assertSame('preserve-existing-rate-state',file_get_contents($root.'/core/rate_limit/preserve.txt'));
            self::assertFileExists($runtime.'/rate_limit/'.md5('scope').'.txt');
            self::assertCount(1, glob($runtime.'/sessions/sess_*'));
        } finally {
            $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
            foreach($iterator as $file){$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());}rmdir($root);
        }
    }
}
