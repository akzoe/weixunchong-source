<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 首页交互契约（Q-07 拆桶：home 域测试自 InteractionValidityContractTest 迁出，断言零变）。
 */
final class HomeInteractionContractTest extends TestCase
{
    private const REPO_ROOT = APP_ROOT;

    public function testHomeDoesNotRetainRetiredNearbyLookup(): void
    {
        $view = (string) file_get_contents(self::REPO_ROOT . '/views/pages/home/index.php');
        $js = (string) file_get_contents(self::REPO_ROOT . '/assets/js/pages/home.js');

        self::assertStringNotContainsString('homeNearby', $view);
        self::assertStringNotContainsString('heroLocation', $view);
        self::assertStringNotContainsString('loadNearby', $js);
        self::assertStringNotContainsString('apis.map.qq.com/ws/location/v1/ip', $js);
    }

    public function testHomeToastFallbackUsesSharedVisibilityClass(): void
    {
        $script = (string) file_get_contents(self::REPO_ROOT . '/assets/js/pages/home.js');
        $css = preg_replace('/\s+/', '', (string) file_get_contents(self::REPO_ROOT . '/assets/home/home.css')) ?? '';

        self::assertStringContainsString("toast.classList.add('app-is-visible')", $script);
        self::assertStringContainsString("toast.classList.remove('app-is-visible')", $script);
        self::assertStringNotContainsString('toast.style.display', $script);
        self::assertMatchesRegularExpression('/\.app-home-toast\{[^}]*display:none;[^}]*\}/', $css, 'home toast 默认须隐藏');
        self::assertStringContainsString('.app-home-toast.app-is-visible{display:block;}', $css);
    }

    public function testHomeFieldErrorsReuseWeuiWarnState(): void
    {
        $validation = (string) file_get_contents(self::REPO_ROOT . '/assets/js/components/form-validation.js');

        self::assertStringContainsString("wrapper.classList.add('app-is-error', 'weui-cell_warn');", $validation);
        self::assertStringContainsString("wrapper.classList.remove('app-is-error', 'app-is-error-pulse', 'weui-cell_warn');", $validation);
        self::assertStringContainsString("field.setAttribute('aria-invalid', 'true');", $validation);
    }

    /**
     * 首页 data-od-id 埋点纯净性 + 选择器可命中守卫（2026-07-03 G01 整改）。
     *
     * 曾因审计脚本把结论 " pass" 直接写进属性值（data-od-id="species-section pass"），
     * home.js 的 querySelector('[data-od-id="species-section"]') 精确匹配命不中 →
     * markSectionError 拿到 null → 未选物种/缺照片时 section 级错误提示静默失效。
     * 埋点值必须是无空格纯 ID，且 JS 引用的每个 ID 必须能在视图精确命中。
     */
    public function testHomeOdIdHooksAreCleanAndResolvable(): void
    {
        $view = (string) file_get_contents(self::REPO_ROOT . '/views/pages/home/index.php');
        preg_match_all('/data-od-id="([^"]*)"/', $view, $m);
        $viewIds = $m[1];

        foreach ($viewIds as $id) {
            self::assertDoesNotMatchRegularExpression(
                '/\s/',
                $id,
                "data-od-id=\"{$id}\" 含空白：埋点值必须是纯 ID，审计结论不得写进属性值"
            );
        }

        self::assertSame(
            [
                'hero', 'buy-form', 'species-section', 'pet-section', 'lost-section',
                'photos-section', 'description-section', 'plan-section', 'agreement-section',
            ],
            $viewIds,
            '首页主任务 data-od-id 清单不得漂移（增删埋点须同步更新此锚点）'
        );

        $js = (string) file_get_contents(self::REPO_ROOT . '/assets/js/pages/home.js');
        preg_match_all('/\[data-od-id="([^"]+)"\]/', $js, $jm);
        self::assertNotEmpty($jm[1], 'home.js 应引用 od-id 定位 section 错误容器');
        foreach (array_unique($jm[1]) as $jsId) {
            self::assertContains(
                $jsId,
                $viewIds,
                "home.js 引用的 [data-od-id=\"{$jsId}\"] 在视图中无精确匹配（section 错误提示会静默失效）"
            );
        }
    }

    public function testHomeKeepsPrimaryJourneyFreeOfCompetingLocationLookup(): void
    {
        $view = (string) file_get_contents(self::REPO_ROOT . '/views/pages/home/index.php');

        self::assertStringNotContainsString('id="heroLocation"', $view);
        self::assertStringNotContainsString('data-od-id="location-search"', $view);
        self::assertStringContainsString('去确认订单', $view);
    }

    public function testHomeUploadFailureKeepsRecoverablePhotoTile(): void
    {
        $home = (string) file_get_contents(self::REPO_ROOT . '/assets/js/pages/home.js');
        $preview = (string) file_get_contents(self::REPO_ROOT . '/assets/js/components/photo-preview.js');
        $uploader = (string) file_get_contents(self::REPO_ROOT . '/assets/js/components/photo-uploader.js');

        self::assertStringContainsString("preview.markUploadFailure(placeholder, message || '照片上传失败', retry);", $home);
        self::assertStringContainsString('function markUploadFailure(item, message, onRetry)', $preview);
        self::assertStringContainsString('上传失败', $preview);
        self::assertStringContainsString('重新上传这张照片', $preview);
        self::assertStringContainsString('移除这张上传失败的照片', $preview);
        self::assertStringContainsString('function retry()', $uploader);
        self::assertStringContainsString('onError(uploadErrorMessage(error), handle, retry)', $uploader);
    }

    public function testPhotoPreviewRenderPreservesPendingTiles(): void
    {
        $preview = (string) file_get_contents(self::REPO_ROOT . '/assets/js/components/photo-preview.js');
        self::assertStringContainsString("filesEl.querySelectorAll('.weui-uploader__file.app-is-uploading, .weui-uploader__file.app-is-upload-failed')", $preview);
    }

    public function testPhotoUploaderFallsBackWhenBitmapDecodeFails(): void
    {
        $uploader = (string) file_get_contents(self::REPO_ROOT . '/assets/js/components/photo-uploader.js');

        self::assertStringContainsString('function isUsableImageDataUrl', $uploader, '压缩产物须先判定为可用 data URL');
        self::assertStringContainsString('if (!isUsableImageDataUrl(dataUrl))', $uploader, 'canvas 返回 data:, 等空壳时须降级，不能当成功直传');
        self::assertStringContainsString('return viaLrz()', $uploader, '不可用 canvas 产物须走 lrz/FileReader');
        self::assertStringContainsString('7 * 1024 * 1024', $uploader, '压缩后 payload 须低于默认 post_max_size=8M');
        self::assertMatchesRegularExpression(
            '/createImageBitmap\(file\)\.then\(function \(bitmap\) \{.*?\.catch\(/s',
            $uploader,
            'createImageBitmap 拒图时必须降级'
        );
        self::assertMatchesRegularExpression(
            '/window\.lrz\(file.*?\.catch\(/s',
            $uploader,
            'lrz 失败时必须继续 FileReader 兜底'
        );
        self::assertStringNotContainsString(
            'onError(error.message',
            $uploader,
            '不得把浏览器原始 error.message 直接展示给用户'
        );
        self::assertMatchesRegularExpression(
            '/function uploadErrorMessage\(error\).*?\/could not be decoded[\s\S]*Invalid image format/s',
            $uploader,
            '须在 uploadErrorMessage 内识别浏览器解码报错与服务端 Invalid image format'
        );
        self::assertStringContainsString(
            '无法识别该图片，请换一张重试',
            $uploader,
            '解码/压缩失败须映射为中文提示'
        );
    }

    public function testPhotoUploaderFailsNonImageImmediatelyWithoutWaitingForCompress(): void
    {
        $uploader = (string) file_get_contents(self::REPO_ROOT . '/assets/js/components/photo-uploader.js');
        $preview = (string) file_get_contents(self::REPO_ROOT . '/assets/js/components/photo-preview.js');
        $home = (string) file_get_contents(self::REPO_ROOT . '/assets/js/pages/home.js');

        self::assertMatchesRegularExpression(
            '/function isImageFile\(file\)[\s\S]*indexOf\([\'"]image\//',
            $uploader,
            '须在压缩前按 MIME 识别非图片'
        );
        self::assertMatchesRegularExpression(
            '/function uploadFile\([\s\S]*isImageFile\(file\)[\s\S]*compressFile\(file, opts\.lrzWidth\)/',
            $uploader,
            '非图片须在 compressFile/lrz 之前失败，不得卡在上传中'
        );
        self::assertStringContainsString('请选择图片文件', $uploader);
        $failRejected = strpos($uploader, "rejected.forEach(function (file) { failFile(file, null, '请选择图片文件'); });");
        $oversizeGate = strpos($uploader, 'if (oversize.length)');
        self::assertNotFalse($failRejected);
        self::assertNotFalse($oversizeGate);
        self::assertLessThan(
            $oversizeGate,
            $failRejected,
            '混选须先给非图片失败块，再拦过大图片'
        );
        self::assertStringContainsString("className = 'weui-uploader__file app-is-uploading'", $preview);
        self::assertStringContainsString("item.classList.contains('app-is-upload-failed')", $preview);
        self::assertStringContainsString("item.classList.contains('app-is-uploading')", $preview);
        self::assertStringContainsString("preview.markUploadFailure(placeholder, message || '照片上传失败', retry);", $home);
        self::assertStringContainsString('countEl.textContent = String(photos.length)', $preview);
    }

    public function testHomePlanSheetOwnsKeyboardFocusLifecycle(): void
    {
        $view = (string) file_get_contents(self::REPO_ROOT . '/views/pages/home/index.php');
        $script = (string) file_get_contents(self::REPO_ROOT . '/assets/js/pages/home.js');

        self::assertStringContainsString('tabindex="-1"', $view);
        self::assertStringContainsString('id="planSheet"', $view);
        self::assertStringContainsString(' hidden inert', $view);
        self::assertStringNotContainsString('id="planSheet" class="weui-popup__container popup-bottom" role="dialog"', $view);
        self::assertStringContainsString('var planSheetOpener = null;', $script);
        self::assertStringContainsString("planSheetOpener = row;", $script);
        self::assertStringContainsString("planSheet.setAttribute('aria-hidden', 'false')", $script);
        self::assertStringContainsString("setAttribute('role', 'dialog')", $script);
        self::assertStringContainsString('planSheet.inert = false', $script);
        self::assertStringContainsString('planSheet.inert = true', $script);
        self::assertStringContainsString("node.setAttribute('inert', '')", $script);
        self::assertStringContainsString("planSheet.setAttribute('aria-hidden', 'false')", $script);
        self::assertStringContainsString("planSheetOpener.focus()", $script);
        self::assertStringContainsString('var sheetOpen = false;', $script);
        self::assertStringContainsString('if (sheetOpen) return;', $script);
        self::assertStringContainsString('sheetOpen = false;', $script);
        self::assertStringContainsString('planSheet.classList.add(\'weui-popup__container--visible\')', $script);
        self::assertStringContainsString('planSheet.classList.remove(\'weui-popup__container--visible\')', $script);
        self::assertStringNotContainsString('closePopup(planSheet)', $script);
        self::assertStringNotContainsString('$planSheet.popup()', $script);
        self::assertStringContainsString("event.key === 'Tab'", $script);
        self::assertStringContainsString("event.key === 'Escape'", $script);
    }

    public function testHomePhotoPreviewUsesWeuiGalleryDemoWithoutUnsafeEval(): void
    {
        $demo = (string) file_get_contents(self::REPO_ROOT . '/assets/home/dist/weui.js');
        $view = (string) file_get_contents(self::REPO_ROOT . '/views/pages/home/index.php');
        $js = (string) file_get_contents(self::REPO_ROOT . '/assets/js/components/photo-preview.js');

        foreach (['weui-gallery__opr', 'weui-icon_gallery-delete'] as $class) {
            self::assertStringContainsString($class, $demo);
            self::assertStringContainsString($class, $view);
        }
        self::assertStringContainsString('<dialog class="app-gallery" id="photoGallery" tabindex="-1"', $view, 'dialog 须可编程聚焦，否则 showModal 自动聚焦删除钮触发白框');
        self::assertStringNotContainsString('weui-gallery__close', $view, '预览层不得再放可见关闭钮——点大图关闭，与 WeUI demo 一致');
        self::assertStringContainsString('aria-label="删除这张照片"', $view, '删除钮 aria-label 须指明对象，不只「删除」');
        self::assertStringContainsString("document.getElementById('photoGallery')", $js);
        self::assertStringContainsString('galleryEl.focus()', $js, 'showModal 后须把焦点收回 dialog 本体，避免删除钮白框且让读屏播报「照片预览」');
        self::assertStringContainsString('照片加载失败', $js, '大图加载失败须关闭预览并 toast 反馈，不静默黑屏（草稿恢复的过期 URL 可触发）');
        self::assertStringContainsString('dataset.previewUrl', $js, '失败探针须比对当前预览 URL，防旧探针误关新图（关闭A→打开B 竞态）');
        self::assertStringContainsString('weui-loading_transparent', $js, '上传中缩略图须有 WeUI loading 动效');
        self::assertStringContainsString('id="photoRemoveDialog"', $view);
        self::assertStringContainsString('data-photo-action="cancel"', $view);
        self::assertStringContainsString('data-photo-action="delete"', $view);
        self::assertStringContainsString('confirmRemoval(url, item)', $js, 'form12 点击缩略图应直接确认删除');
        self::assertStringContainsString("if (action === 'delete' && index > -1)", $js);
        self::assertStringContainsString('weui-uploader__file_status', $js);
        self::assertSame(2, substr_count($js, "status.className = 'app-uploader-status';"));
        self::assertStringContainsString('lrzWidth: 750', (string) file_get_contents(self::REPO_ROOT . '/assets/js/pages/home.js'));
        self::assertStringNotContainsString('window.gallery(', $js, 'WeUI gallery renderer 使用 new Function，会被首页 CSP 拦截');
        self::assertStringNotContainsString("document.createElement('dialog')", $js);
        self::assertStringNotContainsString("document.createElement('div')", $js);
    }


    /**
     * dev router 上传端点与生产 nginx 对齐守卫（2026-07-03 G01 整改）。
     *
     * 生产 nginx 有 location = /app/upload/h5 与 /app/upload/image 的精确转发；
     * php-dev-router 此前缺失，POST /app/upload/h5 在本地恒 404，home.js 只能靠
     * fallback 兜底路径成功 → 本地 E2E 永远带一条 404 噪声且掩盖真实回归。
     */
    public function testDevRouterForwardsUploadEndpointsLikeProductionNginx(): void
    {
        $router = (string) file_get_contents(self::REPO_ROOT . '/tools/php-dev-router.php');
        self::assertStringContainsString(
            '/app/upload/h5',
            $router,
            'dev router 须精确转发 /app/upload/h5（对齐 deploy/nginx-rewrite.conf）'
        );
        self::assertStringContainsString(
            '/app/upload/image',
            $router,
            'dev router 须精确转发 /app/upload/image（对齐 deploy/nginx-rewrite.conf）'
        );
    }

    /**
     * 照片上传管线唯一 implementation 守卫（C1 架构深化 2026-07-03）。
     *
     * 曾双实现且能力不对等：home.js 有压缩(createImageBitmap→lrz→FileReader 三级降级)
     * + 双端点降级，publish-form.js 原图 base64 直传无压缩——发布页在移动网络下
     * 慢且失败率高，home 修过的上传 bug publish 均不受益。收敛为
     * assets/js/components/photo-uploader.js 单一 module，压缩/上传/校验为
     * implementation，预览渲染经回调留在宿主。
     */
    public function testPhotoUploadPipelineIsSharedComponent(): void
    {
        $componentPath = self::REPO_ROOT . '/assets/js/components/photo-uploader.js';
        self::assertFileExists($componentPath, '共享上传组件必须存在');
        $component = (string) file_get_contents($componentPath);

        self::assertStringContainsString('createImageBitmap', $component, '压缩主路径须在组件内');
        self::assertStringContainsString('window.lrz', $component, 'lrz 降级须在组件内');
        self::assertStringContainsString('readAsDataURL', $component, 'FileReader 兜底须在组件内');
        self::assertStringContainsString('fallbackEndpoint', $component, '端点降级须为组件能力');
        self::assertStringContainsString('window.WXCPhotoUploader', $component, '组件须暴露 WXCPhotoUploader');
        self::assertStringContainsString('var pendingCount = 0', $component, '组件须持有上传中名额，防止快速多批次突破上限');
        self::assertStringContainsString('function reservedCount()', $component, '组件须用 committed + pending 统一判断名额');
        self::assertStringContainsString('currentCount() + pendingCount', $component, '名额判断须包含上传中照片');
        self::assertStringContainsString('pendingCount += 1', $component, '开始单文件上传前须预留名额');
        self::assertMatchesRegularExpression('/releasePending\(\);\s*function retry\(\).*?onError\(/s', $component, '失败路径须在允许重试前释放上传中名额');
        self::assertStringContainsString('onUploaded(src, handle); releasePending();', $component, '成功路径须在宿主接收后释放上传中名额');

        foreach ([
            'assets/js/pages/home.js' => 'home',
        ] as $rel => $label) {
            $script = (string) file_get_contents(self::REPO_ROOT . '/' . $rel);
            self::assertStringContainsString('WXCPhotoUploader.bind', $script, "{$label} 必须经组件 interface 上传");
            self::assertStringNotContainsString('createImageBitmap', $script, "{$label} 不得内联压缩管线");
            self::assertStringNotContainsString('readAsDataURL', $script, "{$label} 不得内联 FileReader 上传管线");
        }

        foreach ([
            'controllers/HomeController.php',
        ] as $controllerRel) {
            $controller = (string) file_get_contents(self::REPO_ROOT . '/' . $controllerRel);
            self::assertStringContainsString(
                'js/components/photo-uploader.js',
                $controller,
                basename($controllerRel) . ' extraJs 必须声明上传组件（且先于页面 JS 加载）'
            );
        }
    }

    /**
     * 首页死交互钩子清零守卫（2026-07-03 G01 整改）。
     *
     * data-step-group 属性全库无 JS/CSS 消费者（折叠功能从未落地）；
     * top-nav.php / home/disclosure.php 组件全库零调用方。死钩子会误导
     * 后续开发以为存在对应功能，须删除且不得回潮（回填功能时先落地消费者再放开）。
     */
    public function testHomeViewCarriesNoDeadInteractionHooks(): void
    {
        $view = (string) file_get_contents(self::REPO_ROOT . '/views/pages/home/index.php');
        self::assertStringNotContainsString(
            'data-step-group',
            $view,
            'data-step-group 是无消费者死属性，不得回潮（先在 JS/CSS 落地折叠逻辑再引入）'
        );

        self::assertFileDoesNotExist(
            self::REPO_ROOT . '/views/components/top-nav.php',
            'top-nav 组件全库零调用方（各页 flow-topbar 均手写 markup），已删除不得回潮'
        );
        self::assertFileDoesNotExist(
            self::REPO_ROOT . '/views/components/home/disclosure.php',
            'home/disclosure 组件全库零调用方且 home-disclosure 类无 CSS，已删除不得回潮'
        );
    }

    /**
     * #414 权益对比区「查看说明」反馈链路契约。
     *
     * 走查曾记录 11 个说明控件点击无反馈（wf-simulator 20260929-140916 §E1），
     * 当前代码实测 12 行均可打开 planSheet 对话框（不可复现，疑为会话态伪影）。
     * 契约锁死反馈链路三要素：视图可激活标记 + data-desc 载荷 + JS 委托处理器。
     */
    public function testPlanComparisonInfoRowsAreActivatable(): void
    {
        $view = (string) file_get_contents(self::REPO_ROOT . '/views/pages/home/index.php');
        $js = (string) file_get_contents(self::REPO_ROOT . '/assets/js/pages/home.js');

        $compactView = (string) preg_replace('/\s+/', ' ', $view);
        self::assertStringContainsString(<<<'HTML'
<?php if ($fdesc !== ''): ?> <button type="button" class="app-plan-cmp__row--info app-link" aria-expanded="false" aria-controls="planSheet" data-desc="<?= View::e($fdesc) ?>" aria-label="<?= View::e($fname . '，点击查看说明') ?>">
HTML
            , $compactView, '带说明的权益行须为原生按钮，关联说明弹层并提供名称和内容'
        );
        self::assertStringNotContainsString("planCmp.addEventListener('keydown'", $js, '键盘激活由原生按钮处理，避免重复触发');
        self::assertStringContainsString("planCmp.addEventListener('click'", $js);
        self::assertStringContainsString("e.target.closest('.app-plan-cmp__row--info')", $js);

        self::assertStringContainsString("getAttribute('data-desc')", $js, 'home.js 须读取 data-desc 打开说明');
        self::assertStringContainsString("'role', 'dialog'", $js, 'planSheet 须声明 dialog 角色');
        self::assertStringContainsString("setAttribute('aria-expanded', 'true')", $js, '展开态须同步到激活行');
    }

    /**
     * #415 丢失地区字段三态互斥契约 + 报错文案与标签同词。
     *
     * 走查曾记录「提示可手填 + readonly + 选择器可用」并存（§L1），
     * 现行 initLostAreaPicker 实测两态互斥：选择器可用 → readonly + 隐藏手工提示；
     * 不可用 → 可编辑 + 显示手工提示。契约钉死互斥赋值对，并统一校验用词为标签口径
     * （丢失地区 / 丢失位置）。
     */
    public function testLostAreaFieldStatesAreMutuallyExclusive(): void
    {
        $js = (string) file_get_contents(self::REPO_ROOT . '/assets/js/pages/home.js');
        $view = (string) file_get_contents(self::REPO_ROOT . '/views/pages/home/index.php');

        // 标签与校验报错同词
        self::assertStringContainsString('丢失地区', $view, '视图标签应使用「丢失地区」');
        self::assertStringContainsString('丢失位置', $view, '视图标签应使用「丢失位置」');
        self::assertStringContainsString("lost_area: '请填写丢失地区'", $js, '校验报错须与标签同词');
        self::assertStringContainsString("lost_location: '请填写丢失位置'", $js, '校验报错须与标签同词');
        self::assertStringNotContainsString('请填写丢失区域', $js, '旧用词「丢失区域」不得残留');
        self::assertStringNotContainsString('请填写丢失详细地点', $js, '旧用词「丢失详细地点」不得残留');

        // 互斥态赋值对：回退态（可编辑+提示）与选择器态（readonly+隐提示）不得同存
        self::assertDoesNotMatchRegularExpression(
            '/id="lostAreaInput"[^>]*\breadonly\b/i',
            $view,
            'SSR 不得预置 readonly，避免与可输入 placeholder 并存'
        );
        self::assertMatchesRegularExpression(
            '/function setManualFallback\(\)[\s\S]*?input\.readOnly = false;[\s\S]*?input\.placeholder = \'请输入省\/市\/区\';[\s\S]*?manualTip\.hidden = false;/',
            $js,
            '手工回退态须同时解锁输入、可输入占位并显示提示'
        );
        self::assertMatchesRegularExpression(
            '/input\.readOnly = true;[\s\S]*?input\.placeholder = \'点击选择省\/市\/区\';[\s\S]*?manualTip\.hidden = true;/',
            $js,
            '选择器可用态须同时 readonly、选择占位并隐藏手工提示'
        );
    }
}
