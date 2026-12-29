<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 守护生产 PHP 版本契约（spider T-03 / QXS 采样与环境一致性）。
 *
 * - composer platform 锁定依赖解析为 7.4.33
 * - 单元/集成测试在 PHP 7.4.33 运行（tools/php74-exec.sh + PHPUnit 9.6）
 * - 生产语法由固定镜像中的 PHP 7.4.33 覆盖
 */
final class PhpProductionRuntimeContractTest extends TestCase
{
    public function testComposerPlatformLocksProductionPhp(): void
    {
        $composer = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'),
            true
        );
        $this->assertIsArray($composer);
        $this->assertSame('7.4.33', $composer['config']['platform']['php'] ?? null);
    }

    public function testCiPhp74SyntaxUsesDeployPayload(): void
    {
        $script = dirname(__DIR__, 2) . '/tools/ci-php74-syntax.sh';
        $this->assertFileExists($script);
        $source = (string) file_get_contents($script);
        $this->assertStringContainsString('PHP 7.4', $source);
        $this->assertStringContainsString('--ignore-times', $source);
        $this->assertStringContainsString("--exclude-from='.deployignore'", $source);
        $this->assertStringContainsString('--out-format=%n', $source);

        exec('bash ' . escapeshellarg($script) . ' --list', $payload, $exit);
        $this->assertSame(0, $exit, implode("\n", $payload));
        foreach (['index.php', 'track.php', 'views/layouts/base.php', 'database/run_migration.php'] as $path) {
            $this->assertContains($path, $payload);
        }
        $this->assertSame($payload, preg_grep('/\.php$/', $payload));
        $this->assertSame([], preg_grep('#^(tests|tools)/#', $payload));
    }

    public function testPhp74ConditionalVendorSourceAllowlistIsNarrowAndReported(): void
    {
        $script = dirname(__DIR__, 2) . '/tools/ci-php74-syntax.sh';
        $source = (string) file_get_contents($script);

        $this->assertMatchesRegularExpression('/is_php8_conditional_vendor_source\(\)\s*\{/', $source);
        $matched = preg_match(
            '/is_php8_conditional_vendor_source\(\)\s*\{(?<body>.*?)\n\}/s',
            $source,
            $function
        );
        $this->assertSame(1, $matched, 'PHP 8 conditional-source predicate must be directly reviewable');
        preg_match_all('#vendor/[A-Za-z0-9_./*?-]+#', (string) ($function['body'] ?? ''), $patterns);
        $actualPatterns = array_values(array_unique($patterns[0] ?? []));
        sort($actualPatterns);
        $this->assertSame([
            'vendor/symfony/*/Attribute/*.php',
            'vendor/symfony/polyfill-*/bootstrap80.php',
        ], $actualPatterns, 'Only Symfony runtime-conditional PHP 8 sources may bypass php -l');

        $this->assertStringContainsString('skipped_conditional_sources', $source);
        $this->assertStringContainsString('linted_php_files', $source);
        $this->assertStringContainsString('conditional sources skipped', $source);
        $this->assertStringContainsString('PHP 7 autoload smoke must still run: php bin/console list', $source);
        $this->assertMatchesRegularExpression(
            '/if "\$PHP_BIN" -l "\$ROOT\/\$file".*?linted_php_files=.*?elif is_php8_conditional_vendor_source "\$file"/s',
            $source,
            'Every source must be linted first; only a failing, narrowly allowed conditional source may be skipped'
        );

        exec('bash ' . escapeshellarg($script) . ' --list', $payload, $exit);
        $this->assertSame(0, $exit, implode("\n", $payload));
        foreach ([
            'index.php',
            'vendor/symfony/console/Attribute/AsCommand.php',
            'vendor/symfony/polyfill-intl-grapheme/bootstrap80.php',
            'vendor/symfony/polyfill-intl-normalizer/bootstrap80.php',
            'vendor/symfony/polyfill-mbstring/bootstrap80.php',
            'vendor/symfony/service-contracts/Attribute/SubscribedService.php',
        ] as $path) {
            $this->assertContains($path, $payload, $path . ' must remain in the deployment payload list');
        }
    }

    public function testComposerLockIsTrackedAndInstallersUseIt(): void
    {
        $root = dirname(__DIR__, 2);
        $composer = (string) file_get_contents($root . '/composer.json');
        $deploy = (string) file_get_contents($root . '/deploy.sh');

        $this->assertFileExists($root . '/composer.lock');
        exec('git -C ' . escapeshellarg($root) . ' check-ignore composer.lock', $ignoredOutput, $ignoredExit);
        $this->assertNotSame(0, $ignoredExit, implode("\n", $ignoredOutput));
        $this->assertStringContainsString('composer validate --strict', $composer);
        $this->assertStringContainsString('install --no-dev --optimize-autoloader --no-interaction', $deploy);
        $this->assertStringNotContainsString('install --no-dev --optimize-autoloader --ignore-platform-req=php', $deploy);
    }

    public function testLocalCiReceiptToolingUsesPhp74Runtime(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertGithubWorkflowOnlyRunsChecks($root);
        $ciReceipt = (string) file_get_contents($root . '/tools/ci-receipt.sh');
        $this->assertStringContainsString('"ci":', (string) file_get_contents($root . '/composer.json'));
        $this->assertStringContainsString('ci-receipt', $ciReceipt);
        $syntaxScript = (string) file_get_contents($root . '/tools/ci-php74-syntax.sh');
        $this->assertStringContainsString('ci-php74-syntax', $syntaxScript);
        $this->assertStringContainsString('.deployignore', $syntaxScript);
        $this->assertStringContainsString('.env.php.test.example', (string) file_get_contents($root . '/tests/.env.php.test.example'));
    }

    public function testLocalReleaseVerificationUsesPhp74RuntimeEverywhere(): void
    {
        $root = dirname(__DIR__, 2);
        $composer = json_decode((string) file_get_contents($root . '/composer.json'), true);
        $php74Guard = $root . '/tools/ci-php74-runtime.sh';
        $php74Exec = $root . '/tools/php74-exec.sh';
        $phpunitTool = json_decode((string) file_get_contents($root . '/tools/phpunit/composer.json'), true);
        $deepModulesRunner = $root . '/tools/ci-php74-deep-modules.sh';
        $dockerRunner = $root . '/tools/ci-php74-docker.sh';
        $dockerfile = $root . '/tools/docker/php74/Dockerfile';
        $phpunitRunner = (string) file_get_contents($root . '/tools/run-phpunit.sh');

        $this->assertGithubWorkflowOnlyRunsChecks($root);
        $this->assertFileDoesNotExist($root . '/tools/ci-php83-runtime.sh');
        $this->assertIsArray($composer);
        $this->assertSame([
            'composer validate --strict',
            '@check:dune-map',
            '@ci:checks',
            '@ci:php74-deep-modules',
            '@ci:php74-syntax',
            'WXC_RELEASE_VERIFIED=1 bash tools/ci-receipt.sh write',
        ], $composer['scripts']['ci'] ?? null);
        $this->assertSame('bash tools/ci-php74-runtime.sh', $composer['scripts']['ci:checks'][0] ?? null);
        $this->assertFileExists($php74Guard);
        $this->assertFileExists($php74Exec);
        $this->assertFileExists($deepModulesRunner);
        $this->assertFileExists($dockerRunner);
        $this->assertFileExists($dockerfile);

        $php74GuardSource = (string) file_get_contents($php74Guard);
        $runnerSource = (string) file_get_contents($dockerRunner);
        $dockerfileSource = (string) file_get_contents($dockerfile);
        $this->assertStringContainsString('php74-exec.sh', $php74GuardSource);
        $this->assertStringContainsString('PHP_MAJOR_VERSION', $php74GuardSource);
        $this->assertStringContainsString('php:7.4.33-cli@sha256:', $dockerfileSource);
        $this->assertStringContainsString('--exclude-from="$ROOT/.deployignore"', $runnerSource);
        $this->assertStringContainsString('composer.phar install --no-dev', $runnerSource);
        $this->assertStringContainsString('ci-php74-syntax.sh', $runnerSource);
        $this->assertStringContainsString('php bin/console list', $runnerSource);
        $this->assertIsArray($phpunitTool);
        $this->assertSame('^7.4.33', $phpunitTool['require']['php'] ?? null);
        $this->assertStringContainsString('^9.6', $phpunitTool['require']['phpunit/phpunit'] ?? '');
        $this->assertStringContainsString('php74-exec.sh', $phpunitRunner);
        $php74ExecSource = (string) file_get_contents($php74Exec);
        $this->assertStringContainsString('--add-host=host.docker.internal:host-gateway', $php74ExecSource);
        $this->assertStringContainsString('DB_HOST=', $php74ExecSource);
        $this->assertStringContainsString('host.docker.internal', $php74ExecSource);
    }

    public function testVerificationRuntimeProvidesImageAndConcurrencyExtensions(): void
    {
        self::assertTrue(extension_loaded('gd'), 'PHP 7.4 验证环境必须实际运行图片测试');
        self::assertTrue(extension_loaded('pcntl'), 'PHP 7.4 验证环境必须实际运行并发测试');
    }

    public function testGithubWorkflowOnlyRunsChecks(): void
    {
        $this->assertGithubWorkflowOnlyRunsChecks(dirname(__DIR__, 2));
    }

    private function assertGithubWorkflowOnlyRunsChecks(string $root): void
    {
        $workflow = $root . '/.github/workflows/ci.yml';
        $this->assertSame([$workflow], glob($root . '/.github/workflows/*') ?: []);
        $source = (string) file_get_contents($workflow);
        $this->assertStringContainsString('runs-on: ubuntu-24.04', $source);
        $this->assertStringNotContainsString('self-hosted', $source);
        $this->assertMatchesRegularExpression('/uses: shivammathur\/setup-php@[a-f0-9]{40}\b/', $source);
        $this->assertStringContainsString('PHP_VERSION === "7.4.33"', $source);
        $this->assertStringContainsString('WXC_PHP74_BIN: ${{ github.workspace }}/tools/ci-php74-shards.py', $source);
        $this->assertTrue(is_executable($root . '/tools/ci-php74-shards.py'));
        $this->assertStringContainsString('github.event.pull_request.head.repo.full_name == github.repository', $source);
        $this->assertStringContainsString('contents: read', $source);
        $this->assertStringContainsString('persist-credentials: false', $source);
        $this->assertStringContainsString('fetch-depth: 0', $source);
        $this->assertStringContainsString('bash tools/run-phpunit.sh --testsuite unit', $source);
        $this->assertStringNotContainsString('pull_request_target', $source);
        $this->assertStringNotContainsString('deploy.sh', $source);
        $this->assertStringNotContainsString('ci-receipt.sh', $source);
        $this->assertStringNotContainsString('WXC_RELEASE_VERIFIED', $source);
    }
}
