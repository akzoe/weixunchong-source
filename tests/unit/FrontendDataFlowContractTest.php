<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class FrontendDataFlowContractTest extends TestCase
{
    private const ROOT = APP_ROOT;

    private static function compactCss(string $css): string
    {
        return preg_replace('/\s+/', '', $css) ?? $css;
    }

    public function testBaseLayoutUsesExternalBootstrapForAppData(): void
    {
        $layout = (string) file_get_contents(self::ROOT . '/views/layouts/base.php');
        $bootstrap = (string) file_get_contents(self::ROOT . '/assets/js/common/app-bootstrap.js');

        self::assertStringContainsString('<template id="app-config"', $layout);
        self::assertStringContainsString('js/common/app-bootstrap.js', $layout);
        self::assertStringContainsString("readJsonTemplate('app-config')", $bootstrap);
        self::assertStringNotContainsString('window.APP = {', $layout);
        self::assertStringNotContainsString('window.__APP_DATA__ =', $layout);
        self::assertStringNotContainsString('inlineHeadJs', $layout);
        self::assertStringNotContainsString('inlineJs', $layout);
    }

    public function testOrderDetailDoesNotExposeRawAftersalesStateOrEmptyRows(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/order/detail.php');

        self::assertStringContainsString('AftersalesState::APPLIED', $view);
        self::assertStringContainsString('AftersalesState::label($asState)', $view);
        self::assertStringContainsString("if (!empty(\$order['aftersales_request']))", $view);
        self::assertStringNotContainsString("'text' => \$asState", $view);
        self::assertStringNotContainsString('!AftersalesState::isNotApplied($asState)', $view);
    }

    /**
     * Q-04（2026-07-03 热核审查）：视图层「超时」判定已删除。
     * OrderController::normalizeOrderSnapshot 在 ≥1800s 未付时已把状态归一化为 CANCELED，
     * 视图拿到的 PENDINGPAY 恒在 30min 窗口内（同秒互斥，论证见
     * OrderDetailViewContractTest::testPendingPayFromNormalizerNeverExpiredInSameSecond）；
     * 跨秒竞态由 checkout 的 CheckoutGuard 服务端窗口兜底。
     * 新口径：PENDINGPAY=可点「继续支付」；CANCELED=可点出路，两页不得再有超时死渲染。
     */
    public function testOrderPagesRenderNormalizedStatesWithoutDeadExpiryBranch(): void
    {
        $detail = (string) file_get_contents(self::ROOT . '/views/pages/order/detail.php');
        $list = (string) file_get_contents(self::ROOT . '/views/pages/order/list.php');

        foreach ([$detail, $list] as $source) {
            self::assertStringNotContainsString('超时，请重新购买', $source, '视图不得保留不可达的超时死渲染（状态归一化已由 controller 完成）');
            self::assertStringNotContainsString('$isPayExpired', $source, '视图层不得重复实现过期判定（normalizeOrderSnapshot 是唯一口径）');
        }

        self::assertStringContainsString('href="/app/payment/checkout?order_number=', $detail, 'PENDINGPAY 详情须给继续支付入口');
        self::assertStringContainsString('/app/payment/checkout?order_number=', $list, 'PENDINGPAY 列表卡须给继续支付入口');
        self::assertMatchesRegularExpression(
            '/\$isCanceled[\s\S]{0,400}href="\/app\/"[^>]*>重新购买/',
            $detail,
            'CANCELED 详情须给可点的重新购买出路'
        );
    }

    public function testOrderDetailDoesNotLinkToMissingBenefitsTimeline(): void
    {
        $detail = (string) file_get_contents(self::ROOT . '/views/pages/order/detail.php');

        self::assertStringContainsString('elseif ($payTimeStamp > 0 && !empty($benefitsList))', $detail);
        self::assertStringContainsString("'href' => '#benefits-timeline'", $detail);
        self::assertStringContainsString('$primaryDeliveryAction !== null', $detail);
        self::assertStringContainsString('当前暂无可展示的素材进度', $detail);
        self::assertStringContainsString('href="/app/orders" class="flow-btn weui-btn weui-btn_primary">返回订单列表</a>', $detail);
        self::assertStringNotContainsString('暂无权益进度', $detail);
    }

    public function testSubmissionPhotoArrayValidationReadsRawPostArray(): void
    {
        $service = (string) file_get_contents(self::ROOT . '/core/modules/Submission/SubmissionService.php');

        self::assertStringContainsString('$post = $request->post(null);', $service);
        self::assertStringContainsString('$input = !empty($post[\'photos\']) ? $post[\'photos\'] : (isset($post[\'pay_photos\']) ? $post[\'pay_photos\'] : \'\');', $service);
        self::assertStringContainsString('count($input) > 9', $service);
        self::assertStringNotContainsString('$request->post(\'pay_photos\')', $service);
    }

    public function testFrontendCriticalJsDoesNotUseNativeDialogs(): void
    {
        $files = [
            'assets/js/pages/home.js',
            'assets/js/components/photo-preview.js',
            'assets/js/pages/voucher-refund.js',
            'assets/js/pages/account-settings.js',
        ];
        $violations = [];

        foreach ($files as $relativePath) {
            $source = (string) file_get_contents(self::ROOT . '/' . $relativePath);
            if (preg_match_all('/(?<![.\w$])(?:window\.)?(?:alert|confirm|prompt)\s*\(/i', $source, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as [$call, $offset]) {
                    if ($relativePath === 'assets/js/pages/account-settings.js' && strtolower($call) === 'window.confirm(') {
                        continue;
                    }
                    $violations[] = $relativePath . ':' . (substr_count(substr($source, 0, (int) $offset), "\n") + 1);
                }
            }
        }

        self::assertSame([], $violations);
    }

    public function testHomeUploadFlowUsesRealImagesAndClassToggles(): void
    {
        // Q-05（2026-07-03）：预览/gallery 域迁入共享组件 photo-preview.js，断言随迁
        $js = (string) file_get_contents(self::ROOT . '/assets/js/components/photo-preview.js');

        self::assertStringContainsString("inputBox.classList.toggle('app-is-hidden', photos.length >= maxPhotos)", $js);
        self::assertStringContainsString("img.alt = '已上传的宠物照片'", $js);
        self::assertStringContainsString("li.setAttribute('role', 'button')", $js);
        self::assertStringContainsString("li.setAttribute('tabindex', '0')", $js);
        self::assertStringContainsString("event.key !== 'Enter' && event.key !== ' '", $js);
        self::assertStringContainsString("document.getElementById('photoGallery')", $js);
        self::assertStringContainsString('galleryEl.showModal()', $js, '原生模态 dialog 须隔离背景');
        self::assertStringContainsString("galleryEl.addEventListener('cancel', cancelGallery)", $js, '原生 dialog 的 cancel 事件须处理 Escape');
        self::assertStringContainsString('target.focus()', $js, '关闭后须恢复触发预览的焦点');
        self::assertStringContainsString('var target = items[Math.min(index, items.length - 1)] || document.getElementById(\'photoInput\')', $js, '删除后须聚焦相邻缩略图或上传控件');
        self::assertStringContainsString('photos.splice(index, 1)', $js, '删除后须同步照片状态');
        self::assertStringNotContainsString('inputBox.style.display', $js);
        self::assertStringContainsString("galleryImg.src = url;", $js, '大图使用原生 img 元素，禁止脚本拼接 CSS URL');
        self::assertStringNotContainsString("href=\"javascript:;\"", $js);
    }

    /**
     * 首页表单字段 ↔ 预填清理层对齐守卫（2026-07-03 G01 整改，验收 3）。
     *
     * 首页 POST → BuyController → HomePrefillService::store →（支付后）publish 回填 →
     * 最终落 wx_submitted_info。字段在 view 侧新增/放宽而 sanitizer 侧不知情，就会出现
     * 脏数据直通或字段静默丢失。三点钉死：字段全集、maxlength 上限、枚举值域。
     */
    public function testHomeFormFieldsAlignWithHomePrefillContract(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/home/index.php');
        preg_match_all('/name="([^"\[\]]+)"/', $view, $m);
        $viewFields = array_values(array_unique($m[1]));
        $limits = [
            'pet_name' => 50,
            'breed' => 50,
            'color' => 50,
            'lost_date' => 10,
            'lost_area' => 100,
            'lost_location' => 200,
            'contact_name' => 20,
            'contact_phone' => 11,
            'description' => 500,
        ];

        foreach (array_keys($limits) as $field) {
            self::assertContains($field, $viewFields, "HomePrefill 字段 {$field} 在首页表单缺失");
        }

        self::assertStringContainsString('name="photo" form="photoUpload"', $view, '原始照片不属于购买表单');
        self::assertStringContainsString('<form id="photoUpload" method="dialog" hidden></form>', $view);
        $allowed = array_merge(
            ['photo'],
            array_keys($limits),
            ['species', 'gender', 'size'],            // HomePrefillService::store 特例归一化
            ['agreement_confirmed', 'auto_use', 'auto_public_authorized', 'plan_type', 'csrf_token'] // checkout-only，非 prefill
        );
        foreach ($viewFields as $field) {
            self::assertContains($field, $allowed, "首页新增字段 {$field} 未在 HomePrefillService 登记，预填链路会静默丢弃");
        }

        preg_match_all('/name="([^"]+)"[^>]*maxlength="(\d+)"/', $view, $mm, PREG_SET_ORDER);
        foreach ($mm as $match) {
            $limit = $limits[$match[1]] ?? null;
            if ($limit !== null) {
                self::assertLessThanOrEqual($limit, (int) $match[2], "首页 {$match[1]} maxlength 超过 HomePrefill 上限 {$limit}");
            }
        }

        // gender / size 的 option 值域 = HomeFormFields 中文 canonical 常量（C4 单轨化：
        // service 白名单引用常量 SSOT，不再钉字面数组）
        $service = (string) file_get_contents(self::ROOT . '/core/modules/HomePrefill/HomePrefillService.php');
        preg_match_all('/id="homeGenderSelect"[^>]*>.*?<\/select>/s', $view, $gm);
        preg_match_all('/<option value="([^"]+)"/', (string) ($gm[0][0] ?? ''), $gv);
        self::assertSame(HomeFormFields::GENDERS, $gv[1], '首页性别 option 值域漂移');
        self::assertStringContainsString('in_array($gender, HomeFormFields::GENDERS, true)', $service, 'HomePrefillService 性别白名单须引用常量 SSOT');
        self::assertStringContainsString('in_array($size, HomeFormFields::SIZES, true)', $service, 'HomePrefillService 体型白名单须引用常量 SSOT');
    }

    public function testHomeRestoreFallsBackToServerPrefill(): void
    {
        $js = (string) file_get_contents(self::ROOT . '/assets/js/pages/home.js');

        self::assertStringContainsString('mapServerPrefill(appData.homePrefill)', $js);
        self::assertStringContainsString('hasCorePrefillData(serverDraft)', $js);
    }

    public function testHomeSizeRangesUseSubmittedOptionValues(): void
    {
        $home = (string) file_get_contents(self::ROOT . '/views/pages/home/index.php');
        $js = (string) file_get_contents(self::ROOT . '/assets/js/pages/home.js');

        foreach (['小型', '中型', '大型'] as $value) {
            self::assertStringContainsString('value="' . $value . '"', $home);
            self::assertStringContainsString("'" . $value . "':", $js);
        }
        self::assertStringContainsString('if (opt.value && ranges[opt.value]) opt.text = ranges[opt.value];', $js);
        self::assertStringNotContainsString("small: '小型", $js);
    }

    public function testHomeDoesNotLoadRetiredLocationOrNearbyDataFlow(): void
    {
        $home = (string) file_get_contents(self::ROOT . '/views/pages/home/index.php');
        $js = (string) file_get_contents(self::ROOT . '/assets/js/pages/home.js');

        self::assertStringNotContainsString('location-search', $home);
        self::assertStringNotContainsString('homeNearby', $home);
        self::assertStringNotContainsString('/app/home/top-info', $js);
        self::assertStringNotContainsString('查看其他地区覆盖', $js);
    }

    public function testHomePhoneInputUsesExternalInputHandler(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/home/index.php');
        $js = (string) file_get_contents(self::ROOT . '/assets/js/pages/home.js');

        self::assertStringNotContainsString('oninput=', $view);
        self::assertStringContainsString("phoneInput.addEventListener('input'", $js);
        self::assertStringContainsString("s = s.replace(/[^0-9]/g, '')", $js);
        self::assertStringContainsString("this.value = normalizeContactPhone(this.value)", $js);
    }

    public function testHomeSpeciesCardsDoNotRenderSyncExplanationCopy(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/home/index.php');

        self::assertStringContainsString('<span class="app-selector-mark" aria-hidden="true">🐶</span>', $view);
        self::assertStringContainsString('<span class="app-selector-mark" aria-hidden="true">🐱</span>', $view);
        self::assertStringContainsString('<p>寻找狗狗</p>', $view);
        self::assertStringContainsString('<p>寻找猫咪</p>', $view);
        self::assertStringNotContainsString('<span class="app-selector-mark">狗</span>', $view);
        self::assertStringNotContainsString('<span class="app-selector-mark">猫</span>', $view);
        self::assertStringNotContainsString('品种、体型文案会按狗狗同步', $view);
        self::assertStringNotContainsString('品种、体型文案会按猫咪同步', $view);
    }

    public function testHomeDoesNotRepeatServiceFlowAfterPrimaryAction(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/home/index.php');
        $css = (string) file_get_contents(self::ROOT . '/assets/css/common.css');

        self::assertStringNotContainsString('确认并进入支付', $view);
        self::assertStringNotContainsString('同城寻宠素材生成器', $view);
        self::assertStringNotContainsString('请核对价格并阅读协议', $view);
        self::assertStringNotContainsString('class="home-intro"', $view);
        self::assertStringNotContainsString('class="flow-grid"', $view);
        self::assertStringNotContainsString('录入关键线索', $view);
        self::assertStringNotContainsString('自行转发扩散', $view);
        self::assertStringNotContainsString('.home-page .flow-grid{', $css);
        self::assertStringNotContainsString('.home-page .flow-step{', $css);
        self::assertStringNotContainsString('flow-index', $css);
    }

    public function testHomeHeroKeepsSinglePrimaryActionConnectedToBuyForm(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/home/index.php');
        $css = (string) file_get_contents(self::ROOT . '/assets/css/common.css');

        // 设计收敛（2026-06-29）：hero 不再放双 CTA，直接下接 buyForm，
        // 唯一主行动是底部提交按钮（避免重复主按钮、贴合 weui 扁平基线）。
        self::assertStringContainsString('id="home-hero-title"', $view);
        self::assertStringContainsString('<form id="buyForm"', $view);
        self::assertStringContainsString('action="/app/buy"', $view);
        self::assertSame(1, substr_count($view, 'class="app-submit-box"'));
        self::assertStringContainsString('type="submit">去确认订单', $view);
        self::assertStringNotContainsString('下一步确认', $view);
        self::assertStringNotContainsString('home-primary-action', $view);
        self::assertStringNotContainsString('home-secondary-action', $view);
        self::assertStringContainsString('.home-page .submit-box .weui-btn{', $css);
        self::assertStringContainsString('min-height:50px;', self::compactCss($css));
    }

    public function testHomeDesktopShellCentersBeforeFullBleedHeroOffset(): void
    {
        $css = (string) file_get_contents(self::ROOT . '/assets/css/common.css');
        $compactCss = self::compactCss($css);

        self::assertStringContainsString('.home-page .home-top{', $css);
        self::assertStringContainsString('margin-right:calc(50%-50vw);', $compactCss);
        self::assertStringContainsString('margin-left:calc(50%-50vw);', $compactCss);
        self::assertStringContainsString('@media(min-width:980px){.home-page{width:min(100%,760px);margin:0auto;}', $compactCss);
        self::assertStringContainsString('.home-page.home-nav{', $compactCss);
        self::assertStringContainsString('width:min(calc(100vw-32px),968px);', $compactCss);
        self::assertDoesNotMatchRegularExpression('/\.home-page\.home-nav\{[^}]*border-bottom:/', $compactCss);
    }

    public function testHomeValidationHighlightsMissingFieldsAndSections(): void
    {
        // Q-05（2026-07-03）：校验反馈实现迁入共享组件 form-validation.js；home.js 保留调用点
        $js = (string) file_get_contents(self::ROOT . '/assets/js/pages/home.js');
        $validationJs = (string) file_get_contents(self::ROOT . '/assets/js/components/form-validation.js');
        $css = (string) file_get_contents(self::ROOT . '/assets/css/common.css');
        $view = (string) file_get_contents(self::ROOT . '/views/pages/home/index.php');

        self::assertStringContainsString('class="app-home-form-section app-form-section"', $view);

        self::assertStringContainsString("window.$.toptip(message, 3200, 'error')", $validationJs);
        self::assertStringContainsString('markFieldError(key, required[key])', $js);
        self::assertStringContainsString('markSectionError(', $js);
        self::assertStringContainsString("error.target.scrollIntoView({ behavior: 'smooth', block: 'center' })", $validationJs);
        self::assertStringContainsString("field.setAttribute('aria-invalid', 'true')", $validationJs);
        self::assertStringContainsString('.home-page .form-field.is-error', $css);
        self::assertStringContainsString('.home-page .form-field.is-error,.home-page .selector-list.is-error,.home-page .uploader-panel.is-error,.home-page .agreement-field.is-error{', $css);
        self::assertStringContainsString(
            '.home-page .form-field.is-error,.home-page .selector-list.is-error,.home-page .uploader-panel.is-error,.home-page .agreement-field.is-error{outline:0;background:rgba(250,81,81,0.08);}',
            $css
        );
        self::assertStringContainsString('.home-page .form-field.is-error{z-index:1;}', $css);
        self::assertStringContainsString('.home-page .form-field.is-error{border-radius:0;}', $css);
        self::assertStringNotContainsString(
            '.home-page .home-form .weui-cells_form>.form-field.is-error::before,.home-page .home-form .weui-cells_form>.form-field.is-error+.form-field::before{display:none;}',
            $css,
            '浅红错误背景不得隐藏 WeUI cell 分割线'
        );
        self::assertStringNotContainsString('.is-error{border-radius:var(--control-radius);}', $css);
        self::assertStringNotContainsString('.home-page .weui-cells_form>.form-field.is-error+.form-field.is-error{box-shadow:', $css);
        self::assertStringNotContainsString('box-shadow:inset 0 0 0 2px rgba(250,81,81,.72)', $css);
        self::assertStringNotContainsString('.home-page .agreement-field.is-error,.flow-page .agreement-field.is-error', $css);
        self::assertStringContainsString('flex-wrap:wrap;', self::compactCss($css));
        self::assertStringContainsString('.home-page.textarea-field>.weui-cell__bd', self::compactCss($css));
        // 设计收敛（2026-06-29）：field-error 缩进与 label 宽度耦合，统一为 105px。
        self::assertStringContainsString('flex:00calc(100%-105px);', self::compactCss($css));
        self::assertStringContainsString('max-width:calc(100%-105px);', self::compactCss($css));
        self::assertStringContainsString('pointer-events:none;', self::compactCss($css));
        self::assertStringContainsString('.home-page .section-error', $css);
        self::assertStringContainsString('@keyframes form-error-pulse', $css);
        self::assertStringNotContainsString('.form-field.is-error .weui-input', $css);
        self::assertStringNotContainsString('.form-field.is-error .weui-select', $css);
        self::assertStringNotContainsString('.form-field.is-error .weui-textarea', $css);
        self::assertStringNotContainsString('.form-field.is-error .weui-label', $css);
        self::assertStringNotContainsString('.selector-list.is-error .selector-card', $css);
        self::assertStringNotContainsString('.weui-agree.is-error .weui-agree__text', $css);
    }

    public function testHomePetAndLostFieldsShareAlignedControlColumns(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/home/index.php');
        $css = (string) file_get_contents(self::ROOT . '/assets/css/common.css');

        self::assertStringContainsString('class="weui-cell app-form-field app-home-picker-field"', $view);
        self::assertStringContainsString('id="lostAreaInput"', $view);
        self::assertStringContainsString('.home-page .home-form .weui-cell_select-after{padding-right:16px;padding-left:16px;}', $css);
        self::assertStringContainsString('.home-page .home-form .form-field:not(.textarea-field){padding-top:6px;padding-bottom:6px;}', $css);
        self::assertStringContainsString('.home-page .home-form .form-input,.home-page .home-form .weui-select{box-sizing:border-box;height:44px;min-height:44px;line-height:24px;}', $css);
        self::assertStringNotContainsString(
            '.home-page .home-form .weui-select{height:44px;min-height:44px;line-height:44px;}',
            $css,
            '首页 input 与 select 的文字基线必须一致'
        );
        self::assertStringContainsString('.home-page .home-picker-field .weui-cell__bd{position:relative;padding-right:28px;}', $css);
        self::assertStringContainsString('.home-page .home-picker-field .weui-cell__bd::after{content:"";position:absolute;top:50%;right:3px;width:6px;height:6px;margin-top:-4px;border-width:2px 2px 0 0;border-style:solid;border-color:rgba(0,0,0,.3);transform:rotate(45deg);}', $css);
    }

    public function testHomeLocationAndAgreementDoNotAddCardChrome(): void
    {
        $css = (string) file_get_contents(self::ROOT . '/assets/css/common.css');
        $weui = (string) file_get_contents(self::ROOT . '/assets/weui/css/weui.css');

        self::assertMatchesRegularExpression('/\.weui-btn\{[^}]*border-radius:8px;/s', $weui);
        self::assertMatchesRegularExpression(
            '/\.home-page \.home-top\{[^}]*border-radius:0 0 var\(--control-radius\) var\(--control-radius\);/',
            $css
        );
        self::assertStringNotContainsString('.home-page .location-button,.home-page .home-panel', $css);
        self::assertStringNotContainsString('.home-page .agreement-field,.home-page .home-badge', $css);
        self::assertStringNotContainsString('border-radius:0 0 20px 20px;', $css);
        self::assertStringNotContainsString('.home-page .location-button{display:flex;width:100%;min-height:48px;align-items:center;justify-content:space-between;gap:10px;padding:10px 14px;border:1px solid rgba(255,255,255,0.45);border-radius:14px;', $css);
        self::assertStringNotContainsString('.home-page .uploader-panel.is-error{border-radius:0;', $css);
        self::assertStringNotContainsString('.home-page .location-button .weui-cell__ft{', $css);
    }

    public function testHomeDescriptionUsesPlaceholderAndCounterOnly(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/home/index.php');
        $css = (string) file_get_contents(self::ROOT . '/assets/css/common.css');

        self::assertStringContainsString('class="app-textarea-meta"', $view);
        self::assertStringContainsString('<div class="app-textarea-meta">', $view);
        self::assertStringContainsString('<div class="app-field-error"></div>', $view);
        self::assertStringContainsString('placeholder="描述它的特征、走失经过、常去地点和回应方式"', $view);
        self::assertStringContainsString('aria-describedby="descriptionCount"', $view);
        self::assertStringNotContainsString('id="descriptionHint"', $view);
        self::assertStringNotContainsString('aria-describedby="descriptionHint descriptionCount"', $view);
        self::assertStringNotContainsString('class="textarea-hint"', $view);
        self::assertStringContainsString('.home-page .textarea-meta{', $css);
        self::assertStringContainsString('display:flex;', self::compactCss($css));
        self::assertStringContainsString('.home-page .textarea-counter{', $css);
        self::assertStringContainsString('margin-left:auto;', self::compactCss($css));
        self::assertStringNotContainsString('.textarea-hint{', $css);
    }

    public function testHomeDefaultsToDogAndStandardPlan(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/home/index.php');
        $js = (string) file_get_contents(self::ROOT . '/assets/js/pages/home.js');
        $buyController = (string) file_get_contents(self::ROOT . '/controllers/BuyController.php');

        self::assertStringContainsString('$defaultPlanKey = $hasPlans && isset($plans[\'standard\'])', $view);
        self::assertStringContainsString('app-selector-card app-selector-item app-is-active', $view);
        self::assertStringContainsString('name="species" value="DOG" checked', $view);
        self::assertStringContainsString('$this->request->post(\'plan_type\', \'standard\')', $buyController);
        self::assertStringContainsString("setToggleState('species');\n    setToggleState('plan_type');\n    syncSubmitPrice();", $js);
        self::assertStringNotContainsString('plan-color-target', $view);
        self::assertStringNotContainsString("classList.toggle('f-green'", $js);
        self::assertStringContainsString('.home-page .plan-item.is-active .plan-item__name', (string) file_get_contents(self::ROOT . '/assets/css/common.css'));
        self::assertStringContainsString("<?php if (!empty(\$plan['recommended'])): ?> <span class=\"app-plan-card__flag\">推荐</span><?php endif; ?>", $view, '推荐角标须跟随 plans 配置的 recommended 标记，而非默认选中套餐');
    }

    public function testHomeSelectionCardsDoNotUseTintedBackground(): void
    {
        $css = (string) file_get_contents(self::ROOT . '/assets/css/common.css');

        $view = (string) file_get_contents(self::ROOT . '/views/pages/home/index.php');

        // 设计收敛（2026-06-29）：选项卡回归 weui 原生，选中态用 selector-mark 绿圆标记，
        // 不再靠整卡 tinted 背景；故不得残留旧的 ds-color-primary tint 变量。
        self::assertStringContainsString('app-selector-card app-selector-item', $view);
        self::assertStringContainsString('class="app-selector-mark"', $view);
        self::assertStringContainsString('.home-page .selector-mark{', $css);
        self::assertStringContainsString('.home-page.selector-mark{display:inline-flex;', self::compactCss($css));
        self::assertStringNotContainsString('--ds-color-primary-rgb', $css);
        self::assertStringNotContainsString('.selector-card.is-active{background:rgba', self::compactCss($css));
    }

    public function testHomePlanSheetVisibleCloseButtonClosesPopup(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/home/index.php');
        $js = (string) file_get_contents(self::ROOT . '/assets/js/pages/home.js');

        self::assertStringContainsString('class="app-toolbar"', $view);
        self::assertStringContainsString('class="app-toolbar-inner"', $view);
        self::assertStringContainsString('class="app-picker-button close-popup app-link"', $view);
        self::assertStringContainsString('<button type="button" class="app-picker-button close-popup app-link" aria-label="关闭">关闭</button>', $view);
        self::assertStringContainsString('class="app-modal-content"', $view);
        self::assertStringContainsString('class="weui-cells weui-cells_form app-group"', $view);
        self::assertStringContainsString("planSheet.classList.add('weui-popup__container--visible')", $js);
        self::assertStringContainsString("planSheet.addEventListener('click'", $js);
        self::assertStringNotContainsString('planCmp && planSheet && typeof $', $js);
    }

    public function testHomePlanComparisonTitleIsMergedIntoTableHeader(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/home/index.php');

        // 单页里的权益直接常显，标题与版本名共用一行表头。
        self::assertStringContainsString('<section class="app-plan-comparison" aria-label="权益对比">', $view);
        self::assertStringContainsString('app-plan-cmp__bd app-plan-cmp__bd--strong">权益对比</div>', $view);
        self::assertStringNotContainsString('role="columnheader"', $view);
        self::assertStringNotContainsString('<details class="app-plan-comparison"', $view);
        self::assertStringNotContainsString('查看完整权益对比', $view);
        self::assertStringNotContainsString('plan-cmp-title', $view);
        self::assertStringNotContainsString('class="weui-cell__bd app-plan-cmp__bd app-plan-cmp__bd--strong" aria-hidden="true"></div>', $view);
        self::assertStringNotContainsString('plan-comparison__title', $view);
    }

    public function testCommonCssKeepsAllowedFrontBusinessSelectorsOnly(): void
    {
        $css = (string) file_get_contents(self::ROOT . '/assets/css/common.css');

        foreach (['wxpreview', 'wxp-', 'wx-phone'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $css, $forbidden . ' must not remain in common.css');
        }

        preg_match_all('/\.legal-[A-Za-z0-9_-]+/', $css, $legalMatches);
        $legalSelectors = array_values(array_unique($legalMatches[0] ?? []));
        sort($legalSelectors);
        self::assertSame([
            '.legal-footer-links',
            '.legal-inline-link',
            '.legal-page',
            '.legal-table-scroll',
            '.legal-table-scroll--wide',
        ], $legalSelectors, 'common.css 仅允许 Legal lane 明确交回的共享呈现钩子');

        self::assertStringContainsString('.home-page .home-top{', $css);
        self::assertStringContainsString('.checkout-page{', $css);
        self::assertStringContainsString('.visual-page .poster-photo img{', $css);
        // Allow business page/namespace classes (home, checkout, visual-page, admin, flow, selector, poster, plan, payment, legal,
        // app-* 应用级组件如 app-toast/app-sitemap-page, u-* 工具类如 u-offscreen/u-danger-panel) 与 weui-* 组件类。
        // Publish 删除按钮和订单刷新按钮是跨页面精确钩子，不扩张为 publish-* / order-* 命名空间。
        self::assertDoesNotMatchRegularExpression(
            '/^\\.(?!(?:(?:publish-photo-remove|publish-city-confirm|publish-photo-retry|order-detail-refresh|legal-page)(?=[^A-Za-z0-9_-]|$))|(?:home|checkout|visual-page|admin|flow|selector|poster|plan|payment|legal|app-|u-|faq|species|weui-|is-))[A-Za-z0-9_-]+/m',
            $css
        );
        self::assertDoesNotMatchRegularExpression('/^#/m', $css);
    }

    public function testHomePlanSheetCopyIsUserFacingAndShared(): void
    {
        $plans = require self::ROOT . '/config/plans.php';
        $standardFeatureCopy = [];

        foreach ($plans['standard']['features'] as $feature) {
            $standardFeatureCopy[$feature['name']] = $feature['desc'];
        }

        foreach ($plans['enhanced']['features'] as $feature) {
            if (!isset($standardFeatureCopy[$feature['name']])) {
                continue;
            }

            self::assertSame($standardFeatureCopy[$feature['name']], $feature['desc']);
        }

        $copy = (string) json_encode($plans, JSON_UNESCAPED_UNICODE);
        $home = (string) file_get_contents(self::ROOT . '/views/pages/home/index.php');

        self::assertCount(9, $plans['standard']['features']);
        self::assertCount(12, $plans['enhanced']['features']);
        self::assertStringContainsString('寻宠启事正文', $home);
        self::assertStringContainsString('寻宠启事', $standardFeatureCopy['专属网页']);
        self::assertStringContainsString('寻宠启事', $standardFeatureCopy['AI润色']);
        self::assertStringNotContainsString('寻宠启示', $copy);
        self::assertStringContainsString('生成 1 个展示寻宠启事的网页', $copy);
        self::assertStringContainsString('选择是否同时公开联系方式', $copy);
        self::assertStringContainsString('复制文案', $standardFeatureCopy['AI润色']);
        self::assertStringNotContainsString('一键优化', $copy);
        self::assertStringContainsString('订单、素材与售后处理状态', $copy);
        self::assertStringNotContainsString('短信通知', $copy);
        self::assertStringNotContainsString('关键进度提醒', $copy);
        self::assertStringContainsString('投放满 48 小时或展示满 3,000 人次即结束，以先达到的条件为准', $copy);
        self::assertStringContainsString('不会改变宠物真实外观', $copy);

        foreach (['生成唯一网页链接', '朋友圈尺寸图片', '可打印PDF文件', '专业电子书', 'AI修复模糊照片', '页面链接由你自行转发'] as $oldCopy) {
            self::assertStringNotContainsString($oldCopy, $copy);
        }
    }

    public function testFrontendToastUsesSharedNotifyFallbackChain(): void
    {
        $pageUi = (string) file_get_contents(self::ROOT . '/assets/js/pages/page-ui.js');

        self::assertStringContainsString('notify: notify', $pageUi);
        self::assertStringContainsString("window.$.toast(message, 'text')", $pageUi);
        self::assertStringContainsString("tip.setAttribute('role', 'alert')", $pageUi);

        $home = (string) file_get_contents(self::ROOT . '/assets/js/pages/home.js');
        self::assertStringContainsString("document.getElementById('homeToast')", $home);
        self::assertStringContainsString('toast.textContent = message;', $home);
        foreach ([
            'assets/js/pages/voucher-refund.js' => 'voucherRefundFallbackTip',
        ] as $relativePath => $fallbackId) {
            $source = (string) file_get_contents(self::ROOT . '/' . $relativePath);
            self::assertStringContainsString('window.WXCPageUI.notify', $source, $relativePath);
            self::assertStringContainsString($fallbackId, $source, $relativePath);
        }

        $account = (string) file_get_contents(self::ROOT . '/assets/js/pages/account-settings.js');
        self::assertStringContainsString('updatePersistentStatus(message, !!isError, statusId);', $account);
        self::assertStringNotContainsString('window.WXCPageUI.notify', $account, '账户复制反馈只保留页面内唯一 live region');
    }

    public function testHomeStaticToastIsAnnouncedToAssistiveTechnology(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/home/index.php');

        self::assertStringContainsString('id="homeToast" role="status" aria-live="polite"', $view);
    }

    public function testFlowPagesInheritHomepageDetailLanguage(): void
    {
        $css = (string) file_get_contents(self::ROOT . '/assets/css/common.css');
        $weui = (string) file_get_contents(self::ROOT . '/assets/weui/css/weui.css');

        // weui.css is the base style library — business flow classes belong in common.css
        self::assertStringNotContainsString('.flow-page{', $weui);
        self::assertStringNotContainsString('.flow-shell{', $weui);
        self::assertStringNotContainsString('.visual-page{', $weui);
        self::assertStringNotContainsString('.flow-form-preview{', $weui);
        self::assertStringNotContainsString('Local DESIGN.md convergence patches.', $weui);
        self::assertStringNotContainsString('Visual rebuild: all production front surfaces', $weui);

        // Business flow classes should exist in common.css
        self::assertStringContainsString('.checkout-page{', $css);
        self::assertStringContainsString('.visual-page', $css);

        // weui.css should contain design tokens and WeUI brand
        self::assertStringContainsString('WeUI', $weui);
    }

    public function testFrontendUploadsUseCanonicalRoutes(): void
    {
        $home = (string) file_get_contents(self::ROOT . '/assets/js/pages/home.js');

        self::assertStringContainsString("endpoint: '/app/upload/h5'", $home);
        self::assertStringContainsString("fallbackEndpoint: '/app/index.php?_route=upload/h5'", $home);
    }

    public function testPaymentSelectConfirmIsAButtonNotJavascriptAnchor(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/payment/checkout.php');
        $controller = (string) file_get_contents(self::ROOT . '/controllers/PaymentCheckoutController.php');
        $handoff = (string) file_get_contents(self::ROOT . '/core/modules/PaymentOperations/CheckoutHandoff.php');
        $layout = (string) file_get_contents(self::ROOT . '/views/layouts/payment.php');
        $css = (string) file_get_contents(self::ROOT . '/assets/css/common.css');
        $weui = (string) file_get_contents(self::ROOT . '/assets/weui/css/weui.css');
        $js = (string) file_get_contents(self::ROOT . '/assets/js/pages/payment-checkout.js');

        self::assertStringContainsString('<form id="paymentSelectForm"', $view);
        self::assertStringContainsString('<button type="submit" id="xcPayConfirm"', $view);
        self::assertStringContainsString('name="pay_method"', $view);
        self::assertStringContainsString('class="checkout-summary"', $view);
        self::assertStringContainsString('class="checkout-summary__inner weui-pay-inner"', $view);
        self::assertStringContainsString('class="checkout-countdown checkout-summary__timer weui-payselect-title"', $view);
        self::assertStringNotContainsString('class="checkout-title"', $view);
        self::assertStringContainsString('id="checkoutCountdown"', $view);
        self::assertStringNotContainsString('id="checkoutCountdown" aria-hidden="true"', $view);
        self::assertStringContainsString('aria-label="<?php echo View::e($countdownCopy[\'phase\'] === \'expired\' ? $countdownCopy[\'label\'] : \'交易剩余时间 \' . $remainingAccessibleText); ?>"', $view);
        self::assertStringContainsString('$checkoutCountdownCopy = static function ($seconds)', $view);
        self::assertStringContainsString('id="checkoutCountdownAnnouncement" class="u-offscreen" role="status" aria-live="polite"', $view);
        self::assertStringContainsString('data-deadline-ms="<?php echo View::e((string) $checkoutDeadlineMs); ?>"', $view);
        self::assertStringNotContainsString('id="checkoutCountdownBar"', $view);
        self::assertStringContainsString('class="checkout-amount weui-pay-num"', $view);
        $paymentSectionPos = strpos($view, 'class="checkout-payment-card" aria-labelledby="checkoutPaymentTitle"');
        $orderSectionPos = strpos($view, 'class="checkout-order-card" aria-labelledby="checkoutOrderTitle"');
        self::assertIsInt($paymentSectionPos);
        self::assertIsInt($orderSectionPos);
        self::assertLessThan($orderSectionPos, $paymentSectionPos, '支付方式紧跟应付金额，服务信息随后可核对，其他信息默认折叠');
        // 2026-11-21 前端重构：结算顶栏收编为 page-header 组件（class 变体 checkout-topbar）。
        self::assertStringContainsString("View::component('page-header'", $view, '结算页顶栏须复用 page-header 组件');
        self::assertStringContainsString("'class' => 'checkout-topbar'", $view, '结算页顶栏须保留 checkout-topbar 变体');
        self::assertStringContainsString("'title' => '确认并支付'", $view);
        View::init(['path' => self::ROOT . '/views', 'layout' => 'layouts/base']);
        $checkoutHeader = View::component('page-header', [
            'class' => 'checkout-topbar',
            'backHtml' => '<a class="checkout-back" href="/app/" referrerpolicy="no-referrer" aria-label="返回修改服务信息"><span class="icon icon-109" aria-hidden="true"></span></a>',
            'title' => '确认并支付',
        ]);
        self::assertStringContainsString('class="weui-header bg-white checkout-topbar"', $checkoutHeader);
        self::assertStringContainsString('class="checkout-back" href="/app/" referrerpolicy="no-referrer" aria-label="返回修改服务信息"><span class="icon icon-109" aria-hidden="true"></span></a>', $checkoutHeader);
        self::assertStringNotContainsString('class="checkout-order-card margin15-t"', $view);
        self::assertStringContainsString('class="checkout-order-card" aria-labelledby="checkoutOrderTitle"', $view);
        self::assertStringNotContainsString('class="checkout-order-card" aria-labelledby="checkoutOrderTitle" hidden', $view);
        self::assertStringContainsString('id="checkoutOrderTitle"', $view);
        self::assertStringNotContainsString('class="checkout-section-hint"', $view);
        self::assertStringNotContainsString('class="checkout-edit-link"', $view);
        self::assertStringContainsString('$checkoutPrimaryLabels = [\'服务有效期\' => true, \'联系\' => true];', $view);
        self::assertMatchesRegularExpression("/'label' => '服务有效期'[\s\S]*'label' => '联系'[\s\S]*'label' => '品种'/", $view);
        self::assertStringNotContainsString("'label' => '服务方案'", $view);
        self::assertStringNotContainsString("'label' => '寻找对象'", $view);
        self::assertStringContainsString('$checkoutPrimaryRows', $view);
        self::assertStringContainsString('$checkoutMoreRows', $view);
        self::assertStringContainsString('class="checkout-order-list weui-pay-u"', $view);
        self::assertStringContainsString('<?php foreach ($checkoutPrimaryRows as $row): ?>', $view);
        self::assertStringContainsString('<details class="checkout-order-more">', $view);
        self::assertStringContainsString('查看其他信息', $view);
        self::assertStringContainsString('class="checkout-order-list checkout-order-list--more weui-pay-u"', $view);
        self::assertStringContainsString('<?php foreach ($checkoutMoreRows as $row): ?>', $view);
        self::assertStringContainsString('class="title"><?php echo View::e((string) $row[\'label\']); ?></span>', $view);
        self::assertStringContainsString("'label' => '品种'", $view);
        self::assertStringContainsString("'label' => '毛色'", $view);
        self::assertStringContainsString("'label' => '上传图片'", $view);
        self::assertStringContainsString('class="checkout-methods payment-methods weui-cells<?php echo View::e($hasSingleMethod ? \'\' : \' weui-cells_radio\'); ?>"', $view);
        self::assertStringContainsString('<div class="checkout-section-heading">' . "\n" . '            <div class="checkout-section-title weui-cells__title" id="checkoutPaymentTitle">支付方式</div>', $view);
        self::assertStringContainsString('class="checkout-section-title weui-cells__title" id="checkoutPaymentTitle"', $view);
        self::assertStringNotContainsString('data-method-label=', $view);
        self::assertStringContainsString('$hasSingleMethod = count($methods) === 1;', $view);
        self::assertStringContainsString('checkout-method--static', $view);
        self::assertStringContainsString('payment-method checkout-method--', $view);
        self::assertStringContainsString('weui-check__label', $view);
        self::assertStringNotContainsString('class="checkout-method__inner"', $view);
        self::assertStringContainsString('class="checkout-method__body weui-cell__bd"', $view);
        self::assertStringContainsString('class="checkout-method__check weui-cell__hd"', $view);
        self::assertStringContainsString('class="checkout-method__input weui-check"', $view);
        self::assertStringContainsString('class="checkout-method__mark weui-icon-checked"></i>', $view);
        self::assertStringNotContainsString('checkout-method__radio', $view);
        self::assertStringContainsString('class="checkout-dock pay-div"', $view);
        self::assertStringNotContainsString('class="checkout-dock__amount"', $view);
        self::assertStringNotContainsString('<span>应付</span><strong><small>¥</small><?php echo View::e((string) $priceText); ?></strong>', $view);
        self::assertStringNotContainsString('checkout-dock__method', $view);
        self::assertStringNotContainsString('checkoutSelectedMethod', $view);
        self::assertStringContainsString('class="checkout-pay-button weui-btn weui-btn_primary', $view);
        self::assertStringNotContainsString('id="checkoutRestartForm"', $view);
        self::assertStringNotContainsString('action="/app/payment/checkout/restart"', $view);
        self::assertStringContainsString('<?php if ($checkoutIdText === \'\'): ?>', $view);
        self::assertStringContainsString('id="checkoutTimeoutPopup"', $view);
        self::assertStringContainsString('支付超时通知', $view);
        self::assertStringContainsString('可重新打开收银台，延长 <?php echo (int) $restartExtendMinutes; ?> 分钟。', $view);
        self::assertStringContainsString("\$checkoutIdText !== '' ? '重新打开收银台' : '返回首页'", $view);
        self::assertStringContainsString('确认结果前请勿重复付款', $view);
        self::assertStringNotContainsString('订单已自动取消', $view);
        self::assertStringNotContainsString('id="checkoutTimeoutExit"', $view);
        self::assertStringContainsString('id="checkoutRestartButton"', $view);
        self::assertStringNotContainsString('id="checkoutConfirmStatusButton"', $view);
        self::assertStringNotContainsString('href="/app/orders"', $view);
        self::assertStringNotContainsString('weui-icon-safe-success" aria-hidden="true"', $view);
        self::assertStringContainsString('<template id="paymentCheckoutData">', $view);
        self::assertStringContainsString('public function restart(array $params = []): Response', $controller);
        self::assertStringContainsString('public function abortAttempt(array $params = []): Response', $controller);
        self::assertStringContainsString('付款结果正在确认，请勿重复付款', $handoff);
        self::assertStringContainsString('CheckoutWindow::resume', $handoff);
        self::assertStringContainsString('CheckoutWindow::inspectGet', $handoff);
        self::assertStringNotContainsString('function expiredRestartResult', $handoff);
        self::assertStringNotContainsString('checkout-gateway-mask', $view);
        self::assertStringNotContainsString('weui-half-screen-dialog', $view);
        self::assertStringContainsString('checkout-provider-page', $view);
        self::assertStringContainsString('weui/css/weui.css', $layout);
        self::assertStringContainsString('css/common.css', $layout);
        self::assertStringContainsString('foreach ($extraJs as $js)', $layout);
        self::assertStringNotContainsString('href="javascript:;" id="xcPayConfirm"', $view);
        self::assertStringNotContainsString('mwebUrl', $view);
        self::assertStringNotContainsString('alipayFormContainer', $view);
        self::assertStringNotContainsString('<script>', $view);
        self::assertStringNotContainsString('.checkout-title', $css);
        self::assertStringNotContainsString('.checkout-method__inner{', $css);
        self::assertStringNotContainsString('.checkout-page{', $weui);
        self::assertStringContainsString('font-size:var(--ds-text-display);', self::compactCss($css));
        self::assertStringContainsString('.checkout-methods{', $css);
        self::assertStringContainsString('.checkout-order-list.weui-pay-u{', $css);
        self::assertStringNotContainsString('.checkout-dock__summary', $css);
        self::assertStringNotContainsString('class="checkout-cancel-link"', $view);
        self::assertStringNotContainsString('核对订单信息', $view);
        self::assertStringNotContainsString('暂不支付', $view);
        self::assertStringNotContainsString('公众号内直接调起支付', $controller);
        $checkoutCssStart = strpos($css, '.checkout-summary');
        $checkoutCssEnd = strpos($css, '.visual-page .poster-photo img', (int) $checkoutCssStart);
        self::assertIsInt($checkoutCssStart);
        self::assertIsInt($checkoutCssEnd);
        $checkoutCss = substr($css, (int) $checkoutCssStart, (int) $checkoutCssEnd - (int) $checkoutCssStart);
        $compactCheckoutCss = self::compactCss($checkoutCss);
        self::assertStringNotContainsString('background:linear-gradient(168deg,var(--brand-grad-top)0%,var(--weui-BRAND)46%,#05a44f100%);', $compactCheckoutCss);
        self::assertStringContainsString('background:#fff;', $compactCheckoutCss);
        self::assertStringContainsString('padding:22px16px18px;', $compactCheckoutCss);
        self::assertStringContainsString('.checkout-countdown{', $checkoutCss);
        self::assertStringContainsString('color:var(--common-FG-MUTED);', $compactCheckoutCss);
        self::assertStringNotContainsString('.checkout-countdown__bar{', $checkoutCss);
        self::assertStringContainsString('.checkout-amount,.payment-gateway__amount{', $checkoutCss);
        self::assertStringContainsString('.checkout-amount,.payment-gateway__amount{margin:0;color:var(--weui-FG-0);font-size:40px;', $compactCheckoutCss);
        self::assertStringContainsString('.checkout-page.checkout-amount.weui-pay-num{color:var(--weui-FG-0);font-size:40px;font-weight:600;line-height:1;}', $compactCheckoutCss);
        self::assertStringContainsString('background:#fff;', $compactCheckoutCss);
        self::assertStringContainsString('.checkout-methods.weui-cells::before,.checkout-methods.weui-cells::after{display:none;}', $compactCheckoutCss);
        self::assertStringContainsString('.checkout-method__icon.payment-brand-icon{display:block;width:32px;height:32px;border-radius:var(--control-radius);overflow:hidden;}', $compactCheckoutCss);
        self::assertStringContainsString('.payment-brand-icon--alipay{fill:#1677ff;}', $compactCheckoutCss);
        self::assertStringContainsString('.payment-brand-icon--wechat{fill:#0dc161;}', $compactCheckoutCss);
        self::assertStringNotContainsString('.checkout-method__icon.payment-brand-icon--', $compactCheckoutCss, '品牌色规则不再限定 checkout-method 作用域，供支付跳转页复用');
        self::assertStringNotContainsString('background:var(--ds-color-alipay);', $compactCheckoutCss);
        self::assertStringContainsString('margin:04px8px;', $compactCheckoutCss);
        self::assertStringContainsString('font-size:14px;', $compactCheckoutCss);
        self::assertStringNotContainsString('border-radius:var(--card-radius);', $compactCheckoutCss);
        self::assertStringNotContainsString('.checkout-order-card{display:none;}', $compactCheckoutCss, '服务信息与原生展开入口必须可达');
        self::assertStringContainsString('<details class="checkout-order-more">', $view, '其他信息默认折叠');
        self::assertStringContainsString('<summary><span class="checkout-more-closed">', $view, '保留原生可键盘操作的展开入口');
        self::assertStringContainsString('.checkout-order-card{margin:008px;background:transparent;}', $compactCheckoutCss);
        self::assertStringContainsString('.checkout-order-panel{overflow:hidden;background:var(--weui-BG-2,#fff);}', $compactCheckoutCss);
        self::assertStringContainsString('.checkout-order-list.weui-pay-u{overflow:hidden;margin:0;background:transparent;}', $compactCheckoutCss);
        self::assertStringContainsString('.checkout-order-list.weui-pay-uli{box-sizing:border-box;align-items:flex-start;padding:12px16px;}', $compactCheckoutCss);
        self::assertStringContainsString('.checkout-order-more{margin-top:0;background:transparent;overflow:hidden;border-top:1pxsolidrgba(0,0,0,0.06);}', $compactCheckoutCss);
        self::assertStringContainsString('.checkout-order-moresummary{display:flex;box-sizing:border-box;min-height:44px;', $compactCheckoutCss);
        self::assertStringContainsString('.checkout-order-more:not([open]).checkout-order-list--more{display:none;}', $compactCheckoutCss);
        self::assertStringNotContainsString('.checkout-order-more.checkout-order-list--more{border-radius:0;}', $compactCheckoutCss);
        self::assertStringContainsString('@media(max-width:420px){.checkout-order-list.weui-pay-uli{gap:12px;}.checkout-order-list.weui-pay-u.title{flex:none;width:72px;}.checkout-order-list.weui-pay-u.content{flex:110;text-align:left;}}', $compactCheckoutCss);
        self::assertStringNotContainsString('.checkout-order-list.weui-pay-uli+li{margin-top:8px;}', $compactCheckoutCss);
        self::assertStringNotContainsString('checkout-order-row__label', $css);
        self::assertStringContainsString('min-height:64px;', $compactCheckoutCss);
        self::assertStringContainsString('box-sizing:border-box;min-height:64px;', $compactCheckoutCss);
        self::assertStringContainsString('padding:12px16px;', $compactCheckoutCss);
        self::assertStringContainsString('width:32px;', $compactCheckoutCss);
        self::assertStringContainsString('width:min(100%,520px);margin:0auto;padding:10px12pxcalc(16px+env(safe-area-inset-bottom));', $compactCheckoutCss);
        self::assertStringContainsString('min-height:52px;', $compactCheckoutCss);
        self::assertStringContainsString('padding:12px16px;', $compactCheckoutCss);
        self::assertStringContainsString('font-size:17px;', $compactCheckoutCss);
        self::assertStringNotContainsString('.checkout-dock__amountstrong{', $compactCheckoutCss);
        self::assertStringContainsString('.checkout-pay-button.weui-btn:before,.checkout-restart-button.weui-btn:before,.admin-btn--primary.weui-btn:before{border-radius:var(--control-radius);}', $compactCheckoutCss);
        self::assertStringContainsString('.checkout-pay-button{width:100%;min-width:0;}', $compactCheckoutCss);
        self::assertStringNotContainsString('.checkout-page .checkout-method.payment-method.is-selected{', $checkoutCss);
        self::assertStringContainsString('.checkout-method__check{display:inline-flex;box-sizing:border-box;width:42px;height:24px;', $compactCheckoutCss);
        self::assertStringContainsString('.checkout-method__mark.weui-icon-checked{position:relative;display:inline-flex;box-sizing:border-box;width:22px;height:22px;', $compactCheckoutCss);
        self::assertStringContainsString('.checkout-method__input:checked+.checkout-method__mark.weui-icon-checked{border-color:var(--weui-BRAND);background:var(--weui-BRAND);}', $compactCheckoutCss);
        self::assertStringNotContainsString('.checkout-method--alipay.checkout-method__input:checked', $compactCheckoutCss, '选中标记统一品牌绿，不得保留支付宝蓝覆盖');
        self::assertStringContainsString('.checkout-method__input:checked+.checkout-method__mark.weui-icon-checked:before{display:block;width:9px;height:5px;', $compactCheckoutCss);
        self::assertStringNotContainsString('background-color:transparent;background-image:none!important;border-color:var(--weui-BRAND);', $compactCheckoutCss);
        self::assertStringNotContainsString('.checkout-method__input:checked+.checkout-method__inner.weui-icon-radio::before{display:none;}', $compactCheckoutCss);
        self::assertStringNotContainsString('.checkout-order-review', $checkoutCss);
        self::assertStringNotContainsString('font-size: 42px;', $checkoutCss);
        self::assertStringNotContainsString('font-size: 48px;', $checkoutCss);
        self::assertStringNotContainsString('background: var(--ds-color-danger);', $checkoutCss);
        self::assertStringNotContainsString('color: var(--ds-color-danger);', $checkoutCss);
        self::assertStringContainsString('.checkout-countdown.is-urgent', $css);
        self::assertStringContainsString('.checkout-timeout-popup', $css);
        self::assertStringContainsString('.checkout-restart-button', $css);
        self::assertStringContainsString('.checkout-restart-button{width:100%;min-height:52px;', $compactCheckoutCss);
        self::assertStringNotContainsString('min-height:calc(112px+env(safe-area-inset-bottom));', self::compactCss($checkoutCss));
        self::assertStringContainsString("var orderMore = document.querySelector('.checkout-order-more');", $js);
        self::assertStringContainsString('function scrollExpandedOrderIntoView()', $js);
        self::assertStringContainsString('var safeGap = 18;', $js);
        self::assertStringContainsString('top: safeGap - currentGap', $js);
        self::assertStringContainsString('function syncDockSpace()', $js);
        self::assertStringContainsString("checkoutPage.style.setProperty('--checkout-dock-space'", $js);
        self::assertStringContainsString('new window.ResizeObserver(syncDockSpace).observe(dock)', $js);
        self::assertStringContainsString("orderMore.addEventListener('toggle'", $js);
        self::assertStringContainsString('window.scrollBy({', $js);
        self::assertStringContainsString('function countdownCopy(seconds)', $js);
        self::assertStringContainsString("label: '付款时间已过。请刷新页面查看付款结果。'", $js);
        self::assertStringContainsString('请先核对账单，确认结果前请勿重复付款', $js);
        self::assertStringNotContainsString('请重新支付', $js);
        self::assertStringContainsString("wrap.classList.toggle('is-urgent', copy.phase === 'urgent')", $js);
        self::assertStringContainsString("wrap.classList.toggle('is-expired', copy.phase === 'expired')", $js);
        self::assertStringContainsString('var deadlineMs = parseInt', $js);
        self::assertStringContainsString('Math.ceil((deadlineMs - Date.now()) / 1000)', $js);
        self::assertStringContainsString('seconds === 60 || seconds === 10 || seconds === 0', $js);
        self::assertStringContainsString('result.redirect || pageData.successUrl', $js);
        self::assertStringNotContainsString('trapGatewayTab(event)', $js);
        self::assertStringContainsString('trapTimeoutPopupTab(event)', $js);
        self::assertStringContainsString('input[name="pay_method"][type="hidden"]', $js);
        self::assertStringNotContainsString("radio.type === 'hidden' || !!radio.checked", $js);
        self::assertStringContainsString('$buttonLabel = \'立即支付 ¥\' . $priceText;', $view);
        self::assertStringContainsString('data-button-label="<?php echo View::e($buttonLabel); ?>"', $view);
        self::assertStringContainsString('function syncPayButtonLabel()', $js);
        self::assertStringContainsString("checked.getAttribute('data-button-label')", $js);
        self::assertStringNotContainsString("document.getElementById('checkoutCountdownBar')", $js);
        self::assertStringNotContainsString("document.getElementById('checkoutSelectedMethod')", $js);
        self::assertStringNotContainsString("cell.getAttribute('data-method-label')", $js);
        self::assertStringContainsString('openTimeoutPopup()', $js);
        self::assertStringContainsString('if (isExpired) {', $js);
        self::assertStringContainsString("openTimeoutPopup();\n            return;", $js);
        self::assertStringNotContainsString("document.getElementById('checkoutRestartForm')", $js);
        self::assertStringContainsString('function restartPayment()', $js);
        self::assertStringContainsString("getElementById('checkoutRestartButton')", $js);
        self::assertStringContainsString("form.action = '/app/payment/checkout/restart';", $js);
        self::assertStringContainsString("fetch('/app/payment/checkout/abort-attempt'", $js);
        self::assertStringContainsString("window.WXCCheckoutReturn = {", $js);
        self::assertStringContainsString('markAwaiting: markAwaitingExternalReturn', $js);
        self::assertStringContainsString('confirm: confirmReturnedPayment', $js);
        self::assertStringContainsString("'wxc_checkout_return:' + pageData.checkStatusUrl", $js);
        self::assertStringContainsString('window.sessionStorage.setItem(externalReturnKey', $js);
        self::assertStringContainsString('window.sessionStorage.removeItem(externalReturnKey', $js);
        self::assertStringContainsString('button.checkout-pay-button.weui-btn:focus,button.checkout-restart-button.weui-btn:focus-visible', $compactCheckoutCss);
        $jsapiJs = (string) file_get_contents(self::ROOT . '/assets/js/pages/payment-wechat-jsapi.js');
        self::assertStringContainsString('var hasManualButton = !!payNowButton;', $jsapiJs);
        self::assertStringContainsString('if (payNowButton) payNowButton.addEventListener', $jsapiJs);
        self::assertStringContainsString('window.setTimeout(invokePayment, 150);', $jsapiJs);
    }

    public function testPaymentAlipayAndJsapiUseExternalScriptsAndTemplateData(): void
    {
        $controller = (string) file_get_contents(self::ROOT . '/controllers/PaymentCheckoutController.php');
        $alipayJs = (string) file_get_contents(self::ROOT . '/assets/js/pages/payment-alipay.js');
        $jsapiJs = (string) file_get_contents(self::ROOT . '/assets/js/pages/payment-wechat-jsapi.js');
        $alipayPartial = (string) file_get_contents(self::ROOT . '/views/pages/payment/partials/gateway_alipay.php');
        $wechatPartial = (string) file_get_contents(self::ROOT . '/views/pages/payment/partials/gateway_wechat.php');

        $jsapiPartial = (string) file_get_contents(self::ROOT . '/views/pages/payment/partials/gateway_jsapi.php');
        self::assertStringContainsString('<template id="wechatJsapiPaymentData">', $jsapiPartial);
        self::assertStringNotContainsString('<script>', $jsapiPartial);
        self::assertStringContainsString("document.getElementById('wechatJsapiPaymentData')", $jsapiJs);
        self::assertStringContainsString("window.WeixinJSBridge.invoke('getBrandWCPayRequest'", $jsapiJs);
        self::assertStringContainsString("document.getElementById('submitAlipayForm')", $alipayJs);
        self::assertStringContainsString("container.getAttribute('data-auto-submit') === '1'", $alipayJs);
        self::assertStringContainsString("window.WXCGatewayHandoff.claim('alipay')", $alipayJs);
        self::assertStringContainsString('id="alipayFormContainer" data-auto-submit="1" hidden', $alipayPartial);
        self::assertStringContainsString('form.submit()', $alipayJs);
        self::assertStringContainsString('window.WXCCheckoutReturn.markAwaiting()', $alipayJs);
        $wechatJs = (string) file_get_contents(self::ROOT . '/assets/js/pages/payment-wechat.js');
        self::assertStringContainsString("document.getElementById('mwebPayButton')", $wechatJs);
        self::assertStringContainsString('window.WXCCheckoutReturn.markAwaiting()', $wechatJs);
        self::assertStringContainsString('id="mwebPayButton" data-auto-open="1"', $wechatPartial);
        self::assertStringContainsString('data-h5-unavailable="1"', $wechatPartial);
        self::assertStringContainsString('data-native-unavailable="1"', $wechatPartial);
        self::assertStringContainsString("button.getAttribute('data-auto-open') === '1'", $wechatJs);
        self::assertStringContainsString("window.WXCGatewayHandoff.claim('wechat_h5')", $wechatJs);
        self::assertStringContainsString('window.setTimeout(function () { button.click(); }, 150);', $wechatJs);
        self::assertStringContainsString('button.replaceWith(recovery)', $wechatJs);
        self::assertStringNotContainsString("button.removeAttribute('href')", $wechatJs);
        self::assertStringNotContainsString('directH5GatewayResponse', $controller);
    }

    public function testBuySuccessPageSeparatesManagedDeliveryFromHistoricalVoucherBinding(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/buy/success.php');
        $css = (string) file_get_contents(self::ROOT . '/assets/css/common.css');
        $compactCss = self::compactCss($css);

        self::assertStringContainsString('class="weui-msg success-hero"', $view);
        self::assertStringContainsString('id="successHeroTitle"', $view);
        // 2026-11-21 前端重构：顶栏收编为 page-header 组件（默认 titleTag=h1），页面源码不再出现 <h1> 字面量。
        self::assertStringContainsString("View::component('page-header'", $view, '成功页顶栏须复用 page-header 组件');
        self::assertSame(0, substr_count($view, '<h1'), '成功页 h1 由 page-header 组件提供，源码不得再手写');
        View::init(['path' => self::ROOT . '/views', 'layout' => 'layouts/base']);
        self::assertSame(1, preg_match_all('/<h1\b/', View::component('page-header', ['title' => $pageTitle ?? '支付成功'])), '成功页须恰有一个 h1');
        self::assertSame(1, substr_count($view, 'class="flow-btn weui-btn weui-btn_primary"'));
        self::assertStringContainsString('id="successPrimaryAction"', $view);
        self::assertStringContainsString('$deliveryMode = !empty($deliveryMode);', $view);
        self::assertStringContainsString('} elseif ($deliveryMode && !$deliveryRefunded)', $view);
        self::assertStringContainsString("\$primaryActionHref = \$deliveryWorkspaceUrl;", $view);
        self::assertStringContainsString("\$primaryActionLabel = \$deliveryWorkspaceLabel !== '' ? \$deliveryWorkspaceLabel : '查看订单详情';", $view);
        self::assertStringContainsString('} elseif ($isProcessing)', $view);
        self::assertStringContainsString('} elseif ($hasClaimUrl)', $view);
        self::assertStringContainsString('} elseif ($canRequestClaimToken)', $view);

        // 新交付订单只显示付款/素材状态和受保护用户中心入口；不得触发旧券的领取或展示路径。
        self::assertStringContainsString('if (!$deliveryMode && !$isPaymentRecovery && $isProcessing):', $view);
        self::assertStringContainsString('elseif (!$deliveryMode && !$isPaymentRecovery && ($hasClaimUrl || $canRequestClaimToken)):', $view);
        self::assertStringContainsString('if (!$deliveryMode && !$isPaymentRecovery && $orderNumberText !== \'\'):', $view);
        self::assertStringContainsString('资料已保存，请用微信绑定账户。', $view);
        self::assertStringContainsString('aria-label="微信绑定二维码"', $view);
        self::assertStringContainsString('class="success-qr-panel"', $view);
        self::assertStringContainsString('class="success-status-line" id="claimStatus" role="status" aria-live="polite"', $view);
        self::assertStringNotContainsString('class="success-steps"', $view);
        self::assertStringNotContainsString('class="success-order"', $view);
        self::assertStringNotContainsString('查看我的订单', $view);
        self::assertStringNotContainsString("'支付已完成'", $view);
        self::assertStringNotContainsString('绑定入口暂不可用', $view);
        self::assertStringContainsString("<?php if (\$isProcessing): ?>\n          <button type=\"button\" class=\"weui-btn weui-btn_default\" data-copy-target=\"#orderNo\"", $view);
        self::assertStringContainsString('id="successExitAction"', $view);
        self::assertSame(5, substr_count($view, 'weui-btn_default'), '处理中页次要动作外，付款结果恢复态还允许复制订单号与客服联系');
        self::assertStringNotContainsString('weui-msg__opr-area', $view);
        self::assertStringNotContainsString('weui-msg__extra-area', $view);

        self::assertStringContainsString('.flow-page.buy-success-page.flow-content{display:flex;', $compactCss);
        self::assertStringContainsString('.success-qr-panel{display:flex;justify-content:center;', $compactCss);
        self::assertStringContainsString('.flow-page.buy-success-page#successPrimaryAction{box-sizing:border-box;width:100%;min-height:50px;}', $compactCss);
        self::assertStringContainsString('.success-status-line{', $css);
    }

    public function testPaymentBusinessCssStaysInCommonCss(): void
    {
        // 独立网关页已删（2026-07-03，收银台=checkout.php+partials）；
        // 保留 CSS 归属边界：支付业务类只许进 common.css，不得进冻结的 weui.css/weuix.css。
        $css = (string) file_get_contents(self::ROOT . '/assets/css/common.css');
        $weui = (string) file_get_contents(self::ROOT . '/assets/weui/css/weui.css');
        $weuix = (string) file_get_contents(self::ROOT . '/assets/weui/css/weuix.css');

        self::assertStringNotContainsString('.weui-pay ', $css);
        self::assertStringContainsString('.checkout-page{', $css);
        self::assertStringNotContainsString('.checkout-page{', $weui);
        self::assertStringNotContainsString('.checkout-page{', $weuix);
        // weui.css/weuix.css should not contain business-specific payment selectors
        self::assertStringNotContainsString('.payment-gateway__amount', $weui);
        self::assertStringNotContainsString('.payment-gateway__amount', $weuix);
        self::assertStringNotContainsString('.payment-qr-panel', $weui);
        self::assertStringNotContainsString('.payment-qr-panel', $weuix);
        self::assertStringNotContainsString('.payment-primary-action', $weui);
        self::assertStringNotContainsString('.payment-primary-action', $weuix);
        self::assertStringNotContainsString('.payment-gateway', $weui);
        self::assertStringNotContainsString('.payment-gateway', $weuix);
        self::assertStringNotContainsString('.payment-action-dock', $weui);
        self::assertStringNotContainsString('.payment-action-dock', $weuix);
    }

    public function testPaymentSelectDoesNotPrecreateGatewayPayloads(): void
    {
        $handoff = (string) file_get_contents(self::ROOT . '/core/modules/PaymentOperations/CheckoutHandoff.php');
        $start = strpos($handoff, 'private function resolveGatewayBundle');
        $end = strpos($handoff, 'private function buildGatewayPayload');
        self::assertIsInt($start);
        self::assertIsInt($end);
        $gatewayBundle = substr($handoff, (int) $start, (int) $end - (int) $start);

        self::assertStringContainsString("if (!(\$request->isPost() && \$method !== 'select'))", $gatewayBundle);
        self::assertLessThan(
            strpos($gatewayBundle, '$this->buildGatewayPayload'),
            strpos($gatewayBundle, "if (!(\$request->isPost() && \$method !== 'select'))")
        );
        self::assertStringNotContainsString('createMwebUrl', $gatewayBundle);
        self::assertStringNotContainsString('createJsBizPackage', $gatewayBundle);
        self::assertStringNotContainsString('doWapPay', $gatewayBundle);
        self::assertStringNotContainsString('doPagePay', $gatewayBundle);
        self::assertStringContainsString('private function resolveCheckoutMethod', $handoff);
        self::assertStringContainsString('private function buildGatewayPayload', $handoff);
    }

    public function testPaymentPagesAvoidPseudoLinksAndUseHexJsonFlags(): void
    {
        $files = glob(self::ROOT . '/views/pages/payment/{*.php,partials/*.php}', GLOB_BRACE);
        sort($files);

        self::assertNotEmpty($files, 'payment views should be discoverable');

        foreach ($files as $path) {
            $file = substr((string) $path, strlen(self::ROOT . '/views/pages/payment/'));
            $view = (string) file_get_contents((string) $path);

            self::assertStringNotContainsString('href="javascript:void(0)"', $view, $file);
            self::assertStringNotContainsString("href='javascript:void(0)'", $view, $file);

            if (preg_match_all('/json_encode\([\s\S]*?\);/', $view, $matches)) {
                foreach ($matches[0] as $encodeCall) {
                    self::assertStringContainsString('JSON_HEX_TAG', $encodeCall, $file . ' json_encode lacks JSON_HEX_TAG');
                    self::assertStringContainsString('JSON_HEX_AMP', $encodeCall, $file . ' json_encode lacks JSON_HEX_AMP');
                    self::assertStringContainsString('JSON_HEX_APOS', $encodeCall, $file . ' json_encode lacks JSON_HEX_APOS');
                    self::assertStringContainsString('JSON_HEX_QUOT', $encodeCall, $file . ' json_encode lacks JSON_HEX_QUOT');
                }
            }
        }
    }

    /**
     * 首页必填红星「提交被打回后才显现」：默认 opacity:0（保留占位不跳版 + 留在无障碍树，
     * 读屏始终播报"必填"），提交校验失败时 home.js 给表单加 .show-required 显现。仅首页；
     * flow 页红星保持常显。用 opacity 而非 display:none，避免视觉隐藏连带丢失 a11y 必填语义。
     */
    public function testHomeRequiredStarsHiddenUntilSubmitBounce(): void
    {
        $compact = preg_replace('/\s+/', '', (string) file_get_contents(self::ROOT . '/assets/css/common.css')) ?? '';
        $js = (string) file_get_contents(self::ROOT . '/assets/js/pages/home.js');

        self::assertStringContainsString('.home-page.required{opacity:0;', $compact, '首页必填红星须默认透明（opacity:0）');
        self::assertStringContainsString('.home-page.home-form.show-required.required{opacity:1;}', $compact, '打回后须由 .show-required 显现红星');
        self::assertStringContainsString("form.classList.add('app-show-required')", $js, '提交打回时 home.js 须加 .show-required');
        // 颜色原语与可访问标记不因视觉隐藏而改动（防连带回退 a11y/契约）
        self::assertStringContainsString('.home-page.required,.flow-page.required{color:var(--weui-RED-100);}', $compact, '.required 颜色原语须保留');
    }
}
