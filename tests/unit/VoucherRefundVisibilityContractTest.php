<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 凭证退款域可见性契约（2026-07-02 ToT 用户旅程审查修复）。
 *
 * 实测缺陷：用户申请凭证退款后（wx_refund_requests pending），凭证在订单列表仍显示
 * 「待使用」+「申请退款」按钮；admin 通过后凭证转 refunding/refunded，从所有
 * tab 彻底消失——用户已付的钱在退款过程中"蒸发"。修复三层：
 *   repository 查询扩到退款域 + 最新退款单状态 → controller 四态映射 + scope 过滤
 *   → 售后 tab 并入退款域凭证 → view 三态徽章 + 动作按钮仅纯待使用可见。
 */
final class VoucherRefundVisibilityContractTest extends TestCase
{
    private static function src(string $rel): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel);
    }

    public function testRepositoryFetchesRefundScopeVouchersWithLatestRefundStatus(): void
    {
        $repo = self::src('core/modules/OrderRecords/OrderRepository.php');

        self::assertStringContainsString("v.status IN ('pending','refunding','refunded')", $repo, 'repository 须把退款域凭证纳入查询（否则退款中凭证从列表蒸发）');
        self::assertStringContainsString("SELECT r.status FROM wx_refund_requests r WHERE r.voucher_id = v.id", $repo, '须联查最新生效退款单状态');
        self::assertStringContainsString("r.status IN ('pending','approved','refunding','completed','failed')", $repo, '失败退款单也必须进入退款域，不能误导为待使用');
    }

    public function testControllerMapsVoucherRefundLifecycleToVisibleStates(): void
    {
        $projection = self::src('core/modules/AccountActions/AccountActionProjection.php');

        foreach ([
            "self::VOUCHER_REFUNDED",
            "self::VOUCHER_REFUND_FAILED",
            "self::VOUCHER_REFUNDING",
            "self::VOUCHER_REFUND_REVIEW",
            "'已退款'",
            "'退款失败，需人工核对'",
            "'退款处理中'",
            "'退款审核中'",
        ] as $mapping) {
            self::assertStringContainsString($mapping, $projection, '凭证退款域四态映射缺失: ' . $mapping);
        }
        $orderList = self::src('core/modules/OrderList/OrderListProjection.php');
        self::assertStringContainsString('AccountActionProjection::projectVoucherState([', $orderList, '统一时间线须复用账户行动投影的凭证退款域映射');
        self::assertStringContainsString("'VOUCHER_REFUND_FAILED'", $orderList, '售后 tab 须包含失败退款凭证');
    }

    public function testOrderListRendersRefundBadgesAndHidesActionsForRefundScope(): void
    {
        $view = self::src('views/pages/order/list.php');

        self::assertStringContainsString("'VOUCHER_REFUND_REVIEW' => ['text' => '退款审核中', 'data' => 'pending']", $view);
        self::assertStringContainsString("'VOUCHER_REFUNDING'     => ['text' => '退款处理中', 'data' => 'active']", $view);
        self::assertStringContainsString("'VOUCHER_REFUNDED'      => ['text' => '已退款',     'data' => 'refunded']", $view);
        self::assertStringContainsString("'VOUCHER_REFUND_FAILED' => ['text' => '退款需人工核对', 'data' => 'cancelled']", $view);
        // 凭证行不得走售后状态映射（否则显示裸 aftersales_state「未申请」）
        self::assertStringContainsString('$useAftersales = !$isVoucher && (', $view);
        self::assertStringContainsString("\$activeStatus === 'aftersales'", $view);
        // 动作按钮（申请退款）仅纯待使用凭证可见
        self::assertStringContainsString("if (\$orderState === 'PENDINGUSE')", $view, '退款域凭证不得再露「申请退款」按钮');
    }

    /**
     * 退款理由长度边界三方一致契约（G13 整改 2026-07-03，验收 1）。
     *
     * 10/500 在 view（共享 Unicode 计数器配置）、voucher-refund.js（trim 后提交前校验）、
     * 控制器（mb_strlen(trim) 最终裁决）三处一致；任何一处单独改动都会造成
     * 「前端放行后端拒绝」或「后端收紧用户无提示」。InputFilter 的 refund_reason
     * 键级截断上限必须 > 500，否则超长分支变死代码、用户输入被静默砍。
     */
    public function testReasonLengthBoundsAreConsistentAcrossViewJsAndIntake(): void
    {
        $view = self::src('views/pages/voucher/refund.php');
        self::assertStringContainsString('data-counter-target="refundReasonCount" data-counter-max="500" data-counter-cap', $view, '计数器须按 Unicode 字符启用 500 hard cap');
        self::assertStringNotContainsString('minlength="10"', $view, '原生 minlength 按 UTF-16 code unit 计数，不得与服务端 Unicode 字符口径并存');
        self::assertStringNotContainsString('maxlength="500"', $view, '原生 maxlength 会在共享计数器前按 UTF-16 code unit 截断 emoji');
        self::assertStringContainsString('>0</span>/500', $view, '计数器展示上限须为 500');

        $counter = self::src('assets/js/components/textarea-counter.js');
        self::assertStringContainsString('function characterLength(value)', $counter, '共享计数器须按 Unicode code point 计数');
        self::assertStringContainsString('function truncateCharacters(value, max)', $counter, 'hard cap 须按 Unicode code point 截断');

        $js = self::src('assets/js/pages/voucher-refund.js');
        self::assertStringContainsString('WXCTextareaCounter.characterLength(trimmedValue)', $js, '退款页须复用共享 Unicode 字符口径');
        self::assertStringContainsString('length > 0 && length < 10', $js, '浏览器下界约束漂移');
        self::assertStringContainsString("textarea.setCustomValidity", $js, 'Unicode 口径须接入浏览器约束 API');
        self::assertStringContainsString('trimmedLen < 10', $js, 'JS 下界漂移');
        self::assertStringContainsString('trimmedLen > 500', $js, 'JS 上界漂移');

        $intake = self::src('core/modules/VoucherRefundIntake/VoucherRefundIntake.php');
        self::assertStringContainsString('$reasonLength < 10', $intake, 'Intake 下界漂移');
        self::assertStringContainsString('$reasonLength > 500', $intake, 'Intake 上界漂移');
        self::assertStringContainsString("mb_strlen(\$refundReason, 'UTF-8')", $intake, '长度裁决必须按 UTF-8 字符数');

        $inputFilter = self::src('core/modules/InputSafety/InputFilter.php');
        self::assertMatchesRegularExpression(
            "/'refund_reason'\s*=>\s*(\d+)/",
            $inputFilter,
            'InputFilter 须有 refund_reason 键级上限'
        );
        preg_match("/'refund_reason'\s*=>\s*(\d+)/", $inputFilter, $m);
        self::assertGreaterThan(500, (int) $m[1], 'refund_reason 键级截断必须 > 500，否则控制器超长分支成死代码');
    }

    public function testExpiredRefundSessionUsesSameOriginLoginRecovery(): void
    {
        $js = self::src('assets/js/pages/voucher-refund.js');

        self::assertStringContainsString('xhr.status === 401', $js);
        self::assertStringContainsString('res.redirect && safeRedirect(res.redirect)', $js);
        self::assertStringContainsString('window.location.href = res.redirect', $js);
    }

    public function testRefundErrorsRemainVisibleAndIdentifyTheReasonField(): void
    {
        $view = self::src('views/pages/voucher/refund.php');
        $js = self::src('assets/js/pages/voucher-refund.js');

        self::assertStringContainsString('id="voucherRefundFallbackTip"', $view);
        self::assertStringNotContainsString('id="voucherRefundFallbackTip" class="weui-cells__tips weui-cells__tips_warn" role="alert"', $view);
        self::assertStringContainsString("setAttribute('role', 'alert')", $js);
        self::assertStringContainsString('aria-describedby="refundReasonError voucherRefundFallbackTip"', $view);
        self::assertStringContainsString('class="field-error" id="refundReasonError"', $view);
        self::assertStringContainsString("textarea.setAttribute('aria-invalid', 'true')", $js);
        self::assertStringContainsString("reasonField.classList.add('is-error')", $js);
        self::assertStringContainsString("form.addEventListener('invalid'", $js);
        self::assertStringContainsString('event.preventDefault()', $js);
        self::assertStringContainsString('reasonError.textContent = message', $js);
        self::assertStringContainsString("tip.hidden = false", $js);
    }

    public function testRefundRequestHasTimeoutAndEveryTerminalPathUnlocksSubmit(): void
    {
        $view = self::src('views/pages/voucher/refund.php');
        $js = self::src('assets/js/pages/voucher-refund.js');

        self::assertStringContainsString('aria-busy="false" aria-disabled="false"', $view);
        self::assertStringContainsString('xhr.timeout = 15000', $js);
        self::assertStringContainsString('xhr.onerror = xhr.ontimeout = xhr.onabort', $js);
        self::assertStringContainsString('请先刷新页面查看退款记录，避免重复提交', $js);
        self::assertStringContainsString('finishRequest(unknownResult)', $js);
        self::assertStringContainsString('WXCPageUI.setSubmitLoading(busy, submitButton)', $js);
        $pageUi = self::src('assets/js/pages/page-ui.js');
        self::assertStringContainsString("btn.setAttribute('aria-busy', 'true')", $pageUi);
        self::assertStringContainsString("btn.setAttribute('aria-busy', 'false')", $pageUi);
        self::assertStringContainsString('btn.disabled = !!btn._origDisabled', $pageUi);
    }

    public function testSuccessfulRefundKeepsPersistentResultAndConsistentReviewTiming(): void
    {
        $view = self::src('views/pages/voucher/refund.php');
        $controller = self::src('controllers/VoucherRefundController.php');

        self::assertStringContainsString("\$refundRequestStatus === 'pending' ? '退款申请已提交'", $view);
        self::assertStringContainsString('审核通过后原路退回，到账时间以支付渠道为准。', $view);
        self::assertStringContainsString("\$refundRequestPending ? '，审核通过后原路退回，到账时间以支付渠道为准。' : '。'", $view);
        self::assertStringContainsString('退款已完成，无需继续操作。', $view);
        self::assertStringNotContainsString('24 小时内处理', $view);
        self::assertStringContainsString('通常1-3个工作日', $controller);
    }

    public function testFormalRefundPagePromotesTheSelectedEligibilityFirstTaskFlow(): void
    {
        $view = self::src('views/pages/voucher/refund.php');

        self::assertStringContainsString('>核对资格后申请退款</h2>', $view);
        self::assertStringNotContainsString('已发布订单', $view);
        self::assertStringNotContainsString('已经发布过的', $view);
        self::assertStringContainsString('已核销的凭证请到订单详情申请售后。', $view);
        self::assertStringContainsString('购买后 30 天内、尚未使用的凭证可申请全额退款。审核通过后原路退回，到账时间以支付渠道为准。已核销的凭证请到订单详情申请售后。', $view);
        self::assertStringContainsString('只有待使用凭证支持自助退款', $view);
        self::assertStringNotContainsString('待填写', $view);
        self::assertStringContainsString('aria-label="退款资格摘要"', $view);
        self::assertStringContainsString('id="voucherRefundForm" method="post" action="/app/voucher/refund"', $view);
        self::assertStringContainsString('id="submitBtn" class="weui-btn weui-btn_default"', $view);
        self::assertStringContainsString('CsrfProtection::getHiddenField()', $view);
        self::assertStringContainsString('name="voucher_code" value="<?= View::e((string)$voucher[\'voucher_code\']) ?>"', $view);
        self::assertStringContainsString('id="voucherRefundFallbackTip"', $view);
        self::assertStringNotContainsString('data-prototype-variant', $view);

        $purpose = strpos($view, 'id="voucher-refund-purpose-title"');
        $summary = strpos($view, 'aria-label="退款资格摘要"');
        $form = strpos($view, 'id="voucherRefundForm"');
        self::assertIsInt($purpose);
        self::assertIsInt($summary);
        self::assertIsInt($form);
        self::assertLessThan($summary, $purpose, '主任务说明须先于退款资格摘要');
        self::assertLessThan($form, $summary, '资格摘要须先于真实退款表单');
    }

    /**
     * #557：字段校验只写字段错误并聚焦，不再走通用 notify/toast；
     * 空原因在客户端即被拦截，不创建请求，提示只出现一次。
     */
    public function testEmptyReasonOnlyMarksFieldAndSkipsRequest(): void
    {
        if (trim((string) shell_exec('command -v node')) === '') {
            self::markTestSkipped('node is required to exercise voucher-refund.js');
        }

        $runner = <<<'JS'
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function element(id) {
    return {
        id: id,
        textContent: '',
        hidden: true,
        value: '',
        attributes: new Map(),
        classList: { add() {}, remove() {} },
        setAttribute(name, value) { this.attributes.set(name, String(value)); },
        getAttribute(name) { return this.attributes.has(name) ? this.attributes.get(name) : null; },
        removeAttribute(name) { this.attributes.delete(name); },
        focus() { this.focused = true; },
        setCustomValidity(message) { this.validationMessage = message; },
    };
}

const textarea = element('refundReason');
const field = { error: false, classList: { add() { field.error = true; }, remove() { field.error = false; } } };
textarea.parentNode = { parentNode: field };
const reasonError = element('refundReasonError');
const fallbackTip = element('voucherRefundFallbackTip');
const submitButton = element('submitBtn');
const handlers = {};
const form = {
    action: '/app/voucher/refund',
    querySelector(selector) {
        if (selector === '[name="refund_reason"]') return textarea;
        if (selector === 'button[type="submit"]') return submitButton;
        return null;
    },
    addEventListener(type, handler) { handlers[type] = handler; },
};
const elements = { voucherRefundForm: form, refundReasonError: reasonError, voucherRefundFallbackTip: fallbackTip };
const document = {
    getElementById(id) { return elements[id] || null; },
    querySelector() { return null; },
};
let notifyCalls = 0;
let requests = 0;
function XMLHttpRequest() { requests += 1; }
const window = {
    WXCPageUI: { setSubmitLoading() {}, notify() { notifyCalls += 1; } },
    location: { origin: 'https://www.weixunchong.com' },
};
vm.runInNewContext(fs.readFileSync(process.env.VOUCHER_REFUND_JS, 'utf8'), { window: window, document: document, XMLHttpRequest: XMLHttpRequest }, { filename: 'voucher-refund.js' });

assert.equal(typeof handlers.submit, 'function', 'submit handler missing');
let prevented = false;
handlers.submit({ preventDefault() { prevented = true; } });

assert.equal(prevented, true, 'client validation must still prevent native submit');
assert.equal(requests, 0, 'empty reason must not send a request');
assert.equal(reasonError.textContent, '请填写退款原因（至少 10 字）');
assert.equal(textarea.getAttribute('aria-invalid'), 'true');
assert.equal(textarea.focused, true);
assert.equal(fallbackTip.textContent, '', 'field validation must not duplicate the message');
assert.equal(fallbackTip.hidden, true, 'fallback tip must stay hidden');
assert.equal(notifyCalls, 0, 'field validation must not call the generic notify/toast');
console.log('voucher-refund-behavior ok');
JS;
        exec(
            'VOUCHER_REFUND_JS=' . escapeshellarg(dirname(__DIR__, 2) . '/assets/js/pages/voucher-refund.js')
            . ' node -e ' . escapeshellarg($runner) . ' 2>&1',
            $output,
            $exitCode
        );

        self::assertSame(0, $exitCode, implode(PHP_EOL, $output));
        self::assertStringContainsString('voucher-refund-behavior ok', implode(PHP_EOL, $output));
    }
}
