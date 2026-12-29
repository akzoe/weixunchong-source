(function () {
    'use strict';

    var button = document.getElementById('submitAlipayForm');
    var container = document.getElementById('alipayFormContainer');
    var form = container ? container.querySelector('form') : null;
    var status = document.getElementById('alipayStatus');
    if (!button || !form) return;

    var submitting = false;

    function disableAlipayRetry() {
        submitting = true;
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
        button.classList.add('weui-btn_disabled');
    }

    function submitAlipay() {
        if (submitting) return;
        if (window.WXCCheckoutReturn) window.WXCCheckoutReturn.markAwaiting();
        disableAlipayRetry();
        button.textContent = '正在打开支付宝…';
        if (status) status.textContent = '正在打开支付宝，请勿重复点击。';
        form.submit();
        window.setTimeout(function () {
            if (status) status.textContent = '暂时无法确认付款结果，请核对支付应用或稍后返回本页确认。';
        }, 60000);
    }

    button.addEventListener('click', submitAlipay);
    var returned = window.WXCCheckoutReturn && window.WXCCheckoutReturn.wasAwaitingOnLoad();
    var previouslyOpened = window.WXCGatewayHandoff && window.WXCGatewayHandoff.has('alipay');
    if (previouslyOpened) {
        disableAlipayRetry();
        if (status) status.textContent = '请先查看支付宝账单。付款结果确认前，请勿重复付款。';
        if (returned) window.setTimeout(function () { window.WXCCheckoutReturn.confirm(); }, 0);
    } else if (container.getAttribute('data-auto-submit') === '1'
        && window.WXCGatewayHandoff
        && window.WXCGatewayHandoff.claim('alipay')) {
        window.setTimeout(submitAlipay, 150);
    }

    // 回到页面时不解锁付款按钮；结果只能经 checkout 状态确认。
})();
