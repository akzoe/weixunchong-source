/**
 * buy-success.js — H5 匿名支付成功页交互
 *
 * 能力：
 *   1) 生成公众号引导 QR（使用 assets/weui/js/qrcode.js）
 *   2) 激活唯一的微信绑定主操作
 *   3) 处理中页交付状态轮询（pending/ready/failed 三态，见 /app/buy/claim-status）
 */
(function () {
  'use strict';

  var claimReadyAnnounced = false;

  function renderQrCode() {
    var box = document.getElementById('qrcode');
    if (!box) {
      return;
    }
    var url = box.getAttribute('data-qr') || '';
    if (!url) {
      requestClaimUrl(box);
      return;
    }
    setClaimLoading(box, false);
    activateClaimAction(url);
    try {
      // qrcode.js 实为 qrcanvas 库，全局只有 window.qrcanvas
      if (!window.qrcanvas || typeof window.qrcanvas.qrcanvas !== 'function') throw new Error('qr_library_missing');
      var canvas = window.qrcanvas.qrcanvas({ data: url, size: 180, correctLevel: 'M' });
      if (!canvas) throw new Error('qr_canvas_missing');
      box.innerHTML = '';
      box.appendChild(canvas);
      box.setAttribute('aria-label', '微信绑定二维码，请使用微信扫一扫');
    } catch (e) {
      // QR 库异常/缺失时降级为文本链接
      box.textContent = '';
      box.removeAttribute('role');
      box.removeAttribute('aria-label');
      var link = document.createElement('a');
      link.href = url;
      link.textContent = '二维码不可用，请使用此链接完成微信绑定';
      box.appendChild(link);
    }
    if (!claimReadyAnnounced) {
      claimReadyAnnounced = true;
      markClaimStatus('绑定链接已就绪，请用微信扫码或点击下方按钮。', false);
    }
  }

  function requestClaimUrl(box) {
    var endpoint = box.getAttribute('data-claim-endpoint') || '';
    if (!endpoint || !window.fetch) {
      setClaimLoading(box, false);
      markClaimStatus('无法生成绑定链接，请刷新重试。', true);
      activateRetryAction();
      return;
    }
    var meta = document.querySelector('meta[name="csrf-token"]');
    var body = new FormData();
    body.append('voucher_code', box.getAttribute('data-voucher-code') || '');
    var checkoutId = box.getAttribute('data-checkout-id') || '';
    if (checkoutId) {
      body.append('checkout_id', checkoutId);
    } else {
      body.append('order_number', box.getAttribute('data-order-number') || '');
    }
    body.append('csrf_token', meta ? meta.getAttribute('content') : '');

    window.fetch(endpoint, {
      method: 'POST',
      headers: { 'X-CSRF-Token': meta ? meta.getAttribute('content') : '' },
      credentials: 'same-origin',
      body: body
    }).then(function (resp) {
      return resp.json().then(function (payload) {
        return { ok: resp.ok, status: resp.status, payload: payload };
      });
    }).then(function (result) {
      var payload = result.payload;
      if (!result.ok || !payload || !payload.success || !payload.claimUrl) {
        setClaimLoading(box, false);
        markClaimStatus((payload && payload.message) || '领取入口生成失败，请刷新重试。', true);
        var csrfFailure = payload && payload.error_code === 'CSRF_INVALID';
        if (!csrfFailure && (result.status === 403 || result.status === 410)) activateOrdersAction();
        else activateRetryAction();
        return;
      }
      box.setAttribute('data-qr', payload.claimUrl);
      renderQrCode();
    }).catch(function () {
      setClaimLoading(box, false);
      markClaimStatus('网络异常，请刷新页面后重试。', true);
      activateRetryAction();
    });
  }

  function setClaimLoading(box, loading) {
    if (!box) return;
    box.setAttribute('aria-busy', loading ? 'true' : 'false');
    if (!loading) {
      var spinner = box.querySelector('.weui-loading');
      if (spinner) spinner.remove();
    }
  }

  function markClaimStatus(message, warning) {
    var status = document.getElementById('claimStatus');
    if (status) {
      status.textContent = message;
      status.classList.toggle('success-status-line--warning', !!warning);
    }
  }

  function activateClaimAction(url) {
    var action = document.getElementById('successPrimaryAction');
    if (!action || !url) return;
    action.href = url;
    action.textContent = '打开微信完成绑定';
    action.classList.remove('weui-btn_disabled');
    action.removeAttribute('aria-disabled');
    action.removeAttribute('aria-busy');
  }

  function activateRetryAction() {
    var action = document.getElementById('successPrimaryAction');
    if (!action) return;
    action.href = window.location.href;
    action.textContent = '刷新重试';
    action.classList.remove('weui-btn_disabled');
    action.removeAttribute('aria-disabled');
    action.removeAttribute('aria-busy');
  }

  function activateOrdersAction() {
    activateRetryAction();
    var action = document.getElementById('successPrimaryAction');
    if (!action) return;
    action.href = '/app/orders?status=todo';
    action.textContent = '查看我的订单';
  }

  function guardPendingPrimaryAction() {
    var action = document.getElementById('successPrimaryAction');
    if (!action) return;
    action.addEventListener('click', function (event) {
      if (action.getAttribute('aria-disabled') === 'true') event.preventDefault();
    });
  }

  function copyText(button) {
    var target = document.querySelector(button.getAttribute('data-copy-target') || '');
    var value = target ? (target.textContent || '').trim() : '';
    if (!value) return;
    var done = function () { markDeliveryCopyStatus(button.getAttribute('data-copy-toast') || '已复制'); };
    var fallback = function () {
      var input = document.createElement('textarea');
      input.value = value;
      input.setAttribute('readonly', 'readonly');
      input.className = 'u-offscreen';
      document.body.appendChild(input);
      input.select();
      var copied = false;
      try { copied = document.execCommand('copy'); } catch (ignore) {}
      document.body.removeChild(input);
      if (copied) done();
    };
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(value).then(done, fallback); else fallback();
  }

  function markDeliveryCopyStatus(message) {
    var status = document.getElementById('deliveryStatus');
    if (status) status.textContent = message;
  }

  function initOrderNumberCopy() {
    Array.prototype.forEach.call(document.querySelectorAll('[data-copy-target]'), function (button) {
      button.addEventListener('click', function () { copyText(button); });
    });
  }

  /**
   * 处理中页交付状态轮询：每 3s 查一次 /app/buy/claim-status，三态反馈：
   *   ready  → 凭证已落库，自动刷新（successPage 渲染成功页/跳转）
   *   failed → 补偿队列终态失败，停止轮询并提示联系客服
   *   pending→ 继续等待；约 2 分钟后停止并提示手动刷新
   */
  function initDeliveryPolling() {
    var box = document.querySelector('[data-poll-endpoint]');
    if (!box) {
      return;
    }
    var endpoint = box.getAttribute('data-poll-endpoint') || '';
    var checkoutId = box.getAttribute('data-checkout-id') || '';
    var recoveryId = box.getAttribute('data-recovery-id') || '';
    if (!endpoint || !checkoutId || !recoveryId) {
      return;
    }
    var statusEl = document.getElementById('deliveryStatus');
    var say = function (msg, warning) {
      if (statusEl) {
        statusEl.textContent = msg;
        statusEl.classList.toggle('success-status-line--warning', !!warning);
      }
    };
    function showDeliveryFailure(message, recoveryUrl) {
      var icon = document.getElementById('successHeroIcon');
      var title = document.getElementById('successHeroTitle');
      var desc = document.getElementById('successHeroDesc');
      var action = document.getElementById('successPrimaryAction');
      var exit = document.getElementById('successExitAction');
      if (icon) {
        icon.className = 'weui-icon-warn weui-icon_msg';
        icon.textContent = '';
      }
      if (title) title.textContent = '凭证生成失败';
      if (desc) desc.textContent = '订单已保留，请勿重复付款。';
      say(message, true);
      if (action) {
        action.href = recoveryUrl || '/app/';
        action.textContent = recoveryUrl ? '查看订单恢复说明' : '返回首页查看服务入口';
        action.classList.remove('weui-btn_disabled');
        action.removeAttribute('aria-disabled');
        action.removeAttribute('aria-busy');
      }
      if (exit) exit.hidden = true;
    }
    function showPollingFailure(message) {
      var icon = document.getElementById('successHeroIcon');
      var title = document.getElementById('successHeroTitle');
      var desc = document.getElementById('successHeroDesc');
      var action = document.getElementById('successPrimaryAction');
      if (icon) {
        icon.className = 'weui-icon-warn weui-icon_msg';
        icon.textContent = '';
      }
      if (title) title.textContent = '暂时无法刷新进度';
      if (desc) desc.textContent = '订单已保留，请勿重复付款。';
      say(message, true);
      if (action) {
        action.href = window.location.href;
        action.textContent = '刷新查看结果';
        action.classList.remove('weui-btn_disabled');
        action.removeAttribute('aria-disabled');
        action.removeAttribute('aria-busy');
      }
    }
    if (!window.fetch) {
      showPollingFailure('当前浏览器无法自动刷新进度，请手动刷新本页。');
      return;
    }
    var ticks = 0;
    var inFlight = false;
    var failureStreak = 0;
    function stopPolling() {
      clearInterval(timer);
      timer = null;
    }
    var timer = setInterval(function () {
      if (timer === null) return;
      ticks += 1;
      if (ticks > 40) {
        stopPolling();
        showPollingFailure('自动刷新已暂停。请刷新本页或稍后再试。');
        return;
      }
      if (inFlight) return;
      inFlight = true;
      window.fetch(endpoint + '?checkout_id=' + encodeURIComponent(checkoutId) + '&recovery_id=' + encodeURIComponent(recoveryId), { credentials: 'same-origin' })
        .then(function (resp) {
          if (timer === null) return;
          if (!resp.ok) throw new Error('claim_status_' + resp.status);
          return resp.json();
        })
        .then(function (payload) {
          if (timer === null) return;
          if (!payload || payload.success === false) throw new Error('claim_status_payload');
          failureStreak = 0;
          var state = payload.state;
          if (state === 'ready') {
            stopPolling();
            say('凭证已生成，正在刷新…');
            window.location.reload();
          } else if (state === 'failed') {
            stopPolling();
            showDeliveryFailure(
              '凭证未能生成。请保留页面中的订单号，并查看订单恢复说明。',
              typeof payload.recoveryUrl === 'string' ? payload.recoveryUrl : ''
            );
          } else if (state === 'pending') {
            say('正在创建凭证…', false);
          }
        })
        .catch(function () {
          if (timer === null) return;
          failureStreak += 1;
          if (failureStreak >= 3) {
            stopPolling();
            showPollingFailure('网络不稳定，已停止自动刷新。网络恢复后，请刷新本页。');
            return;
          }
          say('网络连接异常，正在重试（' + failureStreak + '/3）…', true);
        })
        .then(function () { inFlight = false; });
    }, 3000);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () {
      renderQrCode();
      guardPendingPrimaryAction();
      initOrderNumberCopy();
      initDeliveryPolling();
    });
  } else {
    renderQrCode();
    guardPendingPrimaryAction();
    initOrderNumberCopy();
    initDeliveryPolling();
  }
})();
