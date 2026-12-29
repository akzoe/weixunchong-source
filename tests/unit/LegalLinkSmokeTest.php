<?php

use PHPUnit\Framework\TestCase;

/**
 * 守护法律 / 协议 URL 与文件存在性的契约（W6-1，2026-05-06）。
 *
 * 背景：法律协议入口分散在首页、登录页、账户设置、sitemap.xml / sitemap.html，
 *      §496 提示义务依赖这些链接可达。任何文件改名 / 删除都会破坏合规证据链。
 *
 * 守护：
 *   1. 仓库内引用的所有 /app/public/legal/*.html 路径都对应实际存在的文件
 *   2. sitemap.xml 中列出的 legal URL 同步存在
 *   3. 关键入口（首页、登录、账户设置、sitemap）至少包含 3 主协议链接
 */
final class LegalLinkSmokeTest extends TestCase
{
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

    /** 三主协议——任何用户面入口必须三者齐备（§496 4 环之 1） */
    private const THREE_MAIN_AGREEMENTS = [
        'agreement.html',
        'privacy.html',
        'value-added-service-agreement.html',
    ];

    /**
     * @return array<string,array{0:string}>
     */
    public static function provideRequiredLegalFiles(): array
    {
        $cases = [];
        foreach (self::REQUIRED_LEGAL_FILES as $rel) {
            $cases[$rel] = [$rel];
        }
        return $cases;
    }

    /**
     * @dataProvider provideRequiredLegalFiles
     */
    public function testRequiredLegalFileExists(string $relativePath): void
    {
        $absolute = dirname(__DIR__, 2) . '/' . $relativePath;
        $this->assertFileExists(
            $absolute,
            "法律文件 {$relativePath} 必须存在；改名 / 删除会破坏首页 / 登录 / sitemap 链接。"
        );
    }

    public function testSitemapXmlLegalUrlsAllResolveToFiles(): void
    {
        $sitemapXml = (string) file_get_contents(dirname(__DIR__, 2) . '/sitemap.xml');
        $this->assertNotSame('', $sitemapXml, 'sitemap.xml 必须存在且非空。');

        // 抓出 sitemap.xml 中所有 /app/public/legal/* URL
        if (!preg_match_all('#/app/(public/legal/[^<\s]+\.html)#', $sitemapXml, $matches)) {
            $this->fail('sitemap.xml 至少应列出 1 个 /app/public/legal/*.html URL。');
        }

        $repoRoot = dirname(__DIR__, 2);
        foreach (array_unique($matches[1]) as $relPath) {
            $abs = $repoRoot . '/' . $relPath;
            $this->assertFileExists(
                $abs,
                "sitemap.xml 引用了 {$relPath} 但仓库无对应文件，会产生死链 / 影响 SEO。"
            );
        }
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function provideUserFacingEntries(): array
    {
        return [
            'home' => ['views/pages/home/index.php'],
            'auth' => ['views/pages/auth/wechat.php'],
            'account_settings' => ['core/modules/AccountPage/AccountPageProjection.php'],
            'sitemap_html' => ['sitemap.html'],
            'sitemap_xml' => ['sitemap.xml'],
        ];
    }

    /**
     * 关键入口必须同时引用三主协议（§496 提示义务）。
     *
     * @dataProvider provideUserFacingEntries
     */
    public function testEntryReferencesThreeMainAgreements(string $relativePath): void
    {
        $abs = dirname(__DIR__, 2) . '/' . $relativePath;
        $this->assertFileExists($abs);
        $content = (string) file_get_contents($abs);

        foreach (self::THREE_MAIN_AGREEMENTS as $agreement) {
            $this->assertStringContainsString(
                '/app/public/legal/' . $agreement,
                $content,
                "{$relativePath} 必须引用 /app/public/legal/{$agreement}，否则破坏 §496 合规证据链。"
            );
        }
    }

    public function testAccountSettingsRendersLegalLinksFromPresentationModel(): void
    {
        $relativePath = 'views/pages/account/settings.php';
        $content = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);

        $this->assertStringContainsString("\$accountProjectionPage['menus']", $content);
        $this->assertStringContainsString('account_render_menu_items', $content);
        $this->assertStringContainsString("View::e((string) (\$item['href'] ?? ''))", $content);
    }

    public function testAccountSettingsReferencesAllRequiredLegalFiles(): void
    {
        $content = (string) file_get_contents(dirname(__DIR__, 2) . '/core/modules/AccountPage/AccountPageProjection.php');

        foreach (self::REQUIRED_LEGAL_FILES as $relativePath) {
            $this->assertStringContainsString(
                '/app/' . $relativePath,
                $content,
                'AccountPageProjection 协议与合规菜单必须引用 /app/' . $relativePath . '，否则 /app/user 无法触达完整合规文档。'
            );
        }
    }

    public function testLegalPagesDoNotLoadThirdPartyAnalyticsScripts(): void
    {
        $repoRoot = dirname(__DIR__, 2);
        $forbidden = [
            'js.users.51.la',
            'www.clarity.ms/tag',
            'hm.baidu.com/hm.js',
        ];

        foreach (self::REQUIRED_LEGAL_FILES as $relativePath) {
            $content = (string) file_get_contents($repoRoot . '/' . $relativePath);
            foreach ($forbidden as $needle) {
                self::assertStringNotContainsString(
                    $needle,
                    $content,
                    "{$relativePath} must not load third-party analytics script {$needle}."
                );
            }
        }
    }

    public function testLegalPagesDoNotReferenceHistoricalDashboardPaths(): void
    {
        $repoRoot = dirname(__DIR__, 2);

        foreach (self::REQUIRED_LEGAL_FILES as $relativePath) {
            $content = (string) file_get_contents($repoRoot . '/' . $relativePath);
            self::assertStringNotContainsString('/app/dashboard/', $content, "{$relativePath} must point users to current /app/user account paths.");
        }
    }

    public function testPersonalInformationGuidelinesUseRealListsAndOfficialRules(): void
    {
        $content = (string) file_get_contents(dirname(__DIR__, 2) . '/public/legal/personal-information-protection-guidelines.html');

        self::assertMatchesRegularExpression('/<ul>\s*<li>开发者会先征得你的明示同意，再收集你的位置信息。[\s\S]*?<\/ul>/', $content);
        self::assertSame(8, substr_count($content, '<li>'), '开发者处理的信息须保留八个真实 listitem');
        self::assertSame(3, substr_count($content, '>查看官方隐私规则</a>'));
        self::assertStringContainsString('>查看官方服务说明（非隐私规则）</a>', $content);
        self::assertStringNotContainsString('cloud.tencent.com/document/product/1110/36839" rel="noopener noreferrer">查看官方隐私规则', $content);
        self::assertStringNotContainsString('“隐私设置”', $content);
        self::assertStringNotContainsString('“删除订单”', $content);
        self::assertStringContainsString('申请查阅、复制、更正、删除个人信息', $content);
    }

    public function testValueAddedAgreementHasClearReturnLabelWithoutSpacerBreaks(): void
    {
        $content = (string) file_get_contents(dirname(__DIR__, 2) . '/public/legal/value-added-service-agreement.html');

        self::assertStringContainsString('class="legal-inline-link" aria-label="返回用户服务协议">返回用户服务协议</a>', $content);
        self::assertStringContainsString('<h1 class="flow-headline">寻+服务协议</h1>', $content);
        self::assertStringNotContainsString("<p>以下无正文。</p>\n          <br />", $content);
        self::assertStringNotContainsString('<br /><br /><br /><br /><br />', $content);
    }

    public function testCollectionListMatchesHomepageCapabilities(): void
    {
        $content = (string) file_get_contents(dirname(__DIR__, 2) . '/public/legal/collection-list.html');
        self::assertStringContainsString('寻宠物料下单', $content);
        self::assertStringNotContainsString('实名认证', $content);
        self::assertStringNotContainsString('短信验证码', $content);
        self::assertStringNotContainsString('手机验证码', $content);
        self::assertStringNotContainsString('系统定位', $content);
        self::assertStringNotContainsString('点选授权获取的地理位置', $content);
    }

    public function testVisitorAgreementLinksUseXunPlusDocumentTitle(): void
    {
        $home = (string) file_get_contents(dirname(__DIR__, 2) . '/views/pages/home/index.php');
        $login = (string) file_get_contents(dirname(__DIR__, 2) . '/views/pages/auth/wechat.php');
        self::assertStringContainsString('>寻+服务协议</a>', $home);
        self::assertStringContainsString('《寻+服务协议》', $login);
        self::assertStringNotContainsString('增值服务协议', $home);
        self::assertStringNotContainsString('增值服务协议', $login);
    }
}
