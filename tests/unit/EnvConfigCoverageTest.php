<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/subprocess.php';
require_once APP_ROOT . '/tests/support/PhpServerFixture.php';

/**
 * EnvConfigCoverageTest —— 运行时配置加载器刻画性测试。
 *
 * 覆盖 EnvConfig::all() 的完整解析链：
 *   candidatePaths 优先级（APP_CONFIG_PATH → APP_CONFIG_DIR → XDG → HOME → 项目树兜底）、
 *   loadPhpArray 跳过不可读/非数组/空数组文件、
 *   mergePreferValid（主配置占位符/校验失败值让位 fallback、DEBUG/TEST 键单向合并）、
 *   applyEnvOverrides 显式环境变量 + castEnvValue 类型转换、
 *   normalizePaths 相对 PATH_KEYS 按配置目录归一、
 *   configBaseDir 三级回退、pathAllowedByOpenBaseDir 边界（子进程收紧 open_basedir）。
 *
 * 隔离约定：所有被测环境变量在 setEnv() 登记，tearDown 全量还原；临时配置文件在
 * $this->tmpDir 下创建并清理；最后 EnvConfig::setForTesting(previousConfig) 恢复注入态。
 */
final class EnvConfigCoverageTest extends TestCase
{
    private string $tmpDir = '';
    private array $previousEnvConfig = [];
    /** @var array<string,string|false> 被改动的环境变量原值 */
    private array $previousEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/wxc_envcfg_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
        $this->previousEnvConfig = EnvConfig::all();
    }

    protected function tearDown(): void
    {
        foreach ($this->previousEnv as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        $this->previousEnv = [];

        EnvConfig::setForTesting($this->previousEnvConfig);
        Config::reload();

        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->removeTree($this->tmpDir);
        parent::tearDown();
    }

    // ── candidatePaths：优先级、目录展开、去重 ────────────────────

    public function testCandidatePathsOrderExplicitThenXdgThenHomeThenAppRoot(): void
    {
        $appRoot = APP_ROOT;
        $appName = basename($appRoot);
        $this->setEnv('APP_CONFIG_PATH', '  /explicit/custom.php  ');
        $this->setEnv('APP_CONFIG_DIR', '/explicit/dir');
        $this->setEnv('XDG_CONFIG_HOME', '/xdg/cfg');
        $this->setEnv('HOME', '/home/u');

        $paths = $this->invokeEnvConfig('candidatePaths');

        self::assertSame('/explicit/custom.php', $paths[0], 'APP_CONFIG_PATH 必须最先且被 trim');
        self::assertSame('/explicit/dir/.env.php', $paths[1]);
        self::assertSame('/explicit/dir/env.php', $paths[2]);
        self::assertSame('/xdg/cfg/weixunchong/' . $appName . '/.env.php', $paths[3]);
        self::assertSame('/xdg/cfg/weixunchong/' . $appName . '/env.php', $paths[4]);
        self::assertSame('/xdg/cfg/weixunchong/.env.php', $paths[5]);
        self::assertSame('/xdg/cfg/weixunchong/env.php', $paths[6]);
        self::assertSame('/home/u/.config/weixunchong/' . $appName . '/.env.php', $paths[7]);
        self::assertSame('/home/u/.config/weixunchong/' . $appName . '/env.php', $paths[8]);
        self::assertSame('/home/u/.config/weixunchong/.env.php', $paths[9]);
        self::assertSame('/home/u/.config/weixunchong/env.php', $paths[10]);
        self::assertSame($appRoot . '/.env.php', $paths[11]);
        self::assertSame($appRoot . '/env.php', $paths[12], '项目树兜底必须排在最后');
    }

    public function testCandidatePathsSkipsBlankAndRootDirsAndDeduplicates(): void
    {
        $this->setEnv('APP_CONFIG_PATH', '   ');
        $this->setEnv('APP_CONFIG_DIR', '/');
        $this->setEnv('XDG_CONFIG_HOME', null);
        $this->setEnv('HOME', null);

        $paths = $this->invokeEnvConfig('candidatePaths');

        self::assertSame(
            [APP_ROOT . '/.env.php', APP_ROOT . '/env.php'],
            $paths,
            '空白显式路径与 "/" 目录必须被跳过，只剩项目树兜底'
        );
    }

    public function testCandidatePathsDeduplicatesExplicitDirAgainstAppRoot(): void
    {
        $this->setEnv('APP_CONFIG_PATH', null);
        $this->setEnv('APP_CONFIG_DIR', APP_ROOT);
        $this->setEnv('XDG_CONFIG_HOME', null);
        $this->setEnv('HOME', null);

        $paths = $this->invokeEnvConfig('candidatePaths');

        self::assertSame(
            [APP_ROOT . '/.env.php', APP_ROOT . '/env.php'],
            $paths,
            'APP_CONFIG_DIR==APP_ROOT 时不得重复推入相同候选'
        );
    }

    // ── all() 解析：主/fallback 选择与合并 ───────────────────────

    public function testExplicitPathIsPrimaryAndDirFileIsFallback(): void
    {
        $explicit = $this->writeConfigFile('explicit.php', [
            'SITE_NAME' => 'ExplicitSite',
            'MCHID'     => '1234567890',
        ]);
        $dirB = $this->tmpDir . '/dirb';
        mkdir($dirB, 0775, true);
        $this->writeConfigFile($dirB . '/.env.php', [
            'SITE_NAME' => 'FallbackSite',
            'MCHID'     => '0000000000',
            'EXTRA_KEY' => 'from-fallback',
        ]);
        $this->isolateSearchEnv($explicit, $dirB);

        $config = EnvConfig::all();

        self::assertSame('ExplicitSite', $config['SITE_NAME'], '主配置优先');
        self::assertSame('1234567890', $config['MCHID'], '主配置合法值不被 fallback 覆盖');
        self::assertSame('from-fallback', $config['EXTRA_KEY'], 'fallback 补齐主配置缺失键');
        self::assertSame($explicit, EnvConfig::sourcePath(), 'sourcePath 必须是主配置文件路径');
    }

    public function testPrimaryInvalidValueYieldsToFallbackValidValue(): void
    {
        $explicit = $this->writeConfigFile('explicit.php', [
            'SITE_NAME' => 'A',
            'MCHID'     => 'bad-mchid',
        ]);
        $dirB = $this->tmpDir . '/dirb';
        mkdir($dirB, 0775, true);
        $this->writeConfigFile($dirB . '/.env.php', [
            'MCHID' => '2222222222',
        ]);
        $this->isolateSearchEnv($explicit, $dirB);

        self::assertSame(
            '2222222222',
            EnvConfig::get('MCHID'),
            '主配置中校验失败的 MCHID 必须让位给 fallback 的合法值'
        );
    }

    public function testPrimaryInvalidValueKeptWhenFallbackAlsoInvalid(): void
    {
        $explicit = $this->writeConfigFile('explicit.php', ['MCHID' => 'bad-primary']);
        $dirB = $this->tmpDir . '/dirb';
        mkdir($dirB, 0775, true);
        $this->writeConfigFile($dirB . '/.env.php', ['MCHID' => 'bad-fallback']);
        $this->isolateSearchEnv($explicit, $dirB);

        self::assertSame(
            'bad-primary',
            EnvConfig::get('MCHID'),
            '主/备都非法时保留主配置值（fallback 只替换不可用值）'
        );
    }

    public function testPrimaryPlaceholderValueYieldsToFallback(): void
    {
        $explicit = $this->writeConfigFile('explicit.php', [
            'SITE_URL' => 'https://your_domain_here.com',
        ]);
        $dirB = $this->tmpDir . '/dirb';
        mkdir($dirB, 0775, true);
        $this->writeConfigFile($dirB . '/.env.php', [
            'SITE_URL' => 'https://cfg.real-domain.test',
        ]);
        $this->isolateSearchEnv($explicit, $dirB);

        self::assertSame(
            'https://cfg.real-domain.test',
            EnvConfig::get('SITE_URL'),
            '占位符值必须视为不可用并取 fallback'
        );
    }

    public function testDebugKeysFromFallbackOnlyWhenAbsentInPrimary(): void
    {
        $explicit = $this->writeConfigFile('explicit.php', ['SITE_NAME' => 'A']);
        $dirB = $this->tmpDir . '/dirb';
        mkdir($dirB, 0775, true);
        $this->writeConfigFile($dirB . '/.env.php', [
            'DEBUG_MODE' => true,
            'TEST_OPENID' => 'oid_fb',
            'TEST_USER_ID' => 9,
        ]);
        $this->isolateSearchEnv($explicit, $dirB);

        $config = EnvConfig::all();
        self::assertTrue($config['DEBUG_MODE'], '主配置缺 DEBUG 键时取 fallback');
        self::assertSame('oid_fb', $config['TEST_OPENID']);
        self::assertSame(9, $config['TEST_USER_ID']);

        // 主配置显式声明 DEBUG_MODE=false 时，fallback 的 true 不得回潮
        $this->writeConfigFile($explicit, ['SITE_NAME' => 'A', 'DEBUG_MODE' => false]);
        EnvConfig::resetForTesting();
        self::assertFalse(
            EnvConfig::all()['DEBUG_MODE'],
            'fallback 的 DEBUG_MODE=true 不得覆盖主配置显式 false'
        );
    }

    public function testNonArrayConfigFileIsSkippedAsPrimaryCandidate(): void
    {
        $explicit = $this->tmpDir . '/explicit.php';
        file_put_contents($explicit, "<?php return 42;");
        $dirB = $this->tmpDir . '/dirb';
        mkdir($dirB, 0775, true);
        $this->writeConfigFile($dirB . '/.env.php', ['SITE_NAME' => 'Second']);
        $this->isolateSearchEnv($explicit, $dirB);

        $config = EnvConfig::all();
        self::assertSame('Second', $config['SITE_NAME'], '非数组文件必须被跳过，下一个候选升为主配置');
        self::assertSame($dirB . '/.env.php', EnvConfig::sourcePath());
    }

    public function testEmptyArrayConfigFileIsSkippedAsPrimaryCandidate(): void
    {
        $explicit = $this->writeConfigFile('explicit.php', []);
        $dirB = $this->tmpDir . '/dirb';
        mkdir($dirB, 0775, true);
        $this->writeConfigFile($dirB . '/.env.php', ['SITE_NAME' => 'Second']);
        $this->isolateSearchEnv($explicit, $dirB);

        self::assertSame('Second', EnvConfig::all()['SITE_NAME'], '空数组文件等同缺失');
        self::assertSame($dirB . '/.env.php', EnvConfig::sourcePath());
    }

    public function testUnreadableConfigFileIsSkipped(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root 下 chmod 000 仍可读，跳过');
        }
        $explicit = $this->writeConfigFile('explicit.php', ['SITE_NAME' => 'Unreadable']);
        chmod($explicit, 0000);
        $dirB = $this->tmpDir . '/dirb';
        mkdir($dirB, 0775, true);
        $this->writeConfigFile($dirB . '/.env.php', ['SITE_NAME' => 'Readable']);
        $this->isolateSearchEnv($explicit, $dirB);

        try {
            self::assertSame('Readable', EnvConfig::all()['SITE_NAME']);
        } finally {
            chmod($explicit, 0644);
        }
    }

    public function testMissingExplicitPathFallsThroughToDirCandidate(): void
    {
        $dirB = $this->tmpDir . '/dirb';
        mkdir($dirB, 0775, true);
        $this->writeConfigFile($dirB . '/env.php', ['SITE_NAME' => 'DirEnvFile']);
        $this->isolateSearchEnv($this->tmpDir . '/no-such-file.php', $dirB);

        $config = EnvConfig::all();
        self::assertSame('DirEnvFile', $config['SITE_NAME'], 'APP_CONFIG_DIR 下 .env.php 缺失时探测 env.php');
        self::assertSame($dirB . '/env.php', EnvConfig::sourcePath());
    }

    public function testFirstNonEmptySecondaryCandidateWinsFallbackSlot(): void
    {
        $explicit = $this->writeConfigFile('explicit.php', ['SITE_NAME' => 'Primary']);
        $dirB = $this->tmpDir . '/dirb';
        mkdir($dirB, 0775, true);
        $this->writeConfigFile($dirB . '/.env.php', ['EXTRA_KEY' => 'from-dir']);
        $xdg = $this->tmpDir . '/xdg';
        $appName = basename(APP_ROOT);
        mkdir($xdg . '/weixunchong/' . $appName, 0775, true);
        $this->writeConfigFile($xdg . '/weixunchong/' . $appName . '/.env.php', [
            'ONLY_IN_XDG' => 'should-not-merge',
        ]);
        $this->setEnv('APP_CONFIG_PATH', $explicit);
        $this->setEnv('APP_CONFIG_DIR', $dirB);
        $this->setEnv('XDG_CONFIG_HOME', $xdg);
        $this->setEnv('HOME', $this->tmpDir . '/home-none');
        EnvConfig::resetForTesting();

        $config = EnvConfig::all();
        self::assertSame('from-dir', $config['EXTRA_KEY'] ?? null);
        self::assertArrayNotHasKey(
            'ONLY_IN_XDG',
            $config,
            '拿到第一个 fallback 后必须 break，不再读后续候选'
        );
    }

    // ── 环境变量覆盖与类型转换 ───────────────────────────────────

    /** @return array<string, array{0:string,1:string,2:mixed}> */
    public static function envCastProvider(): array
    {
        return [
            'bool true'        => ['DEBUG_MODE', '1', true],
            'bool yes'         => ['AI_ENABLED', 'yes', true],
            'bool off'         => ['DEBUG_AUTO_LOGIN', 'off', false],
            'bool zero'        => ['WECHAT_REFUND_MANUAL_REVIEW_REQUIRED', '0', false],
            'bool arbitrary'   => ['ALIPAY_REFUND_MANUAL_REVIEW_REQUIRED', 'true', true],
            'int port'         => ['DB_PORT', '23306', 23306],
            'int non-numeric'  => ['SESSION_TIMEOUT', 'abc', 0],
            'int voucher days' => ['VOUCHER_EXPIRE_DAYS', '14', 14],
            'int test user'    => ['TEST_USER_ID', '42', 42],
            'string passthrough' => ['SITE_NAME', '  My Site  ', '  My Site  '],
        ];
    }

    /** @dataProvider envCastProvider */
    public function testEnvOverrideCastsValueByKey(string $key, string $raw, $expected): void
    {
        $this->setEnv('APP_CONFIG_PATH', $this->tmpDir . '/none.php');
        $this->setEnv('APP_CONFIG_DIR', null);
        $this->setEnv('XDG_CONFIG_HOME', $this->tmpDir . '/xdg-none');
        $this->setEnv('HOME', $this->tmpDir . '/home-none');
        $this->setEnv($key, $raw);
        EnvConfig::resetForTesting();

        self::assertSame($expected, EnvConfig::get($key), "{$key} 环境变量须按白名单类型转换");
    }

    public function testEnvOverrideBeatsFileConfigValue(): void
    {
        $explicit = $this->writeConfigFile('explicit.php', ['DB_PORT' => 1111]);
        $this->isolateSearchEnv($explicit, null);
        $this->setEnv('DB_PORT', '23306');
        EnvConfig::resetForTesting();

        self::assertSame(23306, EnvConfig::get('DB_PORT'), '显式环境变量必须覆盖文件配置');
    }

    public function testAllowedDomainsEnvParsesCsvAndTrims(): void
    {
        $this->isolateSearchEnv(null, null);
        $this->setEnv('ALLOWED_DOMAINS', ' a.com , ,b.com ,, c.com ');
        EnvConfig::resetForTesting();

        self::assertSame(['a.com', 'b.com', 'c.com'], EnvConfig::get('ALLOWED_DOMAINS'));

        $this->setEnv('ALLOWED_DOMAINS', '   ');
        EnvConfig::resetForTesting();
        self::assertSame([], EnvConfig::get('ALLOWED_DOMAINS'), '空白串须解析为空数组');
    }

    public function testUnsetEnvKeyLeavesFileValueUntouched(): void
    {
        $explicit = $this->writeConfigFile('explicit.php', ['DB_PORT' => 1111]);
        $this->isolateSearchEnv($explicit, null);
        $this->setEnv('DB_PORT', null);
        EnvConfig::resetForTesting();

        self::assertSame(1111, EnvConfig::get('DB_PORT'), '未设置的环境变量不得触碰文件值');
    }

    // ── normalizePaths / configBaseDir ──────────────────────────

    public function testRelativePathKeysAreResolvedAgainstConfigFileDir(): void
    {
        $dir = $this->tmpDir . '/cfgdir';
        mkdir($dir, 0775, true);
        $explicit = $this->writeConfigFile($dir . '/.env.php', [
            'WECHAT_CERT_PATH'               => 'certs/apiclient.pem',
            'WECHAT_CERT_KEY_PATH'           => 'certs/apiclient_key.pem',
            'WECHAT_PLATFORM_PUBLIC_KEY_PATH' => '/abs/platform.pem',
            'SSH_KEY_PATH'                   => 'https://keys.example/id_rsa',
            'LOG_PATH'                       => '',
            'SITE_NAME'                      => 12345,
        ]);
        $this->isolateSearchEnv($explicit, null);

        $config = EnvConfig::all();
        self::assertSame($dir . '/certs/apiclient.pem', $config['WECHAT_CERT_PATH'], '相对路径须拼接配置目录');
        self::assertSame($dir . '/certs/apiclient_key.pem', $config['WECHAT_CERT_KEY_PATH']);
        self::assertSame('/abs/platform.pem', $config['WECHAT_PLATFORM_PUBLIC_KEY_PATH'], '绝对路径原样保留');
        self::assertSame('https://keys.example/id_rsa', $config['SSH_KEY_PATH'], 'URL 形态值原样保留');
        self::assertSame('', $config['LOG_PATH'], '空串不拼接');
        self::assertSame(12345, $config['SITE_NAME'], '非 PATH_KEYS 键不受影响');
    }

    public function testConfigBaseDirFallsBackToAppConfigDirWhenNoFileLoaded(): void
    {
        $emptyDir = $this->tmpDir . '/emptycfg';
        mkdir($emptyDir, 0775, true);
        $this->isolateSearchEnv(null, $emptyDir);
        $this->setEnv('WECHAT_CERT_PATH', 'rel/cert.pem');
        EnvConfig::resetForTesting();

        self::assertSame(
            $emptyDir . '/rel/cert.pem',
            EnvConfig::get('WECHAT_CERT_PATH'),
            '无配置文件命中时，相对 PATH_KEYS 须以 APP_CONFIG_DIR 为基目录'
        );
        self::assertNull(EnvConfig::sourcePath());
    }

    public function testConfigBaseDirFallsBackToAppConfigPathDirname(): void
    {
        $ghost = $this->tmpDir . '/ghostdir/missing.php';
        $this->setEnv('APP_CONFIG_PATH', $ghost);
        $this->setEnv('APP_CONFIG_DIR', null);
        $this->setEnv('XDG_CONFIG_HOME', $this->tmpDir . '/xdg-none');
        $this->setEnv('HOME', $this->tmpDir . '/home-none');
        $this->setEnv('SSH_KEY_PATH', 'keys/id_rsa');
        EnvConfig::resetForTesting();

        self::assertSame(
            $this->tmpDir . '/ghostdir/keys/id_rsa',
            EnvConfig::get('SSH_KEY_PATH'),
            'APP_CONFIG_DIR 缺失时基目录取 APP_CONFIG_PATH 所在目录'
        );
    }

    public function testConfigBaseDirNullLeavesRelativePathsUntouched(): void
    {
        $this->setEnv('APP_CONFIG_PATH', null);
        $this->setEnv('APP_CONFIG_DIR', null);
        $this->setEnv('XDG_CONFIG_HOME', $this->tmpDir . '/xdg-none');
        $this->setEnv('HOME', $this->tmpDir . '/home-none');
        $this->setEnv('WECHAT_CERT_PATH', 'rel/cert.pem');
        EnvConfig::resetForTesting();

        self::assertSame(
            'rel/cert.pem',
            EnvConfig::get('WECHAT_CERT_PATH'),
            '无任何来源目录时相对路径不得被改写'
        );
    }

    // ── get / all / reload / override ────────────────────────────

    public function testAllCachesResultUntilReload(): void
    {
        $explicit = $this->writeConfigFile('explicit.php', ['SITE_NAME' => 'Cached']);
        $this->isolateSearchEnv($explicit, null);

        self::assertSame('Cached', EnvConfig::all()['SITE_NAME']);

        // 二次调用命中缓存分支（self::$config !== null 提前返回）
        self::assertSame('Cached', EnvConfig::all()['SITE_NAME']);

        $this->writeConfigFile($explicit, ['SITE_NAME' => 'Reloaded']);
        $fresh = EnvConfig::reload();
        self::assertSame('Reloaded', $fresh['SITE_NAME'], 'reload 必须清缓存并重新读盘');
        self::assertSame('Reloaded', EnvConfig::get('SITE_NAME'));
    }

    public function testOverrideMutatesRuntimeConfigAndResetsFacade(): void
    {
        $explicit = $this->writeConfigFile('explicit.php', ['SITE_NAME' => 'FromFile', 'SITE_URL' => 'https://a.example']);
        $this->isolateSearchEnv($explicit, null);

        EnvConfig::override('SITE_NAME', 'Overridden');

        self::assertSame('Overridden', EnvConfig::get('SITE_NAME'), 'override 必须立即生效');
        self::assertSame('https://a.example', EnvConfig::get('SITE_URL'), '未覆盖键保持文件值');
        // override 触发 resetDependentCaches → Config 门面同步失效
        self::assertSame('https://a.example/app/x', Config::getSiteUrl('/app/x'));
    }

    // ── mergePreferValid / 校验器 / 占位符（反射直测私有方法）──────

    public function testMergePreferValidEmptyPrimaryReturnsFallback(): void
    {
        $merged = $this->invokeEnvConfig('mergePreferValid', [], ['K' => 'v']);
        self::assertSame(['K' => 'v'], $merged);

        $merged = $this->invokeEnvConfig('mergePreferValid', ['P' => 'x'], []);
        self::assertSame(['P' => 'x'], $merged, '空 fallback 直接返回主配置');
    }

    public function testIsUsableValueTreatsArraysAsUsable(): void
    {
        self::assertTrue($this->invokeEnvConfig('isUsableValue', 'ANY_KEY', ['a', 'b']));
        self::assertFalse($this->invokeEnvConfig('isUsableValue', 'ANY_KEY', null));
        self::assertFalse($this->invokeEnvConfig('isUsableValue', 'ANY_KEY', '   '));
        self::assertTrue($this->invokeEnvConfig('isUsableValue', 'ANY_KEY', '0'));
    }

    /** @return array<string, array{0:string,1:string,2:bool}> */
    public static function configValidatorProvider(): array
    {
        return [
            'mchid ok'          => ['MCHID', '1234567890', true],
            'mchid short'       => ['MCHID', '12345', false],
            'mchid alpha'       => ['MCHID', '123456789a', false],
            'api key ok'        => ['API_KEY', str_repeat('k', 32), true],
            'api key short'     => ['API_KEY', 'short', false],
            'api v3 ok'         => ['API_V3_KEY', str_repeat('v', 32), true],
            'wechat appid ok'   => ['WECHAT_APP_ID', 'wx1234567890abcdef', true],
            'wechat appid bad'  => ['WECHAT_APP_ID', 'wx123', false],
            'wechat secret ok'  => ['WECHAT_APP_SECRET', str_repeat('s', 32), true],
            'alipay appid ok'   => ['ALIPAY_APP_ID', '2021001234567890', true],
            'alipay appid bad'  => ['ALIPAY_APP_ID', '123', false],
            'alipay priv ok'    => ['ALIPAY_PRIVATE_KEY', str_repeat('p', 512), true],
            'alipay priv whitespace ok' => ['ALIPAY_PRIVATE_KEY', str_repeat('p', 600) . str_repeat(' ', 100), true],
            'alipay priv short' => ['ALIPAY_PRIVATE_KEY', 'tiny', false],
            'alipay pub ok'     => ['ALIPAY_PUBLIC_KEY', str_repeat('q', 256), true],
            'alipay pub short'  => ['ALIPAY_PUBLIC_KEY', 'tiny', false],
            'alipay notify ok'  => ['ALIPAY_NOTIFY_URL', 'https://n.example/cb', true],
            'alipay notify bad' => ['ALIPAY_NOTIFY_URL', 'not-a-url', false],
            'alipay return ok'  => ['ALIPAY_RETURN_URL', 'https://r.example/ok', true],
            'notify url ok'     => ['NOTIFY_URL', 'https://n.example/wx', true],
            'wxpay notify bad'  => ['WXPAY_NOTIFY_URL', 'ftp://x', true], // filter_var 接受 ftp scheme
            'wxpay notify invalid' => ['WXPAY_NOTIFY_URL', 'nope', false],
            'site url ok'       => ['SITE_URL', 'https://www.weixunchong.com', true],
            'unlisted key'      => ['SOME_RANDOM_KEY', 'whatever', true],
        ];
    }

    /** @dataProvider configValidatorProvider */
    public function testValidateConfigValueEnforcesPerKeyFormat(string $key, string $value, bool $expected): void
    {
        self::assertSame($expected, $this->invokeEnvConfig('validateConfigValue', $key, $value));
    }

    /** @return array<string, array{0:string,1:bool}> */
    public static function placeholderProvider(): array
    {
        return [
            'your_ prefix'      => ['your_api_key', true],
            'your- prefix'      => ['your-domain', true],
            'example_ prefix'   => ['example_value', true],
            'replace- prefix'   => ['replace-me', true],
            'changeme'          => ['changeme', true],
            'placeholder'       => ['placeholder', true],
            'test_ prefix'      => ['test_openid_x', true],
            'contains your_domain' => ['https://your_domain.example', true],
            'contains your-db'  => ['mysql://your-db:3306', true],
            'contains your_db'  => ['host=your_db', true],
            'contains example.com' => ['https://example.com/x', true],
            'real value'        => ['wx1234567890abcdef', false],
            'mid-string test_'  => ['latest_release', false],
            'bare test'         => ['test', false],
        ];
    }

    /** @dataProvider placeholderProvider */
    public function testLooksLikePlaceholderDetectsTemplateResidue(string $value, bool $expected): void
    {
        self::assertSame($expected, $this->invokeEnvConfig('looksLikePlaceholder', $value));
    }

    /** @return array<string, array{0:string,1:bool}> */
    public static function pathShapeProvider(): array
    {
        return [
            'unix abs'      => ['/etc/hosts', true, false],
            // FIXED: 单引号 '[\\/]' 实为正则 [\/]，反斜杠盘符路径漏判为相对路径
            'win abs'       => ['C:\\cert\\a.pem', true, false],
            'win fwd abs'   => ['D:/cert/a.pem', true, false],
            'relative'      => ['cert/a.pem', false, false],
            'dot relative'  => ['./cert/a.pem', false, false],
            'https url'     => ['https://cdn.example/k.pem', false, true],
            'ftp url'       => ['ftp://cdn.example/k.pem', false, true],
            'protocol-ish'  => ['key.pem:443', false, false],
        ];
    }

    /** @dataProvider pathShapeProvider */
    public function testPathShapeClassifiers(string $path, bool $isAbs, bool $isUrl): void
    {
        self::assertSame($isAbs, $this->invokeEnvConfig('isAbsolutePath', $path));
        self::assertSame($isUrl, $this->invokeEnvConfig('looksLikeUrl', $path));
    }

    public function testNormalizePathForCompareCollapsesDotsAndRelativeRoots(): void
    {
        self::assertSame('/a/c/d', $this->invokeEnvConfig('normalizePathForCompare', '/a/b/../c/./d'));
        self::assertSame('/a/b', $this->invokeEnvConfig('normalizePathForCompare', '\\a\\b'));
        $relative = $this->invokeEnvConfig('normalizePathForCompare', 'rel/path.php');
        self::assertSame(rtrim(str_replace('\\', '/', getcwd() ?: ''), '/') . '/rel/path.php', $relative);
        self::assertSame('/', $this->invokeEnvConfig('normalizePathForCompare', '/.././'));
    }

    public function testPathIsUnderOpenBaseDirMatchesBasesAndRejectsSiblings(): void
    {
        $base = sys_get_temp_dir() . '/wxc_obd_' . bin2hex(random_bytes(3));
        self::assertTrue($this->invokeEnvConfig('pathIsUnderOpenBaseDir', $base . '/sub/x.php', $base));
        self::assertTrue($this->invokeEnvConfig('pathIsUnderOpenBaseDir', $base, $base));
        self::assertFalse($this->invokeEnvConfig('pathIsUnderOpenBaseDir', $base . 'evil/x.php', $base));
        self::assertFalse($this->invokeEnvConfig('pathIsUnderOpenBaseDir', '/etc/hosts', $base));
        self::assertFalse($this->invokeEnvConfig('pathIsUnderOpenBaseDir', $base . '/../escape.php', $base));
        self::assertTrue($this->invokeEnvConfig(
            'pathIsUnderOpenBaseDir',
            $base . '/a.php',
            PATH_SEPARATOR . ' ' . PATH_SEPARATOR . $base
        ));
        $cwd = getcwd() ?: '';
        self::assertTrue($this->invokeEnvConfig('pathIsUnderOpenBaseDir', $cwd . '/EnvConfig.php', '.'));
        self::assertFalse($this->invokeEnvConfig('pathIsUnderOpenBaseDir', '/nope.php', '.'));
    }

    // ── 子进程：open_basedir 收紧路径 ────────────────────────────

    public function testOpenBaseDirGateAndPathNormalizationInSubprocess(): void
    {
        $base = $this->tmpDir . '/allowed';
        mkdir($base . '/sub', 0775, true);

        $script = <<<'PHP'
<?php
$root = '__APP_ROOT__';
$base = '__BASE__';
require $root . '/core/EnvConfig.php';

ini_set('open_basedir', $base);
$m = new ReflectionMethod('EnvConfig', 'pathAllowedByOpenBaseDir');
$m->setAccessible(true);
$n = new ReflectionMethod('EnvConfig', 'normalizePathForCompare');
$n->setAccessible(true);

$results = [
    'inside'    => $m->invoke(null, $base . '/sub/x.php'),
    'base-self' => $m->invoke(null, $base),
    'sibling-prefix' => $m->invoke(null, $base . 'evil/x.php'),
    'outside'   => $m->invoke(null, '/etc/hosts'),
    'dotdot-escape' => $m->invoke(null, $base . '/../escape.php'),
    'norm-rel'  => $n->invoke(null, 'rel/path.php'),
    'norm-dotdot' => $n->invoke(null, '/a/b/../c/./d'),
];
foreach ($results as $k => $v) {
    echo $k . '=' . var_export($v, true) . "\n";
}
PHP;
        $script = str_replace(
            ['__APP_ROOT__', '__BASE__'],
            [APP_ROOT, $base],
            $script
        );
        $result = wxc_test_run_php($script);

        self::assertStringContainsString('inside=true', $result['stdout'], $result['stderr']);
        self::assertStringContainsString('base-self=true', $result['stdout']);
        self::assertStringContainsString('sibling-prefix=false', $result['stdout'], '同前缀兄弟目录不得误判为白名单内');
        self::assertStringContainsString('outside=false', $result['stdout']);
        self::assertStringContainsString('dotdot-escape=false', $result['stdout'], '.. 逃逸必须被归一化后拦截');
        self::assertStringContainsString("norm-rel='" . getcwd() . "/rel/path.php'", $result['stdout']);
        self::assertStringContainsString("norm-dotdot='/a/c/d'", $result['stdout']);
    }

    public function testAppRootFallbackWithoutDefinedConstantInSubprocess(): void
    {
        $explicit = $this->writeConfigFile('explicit.php', ['SITE_NAME' => 'Bare']);
        $script = <<<PHP
<?php
// 不定义 APP_ROOT：走 appRoot() 的 dirname(__DIR__) 分支
require {$this->exportPath(APP_ROOT)} . '/core/EnvConfig.php';
putenv('APP_CONFIG_PATH={$explicit}');
\$config = EnvConfig::all();
echo 'NAME=' . \$config['SITE_NAME'] . '|SRC=' . EnvConfig::sourcePath();
PHP;
        $result = wxc_test_run_php($script);

        self::assertSame('NAME=Bare|SRC=' . $explicit, $result['stdout'], $result['stderr']);
    }

    /**
     * cli-server SAPI 下 resetForTesting/setForTesting 必须拒绝并走 logGuardWarning
     * （生产守卫分支 + Logger 惰性加载）。
     */
    public function testTestingHooksRefusedUnderNonCliSapi(): void
    {
        $fixture = $this->tmpDir . '/srv';
        mkdir($fixture, 0775, true);
        file_put_contents($fixture . '/index.php', str_replace(
            ['__ROOT__', '__TMP__'],
            [APP_ROOT, $this->tmpDir],
            <<<'PHP'
<?php
if (isset($_GET['__ping'])) {
    header('Content-Type: text/plain; charset=utf-8');
    echo 'envconfig-php-s';
    exit;
}
// 独立 APP_ROOT：把 Logger 默认目录钉在 tmp，不污染工作树
define('APP_ROOT', '__TMP__');
// php -S 经 proc_open 继承父进程 env：bootstrap putenv 的 APP_CONFIG_PATH 会指向
// .env.php.test，HOME 也会命中 ~/.config 的真实部署配置 → 'disk' 断言失真。
// 全链清掉并把 HOME 钉到 tmp，保证 EnvConfig 解析不到任何配置文件。
putenv('APP_CONFIG_PATH');
putenv('APP_CONFIG_DIR');
putenv('XDG_CONFIG_HOME');
putenv('HOME=__TMP__');
require '__ROOT__/vendor/autoload.php';
require '__ROOT__/core/EnvConfig.php';

EnvConfig::setForTesting(['SITE_NAME' => 'injected']);
echo 'INJ=' . var_export(EnvConfig::get('SITE_NAME', 'disk'), true) . "\n";

EnvConfig::resetForTesting();
echo 'DONE';
PHP
        ));

        $port = $this->startPhpServer($fixture);
        try {
            $body = (string) @file_get_contents('http://127.0.0.1:' . $port . '/');
        } finally {
            $this->stopPhpServer();
        }

        // setForTesting 被拒 → get 返回磁盘解析结果（无配置 → default 'disk'）
        self::assertStringContainsString("INJ='disk'", $body);
        $log = (string) @file_get_contents($this->tmpDir . '/logs/default.log');
        self::assertStringContainsString(
            '[EnvConfig] setForTesting refused in non-CLI/non-test context',
            $log,
            '拒绝必须经 logGuardWarning 留审计行'
        );
        self::assertStringContainsString(
            '[EnvConfig] resetForTesting refused in non-CLI/non-test context',
            $log
        );
    }

    // ── helpers ──────────────────────────────────────────────────

    /**
     * 把候选路径搜索域收敛到受控临时目录：
     * APP_CONFIG_PATH/APP_CONFIG_DIR 指向给定目标，XDG/HOME 指向空目录，
     * 使项目树兜底之外的候选全部确定。随后 resetForTesting 重新解析。
     */
    private function isolateSearchEnv(?string $explicitPath, ?string $explicitDir): void
    {
        $this->setEnv('APP_CONFIG_PATH', $explicitPath);
        $this->setEnv('APP_CONFIG_DIR', $explicitDir);
        $this->setEnv('XDG_CONFIG_HOME', $this->tmpDir . '/xdg-none');
        $this->setEnv('HOME', $this->tmpDir . '/home-none');
        EnvConfig::resetForTesting();
    }

    private function setEnv(string $name, ?string $value): void
    {
        if (!array_key_exists($name, $this->previousEnv)) {
            $this->previousEnv[$name] = getenv($name);
        }
        if ($value === null) {
            putenv($name);
        } else {
            putenv($name . '=' . $value);
        }
    }

    /** @return string 写入的配置文件路径 */
    private function writeConfigFile(string $relativePath, array $config): string
    {
        $path = strpos($relativePath, '/') === 0 || strpos($relativePath, $this->tmpDir) === 0
            ? $relativePath
            : $this->tmpDir . '/' . $relativePath;
        file_put_contents($path, '<?php return ' . var_export($config, true) . ';');
        return $path;
    }

    /** @return mixed */
    private function invokeEnvConfig(string $method, ...$args)
    {
        $m = wxc_test_accessible(new ReflectionMethod(EnvConfig::class, $method));
        return $m->invoke(null, ...$args);
    }

    private function exportPath(string $path): string
    {
        return var_export($path, true);
    }

    /** @var resource|null */
    private $serverProc = null;
    /** @var list<resource> */
    private array $serverPipes = [];

    private function startPhpServer(string $docroot): int
    {
        $php = PHP_BINDIR . '/php';
        self::assertFileExists($php, 'PHP_BINDIR/php 不可用');

        // 同 AuthCoverageTest：内核分配空闲端口，避免随机段撞陈旧 server。
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket, (string) $error);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr(strrchr($address, ':'), 1);
        $cmd = sprintf(
            '%s -S 127.0.0.1:%d -t %s %s',
            escapeshellarg($php),
            $port,
            escapeshellarg($docroot),
            escapeshellarg($docroot . '/index.php')
        );
        $this->serverProc = proc_open($cmd, [
            0 => ['pipe', 'r'],
            1 => ['file', $this->tmpDir . '/srv-out.log', 'a'],
            2 => ['file', $this->tmpDir . '/srv-err.log', 'a'],
        ], $pipes);
        $this->serverPipes = $pipes;
        self::assertIsResource($this->serverProc, 'php -S 启动失败');

        $error = PhpServerFixture::wait(
            'http://127.0.0.1:' . $port . '/?__ping',
            'envconfig-php-s',
            $this->tmpDir . '/srv-err.log'
        );
        if ($error !== '') {
            self::fail($error);
        }
        return $port;
    }

    private function stopPhpServer(): void
    {
        if (is_resource($this->serverProc)) {
            proc_terminate($this->serverProc);
            proc_close($this->serverProc);
            $this->serverProc = null;
        }
        foreach ($this->serverPipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->serverPipes = [];
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() ? @rmdir((string) $file) : @unlink((string) $file);
        }
        @rmdir($dir);
    }

    public function testPathAllowedWhenOpenBasedirIsEmpty(): void
    {
        if (trim((string) ini_get('open_basedir')) !== '') {
            self::markTestSkipped('open_basedir is set in this process');
        }
        self::assertTrue($this->invokeEnvConfig('pathAllowedByOpenBaseDir', '/etc/hosts'));
    }

    public function testRelativePathIsPrefixedWithCwdBeforeCompare(): void
    {
        $relative = $this->invokeEnvConfig('normalizePathForCompare', 'rel/path.php');
        self::assertStringStartsWith('/', $relative);
        self::assertStringEndsWith('/rel/path.php', $relative);
        self::assertSame(
            $this->invokeEnvConfig('normalizePathForCompare', '/abs/only'),
            '/abs/only'
        );
    }
}
