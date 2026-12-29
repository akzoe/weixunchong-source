<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AfterSalesControllerValidationTest extends TestCase
{
    private const CONTROLLER = APP_ROOT . '/controllers/AfterSalesController.php';
    private const ORDER_DETAIL = APP_ROOT . '/views/pages/order/detail.php';
    private const APPLY_VIEW = APP_ROOT . '/views/pages/after-sales/apply.php';
    private const AFTERSALES_CONFIG = APP_ROOT . '/config/aftersales.php';

    public function testApplyViewAmountInputBoundsMatchBackendValidation(): void
    {
        $view = (string) file_get_contents(self::APPLY_VIEW);

        self::assertStringContainsString('type="number" step="0.01" min="0.01"', $view);
        self::assertStringContainsString(
            'max="<?= View::e((string)($order[\'pay_plan\'] ?? \'0\')) ?>"',
            $view
        );
        self::assertStringContainsString('name="aftersales_request_amount"', $view);
    }

    /**
     * #478：隐藏的部分退款金额框必须退出原生约束校验，否则未提交的非法值
     * （0/负数/超支付额/步长错）仍阻断「尽快与我联系」「全额退款」。
     * 实现约定：JS 在非部分退款模式下置 disabled=true（disabled 控件跳过
     * constraint validation 且不随表单提交），切回时恢复；禁 novalidate 绕过。
     */
    public function testPartialRefundAmountExitsNativeValidationWhenHidden(): void
    {
        $view = (string) file_get_contents(self::APPLY_VIEW);
        $script = (string) file_get_contents(APP_ROOT . '/assets/js/pages/aftersales-apply.js');

        self::assertStringNotContainsString('novalidate', $view, '禁全表 novalidate 绕过约束校验');
        self::assertStringNotContainsString('novalidate', $script, '禁 JS 置 novalidate 绕过约束校验');
        self::assertStringContainsString("var amountInput = document.getElementById('aftersalesRequestAmount');", $script);
        self::assertStringContainsString(
            "if (amountInput) amountInput.disabled = !(checked && checked.value === '部分退款');",
            $script,
            '退出部分退款须置 disabled 退出校验，切回恢复 min/max/step'
        );
        // disabled 切换必须与 hidden 切换同点执行（toggleDetails 启动即收敛 + 每次 change）
        self::assertMatchesRegularExpression(
            '/amountWrap\.hidden = !\(checked && checked\.value === \'部分退款\'\);[^}]*amountInput\.disabled/s',
            $script,
            'disabled 须与 hidden 同切点联动'
        );
        self::assertStringContainsString('toggleDetails();', $script);
    }

    public function testApplyPostGuardsRunBeforeIntakeSubmission(): void
    {
        $source = (string) file_get_contents(self::CONTROLLER);

        $csrfPos = strpos($source, 'CsrfProtection::verifyOrDie()');
        $ipRatePos = strpos($source, '$this->rateLimit(');
        $subjectRatePos = strpos($source, 'RateLimiter::check(');
        $submitPos = strpos($source, '$intake->submit(');

        self::assertIsInt($csrfPos, 'POST 必须验 CSRF');
        self::assertIsInt($ipRatePos, '必须有 IP 维度限流');
        self::assertIsInt($subjectRatePos, '必须有 openid 维度限流');
        self::assertIsInt($submitPos, '通过门禁后必须调用 intake module');
        self::assertLessThan($ipRatePos, $csrfPos, 'CSRF 必须先于 IP 限流');
        self::assertLessThan($subjectRatePos, $ipRatePos, 'IP 限流先于 openid 限流');
        self::assertLessThan($submitPos, $subjectRatePos, '两层限流必须先于领域写入');
    }

    public function testControllerIsOnlyHttpAdapterForAfterSalesIntake(): void
    {
        $source = (string) file_get_contents(self::CONTROLLER);

        self::assertStringContainsString('require_once __DIR__ . \'/../core/modules/AfterSalesIntake/AfterSalesIntake.php\';', $source);
        self::assertStringContainsString('new AfterSalesIntake(Database::getInstance())', $source);
        self::assertStringContainsString('$intake->inspect(', $source);
        self::assertStringContainsString('$intake->submit(', $source);
        self::assertStringNotContainsString('processApplyForm', $source);
        self::assertStringNotContainsString('persistApplyForm', $source);
        self::assertStringNotContainsString('syncRefundRequest', $source);
        self::assertStringNotContainsString('new OrderRepository', $source);
        self::assertStringNotContainsString('new VoucherRepository', $source);
        self::assertStringNotContainsString('new RefundRequestRepository', $source);
        self::assertStringNotContainsString('InputFilter::', $source);
        self::assertStringNotContainsString('beginTransaction', $source);
        self::assertStringNotContainsString('markAftersalesApplied', $source);
        self::assertStringNotContainsString('insertPending', $source);
    }

    public function testControllerMapsIntakeEligibilityToExistingHttpResponses(): void
    {
        $source = (string) file_get_contents(self::CONTROLLER);

        self::assertStringContainsString('AfterSalesIntakeResult::INVALID_ORDER', $source);
        self::assertStringContainsString('AfterSalesIntakeResult::NOT_FOUND', $source);
        self::assertStringContainsString('AfterSalesIntakeResult::ALREADY_APPLIED', $source);
        self::assertStringContainsString('AfterSalesIntakeResult::UNPAID', $source);
        self::assertStringContainsString('aftersales-apply-missing-order', $source);
        self::assertStringContainsString('aftersales-apply-order-not-found', $source);
        self::assertStringContainsString('aftersales-apply-unpaid-order', $source);
        self::assertStringContainsString('订单尚未支付，无法申请售后', $source);
    }

    public function testBrowserPostEligibilityFailuresRenderHtmlWhileAjaxGetsJson(): void
    {
        $source = (string) file_get_contents(self::CONTROLLER);

        self::assertStringContainsString('private function eligibilityFailureResponse(', $source);
        $baseController = (string) file_get_contents(APP_ROOT . '/core/Controller.php');
        self::assertStringContainsString('protected function wantsJsonResponse(): bool', $baseController);
        self::assertStringContainsString("'application/json'", $baseController);
        self::assertStringContainsString("'primaryActionUrl' => '/app/orders'", $source);
        self::assertStringContainsString("'primaryActionUrl' => '/app/order?n=' . urlencode(\$orderNumber)", $source);
        self::assertStringNotContainsString("if (!\$this->request->isGet()) {\n                return \$this->error('订单号格式无效', 400);", $source);
        self::assertStringNotContainsString("if (!\$this->request->isGet()) {\n                return \$this->error('订单不存在或不属于您', 404);", $source);
        self::assertStringNotContainsString("if (!\$this->request->isGet()) {\n                return \$this->error('订单尚未支付，无法申请售后', 400);", $source);
    }

    public function testAftersalesConfigRemainsTheVisibleWhitelist(): void
    {
        $config = require self::AFTERSALES_CONFIG;

        self::assertContains('信息填写错误', $config['issue_types'] ?? []);
        self::assertSame(['全额退款', '部分退款', '尽快与我联系'], $config['request_types'] ?? []);
        self::assertSame(10, $config['max_issue_selection'] ?? null);
    }

    public function testOptimisticAlreadyAppliedFailureIsNotReportedAsSuccess(): void
    {
        $source = (string) file_get_contents(self::CONTROLLER);

        self::assertStringContainsString('&& $result->message() === null', $source);
        self::assertStringContainsString("'订单状态已变化，请返回订单详情核对'", $source);
        self::assertStringContainsString("'errorCode' => '409'", $source);
    }

    public function testApplyViewPrefillsKnownOrderPhoneButKeepsItEditable(): void
    {
        $controller = (string) file_get_contents(self::CONTROLLER);
        $view = (string) file_get_contents(self::APPLY_VIEW);

        self::assertStringContainsString("'phone' => (string) (\$inspection->order()['pay_number'] ?? '')", $controller);
        self::assertStringContainsString('value="<?= View::e($contactPhoneValue) ?>"', $view);
        self::assertStringNotContainsString('id="aftersalesContactPhone" type="tel" readonly', $view);
        self::assertStringNotContainsString('id="aftersalesContactPhone" type="tel" disabled', $view);
    }

    public function testApplyValidationShowsSummaryFieldErrorsAndFirstErrorFocus(): void
    {
        $controller = (string) file_get_contents(self::CONTROLLER);
        $view = (string) file_get_contents(self::APPLY_VIEW);
        $script = (string) file_get_contents(APP_ROOT . '/assets/js/pages/aftersales-apply.js');

        self::assertStringContainsString("'field_errors' => \$fieldErrors", $controller);
        self::assertStringContainsString('id="aftersalesErrorSummary"', $view);
        self::assertStringContainsString('role="alert"', $view);
        self::assertStringContainsString('class="field-error"', $view);
        self::assertStringContainsString('data-counter-target="aftersalesDescriptionCountValue" data-counter-max="2000" data-counter-cap', $view);
        self::assertStringNotContainsString('maxlength="2000"', $view, '原生 maxlength 按 UTF-16 code unit 计数，会提前截断 emoji');
        self::assertStringContainsString('id="aftersalesDescriptionCount"', $view);
        self::assertStringContainsString('id="aftersalesDetailsStatus"', $view);
        self::assertStringContainsString('申请退款需要审核。选择“尽快与我联系”不会申请退款。', $view);
        self::assertStringContainsString('role="status" aria-live="polite"', $view);
        self::assertStringContainsString('id="aftersalesDetails" aria-labelledby="aftersalesDetailsStatus"', $view);
        self::assertStringContainsString('aria-describedby="aftersalesSubmitHelp"', $view);
        self::assertStringContainsString('id="aftersalesSubmitHelp"', $view);
        self::assertStringContainsString('id="aftersalesSubmitButton"', $view);
        self::assertStringContainsString("checked.value === '尽快与我联系'", $script);
        self::assertStringContainsString("? '提交联系申请'", $script);
        self::assertStringContainsString("? '提交退款申请'", $script);
        self::assertStringContainsString('不会发起退款', $script);
        self::assertStringContainsString('创建退款资金申请', $script);
        self::assertStringNotContainsString("detailsStatus.setAttribute('aria-live'", $script);
        self::assertStringContainsString('aria-describedby="aftersalesDescriptionError aftersalesDescriptionCount"', $view);
        self::assertStringContainsString("form.querySelector('[aria-invalid=\"true\"]')", $script);
        self::assertStringContainsString('if (errorSummary)', $script);
        self::assertMatchesRegularExpression(
            '/if \(errorSummary\) \{\s*errorSummary\.focus\(\);\s*\} else \{\s*var firstInvalid = form\.querySelector/',
            $script,
            '有错误摘要时必须先聚焦摘要，再保留首个错误控件作为降级目标'
        );
        self::assertStringContainsString('aria-busy="false" aria-disabled="false"', $view);
        self::assertStringContainsString("submitBtn.setAttribute('aria-busy', 'true')", $script);
        self::assertStringContainsString("submitBtn.setAttribute('aria-disabled', 'true')", $script);
        self::assertStringContainsString("submitBtn.classList.add('weui-btn_loading')", $script);
        self::assertStringContainsString('weui-loading weui-loading_transparent', $script);
        self::assertStringContainsString('说明问题并选择处理方式', $view, '正式售后页须采用 P4.B 的单一任务标题');
        self::assertStringContainsString('请先选择处理方式，再填写说明。', $script, '初始 JS 状态须先引导选择处理方式再填写说明');
        self::assertStringContainsString('您遇到什么问题（可多选）', $view);
        self::assertStringContainsString('需要怎么处理', $view);
        self::assertLessThan(
            strpos($view, 'id="aftersalesRequestTypeTitle"'),
            strpos($view, 'id="aftersalesIssueTypeTitle"'),
            'P4.B 须先收集问题，再选择退款或人工处理方式'
        );
    }

    public function testOrderDetailMasksAftersalesContactPhone(): void
    {
        $view = (string) file_get_contents(self::ORDER_DETAIL);

        self::assertStringContainsString(
            "ViewHelper::maskPhone((string)(\$order['aftersales_contact_phone']",
            $view
        );
    }

    public function testOrderDetailHidesAftersalesButtonForUnpaidOrders(): void
    {
        $view = (string) file_get_contents(self::ORDER_DETAIL);

        self::assertStringContainsString('$orderPaidForAftersales', $view);
        self::assertStringContainsString('trade_state', $view);
        self::assertStringContainsString('申请退款或人工处理', $view);
        self::assertStringContainsString('if ($orderPaidForAftersales && $aftersalesHref !== \'\'):', $view);
    }
}
