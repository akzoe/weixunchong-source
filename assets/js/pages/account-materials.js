(function () {
  'use strict';

  function safeReturnUrl() {
    var root = document.querySelector('[data-material-return-url]');
    var value = root ? root.getAttribute('data-material-return-url') : '';
    try {
      var parsed = new URL(value, window.location.origin);
      if (parsed.origin !== window.location.origin) return '/app/user/materials';
      var order = parsed.searchParams.get('n') || '';
      if (parsed.pathname === '/app/order' && /^(?:[0-9]{18}|[0-9]{14}[a-fA-F0-9]{8}(?:[a-fA-F0-9]{8})?)$/.test(order)) {
        return '/app/order?n=' + encodeURIComponent(order);
      }
    } catch (ignore) {}
    return '/app/user/materials';
  }

  function reloadOwnedProjection(form) {
    var card = form.closest('[data-material-card]');
    var anchor = card && /^material-[0-9]+$/.test(card.id || '') ? '#' + card.id : '';
    var target = safeReturnUrl() + anchor;
    window.setTimeout(function () {
      // A hash-only assign is a same-document navigation: the browser keeps the
      // stale card, so reload the projection the action just changed.
      if (target.split('#')[0] === window.location.pathname + window.location.search) {
        if (anchor) window.location.hash = anchor.slice(1);
        window.location.reload();
        return;
      }
      window.location.assign(target);
    }, 500);
  }

  if (/^#material-[0-9]+$/.test(window.location.hash || '')) {
    var restored = document.getElementById(window.location.hash.slice(1));
    if (restored) restored.focus();
  }

  var forms = document.querySelectorAll('[data-material-claim-form], [data-material-public-form], [data-material-expedite-form], [data-material-clue-form], [data-material-update-form]');

  function feedbackFor(node) {
    var card = node && node.closest ? node.closest('[data-material-card]') : null;
    return (card && card.querySelector('[data-material-feedback]')) || document.getElementById('materialClaimStatus');
  }

  function report(node, message, isError) {
    var status = feedbackFor(node);
    if (!status) return;
    status.hidden = false;
    status.textContent = message;
    status.className = 'weui-cells__tips' + (isError ? ' f-red' : ' f-green');
    if (status.scrollIntoView) status.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  }

  function publicUrl(value) {
    if (typeof value !== 'string' || !/^\/p\/[a-f0-9]{32}$/.test(value)) return '';
    return window.location.origin + value;
  }

  function copyPublicUrl(button) {
    var url = publicUrl(button.getAttribute('data-material-copy-public-url') || '');
    if (!url) {
      report(button, '公开链接已失效，请刷新后重试。', true);
      return;
    }
    function copied() { report(button, '公开链接已复制，请在微信里手动转发。', false); }
    function fallback() {
      var input = document.createElement('textarea');
      input.value = url;
      input.setAttribute('readonly', 'readonly');
      input.className = 'u-offscreen';
      document.body.appendChild(input);
      input.select();
      var ok = false;
      try { ok = document.execCommand('copy'); } catch (ignore) {}
      document.body.removeChild(input);
      if (ok) copied(); else report(button, '复制失败，请长按查看公开页链接后转发。', true);
    }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(url).then(copied, fallback);
    } else {
      fallback();
    }
  }

  Array.prototype.forEach.call(document.querySelectorAll('[data-material-copy-public-url]'), function (button) {
    button.addEventListener('click', function () { copyPublicUrl(button); });
  });

  function redirectToLogin(payload) {
    if (!payload || payload.login_url !== '/app/login?return=%2Fapp%2Fuser%2Fmaterials') return false;
    window.location.assign('/app/login?return=' + encodeURIComponent(safeReturnUrl()));
    return true;
  }

  function submitControl(form, event) {
    if (event && event.submitter && event.submitter.tagName === 'BUTTON') {
      return event.submitter;
    }
    var byForm = form.id
      ? document.querySelector('button[type="submit"][form="' + form.id + '"]')
      : null;
    return byForm || form.querySelector('button[type="submit"]');
  }

  Array.prototype.forEach.call(forms, function (form) {
    var requestUrl = form.getAttribute('data-recovery-request');
    var sendCode = requestUrl && form.querySelector('button[type="button"]');
    if (sendCode) sendCode.addEventListener('click', submitAction);
    form.addEventListener('submit', submitAction);

    function submitAction(event) {
      event.preventDefault();
      var requesting = event.type === 'click';
      var submit = requesting ? sendCode : submitControl(form, event);
      if (!submit || submit.disabled || form.getAttribute('aria-busy') === 'true') return;
      if (requesting && (!form.elements.order_number.reportValidity() || !form.elements.phone.reportValidity())) return;
      if (requestUrl) form.setAttribute('aria-busy', 'true');
      submit.disabled = true;
      submit.setAttribute('aria-busy', 'true');
      var original = submit.textContent;
      submit.textContent = '处理中…';

      // A named action field shadows HTMLFormElement.action. Read the attribute.
      var endpoint = requesting ? requestUrl : form.getAttribute('action') || '';
      var data = new FormData(form);
      if (requesting) data.delete('otp');
      var xhr = new XMLHttpRequest();
      xhr.open('POST', endpoint, true);
      xhr.setRequestHeader('Accept', 'application/json');
      xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
      xhr.timeout = 15000;
      xhr.onreadystatechange = function () {
        if (xhr.readyState !== 4) return;
        if (requestUrl) form.setAttribute('aria-busy', 'false');
        submit.disabled = false;
        submit.setAttribute('aria-busy', 'false');
        submit.textContent = original;
        var payload = null;
        try { payload = JSON.parse(xhr.responseText); } catch (ignore) {}
        if (xhr.status === 401 && requestUrl) {
          window.location.assign('/app/login?return=%2Fapp%2Fuser');
          return;
        }
        if (xhr.status === 401 && redirectToLogin(payload)) return;
        if (xhr.status >= 200 && xhr.status < 300 && payload && payload.success) {
          if (endpoint.indexOf('/materials/public') !== -1) {
            report(form, publicUrl(payload.public_url || '')
              ? '公开链接已生成。请复制链接，再在微信里手动转发。'
              : (payload.message || '公开状态已更新。'), false);
            // Closing, hiding contacts, recovery and withdrawal also change the
            // available links/actions. Reload the owner's stored projection.
            reloadOwnedProjection(form);
            return;
          }
          report(form, payload.message || '处理成功。', false);
          if (requestUrl) {
            if (requesting) form.elements.otp.focus();
            else window.location.assign('/app/order?n=' + encodeURIComponent(data.get('order_number').trim()));
            return;
          }
          if (endpoint.indexOf('/verify') !== -1 || endpoint.indexOf('/materials/clue') !== -1 || endpoint.indexOf('/materials/update') !== -1) {
            reloadOwnedProjection(form);
          }
          return;
        }
        report(form, (payload && payload.message) || '暂时无法处理，请核对信息后重试。', true);
      };
      xhr.onerror = xhr.ontimeout = function () {
        if (requestUrl) form.setAttribute('aria-busy', 'false');
        submit.disabled = false;
        submit.setAttribute('aria-busy', 'false');
        submit.textContent = original;
        report(form, '网络暂时不可用，请稍后重试。', true);
      };
      xhr.send(data);
    }
  });

}());
