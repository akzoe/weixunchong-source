(function () {
    'use strict';

    function readPaymentData() {
        var node = document.getElementById('wechatJsapiPaymentData');
        if (!node) return {};
        try {
            // <template> 的内容存放在 content 文档片段中，node.textContent 恒为空
            var parsed = JSON.parse(node.content.textContent || '{}');
            return parsed && typeof parsed === 'object' ? parsed : {};
        } catch (e) {
            return {};
        }
    }

    function formatTime(seconds) {
        var minute = String(Math.floor(seconds / 60)).padStart(2, '0');
        var second = String(seconds % 60).padStart(2, '0');
        return minute + ':' + second;
    }

    var data = readPaymentData();
    var jsApiParameters = data.jsApiParameters || null;
    var checkStatusParams = data.checkStatusParams || {};
    var successQuery = data.successQuery || {};
    var successUrl = data.successUrl || '/app/buy/success';
    var countdownText = document.getElementById('countdownText');
    var statusText = document.getElementById('statusText');
    var statusAnnouncement = document.getElementById('statusAnnouncement');
    var statusBlock = document.getElementById('statusBlock');
    var payNowButton = document.getElementById('payNowButton');
    var hasManualButton = !!payNowButton;
    var checkoutButton = document.getElementById('xcPayConfirm');
    var deadlineMs = parseInt(data.deadlineMs || 0, 10);
    var remaining = deadlineMs > 0
        ? Math.max(0, Math.ceil((deadlineMs - Date.now()) / 1000))
        : 0;
    var paid = false;
    var invoked = false;
    var expired = false;

    if (!jsApiParameters) return;

    function setStatus(text, loading) {
        if (statusText) statusText.textContent = text;
        if (statusAnnouncement) statusAnnouncement.textContent = text;
        var loadingIcon = statusBlock ? statusBlock.querySelector('.weui-loading') : null;
        if (loadingIcon) {
            loadingIcon.hidden = loading === false;
        }
    }

    function setCheckoutButton(text, disabled) {
        if (!checkoutButton) return;
        checkoutButton.textContent = text;
        checkoutButton.disabled = !!disabled;
        checkoutButton.classList.toggle('weui-btn_disabled', !!disabled);
        if (disabled) checkoutButton.setAttribute('aria-busy', 'true');
        else checkoutButton.removeAttribute('aria-busy');
    }

    function setGatewayButton(text, disabled) {
        if (!payNowButton) return;
        payNowButton.textContent = text;
        payNowButton.disabled = !!disabled;
        payNowButton.classList.toggle('weui-btn_disabled', !!disabled);
        payNowButton.setAttribute('aria-disabled', disabled ? 'true' : 'false');
        if (disabled) payNowButton.setAttribute('aria-busy', 'true');
        else payNowButton.removeAttribute('aria-busy');
    }

    function buildUrl(baseUrl, params) {
        var query = new URLSearchParams(params || {}).toString();
        return baseUrl + (query ? '?' + query : '');
    }

    var checkStatusUrl = buildUrl('/app/payment/check-status', checkStatusParams);

    function goSuccess(voucherCode) {
        if (paid) return;
        paid = true;
        poller.stop();
        setStatus('支付成功', false);

        var params = new URLSearchParams(successQuery);
        if (voucherCode) {
            params.set('voucher_code', voucherCode);
        }
        var queryString = params.toString();
        var target = successUrl + (queryString ? ('?' + queryString) : '');
        window.setTimeout(function () {
            window.location.href = target;
        }, 1200);
    }

    function showPollRecovery(result) {
        var recoveryLink = document.getElementById('wechatJsapiRecoveryLink');
        setStatus(result.message, false);
        setGatewayButton('支付确认已暂停', true);
        setCheckoutButton('支付确认已暂停', false);
        if (recoveryLink) recoveryLink.hidden = false;
    }

    // 轮询状态机（间隔预算/终态消费/网络反馈）收敛在共享 poller，本页只接线
    var poller = window.WXCPaymentPoller.createStatusPoller({
        checkStatusUrl: checkStatusUrl,
        setStatus: function (text) { setStatus(text); },
        currentStatus: function () { return statusAnnouncement ? statusAnnouncement.textContent : ''; },
        onPaid: goSuccess,
        onRecovery: showPollRecovery
    });

    function tick() {
        if (countdownText) countdownText.textContent = formatTime(Math.max(remaining, 0));
        if (remaining <= 0 && !paid) {
            expired = true;
            setStatus('支付结果正在确认，请勿重复付款', false);
            if (hasManualButton) {
                setGatewayButton('付款结果确认中', true);
            }
            setCheckoutButton('付款结果确认中', true);
            poller.stop();
            if (window.WXCCheckoutRecovery && typeof window.WXCCheckoutRecovery.expire === 'function') {
                window.WXCCheckoutRecovery.expire();
            }
            return;
        }
        remaining -= 1;
        window.setTimeout(tick, 1000);
    }

    function abortUnconfirmedPayAttempt() {
        var csrf = document.querySelector('#paymentSelectForm input[name="csrf_token"]');
        var checkoutId = data.checkoutId || '';
        if (!checkoutId || !csrf || !csrf.value) {
            return Promise.resolve(null);
        }
        var body = 'csrf_token=' + encodeURIComponent(csrf.value)
            + '&checkout_id=' + encodeURIComponent(checkoutId);
        return fetch('/app/payment/checkout/abort-attempt', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
            body: body,
            credentials: 'same-origin',
            keepalive: true
        }).catch(function () { return null; });
    }

    function invokePayment() {
        if (expired) return;
        if (!window.WeixinJSBridge || !jsApiParameters || !jsApiParameters.timeStamp) {
            setStatus('请在微信内打开', false);
            setGatewayButton('请在微信内打开', true);
            setCheckoutButton('重新支付', false);
            return;
        }
        if (invoked) return;
        invoked = true;
        setGatewayButton('正在打开微信支付…', true);
        setCheckoutButton('正在打开微信支付…', true);
        setStatus('正在打开微信支付');
        window.WeixinJSBridge.invoke('getBrandWCPayRequest', jsApiParameters, handlePaymentResult);
    }

    function handlePaymentResult(res) {
        if (expired) return;
        var errMsg = res && res.err_msg ? res.err_msg : '';
        if (errMsg.indexOf('ok') !== -1) {
            setStatus('正在确认支付结果');
            poller.poll();
            return;
        }
        if (errMsg.indexOf('cancel') !== -1) {
            invoked = false;
            abortUnconfirmedPayAttempt();
            setStatus('已取消支付，可再次支付或返回修改服务信息', false);
            setGatewayButton('打开微信支付', false);
            setCheckoutButton('重新支付', false);
            return;
        }
        invoked = false;
        showPollRecovery({
            message: '暂时无法确认微信支付结果，请核对支付应用或稍后刷新确认，请勿重复付款。'
        });
        poller.poll();
    }

    if (payNowButton) payNowButton.addEventListener('click', invokePayment);

    var recoveryLink = document.getElementById('wechatJsapiRecoveryLink');
    if (recoveryLink) {
        recoveryLink.addEventListener('click', function () {
            abortUnconfirmedPayAttempt();
        });
    }

    if (window.WeixinJSBridge) {
        window.setTimeout(invokePayment, 150);
    } else {
        document.addEventListener('WeixinJSBridgeReady', function () {
            window.setTimeout(invokePayment, 150);
        });
    }

    tick();
    // 4s：check-status 限流 10 次/30s，3s 会贴满预算（守卫 PaymentChannelHardeningContractTest）
    poller.start();
})();
