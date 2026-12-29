<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;
final class PhpunitRateScopeIsolationTest extends TestCase
{
    public function testBootstrapPreservesPersistentBucketsAndCleansOnlyItsOwnScope(): void
    {
        $root=sys_get_temp_dir().'/wxc-scope-root-'.bin2hex(random_bytes(6));
        foreach (['tests/support','core/modules/RateLimit','core/modules/AdminTicket','core/rate_limit/dashboard_ticket'] as $dir) { mkdir($root.'/'.$dir,0700,true); }
        foreach (['tests/bootstrap.php','tests/support/TestStateResetHook.php','core/modules/RateLimit/RateLimiter.php','core/modules/AdminTicket/DashboardTicket.php'] as $file) { copy(APP_ROOT.'/'.$file,$root.'/'.$file); }
        file_put_contents($root.'/core/EnvConfig.php','<?php class EnvConfig {public static function get($key,$default=""){return $key==="DASHBOARD_TICKET_SECRET"?"fixture-only-secret":$default;}}');
        file_put_contents($root.'/core/rate_limit/preserve.txt','persistent-counter');
        file_put_contents($root.'/core/rate_limit/dashboard_ticket/preserve.json','persistent-ticket');
        $code=<<<'CODE'
putenv('WXC_TEST_RATE_DIR');putenv('WXC_VERIFY_RUNTIME_DIR');require $argv[1].'/tests/bootstrap.php';
$one=RateLimiter::check('fixture',1,900);$two=RateLimiter::check('fixture',1,900);
parse_str(DashboardTicket::sign('fixture-admin'),$ticket);
$first=DashboardTicket::verifyTicket($ticket['dt_k'],$ticket['dt_t'],$ticket['dt_s']);$second=DashboardTicket::verifyTicket($ticket['dt_k'],$ticket['dt_t'],$ticket['dt_s']);
echo json_encode([$one,$two,$first,$second,wxc_test_rate_limit_dir()]);
CODE;
        try {
            $pipes=[];$process=proc_open([PHP_BINARY,'-r',$code,$root],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
            self::assertIsResource($process);$out=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
            self::assertSame(0,proc_close($process),$error.$out);$facts=json_decode($out,true);
            self::assertSame([true,false,'fixture-admin',''],array_slice($facts,0,4));
            self::assertStringStartsWith(realpath(sys_get_temp_dir()).'/wxc-test-rates-',$facts[4]);
            self::assertDirectoryDoesNotExist(rtrim($facts[4],'/'));
            self::assertSame('persistent-counter',file_get_contents($root.'/core/rate_limit/preserve.txt'));
            self::assertSame('persistent-ticket',file_get_contents($root.'/core/rate_limit/dashboard_ticket/preserve.json'));
        } finally {
            $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
            foreach($files as $file){$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());}rmdir($root);
        }
    }
}
