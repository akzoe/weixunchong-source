<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 渲染型整页布局的语言/标准模式契约（WCAG 3.1.1 Language of Page + standards mode）。
 *
 * 覆盖盲区：FrontendCssContractTest::testPublicHtmlHasDoctypeLangAndNoEmptyIds 只守静态 public/*.html；
 * 而所有前台渲染整页的壳（layouts/base、layouts/payment、error/*、wxpreview、poster a4/phone）是 PHP
 * 模板，不在其扫描内。若有人删掉布局的 <!doctype> 或 <html lang="zh-CN">，全站渲染页会失去语言声明
 * （读屏用错发音规则）/ 退出标准模式，且当前无任何测试能拦。本契约钉死每个渲染整页有 doctype 且
 * 在 <html> 之前、并声明 zh-CN。
 */
final class RenderedLayoutLangContractTest extends TestCase
{
    private const LAYOUTS = [
        'views/layouts/base.php',
        'views/layouts/payment.php',
        'views/pages/wxpreview/show.php',
        'views/pages/poster/a4.php',
        'views/pages/poster/phone.php',
    ];

    /** @return array<string,array{0:string}> */
    public static function layoutProvider(): array
    {
        $cases = [];
        foreach (self::LAYOUTS as $rel) {
            $cases[$rel] = [$rel];
        }
        return $cases;
    }

    /**
     * @dataProvider layoutProvider
     */
    public function testRenderedLayoutDeclaresDoctypeAndZhLang(string $rel): void
    {
        $path = dirname(__DIR__, 2) . '/' . $rel;
        self::assertFileExists($path, $rel . ' 缺失');
        $this->assertDocumentShell((string) file_get_contents($path), $rel);
    }

    public function testErrorViewsRenderDoctypeAndZhLang(): void
    {
        View::init(['path' => dirname(__DIR__, 2) . '/views']);
        foreach (['403', '404', '500'] as $code) {
            $rel = 'views/error/' . $code . '.php';
            $this->assertDocumentShell(View::renderPartial('error/' . $code, []), $rel);
        }
    }

    private function assertDocumentShell(string $content, string $rel): void
    {
        $lower = strtolower($content);

        $doctypePos = strpos($lower, '<!doctype html>');
        $htmlPos = strpos($lower, '<html');

        self::assertNotFalse($doctypePos, $rel . ' 须声明 <!doctype html>（standards mode）');
        self::assertNotFalse($htmlPos, $rel . ' 须包含 <html> 根元素');
        self::assertLessThan($htmlPos, $doctypePos, $rel . ' 的 doctype 须出现在 <html> 之前');
        self::assertMatchesRegularExpression(
            '/<html\s+[^>]*lang=["\']zh-CN["\']/i',
            $content,
            $rel . ' 须声明 <html lang="zh-CN">（WCAG 3.1.1 Language of Page）'
        );
    }
}
