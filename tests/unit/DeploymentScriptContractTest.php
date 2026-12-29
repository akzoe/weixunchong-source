<?php

use PHPUnit\Framework\TestCase;

final class DeploymentScriptContractTest extends TestCase
{
    /** @var string[] */
    private $controlledDeployRoots = [];

    protected function tearDown(): void
    {
        foreach ($this->controlledDeployRoots as $root) {
            $this->removeDirectoryTree($root);
        }
        $this->controlledDeployRoots = [];
        parent::tearDown();
    }

    public function testSourceSnapshotCannotDeploy(): void
    {
        $result = $this->runFixtureCommand(APP_ROOT, ['bash', './deploy.sh']);
        self::assertSame(78, $result['exit']);
        self::assertStringContainsString('Deployment disabled', $result['output']);
    }

    private function copyDeployFixture(string $target): void
    {
        $script = (string) file_get_contents(APP_ROOT . '/deploy.sh');
        $offset = strpos($script, 'ROOT="$(cd');
        self::assertNotFalse($offset);
        file_put_contents($target . '/deploy.sh', "#!/usr/bin/env bash\nset -euo pipefail\n" . substr($script, $offset));
    }

    public function testDeployShIsTheSingleProductionScriptEntry(): void
    {
        $root = dirname(__DIR__, 2);

        $this->assertFileExists($root . '/deploy.sh');
        $this->assertFileDoesNotExist(
            $root . '/tasks/install_crontab.sh',
            'cron 安装入口已收敛到 deploy.sh --sync-cron，不得恢复 tasks/install_crontab.sh'
        );
    }

    public function testDeployShUsesDeleteToPreventRemoteDeadFiles(): void
    {
        $deploy = (string) file_get_contents(dirname(__DIR__, 2) . '/deploy.sh');

        $this->assertStringContainsString('--delete', $deploy);
    }

    public function testDeployHygieneBlocksBackupGeneratedJunkAndUntrackedMigrations(): void
    {
        $root = dirname(__DIR__, 2);
        $preflight = (string) file_get_contents($root . '/tools/deploy-preflight.sh');
        $deployIgnore = (string) file_get_contents($root . '/.deployignore');

        foreach (['*.backup', '*.generated', 'backup/', 'backups/', 'generated/', 'assets/css/*.backup', 'assets/css/*.generated'] as $pattern) {
            $this->assertMatchesRegularExpression('/^' . preg_quote($pattern, '/') . '$/m', $deployIgnore);
        }

        $this->assertStringContainsString('Running deploy hygiene preflight', $preflight);
        $this->assertStringContainsString("find assets/css -type f \\( -name '*.backup' -o -name '*.generated' \\)", $preflight);
        $this->assertStringContainsString('git ls-files --others --exclude-standard database/migrations/*.sql', $preflight);
        $this->assertStringContainsString('Refusing to deploy untracked database migrations', $preflight);
        $this->assertStringContainsString('tools/deploy-preflight.sh', (string) file_get_contents($root . '/deploy.sh'));
    }

    public function testDeployHygieneBlocksExecutableAndDatabaseArtifactsUnderAssets(): void
    {
        $root = dirname(__DIR__, 2);
        $preflight = (string) file_get_contents($root . '/tools/deploy-preflight.sh');
        $remotePost = (string) file_get_contents($root . '/deploy/remote-post.sh');
        $deployIgnore = (string) file_get_contents($root . '/.deployignore');
        $gitIgnore = (string) file_get_contents($root . '/.gitignore');
        $rewrite = (string) file_get_contents($root . '/deploy/nginx-rewrite.conf');
        $devRouter = (string) file_get_contents($root . '/tools/php-dev-router.php');

        foreach (['assets/weui-v2/', 'assets/weui-v3/', 'assets/weui-v4/'] as $pattern) {
            $this->assertMatchesRegularExpression(
                '/^' . preg_quote($pattern, '/') . '$/m',
                $deployIgnore,
                'removed legacy WeUI packages must not deploy'
            );
            $this->assertMatchesRegularExpression(
                '/^' . preg_quote($pattern, '/') . '$/m',
                $gitIgnore,
                'removed legacy WeUI packages must not re-enter git'
            );
        }

        $this->assertStringContainsString('Refusing to deploy executable/database artifacts under assets/', $preflight);
        $this->assertStringContainsString("-name '*.php'", $preflight);
        $this->assertStringContainsString("-name '*.sql'", $preflight);
        $this->assertStringContainsString("-name '*.db'", $preflight);
        $this->assertStringContainsString('for prune_name in weui-remote-prune.paths', $remotePost);
        $this->assertStringContainsString('weui-remote-prune.paths', $remotePost);
        $this->assertStringContainsString('Removing excluded unsafe ${prune_name%-remote-prune.paths} demo/tooling artifacts from remote app tree', $remotePost);
        $legacyRemoteDirs = (string) file_get_contents($root . '/deploy/legacy-remote-dirs.txt');
        foreach (['assets/weui-v2', 'assets/weui-v3', 'assets/weui-v4'] as $legacyDir) {
            $this->assertStringContainsString($legacyDir, $legacyRemoteDirs);
        }
        foreach ([
            'assets/weui/css/weui.css',
            'assets/weui/css/weuix.css',
            'assets/weui/js/qrcode.js',
            'assets/weui/js/lrz.min.js',
            'assets/weui/js/picker.city.js',
            'assets/weui/js/city.data.js',
            'assets/weui/js/zepto.min.js',
            'assets/weui/js/zepto.weui.js',
        ] as $runtimeAsset) {
            $this->assertStringNotContainsString($runtimeAsset, $deployIgnore);
            $this->assertStringNotContainsString($runtimeAsset, $gitIgnore);
        }
        foreach ([
            'assets/weui/js/axios.min.js',
            'assets/weui/js/clipboard.min.js',
            'assets/weui/js/countUp.min.js',
            'assets/weui/js/docs.js',
            'assets/weui/js/echo.min.js',
            'assets/weui/js/eruda.js',
            'assets/weui/js/f2.min.js',
            'assets/weui/js/f2.pc.js',
            'assets/weui/js/fn.js',
            'assets/weui/js/iscroll-lite.js',
            'assets/weui/js/iscroll-lite.min.js',
            'assets/weui/js/legacy-static-fixtures.js',
            'assets/weui/js/lottie.js',
            'assets/weui/js/macy.js',
            'assets/weui/js/marked.min.js',
            'assets/weui/js/mock.min.js',
            'assets/weui/js/pcas.js',
            'assets/weui/js/php.js',
            'assets/weui/js/playground.js',
            'assets/weui/js/sidebar.js',
            'assets/weui/js/sound.js',
            'assets/weui/js/swipe.js',
            'assets/weui/js/tv.js',
            'assets/weui/js/zepto.fullpage.js',
        ] as $nonRuntimeAsset) {
            $this->assertMatchesRegularExpression(
                '/^' . preg_quote($nonRuntimeAsset, '/') . '$/m',
                $deployIgnore,
                'non-runtime WeUI JS must not enter the deployment payload'
            );
        }
        $weuiPrune = (string) file_get_contents($root . '/deploy/weui-remote-prune.paths');
        $this->assertStringContainsString('assets/weui/demo', $weuiPrune);
        $this->assertStringContainsString('assets/weui/images', $weuiPrune);
        $this->assertStringContainsString('assets/weui/docs', $weuiPrune);
        $this->assertStringContainsString('assets/weui/php', $weuiPrune);
        $this->assertStringContainsString('assets/weui/js/f2.min.js', $weuiPrune);
        $this->assertStringContainsString('assets/weui/js/lottie.js', $weuiPrune);
        foreach ([
            'assets/weui/css/weui.css',
            'assets/weui/css/weuix.css',
            'assets/weui/js/qrcode.js',
            'assets/weui/js/lrz.min.js',
            'assets/weui/js/picker.city.js',
            'assets/weui/js/city.data.js',
            'assets/weui/js/zepto.min.js',
            'assets/weui/js/zepto.weui.js',
        ] as $runtimeAsset) {
            $this->assertStringNotContainsString($runtimeAsset, $deployIgnore);
            $this->assertStringNotContainsString($runtimeAsset, $gitIgnore);
            $this->assertStringNotContainsString($runtimeAsset, $weuiPrune);
        }
        $this->assertStringNotContainsString('rm -rf $REMOTE_PATH/assets/weui-v3"', (string) file_get_contents($root . '/deploy.sh'));
        $this->assertStringNotContainsString('rm -rf $REMOTE_PATH/assets/weui-v4"', (string) file_get_contents($root . '/deploy.sh'));

        $this->assertStringContainsString('location ^~ /app/assets/weui/php/', $rewrite);
        $this->assertStringContainsString('location ^~ /app/assets/weui/demo/', $rewrite);
        $this->assertStringContainsString('^/app/assets/.*\\.(php|phtml|php3|php4|php5|phar|db|sqlite3|sql', $rewrite);

        $this->assertStringContainsString("['php', 'phtml', 'phar', 'sql', 'db', 'sqlite', 'sqlite3']", $devRouter);
    }

    public function testDeploySecretsStayOutOfRepositoryTree(): void
    {
        $root = dirname(__DIR__, 2);
        $deploy = (string) file_get_contents($root . '/deploy.sh');
        $package = (string) file_get_contents($root . '/tools/build-handoff-package.sh');
        $deployIgnore = (string) file_get_contents($root . '/.deployignore');
        $gitIgnore = (string) file_get_contents($root . '/.gitignore');

        $this->assertFileDoesNotExist($root . '/.env.php', '生产 secrets 不应留在仓库工作树根目录');
        $this->assertStringContainsString('DEPLOY_ENV_PHP', $deploy);
        $this->assertStringContainsString('APP_CONFIG_PATH', $deploy);
        $this->assertStringContainsString('$HOME/.config/weixunchong/$APP_NAME', $deploy);
        $this->assertStringNotContainsString('ENV_PHP="$(dirname "$0")/.env.php"', $deploy);
        $this->assertStringContainsString('Refusing to deploy in-tree env secret file', (string) file_get_contents($root . '/tools/deploy-preflight.sh'));
        $this->assertStringContainsString('EXPECTED_REMOTE_PATH="/srv/example.invalid/app"', $deploy);
        $this->assertStringContainsString('REMOTE_PATH must be $EXPECTED_REMOTE_PATH', $deploy);
        $this->assertStringNotContainsString('--include-private-config', $package);
        $this->assertStringContainsString("EXCLUDES+=('./ops/private-config/*')", $package);
        $this->assertStringContainsString("reject_entry_regex '(^|/)ops/private-config/'", $package);

        foreach (['.env.php', '.env', 'env.php', '.env.ssh', '*.pem', '*.key', '*.crt', '*.cer', '*.p12', '*.pfx', 'id_rsa', 'id_ed25519', 'ops/private-config/'] as $pattern) {
            $this->assertMatchesRegularExpression('/^' . preg_quote($pattern, '/') . '$/m', $deployIgnore);
        }
        foreach (['.env.php', 'env.php', '.env', '.env.ssh', '*.pem', '*.key', '*.crt', '*.cer', '*.p12', '*.pfx', 'id_rsa', 'id_ed25519', 'ops/private-config/'] as $pattern) {
            $this->assertMatchesRegularExpression('/^' . preg_quote($pattern, '/') . '$/m', $gitIgnore);
        }
    }

    public function testHistoricalSecretResidueIsDeniedAtHttpBoundary(): void
    {
        $root = dirname(__DIR__, 2);
        $rewrite = (string) file_get_contents($root . '/deploy/nginx-rewrite.conf');

        self::assertStringContainsString('location ~* ^/app/(?:.*\\/)?(?:\\.[^/]+|env\\.php|config\\.local\\.php|id_(?:rsa|ed25519|ecdsa|dsa)|[^/]+\\.(?:pem|key|crt|cer|p12|pfx))$', $rewrite);

        foreach (['/app/.env.ssh', '/app/public/.env', '/app/id_rsa', '/app/public/client.pem'] as $uri) {
            $script = sprintf(
                '$_SERVER["REQUEST_URI"]=%s; ob_start(); include %s; $body=ob_get_clean(); echo http_response_code()."|".$body;',
                var_export($uri, true),
                var_export($root . '/tools/php-dev-router.php', true)
            );
            $output = [];
            $exit = 0;
            exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script), $output, $exit);

            self::assertSame(0, $exit, $uri);
            self::assertSame('404|Not Found', implode("\n", $output), $uri);
        }

        foreach (['/app/assets/../README.md', '/app/admin/assets/../../../README.md', '/app/controllers/wxpreview/../notify-voucher.php'] as $uri) {
            $script = sprintf(
                '$_SERVER["REQUEST_URI"]=%s; $_SERVER["REQUEST_METHOD"]="GET"; ob_start(); include %s; $body=ob_get_clean(); echo http_response_code()."|".$body;',
                var_export($uri, true),
                var_export($root . '/tools/php-dev-router.php', true)
            );
            $output = [];
            $exit = 0;
            exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script), $output, $exit);

            self::assertSame(0, $exit, $uri);
            self::assertSame('404|Not Found', implode("\n", $output), $uri);
        }
    }

    public function testDeployIgnoreExcludesLocalToolCaches(): void
    {
        $deployIgnore = (string) file_get_contents(dirname(__DIR__, 2) . '/.deployignore');

        foreach (['.venv/', '.playwright-cli/', '.playwright-mcp/', '.codegraph/', '.codebase-memory/', '.ralph/', 'node_modules/', 'scripts/', 'tests_list.txt', '.htaccess', 'logs/', 'upload/', 'uploads/', 'rate_limit/', 'core/rate_limit/'] as $pattern) {
            $this->assertMatchesRegularExpression('/^' . preg_quote($pattern, '/') . '$/m', $deployIgnore);
        }
    }

    public function testPhpunitResultCacheIsExcludedAndRemoteCleanupIsScoped(): void
    {
        $root = dirname(__DIR__, 2);
        $deployIgnore = (string) file_get_contents($root . '/.deployignore');
        $remotePost = (string) file_get_contents($root . '/deploy/remote-post.sh');

        self::assertMatchesRegularExpression('/^\/\.phpunit\.result\.cache$/m', $deployIgnore);
        self::assertStringContainsString('rm -f "$REMOTE_PATH/.phpunit.result.cache"', $remotePost);
        self::assertStringNotContainsString('rm -rf "$REMOTE_PATH/.phpunit', $remotePost);
    }

    public function testDeployRestoresRuntimeOwnershipRegardlessOfSenderUid(): void
    {
        $root = dirname(__DIR__, 2);
        $deploy = (string) file_get_contents($root . '/deploy.sh');
        $remotePost = (string) file_get_contents($root . '/deploy/remote-post.sh');

        self::assertSame(2, substr_count($deploy, 'rsync -az --no-owner --no-group'));
        self::assertStringContainsString('chown -R www:www "$REMOTE_PATH"', $remotePost);
        self::assertStringNotContainsString('--from=root:root', $remotePost);
    }

    public function testHistoricalProductionUnneededCandidatesCannotReenterDeploy(): void
    {
        $root = dirname(__DIR__, 2);
        $deployIgnore = (string) file_get_contents($root . '/.deployignore');
        $gitIgnore = (string) file_get_contents($root . '/.gitignore');

        foreach ([
            '.codegraph/' => 'delete-local: generated analysis cache is production-unneeded and should not be preserved locally',
            '.codebase-memory/' => 'delete-local: generated knowledge-graph cache is production-unneeded and should not be preserved locally',
            '.htaccess' => 'keep-local-but-exclude: nginx production ignores .htaccess; do not deploy it',
            'controllers/weixin/WXCertUtil/' => 'keep-local-but-exclude: never rsync merchant cert trees; remote leftovers are pruned after deploy',
            'tests_list.txt' => 'delete-local: ad hoc test inventory is production-unneeded',
            'assets/weui-v2/' => 'delete-local: removed legacy WeUI package must not deploy',
            'assets/weui-v3/' => 'delete-local: removed legacy WeUI package must not deploy',
            'assets/weui-v4/' => 'delete-local: removed legacy WeUI package must not deploy',
        ] as $candidate => $message) {
            $this->assertDeployIgnoreProtectsPath($deployIgnore, $candidate, $message);
        }

        foreach ([
            '.codegraph/' => 'delete-local: generated analysis cache must stay ignored locally',
            '.codebase-memory/' => 'delete-local: generated knowledge-graph cache must stay ignored locally',
            'tests_list.txt' => 'delete-local: ad hoc test inventory must stay ignored locally',
            'assets/weui-v2/' => 'delete-local: removed legacy WeUI package must stay ignored locally',
            'assets/weui-v3/' => 'delete-local: removed legacy WeUI package must stay ignored locally',
            'assets/weui-v4/' => 'delete-local: removed legacy WeUI package must stay ignored locally',
        ] as $candidate => $message) {
            $this->assertIgnoreProtectsPath($gitIgnore, $candidate, $message, '.gitignore');
        }
    }

    public function testRemoteResidueDryRunListIsReviewOnlyAndTightlyScoped(): void
    {
        $root = dirname(__DIR__, 2);
        $listPath = $root . '/deploy/remote-residue-dry-run.paths';
        $this->assertFileExists($listPath);

        $list = (string) file_get_contents($listPath);
        $deploy = (string) file_get_contents($root . '/deploy.sh');
        $remotePost = (string) file_get_contents($root . '/deploy/remote-post.sh');

        $this->assertStringContainsString('dry-run review only', $list);
        $this->assertStringNotContainsString('remote-residue-dry-run.paths', $deploy);
        $this->assertStringNotContainsString('remote-residue-dry-run.paths', $remotePost);
        $this->assertStringContainsString('controllers/weixin/WXCertUtil', $list);

        foreach (array_filter(array_map('trim', explode("\n", $list))) as $path) {
            if ($path === '' || strpos($path, '#') === 0) {
                continue;
            }
            $this->assertStringNotContainsString('$REMOTE_PATH', $path);
            $this->assertStringNotContainsString('*', $path);
            $this->assertStringStartsNotWith('/', $path);
            $this->assertNotContains($path, ['.', 'app', 'www', 'wwwroot', 'controllers', 'core', 'assets', 'deploy']);
            $this->assertStringNotContainsString('..', $path);
        }
    }

    public function testCronReadErrorNeverReplacesAnExistingSchedule(): void
    {
        $dir = APP_ROOT . '/tmp/cron-test-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $this->controlledDeployRoots[] = $dir;
        $this->writeExecutable($dir . '/id', "#!/bin/sh\necho fixture");
        $this->writeExecutable($dir . '/remote', "#!/bin/sh\nshift\nexec env \"\$@\"");
        $this->writeExecutable($dir . '/crontab', <<<'SH'
#!/bin/sh
if [ "$1" = "-" ]; then cat > "$FIXTURE/table"; exit 0; fi
if [ -e "$FIXTURE/table" ]; then cat "$FIXTURE/table"; exit 0; fi
case "$MODE" in
  unreadable) echo "cannot read spool" >&2; exit 1 ;;
  empty) echo "no crontab for $(id -un)" >&2; exit 1 ;;
  existing) echo '0 3 * * * /opt/keep-backup' ;;
esac
SH
        );
        foreach (['unreadable', 'empty', 'existing'] as $mode) {
            $run = $this->runFixtureCommand($dir, ['bash', APP_ROOT . '/tools/deploy-sync-cron.sh'], [
                'SSH_CMD' => $dir . '/remote', 'PATH' => $dir . ':' . getenv('PATH'), 'FIXTURE' => $dir,
                'MODE' => $mode, 'USER' => 'fixture', 'HOST' => 'fixture.invalid', 'DRY_RUN' => '',
                'REMOTE_PATH' => '/srv/example.invalid/app',
            ]);
            if ($mode === 'unreadable') {
                self::assertNotSame(0, $run['exit'], $run['output']);
                self::assertFileDoesNotExist($dir . '/table');
                continue;
            }
            self::assertSame(0, $run['exit'], $run['output']);
            $table = file_get_contents($dir . '/table');
            self::assertSame(1, substr_count($table, 'bin/console delivery:process'));
            self::assertSame($mode === 'existing', strpos($table, '/opt/keep-backup') !== false);
            unlink($dir . '/table');
        }
    }

    public function testDeployShExposesCronSyncOption(): void
    {
        $root = dirname(__DIR__, 2);
        $deploy = (string) file_get_contents($root . '/deploy.sh');
        $cron = (string) file_get_contents($root . '/tools/deploy-sync-cron.sh');
        $deployIgnore = (string) file_get_contents($root . '/.deployignore');

        $this->assertStringContainsString('--sync-cron', $deploy);
        $this->assertStringContainsString('tools/deploy-sync-cron.sh', $deploy);
        $this->assertStringContainsString('local tasks/crontab.example', $cron);
        $this->assertStringContainsString('CRON_ENTRIES="$(awk', $cron);
        $this->assertStringContainsString('CRON_PAYLOAD="$(printf', $cron);
        $this->assertStringContainsString('base64 --decode', $cron);
        $this->assertStringContainsString('No bin/console cron entries received from deploy client', $cron);
        $this->assertStringContainsString('chown -R www:www "$REMOTE_PATH"', (string) file_get_contents($root . '/deploy/remote-post.sh'));
        $this->assertStringContainsString('rm -rf "$REMOTE_PATH/tasks"', (string) file_get_contents($root . '/deploy/remote-post.sh'));
        $this->assertStringContainsString('set -euo pipefail', $cron);
        $this->assertMatchesRegularExpression('/^tasks\/$/m', $deployIgnore);
        $this->assertStringContainsString('fixture-retired-queue', $cron);
        $this->assertStringContainsString('fixture-retired-refund', $cron);
        $this->assertStringContainsString('app "/bin/console audit:invariants") { next }', $cron);
        foreach (['delivery:process', 'delivery:expire-public', 'delivery:purge-artifacts', 'delivery:recover-expedited'] as $deliveryCommand) {
            $this->assertStringContainsString('app "/bin/console ' . $deliveryCommand . '") { next }', $cron);
            $this->assertStringContainsString('"$APP_DIR/bin/console $command"', $cron);
        }
        $this->assertStringContainsString('Missing managed delivery cron entries:', $cron);
    }

    public function testDeployShHelpDoesNotRequireSshConfiguration(): void
    {
        $deploy = (string) file_get_contents(dirname(__DIR__, 2) . '/deploy.sh');
        $helpPosition = strpos($deploy, '--help|-h');
        $keyCheckPosition = strpos($deploy, 'Key file $KEY_FILE not found');

        $this->assertIsInt($helpPosition);
        $this->assertIsInt($keyCheckPosition);
        $this->assertLessThan($keyCheckPosition, $helpPosition);
    }

    public function testDeployConfigUsesCommonRepositoryNameInsideLinkedWorktree(): void
    {
        $parent = sys_get_temp_dir() . '/wxc-deploy-config-' . bin2hex(random_bytes(8));
        $main = $parent . '/main-repo';
        $linked = $parent . '/release-worktree';
        $this->controlledDeployRoots[] = $parent;
        mkdir($main, 0777, true);
        $this->copyDeployFixture($main);

        foreach ([
            ['git', 'init', '-q'],
            ['git', 'config', 'user.email', 'deploy-config@example.invalid'],
            ['git', 'config', 'user.name', 'Deploy Config Test'],
            ['git', 'add', '--', 'deploy.sh'],
            ['git', 'commit', '-q', '-m', 'fixture'],
            ['git', 'worktree', 'add', '-q', '-b', 'release', $linked],
        ] as $command) {
            $result = $this->runFixtureCommand($main, $command);
            $this->assertSame(0, $result['exit'], $result['output']);
        }

        $result = $this->runFixtureCommand($linked, ['bash', './deploy.sh'], [
            'HOME' => $parent . '/home',
            'APP_CONFIG_PATH' => '',
            'APP_CONFIG_DIR' => '',
            'DEPLOY_CONFIG_DIR' => '',
            'DEPLOY_ENV_PHP' => '',
        ]);
        $this->assertNotSame(0, $result['exit']);
        $this->assertStringContainsString($parent . '/home/.config/weixunchong/main-repo/.env.php', $result['output']);
        $this->assertStringNotContainsString('/weixunchong/release-worktree/.env.php', $result['output']);
    }

    public function testAppNginx404UsesRepositoryOwnedFriendlyPage(): void
    {
        $root = dirname(__DIR__, 2);
        $rewrite = (string) file_get_contents($root . '/deploy/nginx-rewrite.conf');
        $html = (string) file_get_contents($root . '/public/404.html');

        $this->assertStringContainsString('location = /app/index.php', $rewrite);
        $this->assertStringContainsString('fastcgi_intercept_errors off;', $rewrite);
        $this->assertStringContainsString('<html lang="zh-CN">', $html);
        $this->assertStringContainsString('找不到这个页面', $html);
        $this->assertStringContainsString('/app/', $html);
    }

    public function testWxpreviewPublicRouteIsMirroredInNginxRewrite(): void
    {
        $root = dirname(__DIR__, 2);
        $rewrite = (string) file_get_contents($root . '/deploy/nginx-rewrite.conf');
        $orderDetail = (string) file_get_contents($root . '/views/pages/order/detail.php');

        $this->assertStringContainsString('/wxpreview/', $orderDetail);
        $this->assertStringContainsString('location ~ ^/wxpreview/', $rewrite);
        $this->assertStringContainsString('/app/controllers/wxpreview/index.php', $rewrite);
    }

    public function testAppNginxBlocksSourceDirectoriesFromHttp(): void
    {
        $rewrite = (string) file_get_contents(dirname(__DIR__, 2) . '/deploy/nginx-rewrite.conf');

        foreach ([
            '/app/vendor/',
            '/app/tasks/',
            '/app/bin/',
            '/app/core/',
            '/app/config/',
            '/app/database/',
            '/app/scripts/',
            '/app/tools/',
            '/app/tests/',
            '/app/logs/',
            '/app/rate_limit/',
            '/app/views/',
            '/app/controllers/',
            '/app/admin/controllers/',
            '/app/admin/views/',
            '/app/admin/config/',
            '/app/admin/AdminRouter.php',
            '/app/admin/DashboardController.php',
            '/app/.env.php',
            '/app/env.php',
            '/app/config.local.php',
        ] as $prefix) {
            $this->assertStringContainsString('location ^~ ' . $prefix, $rewrite);
        }
        $this->assertStringNotContainsString('location ~* ^/app/(vendor|tasks|bin)/', $rewrite);
        $this->assertStringContainsString('location = /app/admin/index.php', $rewrite);
        $this->assertStringContainsString('location = /app/admin/health.php', $rewrite);
        $this->assertStringContainsString('location = /app/controllers/wxpreview/index.php', $rewrite);
    }

    public function testLegacyNotifyVoucherScriptsReturn410AtNginxLayer(): void
    {
        $rewrite = (string) file_get_contents(dirname(__DIR__, 2) . '/deploy/nginx-rewrite.conf');

        $this->assertStringContainsString('location ^~ /app/controllers/notify-voucher.php', $rewrite);
        $this->assertStringContainsString('return 410;', $rewrite);
    }

    public function testDeployShSyncsNginxRewriteAndCleansLegacyRemoteDirs(): void
    {
        $root = dirname(__DIR__, 2);
        $deploy = (string) file_get_contents($root . '/deploy.sh');
        $remotePost = (string) file_get_contents($root . '/deploy/remote-post.sh');
        $legacy = (string) file_get_contents($root . '/deploy/legacy-remote-dirs.txt');

        $this->assertStringContainsString('--sync-nginx', $deploy);
        $this->assertStringContainsString('--nginx-only', $deploy);
        $this->assertStringContainsString('sync_nginx_rewrite', $deploy);
        $this->assertStringContainsString('verify_legacy_notify_410', $deploy);
        $this->assertStringContainsString('legacy-remote-dirs.txt', $remotePost);
        $this->assertMatchesRegularExpression('/^dashboard$/m', $legacy);
        $this->assertMatchesRegularExpression('/^assets\\/prototype$/m', $legacy);
        $this->assertMatchesRegularExpression('/^admin\\/prototypes$/m', $legacy);
        $this->assertMatchesRegularExpression('/^controllers\\/weixin\\/WXCertUtil$/m', $legacy);
    }

    public function testDeployShRunsReleaseVerificationBeforeRsyncOnRealDeploys(): void
    {
        $root = dirname(__DIR__, 2);
        $deploy = (string) file_get_contents($root . '/deploy.sh');
        $composer = (string) file_get_contents($root . '/composer.json');

        $ciGatePosition = strpos($deploy, "\n    run_release_verification_gate\n");
        $rsyncSectionPosition = strpos($deploy, "--exclude-from='.deployignore'");

        $this->assertIsInt($ciGatePosition);
        $this->assertIsInt($rsyncSectionPosition);
        $this->assertLessThan($rsyncSectionPosition, $ciGatePosition);
        $this->assertStringContainsString('release verification predeploy gate', $deploy);
        $this->assertStringNotContainsString('DEPLOY_SKIP_COMPOSER_CI', $deploy);
        $this->assertStringContainsString('tools/ci-receipt.sh verify', $deploy);
        $this->assertStringContainsString('WXC_RELEASE_VERIFIED=1 bash tools/ci-receipt.sh write', $composer);
    }

    public function testDeployUsesReservedFixtureHostByDefault(): void
    {
        $result = $this->runControlledDeployScenario('default-host');

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertStringContainsString('Target: deploy-test@192.0.2.42:', $result['output']);
    }

    public function testDeployRejectsConflictingHostBeforeAnyTransport(): void
    {
        foreach (['wrong-env-host', 'wrong-config-host'] as $scenario) {
            $result = $this->runControlledDeployScenario($scenario);

            $this->assertNotSame(0, $result['exit'], $scenario);
            $this->assertStringContainsString('must be 192.0.2.42', $result['output']);
            $this->assertSame('', $result['log'], $scenario);
        }
    }

    public function testDeployReusesValidCiReceiptWithoutDroppingRemoteGates(): void
    {
        $result = $this->runControlledDeployScenario('valid-ci-receipt');

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertStringContainsString('Reusing verified release receipt', $result['output']);
        $this->assertSame(1, substr_count($result['log'], "composer\n"), '快路径只构建一次独立 production vendor 缓存');
        foreach (['app-rsync', 'vendor-rsync', 'remote-post', 'nginx-rsync', 'nginx-reload'] as $phase) {
            $this->assertSame(1, $this->phaseAttempts($result['log'], $phase), $phase . ' 门禁不得被 receipt 跳过');
        }
        $this->assertSame(3, $this->phaseAttempts($result['log'], 'health'), '410、前台与 admin health 三项门禁不得被 receipt 跳过');
        $this->assertDevVendorRestored($result['root']);
    }

    public function testDeployStopsWhenSuccessfulCiDoesNotProduceValidReceipt(): void
    {
        $result = $this->runControlledDeployScenario('missing-ci-receipt');

        $this->assertNotSame(0, $result['exit'], $result['output']);
        $this->assertStringContainsString('gate failed', $result['output']);
        $this->assertSame(0, $this->phaseAttempts($result['log'], 'app-rsync'));
        $this->assertSame(0, $this->phaseAttempts($result['log'], 'vendor-rsync'));
    }

    public function testCiReceiptFailsClosedWhenGitStateOrAgeChanges(): void
    {
        $root = $this->createCiReceiptFixture();
        $receipt = $root . '/tmp/release-ci.receipt';
        $environment = [
            'WXC_CI_RECEIPT' => $receipt,
            'WXC_CI_RECEIPT_MAX_AGE_SECONDS' => '1800',
            'WXC_RELEASE_VERIFIED' => '1',
        ];

        $unverified = $this->runFixtureCommand(
            $root,
            ['bash', 'tools/ci-receipt.sh', 'write'],
            ['WXC_CI_RECEIPT' => $receipt]
        );
        $this->assertNotSame(0, $unverified['exit'], '直接写 receipt 必须 fail closed');
        $this->assertFileDoesNotExist($receipt);

        $written = $this->runFixtureCommand($root, ['bash', 'tools/ci-receipt.sh', 'write'], $environment);
        $this->assertSame(0, $written['exit'], $written['output']);
        $this->assertFileExists($receipt);
        $this->assertStringContainsString("profile=release-v2\n", (string) file_get_contents($receipt));
        $verified = $this->runFixtureCommand($root, ['bash', 'tools/ci-receipt.sh', 'verify'], $environment);
        $this->assertSame(0, $verified['exit'], $verified['output']);

        file_put_contents($root . '/app.php', "<?php\n// dirty\n");
        $dirty = $this->runFixtureCommand($root, ['bash', 'tools/ci-receipt.sh', 'verify'], $environment);
        $this->assertNotSame(0, $dirty['exit'], 'tracked 变更必须使 receipt 失效');
        $dirtyWrite = $this->runFixtureCommand($root, ['bash', 'tools/ci-receipt.sh', 'write'], $environment);
        $this->assertNotSame(0, $dirtyWrite['exit'], '脏工作树不能把未生成凭据报告为成功');
        $this->assertFileDoesNotExist($receipt);

        file_put_contents($root . '/app.php', "<?php\n");
        $restored = $this->runFixtureCommand($root, ['bash', 'tools/ci-receipt.sh', 'write'], $environment);
        $this->assertSame(0, $restored['exit'], $restored['output']);
        file_put_contents($root . '/new-runtime.php', "<?php\n");
        $untracked = $this->runFixtureCommand($root, ['bash', 'tools/ci-receipt.sh', 'verify'], $environment);
        $this->assertNotSame(0, $untracked['exit'], '未跟踪运行时代码必须使 receipt 失效');
        unlink($root . '/new-runtime.php');

        $newHead = $this->runFixtureCommand($root, ['git', 'commit', '--allow-empty', '-m', 'new head']);
        $this->assertSame(0, $newHead['exit'], $newHead['output']);
        $headChanged = $this->runFixtureCommand($root, ['bash', 'tools/ci-receipt.sh', 'verify'], $environment);
        $this->assertNotSame(0, $headChanged['exit'], 'HEAD 变化必须使 receipt 失效');

        $rewritten = $this->runFixtureCommand($root, ['bash', 'tools/ci-receipt.sh', 'write'], $environment);
        $this->assertSame(0, $rewritten['exit'], $rewritten['output']);
        $indexFile = $root . '/.git/index';
        $indexBackup = (string) file_get_contents($indexFile);
        file_put_contents($indexFile, 'corrupt');
        $corruptIndex = $this->runFixtureCommand($root, ['bash', 'tools/ci-receipt.sh', 'verify'], $environment);
        $this->assertNotSame(0, $corruptIndex['exit'], 'git status 失败不能被当成干净工作树');
        file_put_contents($indexFile, $indexBackup);
        $recovered = $this->runFixtureCommand($root, ['bash', 'tools/ci-receipt.sh', 'verify'], $environment);
        $this->assertSame(0, $recovered['exit'], $recovered['output']);
        $contents = (string) file_get_contents($receipt);
        file_put_contents($receipt, preg_replace('/^created_at=\d+$/m', 'created_at=1', $contents));
        $expired = $this->runFixtureCommand($root, ['bash', 'tools/ci-receipt.sh', 'verify'], $environment);
        $this->assertNotSame(0, $expired['exit'], '过期 receipt 必须使 deploy 回到完整 CI');
    }

    public function testProductionCacheRefreshesClassMapWithUnchangedLockFile(): void
    {
        $root = APP_ROOT . '/tmp/vendor-test-' . bin2hex(random_bytes(6));
        $this->controlledDeployRoots[] = $root;
        mkdir($root . '/core', 0700, true);
        mkdir($root . '/controllers');
        file_put_contents($root . '/composer.json', '{"name":"test/cache","autoload":{"classmap":["core/","controllers/"]}}');
        $deploy = file_get_contents(APP_ROOT . '/deploy.sh');
        $start = strpos($deploy, 'production_lock_hash()');
        $functions = substr($deploy, $start, strpos($deploy, 'run_transport_phase()') - $start);
        $script = <<<'SH'
set -eu
ROOT=$PWD
detect_composer_bin() { echo "$PHP_BIN $COMPOSER_PHAR"; }
assert_no_dev_vendor() { test ! -d "$1/phpunit"; }
SH;
        $script .= "\n" . $functions . "\nprepare_production_vendor\n";
        $env = ['PHP_BIN' => PHP_BINARY, 'COMPOSER_PHAR' => APP_ROOT . '/composer.phar', 'COMPOSER_DISABLE_NETWORK' => '1',
            'COMPOSER_HOME' => $root . '/home', 'DEPLOY_SKIP_COMPOSER' => '0'];
        $initial = $this->runFixtureCommand($root, [PHP_BINARY, APP_ROOT . '/composer.phar', 'update', '--no-install', '--no-interaction'], $env);
        self::assertSame(0, $initial['exit'], $initial['output']);
        foreach (['Original', 'Replacement'] as $name) {
            file_put_contents($root . '/core/ClassFile.php', '<?php class ' . $name . ' {}');
            $run = $this->runFixtureCommand($root, ['bash', '-c', $script], $env);
            self::assertSame(0, $run['exit'], $run['output']);
            $map = require $root . '/tmp/vendor-prod/project/vendor/composer/autoload_classmap.php';
            self::assertArrayHasKey($name, $map);
        }
        self::assertArrayNotHasKey('Original', $map);
    }

    public function testDeployPayloadFailsClosedOnDevelopmentVendor(): void
    {
        $root = dirname(__DIR__, 2);
        $deploy = (string) file_get_contents($root . '/deploy.sh');
        $remotePost = (string) file_get_contents($root . '/deploy/remote-post.sh');

        $preparePosition = strpos($deploy, "\n    prepare_production_vendor\n");
        $rsyncPosition = strpos($deploy, "--exclude-from='.deployignore'");

        $this->assertIsInt($preparePosition);
        $this->assertIsInt($rsyncPosition);
        $this->assertLessThan($rsyncPosition, $preparePosition);
        $this->assertStringContainsString('install --no-dev --optimize-autoloader', $deploy);
        $this->assertStringContainsString('COMPOSER_VENDOR_DIR=', $deploy);
        $this->assertStringContainsString('layout=in-project-vendor', $deploy);
        $this->assertStringContainsString('ln -sfn "$ROOT/core" "$stage/core"', $deploy);
        $this->assertStringContainsString('--working-dir="$stage"', $deploy);
        $this->assertStringNotContainsString('COMPOSER_VENDOR_DIR="$cache_root" $COMPOSER_BIN install', $deploy);
        $this->assertStringContainsString('--exclude vendor/', $deploy);
        $this->assertStringContainsString('run_transport_phase "vendor-rsync" rsync', $deploy);
        $this->assertStringContainsString('assert_no_dev_vendor', $deploy);
        $this->assertStringContainsString('DEPLOY_SKIP_COMPOSER=1 requires a production-only vendor', $deploy);
        $this->assertStringContainsString('Production vendor preparation requires Composer', $deploy);
        $this->assertStringContainsString('trap cleanup_deploy_workspace EXIT', $deploy);
        $this->assertStringContainsString('run_transport_phase "app-rsync" rsync', $deploy);
        $this->assertStringContainsString('run_transport_phase "remote-post" run_remote_post', $deploy);
        $this->assertStringContainsString('run_transport_phase "nginx-reload" reload_nginx_remote', $deploy);
        $this->assertStringContainsString('run_transport_phase "nginx-rsync"', $deploy);
        $this->assertStringContainsString('if [ "$exit_code" -ne 255 ]', $deploy);
        $this->assertStringContainsString('transport failure exhausted 2 attempts', $deploy);
        $this->assertStringContainsString('DEPLOY_RETRY_DELAY_SECONDS', $deploy);
        $this->assertStringContainsString('ControlMaster=auto', $deploy);
        $this->assertStringContainsString('ControlPersist=30s', $deploy);
        $this->assertStringContainsString('phase=$label attempt=$attempt exit=$exit_code duration=${duration}s', $deploy);

        foreach (['phpunit', 'phpstan', 'bin/phpunit', 'bin/phpstan'] as $devPath) {
            $this->assertStringContainsString($devPath, $deploy);
        }
        foreach (['vendor/phpunit', 'vendor/phpstan', 'vendor/bin/phpunit', 'vendor/bin/phpstan'] as $devPath) {
            $this->assertStringContainsString($devPath, $remotePost);
        }
        $this->assertStringContainsString('Development dependency remains in production payload', $remotePost);
    }

    public function testDeployRetriesOneAppTransportFailureThenCompletesAllPhases(): void
    {
        $result = $this->runControlledDeployScenario('app-255-then-0');

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertSame(2, $this->phaseAttempts($result['log'], 'app-rsync'));
        $this->assertSame(1, $this->phaseAttempts($result['log'], 'remote-post'));
        $this->assertSame(1, $this->phaseAttempts($result['log'], 'nginx-rsync'));
        $this->assertSame(1, $this->phaseAttempts($result['log'], 'nginx-reload'));
        $this->assertDevVendorRestored($result['root']);
    }

    public function testDeployStopsAfterTwoAppTransportFailuresAndRestoresDevVendor(): void
    {
        $result = $this->runControlledDeployScenario('app-255-always');

        $this->assertNotSame(0, $result['exit'], $result['output']);
        $this->assertSame(2, $this->phaseAttempts($result['log'], 'app-rsync'));
        $this->assertSame(0, $this->phaseAttempts($result['log'], 'remote-post'));
        $this->assertSame(0, $this->phaseAttempts($result['log'], 'nginx-rsync'));
        $this->assertDevVendorRestored($result['root']);
    }

    public function testDeployDoesNotRetryAppPermissionOrSemanticFailure(): void
    {
        $result = $this->runControlledDeployScenario('app-semantic');

        $this->assertNotSame(0, $result['exit'], $result['output']);
        $this->assertSame(1, $this->phaseAttempts($result['log'], 'app-rsync'));
        $this->assertSame(0, $this->phaseAttempts($result['log'], 'remote-post'));
        $this->assertSame(0, $this->phaseAttempts($result['log'], 'nginx-rsync'));
        $this->assertDevVendorRestored($result['root']);
    }

    public function testDeployRetriesOnlyTransportFailureForRemotePost(): void
    {
        $transport = $this->runControlledDeployScenario('remote-255-then-0');
        $semantic = $this->runControlledDeployScenario('remote-semantic');

        $this->assertSame(0, $transport['exit'], $transport['output']);
        $this->assertSame(2, $this->phaseAttempts($transport['log'], 'remote-post'));
        $this->assertSame(1, $this->phaseAttempts($transport['log'], 'nginx-rsync'));
        $this->assertDevVendorRestored($transport['root']);

        $this->assertNotSame(0, $semantic['exit'], $semantic['output']);
        $this->assertSame(1, $this->phaseAttempts($semantic['log'], 'remote-post'));
        $this->assertSame(0, $this->phaseAttempts($semantic['log'], 'nginx-rsync'));
        $this->assertDevVendorRestored($semantic['root']);
    }

    public function testDeployCapsRemotePostTransportFailuresAtTwoAttempts(): void
    {
        $result = $this->runControlledDeployScenario('remote-255-always');

        $this->assertNotSame(0, $result['exit'], $result['output']);
        $this->assertSame(2, $this->phaseAttempts($result['log'], 'remote-post'));
        $this->assertSame(0, $this->phaseAttempts($result['log'], 'nginx-rsync'));
        $this->assertDevVendorRestored($result['root']);
    }

    public function testDeployRetriesOneNginxTransportFailureThenContinues(): void
    {
        $result = $this->runControlledDeployScenario('nginx-255-then-0');

        $this->assertSame(0, $result['exit'], $result['output']);
        $this->assertSame(2, $this->phaseAttempts($result['log'], 'nginx-rsync'));
        $this->assertSame(1, $this->phaseAttempts($result['log'], 'nginx-reload'));
        $this->assertGreaterThan(0, $this->phaseAttempts($result['log'], 'health'));
        $this->assertDevVendorRestored($result['root']);
    }

    public function testDeployCapsNginxReloadTransportFailuresAndSkipsHealth(): void
    {
        $result = $this->runControlledDeployScenario('nginx-reload-255-always');

        $this->assertNotSame(0, $result['exit'], $result['output']);
        $this->assertSame(2, $this->phaseAttempts($result['log'], 'nginx-reload'));
        $this->assertSame(0, $this->phaseAttempts($result['log'], 'health'));
        $this->assertDevVendorRestored($result['root']);
    }

    public function testDeployDoesNotRetryNginxSemanticFailureOrRunLaterPhases(): void
    {
        $result = $this->runControlledDeployScenario('nginx-semantic');

        $this->assertNotSame(0, $result['exit'], $result['output']);
        $this->assertSame(1, $this->phaseAttempts($result['log'], 'nginx-rsync'));
        $this->assertSame(0, $this->phaseAttempts($result['log'], 'nginx-reload'));
        $this->assertSame(0, $this->phaseAttempts($result['log'], 'health'));
        $this->assertDevVendorRestored($result['root']);
    }

    public function testDeployPathMustStayInsideOwnedAppRoot(): void
    {
        $deploy = (string) file_get_contents(dirname(__DIR__, 2) . '/deploy.sh');

        $this->assertStringContainsString('EXPECTED_REMOTE_PATH="/srv/example.invalid/app"', $deploy);
        $this->assertStringContainsString('[ "$REMOTE_PATH" != "$EXPECTED_REMOTE_PATH" ]', $deploy);
        $this->assertStringContainsString('ERROR: REMOTE_PATH must be $EXPECTED_REMOTE_PATH', $deploy);
        $this->assertStringNotContainsString('REMOTE_PATH%/app', $deploy);
    }

    public function testHandoffPackageBuilderIsReproducibleAndSecretSafeByDefault(): void
    {
        $root = dirname(__DIR__, 2);
        $script = (string) file_get_contents($root . '/tools/build-handoff-package.sh');
        $readme = (string) file_get_contents($root . '/README.md');

        $this->assertStringContainsString('tmp/pkg_1.zip', $script);
        $this->assertStringContainsString("require_entry \"\$required\"", $script);
        $this->assertStringContainsString('grep -Fxq "$path" <<< "$LIST"', $script);
        $this->assertStringContainsString('grep -Eq "$pattern" <<< "$LIST"', $script);
        $this->assertStringNotContainsString('printf \'%s\\n\' "$LIST" | grep', $script);
        foreach ([
            'README.md',
            'CONTEXT.md',
            'deploy.sh',
            'composer.lock',
            'assets/weui/css/weui.css',
            'assets/weui/css/weuix.css',
            'assets/weui/js/qrcode.js',
            'assets/weui/js/lrz.min.js',
            'assets/weui/js/picker.city.js',
            'assets/weui/js/city.data.js',
            'assets/weui/js/zepto.min.js',
            'assets/weui/js/zepto.weui.js',
            'tests/unit/DeploymentScriptContractTest.php',
        ] as $entry) {
            $this->assertStringContainsString($entry, $script);
        }
        $this->assertStringNotContainsString('assets/weui-v3/js/qrcode.js', $script);
        $this->assertStringNotContainsString('assets/weui-v4/css/weui.css', $script);
        foreach (['HANDOFF.md', 'SUPERAGENTS.md', 'module-dev-map.txt', 'CLAUDE.md'] as $removedEntry) {
            $this->assertStringNotContainsString($removedEntry, $script);
        }
        foreach ([
            './.git/*', './vendor/*', './node_modules/*', './logs/*', './tmp/*',
            './upload/*', './uploads/*', './rate_limit/*', './core/rate_limit/*',
            './cache/*', './storage/*', './.phpunit.cache/*', './.venv/*',
            './.claude/*', './.cursor/*', './.hermes/*', './.ralph/*', './.od-skills/*',
            './.githooks/*', './scripts/*', './.DS_Store', '*/.DS_Store',
            './filemap.tsv', './.mcp.json', './.cursorignore',
            './.env.php', './.env.php.test', './.env', './.env.ssh',
            './*.pem', './*.key', './*.crt', './*.cer', './*.p12', './*.pfx',
            './id_rsa', './id_ed25519',
        ] as $pattern) {
            $this->assertStringContainsString($pattern, $script);
        }
        foreach (['env/private config', 'cert/key material', 'runtime data', 'local caches', 'agent/cache directories', 'local agent configuration/hooks', 'system cache'] as $guard) {
            $this->assertStringContainsString($guard, $script);
        }
        $this->assertStringContainsString('bash tools/build-handoff-package.sh', $readme);
        $this->assertStringContainsString('真实密钥资料仅在明确授权时单独交付', $readme);
    }

    public function testDeployHealthCheckFailsClosedAndParsesJsonWithPhp(): void
    {
        $deploy = (string) file_get_contents(dirname(__DIR__, 2) . '/deploy.sh');

        $this->assertStringContainsString('parse_health_status()', $deploy);
        $this->assertStringContainsString('json_decode($body, true)', $deploy);
        $this->assertStringContainsString('DEPLOY_ALLOW_DEGRADED_HEALTH', $deploy);
        $this->assertStringContainsString('Dashboard health check FAILED', $deploy);
        $this->assertStringContainsString('exit 1', $deploy);
        $this->assertStringNotContainsString('Dashboard health check WARNING', $deploy);
    }

    public function testNginxRewriteDeniesDirectPhpControllersExceptExplicitEntrypoints(): void
    {
        $rewrite = (string) file_get_contents(dirname(__DIR__, 2) . '/deploy/nginx-rewrite.conf');

        $this->assertStringNotContainsString('if ($uri ~* ^/app/controllers/.*\\.php$)', $rewrite);
        $this->assertStringNotContainsString('if ($uri ~* ^/app/admin/.*\\.php$)', $rewrite);
        $this->assertStringNotContainsString('location ~* ^/app/(controllers|admin)/.*\\.php$', $rewrite);
        $this->assertStringContainsString('location ^~ /app/controllers/', $rewrite);
        $this->assertStringContainsString('location ^~ /app/admin/controllers/', $rewrite);
        $this->assertStringContainsString('location = /app/admin/index.php', $rewrite);
        $this->assertStringContainsString('location = /app/admin/health.php', $rewrite);
        $this->assertStringContainsString('location = /app/controllers/wxpreview/index.php', $rewrite);
        $this->assertStringContainsString('internal;', $rewrite);
    }

    private function assertDeployIgnoreProtectsPath(string $deployIgnore, string $path, string $message): void
    {
        $this->assertIgnoreProtectsPath($deployIgnore, $path, $message, '.deployignore');
    }

    /**
     * @return array{exit: int, output: string, log: string, root: string}
     */
    private function runControlledDeployScenario(string $scenario): array
    {
        $sourceRoot = dirname(__DIR__, 2);
        $root = sys_get_temp_dir() . '/wxc-deploy-contract-' . bin2hex(random_bytes(8));
        $bin = $root . '/adapter-bin';
        $this->controlledDeployRoots[] = $root;

        foreach ([$root, $bin, $root . '/deploy', $root . '/tools', $root . '/vendor/phpunit', $root . '/vendor/phpstan', $root . '/vendor/bin'] as $directory) {
            if (!mkdir($directory, 0777, true) && !is_dir($directory)) {
                $this->fail('Unable to create controlled deploy fixture: ' . $directory);
            }
        }

        foreach ([
            'deploy/remote-post.sh',
            'deploy/nginx-rewrite.conf',
            'tools/deploy-preflight.sh',
            '.deployignore',
            'composer.json',
        ] as $relativePath) {
            $target = $root . '/' . $relativePath;
            if (!copy($sourceRoot . '/' . $relativePath, $target)) {
                $this->fail('Unable to copy controlled deploy fixture file: ' . $relativePath);
            }
        }

        $this->copyDeployFixture($root);
        touch($root . '/vendor/bin/phpunit');
        touch($root . '/vendor/bin/phpstan');
        touch($root . '/deploy-key');
        file_put_contents($root . '/adapter.log', '');

        $this->writeExecutable($bin . '/composer', <<<'BASH'
#!/usr/bin/env bash
set -eu
printf 'composer\n' >> "$DEPLOY_ADAPTER_LOG"
vendor_dir="${COMPOSER_VENDOR_DIR:-vendor}"
mkdir -p "$vendor_dir/bin"
touch "$vendor_dir/autoload.php"
case " $* " in
  *" ci "*)
    if [ "$DEPLOY_ADAPTER_SCENARIO" != "missing-ci-receipt" ]; then
      touch "$DEPLOY_ADAPTER_STATE/ci-verified"
    fi
    ;;
  *" --no-dev "*)
    rm -rf "$vendor_dir/phpunit" "$vendor_dir/phpstan" "$vendor_dir/bin/phpunit" "$vendor_dir/bin/phpstan"
    ;;
  *" install "*)
    mkdir -p vendor/phpunit vendor/phpstan vendor/bin
    touch vendor/bin/phpunit vendor/bin/phpstan
    ;;
esac
BASH
        );
        $this->writeExecutable($root . '/tools/ci-receipt.sh', <<<'BASH'
#!/usr/bin/env bash
set -eu
if [ "${1:-}" = "verify" ]; then
    if [ "$DEPLOY_ADAPTER_SCENARIO" = "valid-ci-receipt" ] || [ -f "$DEPLOY_ADAPTER_STATE/ci-verified" ]; then
        exit 0
    fi
fi
exit 1
BASH
        );
        $this->writeExecutable($bin . '/rsync', <<<'BASH'
#!/usr/bin/env bash
set -eu
case " $* " in
  *deploy/nginx-rewrite.conf*) phase=nginx-rsync ;;
  *.wxc-lock-hash*) phase=vendor-rsync ;;
  *) phase=app-rsync ;;
esac
count_file="$DEPLOY_ADAPTER_STATE/$phase"
attempt=1
if [ -f "$count_file" ]; then attempt=$(( $(cat "$count_file") + 1 )); fi
printf '%s' "$attempt" > "$count_file"
printf '%s attempt=%s\n' "$phase" "$attempt" >> "$DEPLOY_ADAPTER_LOG"
case "$DEPLOY_ADAPTER_SCENARIO:$phase:$attempt" in
  app-255-then-0:app-rsync:1|nginx-255-then-0:nginx-rsync:1) exit 255 ;;
  app-255-always:app-rsync:*) exit 255 ;;
  app-semantic:app-rsync:1|nginx-semantic:nginx-rsync:1) exit 23 ;;
esac
BASH
        );
        $this->writeExecutable($bin . '/ssh', <<<'BASH'
#!/usr/bin/env bash
set -eu
case " $* " in
  *" -O exit "*) phase=control-close ;;
  *REMOTE_PATH=*) phase=remote-post ;;
  *) phase=nginx-reload ;;
esac
count_file="$DEPLOY_ADAPTER_STATE/$phase"
attempt=1
if [ -f "$count_file" ]; then attempt=$(( $(cat "$count_file") + 1 )); fi
printf '%s' "$attempt" > "$count_file"
printf '%s attempt=%s\n' "$phase" "$attempt" >> "$DEPLOY_ADAPTER_LOG"
case "$DEPLOY_ADAPTER_SCENARIO:$phase:$attempt" in
  remote-255-then-0:remote-post:1) exit 255 ;;
  remote-255-always:remote-post:*|nginx-reload-255-always:nginx-reload:*) exit 255 ;;
  remote-semantic:remote-post:1) exit 1 ;;
esac
BASH
        );
        $this->writeExecutable($bin . '/curl', <<<'BASH'
#!/usr/bin/env bash
set -eu
printf 'health attempt=1\n' >> "$DEPLOY_ADAPTER_LOG"
case " $* " in
  *notify-voucher.php*) printf '410' ;;
  *"%{http_code}"*) printf '200' ;;
  *) printf '{"status":"ok"}' ;;
esac
BASH
        );

        $environment = getenv();
        unset(
            $environment['APP_CONFIG_PATH'],
            $environment['APP_CONFIG_DIR'],
            $environment['DEPLOY_CONFIG_DIR'],
            $environment['DEPLOY_ENV_PHP']
        );
        $environment['PATH'] = $bin . ':' . (string) getenv('PATH');
        $environment['DEPLOY_CONFIG_DIR'] = $root;
        $environment['DEPLOY_HOST'] = $scenario === 'wrong-env-host' ? 'controlled.invalid' : '192.0.2.42';
        if ($scenario === 'default-host') {
            unset($environment['DEPLOY_HOST']);
        } elseif ($scenario === 'wrong-config-host') {
            file_put_contents($root . '/.env.php', "<?php return ['SSH_HOST' => 'controlled.invalid'];");
        }
        $environment['DEPLOY_PORT'] = '22';
        $environment['DEPLOY_USER'] = 'deploy-test';
        $environment['DEPLOY_PATH'] = '/srv/example.invalid/app';
        $environment['DEPLOY_KEY'] = $root . '/deploy-key';
        $environment['DEPLOY_NGINX_REWRITE_PATH'] = '/etc/nginx/example.invalid.conf';
        $environment['DEPLOY_RETRY_DELAY_SECONDS'] = '0';
        $environment['DEPLOY_ADAPTER_SCENARIO'] = $scenario;
        $environment['DEPLOY_ADAPTER_STATE'] = $root;
        $environment['DEPLOY_ADAPTER_LOG'] = $root . '/adapter.log';

        $pipes = [];
        $process = proc_open(
            ['bash', './deploy.sh'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            $environment
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        return [
            'exit' => $exit,
            'output' => $output,
            'log' => (string) file_get_contents($root . '/adapter.log'),
            'root' => $root,
        ];
    }

    private function writeExecutable(string $path, string $contents): void
    {
        file_put_contents($path, $contents . "\n");
        chmod($path, 0755);
    }

    private function createCiReceiptFixture(): string
    {
        $sourceRoot = dirname(__DIR__, 2);
        $root = sys_get_temp_dir() . '/wxc-ci-receipt-' . bin2hex(random_bytes(8));
        $this->controlledDeployRoots[] = $root;
        mkdir($root . '/tools', 0777, true);
        mkdir($root . '/tmp', 0777, true);
        copy($sourceRoot . '/tools/ci-receipt.sh', $root . '/tools/ci-receipt.sh');
        chmod($root . '/tools/ci-receipt.sh', 0755);
        file_put_contents($root . '/composer.json', "{}\n");
        file_put_contents($root . '/composer.lock', "{}\n");
        file_put_contents($root . '/app.php', "<?php\n");
        file_put_contents($root . '/.gitignore', "tmp/\n");

        foreach ([
            ['git', 'init', '-q'],
            ['git', 'config', 'user.email', 'ci-receipt@example.invalid'],
            ['git', 'config', 'user.name', 'CI Receipt Test'],
            ['git', 'add', '--', '.gitignore', 'app.php', 'composer.json', 'composer.lock', 'tools/ci-receipt.sh'],
            ['git', 'commit', '-q', '-m', 'fixture'],
        ] as $command) {
            $result = $this->runFixtureCommand($root, $command);
            $this->assertSame(0, $result['exit'], $result['output']);
        }

        return $root;
    }

    /** @param list<string> $command @param array<string,string> $environment @return array{exit:int,output:string} */
    private function runFixtureCommand(string $root, array $command, array $environment = []): array
    {
        $pipes = [];
        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            array_merge(getenv(), $environment)
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'output' => $output];
    }

    private function phaseAttempts(string $log, string $phase): int
    {
        return preg_match_all('/^' . preg_quote($phase, '/') . ' attempt=/m', $log);
    }

    private function assertDevVendorRestored(string $root): void
    {
        foreach (['vendor/phpunit', 'vendor/phpstan', 'vendor/bin/phpunit', 'vendor/bin/phpstan'] as $relativePath) {
            $this->assertFileExists($root . '/' . $relativePath, 'Dev vendor was not restored: ' . $relativePath);
        }
    }

    private function removeDirectoryTree(string $root): void
    {
        if (!is_dir($root)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($root);
    }

    private function assertIgnoreProtectsPath(string $ignore, string $path, string $message, string $label): void
    {
        $patterns = array_values(array_filter(array_map('trim', explode("\n", $ignore)), static function (string $line): bool {
            return $line !== '' && strpos($line, '#') !== 0;
        }));

        foreach ($patterns as $pattern) {
            if ($pattern === $path) {
                $this->addToAssertionCount(1);
                return;
            }

            if (substr($pattern, -1) === '/' && strpos($path . '/', $pattern) === 0) {
                $this->addToAssertionCount(1);
                return;
            }

            if (fnmatch($pattern, $path, FNM_PATHNAME)) {
                $this->addToAssertionCount(1);
                return;
            }
        }

        $this->fail($message . ': missing ' . $label . ' protection for ' . $path);
    }
}
