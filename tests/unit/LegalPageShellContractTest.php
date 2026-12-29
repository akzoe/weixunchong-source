<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 合规静态页 shell 契约 —— 收编 tools/check-legal-shell.php 的全部断言。
 *
 * 守护对象：public/legal/**.html 的 WeUI 文档壳——CSS 序、标准 favicon、
 * legal-page body 类、weui-article 正文壳、文内 h1.flow-headline 标题 +
 * legal-inline-link 具名返回链接、flow-content legal-layout 主区、
 * weui-footer 署名页脚；并钉住「不再有 flow-topbar / legal-toc /
 * weui-cell_access 锚点目录」三项反模式。
 *
 * 断言风格同 *ContractTest 先例：逐文件读源做结构断言，不起服务、不开库。
 */
final class LegalPageShellContractTest extends TestCase
{
    /** @return array<int,string> */
    private static function legalFiles(): array
    {
        $root = dirname(__DIR__, 2);
        $files = array_merge(
            glob($root . '/public/legal/*.html') ?: [],
            glob($root . '/public/legal/privacy/*.html') ?: []
        );
        sort($files);

        return $files;
    }

    public function testLegalFilesExist(): void
    {
        self::assertNotEmpty(self::legalFiles(), 'public/legal 下必须存在合规静态页');
    }

    public function testLegalPagesKeepStandardShell(): void
    {
        $root = dirname(__DIR__, 2);

        foreach (self::legalFiles() as $file) {
            $html = (string) file_get_contents($file);
            $rel = substr($file, strlen($root) + 1);

            $weuiPos = strpos($html, '/app/assets/weui/css/weui.css');
            $commonPos = strpos($html, '/app/assets/css/common.css');
            self::assertNotFalse($weuiPos, $rel . ': missing weui.css link');
            self::assertNotFalse($commonPos, $rel . ': missing common.css link');
            self::assertLessThan(
                $commonPos,
                $weuiPos,
                $rel . ': CSS order must be weui.css before common.css'
            );

            self::assertStringContainsString(
                '<link rel="icon" type="image/png" href="/app/assets/img/logo.png">',
                $html,
                $rel . ': missing standard favicon link'
            );
            self::assertStringContainsString(
                '<body ontouchstart class="flow-page app-static-page legal-page">',
                $html,
                $rel . ': missing standard legal body class'
            );
            self::assertSame(
                1,
                preg_match('/<article[^>]*class="[^"]*weui-article/', $html),
                $rel . ': missing weui-article shell'
            );
            self::assertStringNotContainsString(
                'flow-topbar',
                $html,
                $rel . ': legal pages must not keep a flow-topbar'
            );
            self::assertStringNotContainsString(
                'legal-toc',
                $html,
                $rel . ': legal pages must not keep legal-toc'
            );
            self::assertStringNotContainsString(
                'weui-cell_access',
                $html,
                $rel . ': legal pages must not keep weui-cell heading-anchor TOC'
            );
            self::assertSame(
                1,
                preg_match(
                    '/<article[^>]*>\s*<h1 class="flow-headline">[^<]+<\/h1>\s*<p><a href="[^"]+" class="legal-inline-link" aria-label="[^"]+">[^<]+<\/a><\/p>/s',
                    $html
                ),
                $rel . ': article must open with a content title and named return link'
            );
            self::assertStringContainsString(
                '<main class="flow-content legal-layout">',
                $html,
                $rel . ': missing standard legal main shell'
            );
            self::assertSame(
                1,
                preg_match(
                    '/<footer class="flow-section weui-footer">.*?<p class="weui-footer__text">© 微寻宠 · weixunchong\.com<\/p>\s*<\/footer>/s',
                    $html
                ),
                $rel . ': footer shell does not match legal shell contract'
            );
        }
    }
}
