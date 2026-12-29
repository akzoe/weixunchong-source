/**
 * voucher/refund 页面行为
 *
 * P3 W3-1（2026-05-03）：从 views/pages/voucher/refund.php 内联抽出。
 * 职责：退款申请表单提交（AJAX），含客户端字数校验 + loading / toast 反馈。
 *
 * @minSupport IE10+ / Safari 8+ / Chrome 30+ (project baseline)
 *   使用 XMLHttpRequest + FormData，与项目最低兼容性对齐。
 */
(function () {
    'use strict';

    var form = document.getElementById('voucherRefundForm');
    if (!form) return;
    var submitButton = form.querySelector('button[type="submit"]');
    var requestPending = false;

    function getReasonTextarea() {
        return form.querySelector('[name="refund_reason"]');
    }

    function getReasonField(textarea) {
        return textarea && textarea.parentNode ? textarea.parentNode.parentNode : null;
    }

    function getReasonError() {
        return document.getElementById('refundReasonError');
    }

    function setSubmitBusy(busy) {
        if (!submitButton || !window.WXCPageUI) return;
        window.WXCPageUI.setSubmitLoading(busy, submitButton);
    }

    function safeRedirect(url) {
        if (!url) return false;
        try {
            return new URL(url, window.location.origin).origin === window.location.origin;
        } catch (e) {
            return false;
        }
    }

    function notify(message) {
        var tip = document.getElementById('voucherRefundFallbackTip');
        if (tip) {
            tip.hidden = false;
            tip.inert = false;
            tip.setAttribute('aria-hidden', 'false');
            tip.setAttribute('role', 'alert');
            tip.setAttribute('aria-live', 'assertive');
            tip.textContent = message;
        }
        if (window.WXCPageUI && typeof window.WXCPageUI.notify === 'function') {
            window.WXCPageUI.notify(message, 'voucherRefundFallbackTip');
        }
    }

    function finishRequest(message) {
        requestPending = false;
        setSubmitBusy(false);
        if (message) notify(message);
    }

    function markReasonInvalid(message) {
        var textarea = getReasonTextarea();
        if (!textarea) return;
        textarea.setAttribute('aria-invalid', 'true');
        var reasonField = getReasonField(textarea);
        if (reasonField) reasonField.classList.add('is-error');
        var reasonError = getReasonError();
        if (reasonError) reasonError.textContent = message;
        textarea.focus();
    }

    function reasonLength(textarea) {
        var field = textarea || getReasonTextarea();
        var trimmedValue = field ? field.value.trim() : '';
        return window.WXCTextareaCounter
            ? WXCTextareaCounter.characterLength(trimmedValue)
            : trimmedValue.length;
    }

    function syncReasonValidity(textarea) {
        textarea = textarea || getReasonTextarea();
        var length = reasonLength(textarea);
        if (!textarea) return length;
        textarea.setCustomValidity(length > 0 && length < 10
            ? '请填写至少 10 字的退款原因'
            : (length > 500 ? '退款原因不能超过 500 字' : ''));
        return length;
    }

    function clearReasonErrorState(textarea) {
        var field = textarea || getReasonTextarea();
        if (!field) return;
        field.removeAttribute('aria-invalid');
        var reasonField = getReasonField(field);
        if (reasonField) reasonField.classList.remove('is-error');
        var reasonError = getReasonError();
        if (reasonError) reasonError.textContent = '';
        syncReasonValidity(field);
    }

    function restoreReasonDraft(draft) {
        if (!draft) return;
        var textarea = getReasonTextarea();
        if (!textarea || textarea.value) return;
        textarea.value = draft;
        if (window.WXCTextareaCounter && typeof window.WXCTextareaCounter.autoInit === 'function') {
            window.WXCTextareaCounter.autoInit();
        }
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
        syncReasonValidity(textarea);
    }

    form.addEventListener('input', function (event) {
        if (!event.target || event.target.name !== 'refund_reason') return;
        clearReasonErrorState(event.target);
    });

    form.addEventListener('invalid', function (event) {
        if (!event.target || event.target.name !== 'refund_reason') return;
        event.preventDefault();
        var length = reasonLength(event.target);
        markReasonInvalid(length > 500 ? '退款原因不能超过 500 字' : '请填写退款原因（至少 10 字）');
    }, true);

    syncReasonValidity();

    // W1-3（2026-05-06）：待使用服务仅全额退款，部分退款 UI/校验已移除（hidden refund_type=full）。
    form.addEventListener('submit', function (event) {
        event.preventDefault();
        if (requestPending) return;

        var textarea = getReasonTextarea();
        var trimmedLen = syncReasonValidity(textarea);
        if (trimmedLen < 10) {
            markReasonInvalid('请填写退款原因（至少 10 字）');
            return;
        }
        if (trimmedLen > 500) {
            markReasonInvalid('退款原因不能超过 500 字');
            return;
        }

        var reasonDraft = textarea ? textarea.value : '';
        requestPending = true;
        setSubmitBusy(true);

        var xhr = new XMLHttpRequest();
        xhr.open('POST', form.action, true);
        xhr.timeout = 15000;
        // FR-007：csrf-interceptor.js 不拦截原生 XHR，显式注入 token
        var csrfMeta = document.querySelector('meta[name="csrf-token"]');
        if (csrfMeta && csrfMeta.content) {
            xhr.setRequestHeader('X-CSRF-Token', csrfMeta.content);
        }
        var unknownResult = '暂时无法确认退款申请是否已提交。请先刷新页面查看退款记录，避免重复提交。';
        xhr.onload = function () {
            var res = {};
            try { res = JSON.parse(xhr.responseText || '{}'); } catch (e) {}
            if (xhr.status >= 200 && xhr.status < 300 && res.success) {
                finishRequest(res.message || '提交成功');
                setTimeout(function () { window.location.reload(); }, 900);
                return;
            }
            if (xhr.status === 401 && res.redirect && safeRedirect(res.redirect)) {
                finishRequest(res.message || '登录已过期，正在跳转');
                window.location.href = res.redirect;
                return;
            }
            restoreReasonDraft(reasonDraft);
            finishRequest(xhr.status >= 500 ? unknownResult : (res.message || unknownResult));
        };
        xhr.onerror = xhr.ontimeout = xhr.onabort = function () {
            restoreReasonDraft(reasonDraft);
            finishRequest(unknownResult);
        };
        try {
            xhr.send(new FormData(form));
        } catch (error) {
            restoreReasonDraft(reasonDraft);
            finishRequest(unknownResult);
        }
    });
})();
