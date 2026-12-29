(function () {
  'use strict';

  function initMwebGuard() {
    var button = document.getElementById('mwebPayButton');
    var status = document.getElementById('wechatGatewayStatus');
    if (!button) return;
    if (/MicroMessenger/i.test(navigator.userAgent)) {
      var recovery = document.createElement('p');
      recovery.className = 'weui-cells__tips weui-cells__tips_warn';
      recovery.textContent = '微信里无法使用这种付款方式。请返回选择其他方式，或用手机浏览器打开本页。';
      button.replaceWith(recovery);
      return;
    }
    function disableMwebRetry() {
      button.setAttribute('aria-disabled', 'true');
      button.setAttribute('aria-busy', 'true');
      button.classList.add('weui-btn_disabled');
    }
    function markMwebAwaiting(event) {
      if (button.getAttribute('aria-disabled') === 'true') {
        if (event) event.preventDefault();
        return;
      }
      if (status) status.textContent = '正在打开微信支付，请在付款后返回本页确认结果。';
      disableMwebRetry();
      if (window.WXCCheckoutReturn) window.WXCCheckoutReturn.markAwaiting();
    }
    button.addEventListener('click', markMwebAwaiting);
    // 回到页面时不重开付款链接；结果只能经 checkout 状态确认。
    var returned = window.WXCCheckoutReturn && window.WXCCheckoutReturn.wasAwaitingOnLoad();
    var previouslyOpened = window.WXCGatewayHandoff && window.WXCGatewayHandoff.has('wechat_h5');
    if (previouslyOpened) {
      disableMwebRetry();
      if (status) status.textContent = '微信支付已打开过。请先确认付款结果，请勿重复付款。';
      if (returned) window.setTimeout(function () { window.WXCCheckoutReturn.confirm(); }, 0);
    } else if (button.getAttribute('data-auto-open') === '1'
      && window.WXCGatewayHandoff
      && window.WXCGatewayHandoff.claim('wechat_h5')) {
      window.setTimeout(function () { button.click(); }, 150);
    }
  }

  function initNativeQr() {
    var container = document.getElementById('qrcode');
    if (!container) return;

    var countdownEl = document.getElementById('countdownText');
    var statusEl = document.getElementById('statusText');
    var statusBlock = document.getElementById('statusBlock');
    var fallbackLink = document.getElementById('wechatQrFallbackLink');
    var remaining = 300;
    var paid = false;
    var finished = false;
    var tickTimer = null;
    var poller = null;

    function hideLoading() {
      var icon = statusBlock && statusBlock.querySelector('.weui-loading');
      // hidden 属性 + common.css 的 .weui-loading[hidden] 规则；is-hidden 类无 CSS 支撑
      if (icon) icon.hidden = true;
    }
    function formatTime(s) {
      return String(Math.floor(s / 60)).padStart(2, '0') + ':' + String(s % 60).padStart(2, '0');
    }
    function showQrRecovery(message) {
      if (finished) return;
      finished = true;
      if (tickTimer !== null) clearTimeout(tickTimer);
      if (poller) poller.stop();
      hideLoading();
      container.classList.add('is-expired');
      container.setAttribute('role', 'img');
      container.setAttribute('aria-label', '微信支付二维码暂时无法显示');
      if (statusEl) statusEl.textContent = message;
      if (fallbackLink) fallbackLink.hidden = false;
    }
    function goSuccess(voucherCode) {
      if (paid) return;
      paid = true;
      finished = true;
      if (tickTimer !== null) clearTimeout(tickTimer);
      if (poller) poller.stop();
      if (statusEl) statusEl.textContent = '支付成功';
      hideLoading();
      var params = new URLSearchParams({ checkout_id: container.getAttribute('data-checkout-id') || '' });
      if (voucherCode) params.set('voucher_code', voucherCode);
      setTimeout(function () { window.location.href = '/app/buy/success?' + params.toString(); }, 1200);
    }
    function tick() {
      if (finished) return;
      if (countdownEl) countdownEl.textContent = formatTime(Math.max(remaining, 0));
      if (remaining <= 0 && !paid) {
        if (poller) poller.stop();
        showQrRecovery('二维码已过期，付款结果可能仍在确认。请返回首页，稍后确认；请勿重复付款。');
        return;
      }
      remaining -= 1;
      tickTimer = setTimeout(tick, 1000);
    }

    var codeUrl = container.getAttribute('data-code-url') || '';
    if (!window.qrcanvas || !codeUrl) {
      showQrRecovery('二维码暂时无法显示，请刷新二维码或返回其他支付方式。');
      return;
    }
    try {
      var canvas = window.qrcanvas.qrcanvas({ data: codeUrl, size: 200, correctLevel: 'M' });
      if (!canvas) {
        showQrRecovery('二维码暂时无法显示，请刷新二维码或返回其他支付方式。');
        return;
      }
      container.innerHTML = '';
      container.appendChild(canvas);
      container.setAttribute('role', 'img');
      container.setAttribute('aria-label', '微信支付二维码，请使用微信扫一扫');
    } catch (e) {
      showQrRecovery('二维码暂时无法显示，请刷新二维码或返回其他支付方式。');
      return;
    }

    // 轮询状态机（间隔预算/终态消费/网络反馈）收敛在共享 poller，本页只接线
    poller = window.WXCPaymentPoller.createStatusPoller({
      checkStatusUrl: container.getAttribute('data-check-status-url') || '',
      setStatus: function (text) { if (statusEl) statusEl.textContent = text; },
      currentStatus: function () { return statusEl ? statusEl.textContent : ''; },
      onPaid: goSuccess,
      onRecovery: function (result) { showQrRecovery(result.message); }
    });
    tick();
    poller.start();
  }

  initMwebGuard();
  initNativeQr();
})();
