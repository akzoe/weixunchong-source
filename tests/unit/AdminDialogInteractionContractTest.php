<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Admin 对话框交互契约（2026-07-02 ToT 管理员旅程审查修复）。
 *
 * 三个真实缺陷的回归网（Playwright 实测发现，修一个钉一个）：
 *  1. orders/refund 的静态 <dialog><form method="dialog"> 内无 type=submit 按钮，
 *     二级密码框按 Enter 触发浏览器隐式提交 → 对话框静默关闭、输入丢弃。
 *     修复 = JS 拦截 form submit 统一走确认逻辑（回车 = 确认）。
 *  2. components.js showModal 的 onCancel 只认 returnValue==='cancel'，
 *     Esc（原生 cancel 关闭）returnValue 为空串 → requestSecondaryPassword 的
 *     Promise 永远挂起，取消回调丢失。修复 = 非 'programmatic' 一律视为取消，
 *     且 showModal 前重置 returnValue 防上次值残留误判。
 *  3. admin footer 的 components.js / pageJs 无版本参数 → 改 JS 后生产浏览器
 *     长缓存命中旧版。修复 = filemtime 版本参数（与 header 的 common.css 同款口径）。
 */
final class AdminDialogInteractionContractTest extends TestCase
{
    private static function src(string $rel): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel);
    }

    public function testOrdersModalInterceptsImplicitDialogFormSubmit(): void
    {
        $js = self::src('admin/assets/js/pages/orders.js');

        self::assertStringContainsString("customModal.modal.querySelector('form')", $js, 'orders.js 须定位 customModal 表单');
        self::assertMatchesRegularExpression(
            '/form\.addEventListener\(\'submit\',\s*\(e\)\s*=>\s*\{\s*e\.preventDefault\(\);\s*submitAction\(\);/s',
            $js,
            'orders.js 须拦截 dialog form 隐式提交并走 submitAction（回车=确认，防静默关闭丢输入）'
        );
    }

    public function testOrdersModalCannotCloseWhileRiskActionIsSubmitting(): void
    {
        $js = self::src('admin/assets/js/pages/orders.js');

        self::assertStringContainsString('if (!this.modal || actionSubmitting) return;', $js);
        self::assertStringContainsString("modal.addEventListener('cancel', (e) =>", $js);
        self::assertStringContainsString('if (actionSubmitting) e.preventDefault();', $js);
        self::assertStringContainsString("customModal.setControlsLocked(true)", $js);
        self::assertStringContainsString("customModal.setControlsLocked(false)", $js);
        self::assertStringContainsString("if (data.success && data.outcome === 'completed') closeAfterCompletion = true;", $js);
        self::assertStringContainsString('if (closeAfterCompletion) customModal.close();', $js);
    }

    public function testRefundModalInterceptsImplicitDialogFormSubmit(): void
    {
        $js = self::src('admin/assets/js/pages/refund.js');

        self::assertMatchesRegularExpression(
            '/form\.addEventListener\(\'submit\',\s*\(e\)\s*=>\s*\{\s*e\.preventDefault\(\);\s*confirmReview\(\);/s',
            $js,
            'refund.js 须拦截 reviewModal form 隐式提交并走 confirmReview'
        );
    }

    /**
     * #439：reviewModal 二级密码输入框的属性层必填语义。
     * label 宣称「二级密码（必填）」，input 必须带 required +
     * aria-required="true"（与 managed-refunds 的 managedRefundPassword 同标准）；
     * JS 空值内联报错保留为第二道防线，adminNote 的动态必填管理不在本契约内
     * （由 DashboardRefundPageContractTest 钉住）。
     */
    public function testRefundReviewSecPasswordInputDeclaresRequiredSemantics(): void
    {
        $view = self::src('admin/views/refund/index.php');

        self::assertMatchesRegularExpression(
            '/<input\b(?=[^>]*\bid="secPassword")[^>]*\srequired(?=[\s>=])[^>]*>/s',
            $view,
            'reviewModal #secPassword 须带 required 属性，与 label「二级密码（必填）」口径一致'
        );
        self::assertMatchesRegularExpression(
            '/<input\b(?=[^>]*\bid="secPassword")[^>]*aria-required="true"[^>]*>/s',
            $view,
            'reviewModal #secPassword 须带 aria-required="true"，辅助技术语义一致'
        );
        self::assertStringContainsString(
            '二级密码（必填）',
            $view,
            'label「（必填）」文案与 required 属性须同存'
        );

        $js = self::src('admin/assets/js/pages/refund.js');
        self::assertStringContainsString(
            "showReviewError('请输入二级密码后再确认本次退款决定。', secPassword)",
            $js,
            'JS 空值内联报错作为第二道防线保留，不随属性收口移除'
        );
    }

    public function testSharedModalTreatsNonProgrammaticCloseAsCancel(): void
    {
        $js = self::src('admin/assets/js/components.js');

        self::assertStringContainsString(
            "returnValue !== 'programmatic'",
            $js,
            'components.js onClose 须把非 programmatic 关闭（含 Esc 空串）一律视为取消，防 Promise 挂起'
        );
        self::assertStringNotContainsString(
            "returnValue === 'cancel'",
            $js,
            '不得回潮为只认 cancel 的窄判定（Esc 关闭时 returnValue 是空串）'
        );
        self::assertMatchesRegularExpression(
            '/dlg\.returnValue\s*=\s*\'\';\s*\n\s*if \(typeof dlg\.showModal/s',
            $js,
            'showModal 前须重置 returnValue，防上次关闭值残留误判'
        );
    }

    public function testSharedModalInterceptsImplicitDialogFormSubmit(): void
    {
        $js = self::src('admin/assets/js/components.js');

        self::assertStringContainsString("var form = dlg.querySelector('form')", $js, '共享 dialog 须定位内部 form');
        self::assertStringContainsString("form && form.addEventListener('submit', onSubmit)", $js, '共享 dialog 须拦截 Enter 隐式提交');
        self::assertMatchesRegularExpression(
            "/function onSubmit\\(e\\)\\s*\\{\\s*e && e\\.preventDefault\\(\\);\\s*if \\(typeof opts\\.onConfirm === 'function'\\)/s",
            $js,
            '共享 dialog Enter 提交须走 onConfirm，而不是浏览器默认关闭并丢输入'
        );
        self::assertStringContainsString("form && form.removeEventListener('submit', onSubmit)", $js, '共享 dialog 关闭时须移除 submit handler');
    }

    public function testCanceledConfirmFormDoesNotEnterBusyState(): void
    {
        $js = self::src('admin/assets/js/interactions.js');

        self::assertStringContainsString('if (e.defaultPrevented', $js);
        self::assertStringContainsString("form.hasAttribute('data-confirm')", $js);
        self::assertStringContainsString("form.dataset.confirmed !== '1'", $js);
    }

    public function testSearchStatusSelectDoesNotAutoSubmitTheFilterForm(): void
    {
        $js = self::src('admin/assets/js/interactions.js');

        self::assertStringNotContainsString("form[role=\"search\"] select[name=\"status\"]", $js);
        self::assertStringNotContainsString('select.form.requestSubmit', $js);
        self::assertStringNotContainsString('select.form.submit()', $js);
    }

    public function testSystemCancelHintDoesNotSquatRefundResultSlot(): void
    {
        $js = self::src('admin/assets/js/pages/system.js');

        self::assertStringContainsString("notify('已取消安全确认', 'info')", $js, '取消提示须走 toast');
        self::assertStringNotContainsString(
            "setResult(document.getElementById('refundResult'), false, '已取消安全确认')",
            $js,
            '取消提示不得驻留 refundResult（该区专属退款执行结果，驻留会长期误导）'
        );
    }

    public function testAdminFooterJsCarriesFilemtimeVersionParams(): void
    {
        $footer = self::src('admin/views/layout/footer.php');

        self::assertStringContainsString('$adminJsVersion', $footer);
        self::assertStringContainsString('View::fileVersion', $footer);
        self::assertMatchesRegularExpression(
            '/components\.js\?v=<\?= htmlspecialchars\(\$adminJsVersion\(/',
            $footer,
            'components.js 须带文件版本参数'
        );
        self::assertMatchesRegularExpression(
            '/\$src, ENT_QUOTES\) \?>\?v=<\?= htmlspecialchars\(\$adminJsVersion\(\$src\)/',
            $footer,
            'pageJs 须带文件版本参数'
        );
        self::assertStringNotContainsString('interactions.js?v=2026-05-12-apple', $footer, '手写死版本号已由 filemtime 取代');
    }
}
