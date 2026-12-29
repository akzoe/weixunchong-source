<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 首页 JS 结构契约（Q-05，2026-07-03 热核审查）。
 *
 * home.js 曾单文件破 1000 行（选择器卡/校验/照片预览/gallery/cityPicker/nearby 全内聚）。
 * 本守卫钉住拆分后的结构：
 *   - 照片预览与大图 gallery → assets/js/components/photo-preview.js（window.WXCPhotoPreview）；
 *   - 表单校验反馈（字段/分区错误、聚焦滚动）→ assets/js/components/form-validation.js
 *     （window.WXCFormValidation）；
 *   - home.js 只留页面编排（分步旅程/选项联动/持久化/提交/hero 定位/nearby），行数 ≤760。
 */
final class HomePageJsLayoutContractTest extends TestCase
{
    private const ROOT = APP_ROOT;

    public function testHomePageScriptStaysUnderBudget(): void
    {
        $path = self::ROOT . '/assets/js/pages/home.js';
        $lines = substr_count((string) file_get_contents($path), "\n") + 1;
        self::assertLessThanOrEqual(
            760,
            $lines,
            "home.js 应只留页面编排（≤760 行），实测 {$lines} 行；照片预览进 photo-preview.js，校验反馈进 form-validation.js"
        );
    }

    public function testPhotoPreviewComponentExists(): void
    {
        $path = self::ROOT . '/assets/js/components/photo-preview.js';
        self::assertFileExists($path, '缺照片预览组件 components/photo-preview.js');
        $src = (string) file_get_contents($path);

        self::assertMatchesRegularExpression('/window\.WXCPhotoPreview\s*=/', $src, '组件须暴露 window.WXCPhotoPreview');
        foreach (['create', 'addUploadingItem', 'addPhoto', 'setPhotos', 'count', 'list'] as $api) {
            self::assertMatchesRegularExpression(
                '/\b' . $api . '\s*[:(]/',
                $src,
                "photo-preview.js 须提供 {$api} 接口"
            );
        }
    }

    public function testFormValidationComponentExists(): void
    {
        $path = self::ROOT . '/assets/js/components/form-validation.js';
        self::assertFileExists($path, '缺表单校验组件 components/form-validation.js');
        $src = (string) file_get_contents($path);

        self::assertMatchesRegularExpression('/window\.WXCFormValidation\s*=/', $src, '组件须暴露 window.WXCFormValidation');
        foreach (['markFieldError', 'markSectionError', 'clearAllErrors', 'moveToError', 'showValidationSummary'] as $api) {
            self::assertMatchesRegularExpression(
                '/\b' . $api . '\s*[:(]/',
                $src,
                "form-validation.js 须提供 {$api} 接口"
            );
        }
    }

    public function testHomeUsesInlineValidationAndCityPickerFallbackStaysAvailable(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/home/index.php');
        $js = (string) file_get_contents(self::ROOT . '/assets/js/pages/home.js');
        $validationJs = (string) file_get_contents(self::ROOT . '/assets/js/components/form-validation.js');
        $css = (string) file_get_contents(self::ROOT . '/assets/home/home.css');

        self::assertStringNotContainsString('id="homeValidationSummary"', $view);
        self::assertStringNotContainsString('data-validation-errors', $view);
        self::assertStringContainsString('id="lostAreaManualTip"', $view);
        self::assertStringNotContainsString('id="lostAreaInput" type="text" name="lost_area" maxlength="100" placeholder="点击选择省/市/区" readonly', $view);
        self::assertStringNotContainsString('homeValidationSummary', $js);
        self::assertStringContainsString('function initLostAreaPicker()', $js);
        self::assertStringContainsString("typeof window.WXCPublishCityPicker.bind !== 'function'", $js);
        self::assertStringContainsString("title: '选择丢失地区'", $js);
        self::assertStringContainsString("input.readOnly = false", $js);
        self::assertStringContainsString("input.setAttribute('aria-describedby', manualTip.id)", $js);
        self::assertStringNotContainsString("input.removeAttribute('aria-expanded')", $js, '首页 fallback 不得维护原生 text input 不支持的展开态');
        self::assertStringContainsString('function isCurrentFieldValid(field)', $js);
        self::assertStringContainsString('validation.clearSectionError(photoInput.closest(\'.app-form-section\'))', $js);
        self::assertStringContainsString('function showValidationSummary(errors)', $validationJs);
        self::assertStringContainsString('showValidationTip(message)', $validationJs);
        self::assertStringNotContainsString('.home-validation-summary', $css);
        self::assertStringContainsString('.app-home-picker-field.app-is-manual', $css);

        $cityPicker = (string) file_get_contents(self::ROOT . '/assets/js/pages/publish-city-picker.js');
        self::assertStringNotContainsString('publish-city-cancel', $cityPicker);
        self::assertStringNotContainsString('取消</button>', $cityPicker);
        self::assertStringContainsString('publish-city-confirm', $cityPicker);
    }

    public function testHomeValidationSummaryListsEveryMissingPhraseIncludingAgreement(): void
    {
        $js = (string) file_get_contents(self::ROOT . '/assets/js/pages/home.js');
        $validationJs = (string) file_get_contents(self::ROOT . '/assets/js/components/form-validation.js');

        self::assertStringContainsString("'请阅读三份协议，同意后勾选“已阅读并同意”'", $js);
        self::assertStringContainsString("'请至少上传 1 张宠物照片'", $js);
        self::assertStringNotContainsString('auto_public_authorized', $js, '可选公开授权不得进入必选漏填清单');
        self::assertStringContainsString('validation.showValidationSummary(errors)', $js);
        self::assertStringNotContainsString('homeValidationSummary', $js);
        self::assertMatchesRegularExpression(
            '/var phrases = [\s\S]*phrases\.join\([\'"]、[\'"]\)/',
            $validationJs,
            '漏填条须列出每一项短语，数字与清单一致'
        );
        self::assertStringNotContainsString("' 个漏填项：' + first", $validationJs);
        self::assertStringContainsString("tip.setAttribute('role', 'alert')", $validationJs);
    }

    public function testHomeControllerLoadsComponentsBeforePageScript(): void
    {
        $src = (string) file_get_contents(self::ROOT . '/controllers/HomeController.php');

        $preview = strpos($src, "'js/components/photo-preview.js'");
        $validation = strpos($src, "'js/components/form-validation.js'");
        $cityPicker = strpos($src, "'js/pages/publish-city-picker.js'");
        $home = strpos($src, "'js/pages/home.js'");

        self::assertIsInt($preview, 'HomeController extraJs 须声明 photo-preview.js');
        self::assertIsInt($validation, 'HomeController extraJs 须声明 form-validation.js');
        self::assertIsInt($cityPicker, 'HomeController extraJs 须声明共享 city picker adapter');
        self::assertIsInt($home, 'HomeController extraJs 须声明 home.js');
        self::assertLessThan($home, $preview, 'photo-preview.js 须先于 home.js 加载');
        self::assertLessThan($home, $validation, 'form-validation.js 须先于 home.js 加载');
        self::assertLessThan($home, $cityPicker, '共享 city picker adapter 须先于 home.js 加载');
    }
}
