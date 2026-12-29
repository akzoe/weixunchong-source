<?php

use PHPUnit\Framework\TestCase;

/**
 * 守护 controllers/weixin/ shim 契约。
 *
 * 背景：旧 OAuth 外部链接（微信 CALLBACK_URL、老宣传物料）可能仍指向
 * /weixin/index.php、/weixin/callback.php、/weixin/login.php。
 * 当前架构用"shim 302 跳 AuthController + .htaccess 双层防护"取代原先的业务脚本：
 *   - shim 文件：行数受限、纯 302 重定向、不含业务 token
 *   - .htaccess 第一层：RewriteRule 把三个 shim 各自重定向到 /app/auth/*
 *   - .htaccess 第二层：对 controllers/weixin/*.php 其它可能路径 [F,L] 兜底禁止
 *
 * 本测试守护该契约。若未来有人在 shim 内加业务代码、删除 .htaccess 规则，均会失败。
 */
final class WeixinShimContractTest extends TestCase
{
    private const SHIMS = [
        'controllers/weixin/index.php'    => '/app/login',
        'controllers/weixin/callback.php' => '/app/login/callback',
        'controllers/weixin/login.php'    => '/app/login/start',
    ];

    /** 业务 token 出现 = shim 被破坏 */
    private const FORBIDDEN_TOKENS_IN_SHIM = [
        'Database',
        'PDO',
        'curl_init',
        '$_POST',
        '$_SESSION',
        'Auth::',
        'require_once',
    ];

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function provideShims(): array
    {
        $cases = [];
        foreach (self::SHIMS as $file => $target) {
            $cases[$file] = [$file, $target];
        }
        return $cases;
    }

    /**
     * @dataProvider provideShims
     */
    public function testShimIsPureRedirect(string $relativePath, string $expectedTarget): void
    {
        $root = dirname(__DIR__, 2);
        $path = $root . '/' . $relativePath;

        $this->assertFileExists($path);
        $content = (string) file_get_contents($path);

        // 1. 禁业务 token
        foreach (self::FORBIDDEN_TOKENS_IN_SHIM as $token) {
            $this->assertStringNotContainsString(
                $token,
                $content,
                "{$relativePath} 是纯重定向 shim；禁止出现 '{$token}'。"
                . "如需新增业务逻辑，请放 AuthController 而非此文件。"
            );
        }

        // 2. 必须包含 302 重定向到正确目标
        $this->assertStringContainsString($expectedTarget, $content);
        $this->assertStringContainsString('302', $content);
        $this->assertStringContainsString('exit', $content);
        $this->assertStringContainsString('Location', $content);

        // 3. 文件体量受限：原始为 14-15 行，放宽上限到 20
        $lineCount = count(explode("\n", $content));
        $this->assertLessThanOrEqual(
            20,
            $lineCount,
            "{$relativePath} 必须保持 20 行以内；shim 禁止扩展"
        );
    }

    public function testHtaccessKeepsShim302Rules(): void
    {
        $htaccess = (string) file_get_contents(dirname(__DIR__, 2) . '/.htaccess');

        // 三条 302 规则
        $this->assertStringContainsString('^controllers/weixin/index\.php$', $htaccess);
        $this->assertStringContainsString('^controllers/weixin/login\.php$', $htaccess);
        $this->assertStringContainsString('^controllers/weixin/callback\.php$', $htaccess);

        // 重定向目标
        $this->assertStringContainsString('/app/login', $htaccess);
        $this->assertStringContainsString('/app/login/start', $htaccess);
        $this->assertStringContainsString('/app/login/callback', $htaccess);
    }

    public function testHtaccessHasForbidDirectAccessGuard(): void
    {
        $htaccess = (string) file_get_contents(dirname(__DIR__, 2) . '/.htaccess');

        // [F,L] 兜底：其它 controllers/weixin/*.php 路径必须被禁止直访
        $this->assertStringContainsString('^/app/controllers/weixin/.*\.php$', $htaccess);
        $this->assertStringContainsString('[F,L]', $htaccess);
    }
}
