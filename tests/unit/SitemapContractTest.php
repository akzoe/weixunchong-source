<?php

use PHPUnit\Framework\TestCase;

/**
 * sitemap.html / sitemap.xml / robots.txt 守护契约（2026-05-07 sitemap 审计修复后新增）。
 *
 * 背景：2026-05-07 sitemap 审计发现 sitemap.xml 含不可索引的历史 URL；
 *      2026-05-08 owner 决策删除 legacy 路由，旧 URL 直接 404。
 *      sitemap.html 只能列出现行路由、仍存在的兼容入口与 410 边界。
 *
 * 守护范围：
 *   1. sitemap.xml well-formed XML（公开可索引子集）
 *   2. sitemap.xml 不得包含已退役 URL 或 noindex 内部注册表
 *   3. sitemap.xml / sitemap.html 必须列出 LegalLinkSmokeTest::REQUIRED_LEGAL_FILES 全部 8 项
 *   4. sitemap.html 为临时 Admin 内部路由全览：noindex + 含 Admin/用户态/legacy/deny 可点链接
 *   5. docs/robots.txt.snapshot 的 /app/* Disallow 与 core/Controller.php::shouldNoindex()
 *      的 $prefixes 在「关键用户态路径」上保持一致（双重防御）
 */
final class SitemapContractTest extends TestCase
{
    private const REPO_ROOT = __DIR__ . '/../..';

    /** 与 LegalLinkSmokeTest::REQUIRED_LEGAL_FILES 同步 */
    private const REQUIRED_LEGAL_FILES = [
        'public/legal/agreement.html',
        'public/legal/privacy.html',
        'public/legal/value-added-service-agreement.html',
        'public/legal/collection-list.html',
        'public/legal/personal-information-protection-guidelines.html',
        'public/legal/privacy/info-table.html',
        'public/legal/privacy/ad-partner.html',
        'public/legal/privacy/android-sdk.html',
    ];

    public function testSitemapXmlIsWellFormed(): void
    {
        $xml = file_get_contents(self::REPO_ROOT . '/sitemap.xml');
        $this->assertNotFalse($xml, 'sitemap.xml 必须存在且可读。');

        libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml);
        libxml_clear_errors();

        $this->assertNotFalse($doc, 'sitemap.xml 必须是 well-formed XML，否则爬虫整份丢弃。');
    }

    /**
     * sitemap.xml 不得指向不可索引的历史 URL。
     * 防止：搜索引擎抓 sitemap → 命中 redirect → 浪费抓取预算 + canonical 困扰。
     */
    public function testSitemapXmlContainsNoRetiredOrNonIndexableUrls(): void
    {
        $xml = (string) file_get_contents(self::REPO_ROOT . '/sitemap.xml');

        // 关键回潮防线：左侧字符串若出现在 sitemap.xml 中，立即失败
        $forbidden = [
            '/app/redemption</loc>'        => '已删除的 legacy 路径，直接 404',
            '/app/redpacket'               => '已删除的 legacy 路径，直接 404',
            '/app/publish/cat</loc>'       => '已删除的 legacy 路径，直接 404',
            '/app/publish/dog</loc>'       => '已删除的 legacy 路径，直接 404',
            '/app/publish?species=cat</loc>' => '卡券发布已删除，不属于公开可索引 sitemap',
            '/app/publish?species=dog</loc>' => '卡券发布已删除，不属于公开可索引 sitemap',
            '/app/voucher</loc>'           => '已 301 → /app/orders?status=pending_use（VoucherController::index）',
            '/app/auth/login</loc>'        => '已删除的 legacy 路径，直接 404',
            '/app/user/about</loc>'         => '已删除的 legacy 路径，直接 404',
            '/app/user/agreements</loc>'    => '已删除的 legacy 路径，直接 404',
            '/app/aftersales</loc>'       => '已 301 → /app/orders?status=aftersales（Batch C）',
            '/app/aftersales/list</loc>'  => '已 301 → /app/orders?status=aftersales（Batch C）',
        ];

        foreach ($forbidden as $needle => $reason) {
            $this->assertStringNotContainsString(
                $needle,
                $xml,
                "sitemap.xml 不得包含 {$needle}：{$reason}。" .
                '已退役路径或 noindex 页面不得进入公开 sitemap。'
            );
        }
    }

    public function testSitemapXmlDoesNotListInternalRouteRegistry(): void
    {
        $xml = (string) file_get_contents(self::REPO_ROOT . '/sitemap.xml');

        $this->assertStringNotContainsString(
            'https://www.weixunchong.com/app/sitemap.html',
            $xml,
            'sitemap.html 是 Admin/internal noindex 路由注册表，不应进入公开 XML sitemap。'
        );
    }

    public function testSitemapHtmlDoesNotDeclareDeletedLegacyRedirects(): void
    {
        $html = (string) file_get_contents(self::REPO_ROOT . '/sitemap.html');

        $retired = [
            '/app/redemption',
            '/app/redpacket',
            '/app/publish/cat',
            '/app/publish/dog',
            '/app/auth/login',
            '/app/user/about',
            '/app/user/agreements',
        ];

        foreach ($retired as $url) {
            $this->assertStringNotContainsString(
                'href="' . $url . '"',
                $html,
                "sitemap.html 不得把已删除且直接 404 的 legacy URL {$url} 声明为重定向入口。"
            );
        }

        $this->assertStringContainsString(
            'href="/app/voucher"',
            $html,
            'sitemap.html 应保留仍由现行路由处理的 /app/voucher 入口。'
        );
        $this->assertStringNotContainsString(
            'href="/app/publish',
            $html,
            'sitemap.html 不得把已删除的卡券发布入口声明为可点链接。'
        );
    }

    /**
     * sitemap.html 必须列出 LegalLinkSmokeTest 全部 8 项合规文档。
     * 双重守护：LegalLinkSmokeTest 守护文件存在 + 主协议覆盖；
     *           SitemapContractTest 守护「合规清单完整列入 sitemap」。
     */
    public function testSitemapHtmlListsAllRequiredLegalFiles(): void
    {
        $html = (string) file_get_contents(self::REPO_ROOT . '/sitemap.html');
        foreach (self::REQUIRED_LEGAL_FILES as $rel) {
            $this->assertStringContainsString(
                '/app/' . $rel,
                $html,
                "sitemap.html 必须列出 /app/{$rel}（与 LegalLinkSmokeTest 清单完全一致）。"
            );
        }
    }

    public function testSitemapXmlListsAllRequiredLegalFiles(): void
    {
        $xml = (string) file_get_contents(self::REPO_ROOT . '/sitemap.xml');
        foreach (self::REQUIRED_LEGAL_FILES as $rel) {
            $this->assertStringContainsString(
                '/app/' . $rel,
                $xml,
                "sitemap.xml 必须列出 /app/{$rel}（与 LegalLinkSmokeTest 清单完全一致）。"
            );
        }
    }

    public function testSitemapLegalHtmlPagesHaveDescriptionAndCanonical(): void
    {
        foreach (self::REQUIRED_LEGAL_FILES as $rel) {
            $path = self::REPO_ROOT . '/' . $rel;
            $html = (string) file_get_contents($path);
            $canonical = 'https://www.weixunchong.com/app/' . $rel;

            $this->assertStringContainsString('<meta name="description"', $html, $rel . ' 必须有搜索摘要');
            $this->assertStringContainsString($canonical, $html, $rel . ' 必须声明 canonical');
        }
    }

    public function testSitemapHtmlIsAdminInternalRegistry(): void
    {
        $html = (string) file_get_contents(self::REPO_ROOT . '/sitemap.html');

        $this->assertStringContainsString('noindex,nofollow', $html, '内部路由全览必须 noindex，避免与 sitemap.xml 竞争索引。');

        foreach ([
            '/app/admin/index.php?page=orders',
            '/app/admin/index.php?page=refund',
            '/app/admin/index.php?page=system',
            '/app/admin/health.php',
            '/app/orders?status=pending_use',
            '/app/voucher/claim',
            '/app/voucher/XC',
        ] as $needle) {
            $this->assertStringContainsString($needle, $html, "sitemap.html 内部全览应列出 {$needle}。");
        }
    }

    public function testSitemapHtmlLinksVoucherEntryForAdminAudit(): void
    {
        $html = (string) file_get_contents(self::REPO_ROOT . '/sitemap.html');

        $this->assertStringContainsString('href="/app/voucher"', $html, '临时 Admin 巡检页应可点 GET /app/voucher 兼容入口。');
        $this->assertStringNotContainsString('href="/app/voucher?code=', $html, '虚构凭证不得成为可点死链。');
        $this->assertStringContainsString('GET /app/voucher?code={code}', $html, 'query-code 路由事实仍须可见。');
    }

    /**
     * 公开寻宠页 SEO 契约（G-公开页整改）：/page/{order}.html 是全站唯一主动收录的
     * 用户内容页，controller 必须提供 canonical（生产公开 URL 形态，与 sitemap.html
     * 样例锚一致）、显式 noindex=false、og 图片与描述；缺一即分享卡片/收录降级。
     */
    public function testPublicPosterPageProvidesSeoContractAlignedWithSitemap(): void
    {
        $controller = (string) file_get_contents(self::REPO_ROOT . '/controllers/PosterController.php');

        $this->assertStringContainsString(
            "Config::getSiteUrl('/page/' . \$data['orderNumber'] . '.html')",
            $controller,
            'canonical 必须是公开 URL 形态 /page/{order}.html（非内部 /app/poster 路径），且经 SITE_URL 解析'
        );
        $this->assertStringContainsString("'noindex'         => false", $controller, '寻宠专页必须显式允许收录');
        $this->assertStringContainsString("Config::toAbsoluteUrl(\$data['primaryPhoto'])", $controller, '分享卡片须带宠物主图（相对路径须经 SITE_URL 转绝对）');
        $this->assertStringContainsString("'pageDescription' => \$data['shareDesc']", $controller, '搜索摘要须为分享描述');

        // Keep the public URL shape auditable without an unowned, broken example link.
        $sitemapHtml = (string) file_get_contents(self::REPO_ROOT . '/sitemap.html');
        $this->assertMatchesRegularExpression(
            '#data-example-url="https://www\.weixunchong\.com/page/[0-9a-f]+\.html"#',
            $sitemapHtml,
            'sitemap.html must retain the public URL shape as non-navigable example'
        );
    }

    /**
     * 关键用户态路径必须同时在 robots.txt（爬虫层）与 shouldNoindex()（HTML meta 层）
     * 出现，形成纵深防御。任一缺失都会让该路径被搜索引擎索引。
     */
    public function testRobotsAndShouldNoindexAreInSync(): void
    {
        $robots = (string) file_get_contents(self::REPO_ROOT . '/docs/robots.txt.snapshot');
        $controller = (string) file_get_contents(self::REPO_ROOT . '/core/Controller.php');

        // 抽 robots.txt /app/* Disallow
        preg_match_all('#^Disallow:\s+/app(/[\w\-/.]+)#m', $robots, $rm);
        $disallows = array_unique($rm[1]);
        $this->assertNotEmpty($disallows, 'robots.txt.snapshot 至少应有 1 条 /app/* Disallow');

        // 抽 shouldNoindex() 的 $prefixes
        if (!preg_match('#static \$prefixes = \[(.*?)\];#s', $controller, $cm)) {
            $this->fail('core/Controller.php::shouldNoindex() 中找不到 $prefixes 数组');
        }
        preg_match_all("#'(/[\w\-/.]+)'#", $cm[1], $pm);
        $prefixes = array_unique($pm[1]);

        $this->assertContains(
            '/sitemap.html',
            $disallows,
            'docs/robots.txt.snapshot 必须含 Disallow: /app/sitemap.html（内部路由注册表爬虫层屏蔽）。'
        );

        // 关键用户态路径（任一缺失就破坏 SEO 隔离）
        $critical = ['/auth', '/user', '/order', '/voucher', '/payment'];
        foreach ($critical as $path) {
            $this->assertContains(
                $path,
                $prefixes,
                "core/Controller.php::shouldNoindex() 必须含 {$path}（HTML noindex 防御层）。"
            );
            $this->assertContains(
                $path,
                $disallows,
                "docs/robots.txt.snapshot 必须含 Disallow: /app{$path}（爬虫层屏蔽）。"
            );
        }
    }
}
