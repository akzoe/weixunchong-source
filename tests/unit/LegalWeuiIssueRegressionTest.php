<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class LegalWeuiIssueRegressionTest extends TestCase
{
    private const REPO_ROOT = __DIR__ . '/../..';

    /**
     * @return array<string,array{0:string,1:string,2:string}>
     */
    public static function namedReturnLinksProvider(): array
    {
        return [
            'agreement' => ['public/legal/agreement.html', '/app/', '返回微寻宠首页'],
            'privacy' => ['public/legal/privacy.html', '/app/', '返回微寻宠首页'],
            'guidelines' => ['public/legal/personal-information-protection-guidelines.html', '/app/public/legal/privacy.html', '返回隐私保护政策'],
            'collection list' => ['public/legal/collection-list.html', '/app/public/legal/privacy.html', '返回隐私保护政策'],
            'value-added agreement' => ['public/legal/value-added-service-agreement.html', '/app/public/legal/agreement.html', '返回用户服务协议'],
            'information table' => ['public/legal/privacy/info-table.html', '/app/public/legal/privacy.html', '返回隐私保护政策'],
            'Android SDK' => ['public/legal/privacy/android-sdk.html', '/app/public/legal/privacy.html', '返回隐私保护政策'],
            'advertising partners' => ['public/legal/privacy/ad-partner.html', '/app/public/legal/privacy.html', '返回隐私保护政策'],
            'charity redirect' => ['public/redirect/gongyi.html', '/app/', '返回微寻宠首页'],
            'official account redirect' => ['public/redirect/gongzhonghao.html', '/app/', '返回微寻宠首页'],
            'static 404' => ['public/404.html', '/app/', '返回微寻宠首页'],
            'static owner-only' => ['public/404-cant-visit-others.html', '/app/', '返回微寻宠首页'],
        ];
    }

    /**
     * @dataProvider namedReturnLinksProvider
     */
    public function testSecondaryPagesExposeNamedReturnDestinations(
        string $relativePath,
        string $expectedHref,
        string $expectedAccessibleName
    ): void {
        $xpath = $this->xpathFor($relativePath);
        $links = $xpath->query(
            "//main//a[@href='" . $expectedHref . "' and @aria-label='" . $expectedAccessibleName . "']"
        );

        self::assertNotFalse($links, $relativePath);
        self::assertCount(1, $links, $relativePath . ' must expose one primary return link');
        $link = $links->item(0);
        self::assertInstanceOf(DOMElement::class, $link);
        self::assertSame($expectedHref, $this->elementAttribute($link, 'href'), $relativePath);
        self::assertSame($expectedAccessibleName, $this->elementAttribute($link, 'aria-label'), $relativePath);
    }

    /**
     * @return array<string,array{0:string,1:array<int,string>}>
     */
    public static function longDocumentSectionProvider(): array
    {
        return [
            'agreement' => [
                'public/legal/agreement.html',
                array_map(static function (int $number): string {
                    return 'agreement-section-' . $number;
                }, range(1, 16)),
            ],
            'privacy' => [
                'public/legal/privacy.html',
                array_map(static function (int $number): string {
                    return 'privacy-section-' . $number;
                }, range(1, 12)),
            ],
            'personal information guidelines' => [
                'public/legal/personal-information-protection-guidelines.html',
                [
                    'guidelines-information',
                    'guidelines-third-party',
                    'guidelines-plugins',
                    'guidelines-sdks',
                    'guidelines-rights',
                    'guidelines-storage',
                    'guidelines-use',
                    'guidelines-disclosure',
                ],
            ],
            'value-added agreement' => [
                'public/legal/value-added-service-agreement.html',
                array_map(static function (int $number): string {
                    return 'value-added-section-' . $number;
                }, range(1, 13)),
            ],
        ];
    }

    /**
     * @param array<int,string> $headingIds
     * @dataProvider longDocumentSectionProvider
     */
    public function testLongDocumentsKeepSectionHeadingsWithoutCellAnchors(
        string $relativePath,
        array $headingIds
    ): void {
        $html = (string) file_get_contents(self::REPO_ROOT . '/' . $relativePath);
        $xpath = $this->xpathFor($relativePath);
        $toc = $xpath->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' legal-toc ')]");
        $cells = $xpath->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' weui-cell_access ')]");

        self::assertStringNotContainsString('legal-toc', $html, $relativePath);
        self::assertNotFalse($toc, $relativePath);
        self::assertNotFalse($cells, $relativePath);
        self::assertCount(0, $toc, $relativePath . ' must not keep a weui-cell table of contents');
        self::assertCount(0, $cells, $relativePath . ' must not keep weui-cell_access heading anchors');

        foreach ($headingIds as $headingId) {
            $headings = $xpath->query("//*[@id='" . $headingId . "'][self::h2 or self::h3 or self::h4]");
            self::assertNotFalse($headings, $relativePath);
            self::assertCount(1, $headings, $relativePath . ' must expose heading #' . $headingId);
        }
    }

    public function testLegalDocumentScriptDoesNotInjectTocReturns(): void
    {
        $script = (string) file_get_contents(self::REPO_ROOT . '/assets/js/components/legal-document.js');
        self::assertStringNotContainsString('bindTocReturns', $script);
        self::assertStringNotContainsString('data-legal-back-to-toc', $script);
        self::assertStringNotContainsString('data-legal-toc-heading', $script);
        self::assertStringNotContainsString('返回目录', $script);
        self::assertStringContainsString("event.key !== 'ArrowLeft' && event.key !== 'ArrowRight'", $script);
    }

    public function testLegalTableHintsDescribeKeyboardHorizontalScroll(): void
    {
        foreach (self::legalTableProvider() as $fixture) {
            $xpath = $this->xpathFor($fixture[0]);
            $regions = $xpath->query("//div[contains(concat(' ', normalize-space(@class), ' '), ' legal-table-scroll ') and @aria-describedby]");
            $hints = $xpath->query("//*[@id and contains(normalize-space(.), '左右滑动')]");

            self::assertNotFalse($regions, $fixture[0]);
            self::assertNotFalse($hints, $fixture[0]);
            self::assertCount(1, $regions, $fixture[0] . ' must connect its table region to a visible scroll hint');
            self::assertCount(1, $hints, $fixture[0] . ' must expose one visible horizontal scroll hint');
            self::assertSame(
                $this->elementAttribute($hints->item(0), 'id'),
                $this->elementAttribute($regions->item(0), 'aria-describedby')
            );
        }

        $script = (string) file_get_contents(self::REPO_ROOT . '/assets/js/components/legal-document.js');
        self::assertStringContainsString("event.key !== 'ArrowLeft' && event.key !== 'ArrowRight'", $script);
        self::assertStringContainsString('region.scrollLeft +=', $script);
    }

    /**
     * @return array<string,array{0:string,1:array<string,int>}>
     */
    public static function documentActionLinksProvider(): array
    {
        return [
            'agreement' => ['public/legal/agreement.html', [
                '/app/user' => 2,
                'https://www.weixunchong.com/' => 2,
                'mailto:kefu@weixunchong.com' => 5,
                'value-added-service-agreement.html' => 2,
            ]],
            'privacy' => ['public/legal/privacy.html', [
                'mailto:kefu@weixunchong.com' => 5,
                '/app/public/legal/collection-list.html' => 1,
                '/app/public/legal/personal-information-protection-guidelines.html' => 2,
            ]],
            'personal information guidelines' => ['public/legal/personal-information-protection-guidelines.html', [
                'mailto:kefu@weixunchong.com' => 2,
            ]],
            'value-added agreement' => ['public/legal/value-added-service-agreement.html', [
                '/app/voucher/refund' => 1,
                'mailto:kefu@weixunchong.com' => 3,
            ]],
            'information table' => ['public/legal/privacy/info-table.html', [
                '/app/public/legal/privacy/android-sdk.html' => 1,
            ]],
        ];
    }

    /**
     * @param array<string,int> $minimumHrefCounts
     * @dataProvider documentActionLinksProvider
     */
    public function testDocumentActionsAreDirectlyOperableAndExposeInlineLinkHook(
        string $relativePath,
        array $minimumHrefCounts
    ): void {
        $xpath = $this->xpathFor($relativePath);

        foreach ($minimumHrefCounts as $href => $minimumCount) {
            $links = $xpath->query("//a[@href='" . $href . "' and contains(concat(' ', normalize-space(@class), ' '), ' legal-inline-link ')]");
            self::assertNotFalse($links, $relativePath);
            self::assertGreaterThanOrEqual(
                $minimumCount,
                $links->length,
                $relativePath . ' must expose actionable link ' . $href
            );
        }
    }

    /**
     * @return array<string,array{0:string,1:string,2:string,3:int,4:int}>
     */
    public static function legalTableProvider(): array
    {
        return [
            'collection list' => ['public/legal/collection-list.html', '个人信息收集清单表格', '微寻宠个人信息收集清单', 5, 6],
            'information table' => ['public/legal/privacy/info-table.html', '个人信息及用途对照表格', '个人信息类别、示例字段、主要用途及必要性', 4, 6],
            'Android SDK' => ['public/legal/privacy/android-sdk.html', 'Android SDK 说明表格', 'Android SDK 与能力信息', 3, 4],
            'advertising partners' => ['public/legal/privacy/ad-partner.html', '广告合作伙伴信息表格', '广告合作伙伴处理信息与用途', 3, 3],
        ];
    }

    /**
     * @dataProvider legalTableProvider
     */
    public function testLegalTablesExposeNamesHeadersAndFocusableScrollRegions(
        string $relativePath,
        string $regionLabel,
        string $caption,
        int $columnCount,
        int $rowCount
    ): void {
        $xpath = $this->xpathFor($relativePath);
        $regions = $xpath->query("//div[contains(concat(' ', normalize-space(@class), ' '), ' legal-table-scroll ') and @role='region' and @tabindex='0' and @aria-label='" . $regionLabel . "']");
        self::assertNotFalse($regions, $relativePath);
        self::assertCount(1, $regions, $relativePath . ' must expose one keyboard-scrollable table region');

        $tables = $xpath->query("//div[contains(concat(' ', normalize-space(@class), ' '), ' legal-table-scroll ')]/table");
        self::assertNotFalse($tables, $relativePath);
        self::assertCount(1, $tables, $relativePath);

        $captions = $xpath->query("//table/caption[normalize-space(.)='" . $caption . "']");
        $columnHeaders = $xpath->query('//table/thead/tr/th[@scope="col"]');
        $rowHeaders = $xpath->query('//table/tbody/tr/th[@scope="row"]');
        $firstColumnDataCells = $xpath->query('//table/tbody/tr/*[1][self::td]');
        self::assertNotFalse($captions, $relativePath);
        self::assertNotFalse($columnHeaders, $relativePath);
        self::assertNotFalse($rowHeaders, $relativePath);
        self::assertNotFalse($firstColumnDataCells, $relativePath);
        self::assertCount(1, $captions, $relativePath . ' must name the table');
        self::assertCount($columnCount, $columnHeaders, $relativePath . ' must scope every column header');
        self::assertCount($rowCount, $rowHeaders, $relativePath . ' must scope every row header');
        self::assertCount(0, $firstColumnDataCells, $relativePath . ' first-column cells must be row headers');
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function publicLegalPageProvider(): array
    {
        return [
            'agreement' => ['public/legal/agreement.html'],
            'privacy' => ['public/legal/privacy.html'],
            'personal information guidelines' => ['public/legal/personal-information-protection-guidelines.html'],
            'collection list' => ['public/legal/collection-list.html'],
            'value-added agreement' => ['public/legal/value-added-service-agreement.html'],
            'information table' => ['public/legal/privacy/info-table.html'],
            'Android SDK' => ['public/legal/privacy/android-sdk.html'],
            'advertising partners' => ['public/legal/privacy/ad-partner.html'],
        ];
    }

    /**
     * @dataProvider publicLegalPageProvider
     */
    public function testPublicLegalFootersStayInTheVisitorJourneyAndExposeWrappingHook(string $relativePath): void
    {
        $xpath = $this->xpathFor($relativePath);
        $footerLinks = $xpath->query("//footer//p[contains(concat(' ', normalize-space(@class), ' '), ' weui-footer__links ') and contains(concat(' ', normalize-space(@class), ' '), ' legal-footer-links ')]");
        $internalRegistryLinks = $xpath->query("//footer//a[@href='/app/sitemap.html']");

        self::assertNotFalse($footerLinks, $relativePath);
        self::assertNotFalse($internalRegistryLinks, $relativePath);
        self::assertCount(1, $footerLinks, $relativePath . ' must expose the large-text wrapping hook');
        self::assertCount(0, $internalRegistryLinks, $relativePath . ' must not send visitors to the Admin route registry');
    }

    public function testCollectionListDoesNotInsertEmptyScrollGapAfterTheTable(): void
    {
        $xpath = $this->xpathFor('public/legal/collection-list.html');
        $emptyTopLevelBlocks = $xpath->query('//article/*[self::br or (self::p and not(normalize-space()) and br)]');

        self::assertNotFalse($emptyTopLevelBlocks);
        self::assertCount(0, $emptyTopLevelBlocks, 'The footer must follow the collection table without empty scrolling blocks');
    }

    public function testCharityRedirectWaitsForAnExplicitUserChoice(): void
    {
        $xpath = $this->xpathFor('public/redirect/gongyi.html');
        $countdowns = $xpath->query('//*[@data-countdown-seconds or @id="countdown"]');
        $continueLinks = $xpath->query("//a[@id='go-link' and @href='https://gongyi.qq.com/']");
        $domainLabels = $xpath->query("//a[@id='go-link']/text()[contains(., 'gongyi.qq.com')]");
        $pageText = (string) file_get_contents(self::REPO_ROOT . '/public/redirect/gongyi.html');

        self::assertNotFalse($countdowns);
        self::assertNotFalse($continueLinks);
        self::assertNotFalse($domainLabels);
        self::assertCount(0, $countdowns, 'The page must not start an automatic departure countdown');
        self::assertCount(1, $continueLinks, 'The explicit continue action must remain available');
        self::assertCount(1, $domainLabels, 'The continue action must show the external target domain');
        self::assertStringNotContainsString('自动跳转', $pageText);
    }

    public function testOfficialAccountPageUsesVerifiedTargetAndAccessibleFallback(): void
    {
        $target = 'https://weixin.qq.com/r/MRKOlqnEmvTlre3190cj';
        $xpath = $this->xpathFor('public/redirect/gongzhonghao.html');
        $qrTargets = $xpath->query("//*[@id='qrcode' and @data-qr='" . $target . "' and @role='img' and normalize-space(@aria-label)!='' and @aria-describedby='official-account-instructions']");
        $instructions = $xpath->query("//*[@id='official-account-instructions']");
        $fallbackRows = $xpath->query("//a[@href='" . $target . "' and contains(concat(' ', normalize-space(@class), ' '), ' weui-cell ') and contains(concat(' ', normalize-space(@class), ' '), ' weui-cell_access ')]");
        $greenHeaders = $xpath->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' flow-header--green ')]");
        $lowContrastPrimaryButtons = $xpath->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' weui-btn_primary ')]");

        self::assertNotFalse($qrTargets);
        self::assertNotFalse($instructions);
        self::assertNotFalse($fallbackRows);
        self::assertNotFalse($greenHeaders);
        self::assertNotFalse($lowContrastPrimaryButtons);
        self::assertCount(1, $qrTargets, 'The QR region must expose its verified target to assistive technology');
        self::assertCount(1, $instructions, 'The QR description must remain available when scripts fail');
        self::assertCount(1, $fallbackRows, 'The full fallback row must be a link to the verified target');
        self::assertCount(0, $greenHeaders, 'Core instructions must not use the low-contrast green header treatment');
        self::assertCount(0, $lowContrastPrimaryButtons, 'The page must not use the low-contrast green primary button treatment');
    }

    private function elementAttribute(?DOMNode $node, string $attribute): string
    {
        self::assertInstanceOf(DOMElement::class, $node);

        /** @var DOMElement $element */
        $element = $node;

        return $element->getAttribute($attribute);
    }

    private function xpathFor(string $relativePath): DOMXPath
    {
        $html = (string) file_get_contents(self::REPO_ROOT . '/' . $relativePath);
        self::assertNotSame('', $html, $relativePath . ' must be readable');

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML($html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        self::assertTrue($loaded, $relativePath . ' must be parseable HTML');

        return new DOMXPath($document);
    }
}
