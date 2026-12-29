(function () {
    'use strict';

    function setCopyStatus(message, failed) {
        var status = document.getElementById('orderCopyStatus');
        if (status) {
            status.setAttribute('role', failed ? 'alert' : 'status');
            status.setAttribute('aria-live', failed ? 'assertive' : 'polite');
            status.setAttribute('aria-atomic', 'true');
            status.textContent = message;
            status.hidden = false;
            status.classList.toggle('weui-cells__tips_warn', !!failed);
            if (failed && typeof status.focus === 'function') {
                try { status.focus({ preventScroll: true }); } catch (e) { try { status.focus(); } catch (e2) {} }
            }
        }
        if (!failed && window.WXCPageUI && typeof window.WXCPageUI.toast === 'function') {
            window.WXCPageUI.toast(message);
        }
    }

    function fallbackCopy(text) {
        var textarea = document.createElement('textarea');
        textarea.value = text;
        textarea.className = 'u-offscreen';
        document.body.appendChild(textarea);
        textarea.select();
        var copied = false;
        try {
            copied = document.execCommand('copy') === true;
        } catch (error) {
            copied = false;
        } finally {
            document.body.removeChild(textarea);
        }
        return copied;
    }

    function copyText(text) {
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
            return navigator.clipboard.writeText(text).then(function () {
                return true;
            }).catch(function () {
                return fallbackCopy(text);
            });
        }
        return Promise.resolve(fallbackCopy(text));
    }

    document.addEventListener('click', function (event) {
        var control = event.target.closest('[data-order-copy-target]');
        if (!control) return;
        event.preventDefault();

        var target = document.querySelector(control.getAttribute('data-order-copy-target'));
        if (!target) {
            setCopyStatus('复制失败，请手动选择文案', true);
            return;
        }

        control.disabled = true;
        control.setAttribute('aria-busy', 'true');
        copyText(target.innerText || target.textContent || '').then(function (copied) {
            if (copied) {
                setCopyStatus(control.getAttribute('data-copy-toast') || '已复制', false);
            } else {
                setCopyStatus('复制失败，请手动选择文案', true);
            }
        }).catch(function () {
            setCopyStatus('复制失败，请手动选择文案', true);
        }).then(function () {
            control.disabled = false;
            control.setAttribute('aria-busy', 'false');
        });
    });

    var syncForm = document.getElementById('orderSyncForm');
    if (!syncForm || typeof window.fetch !== 'function') return;

    syncForm.addEventListener('submit', function (event) {
        event.preventDefault();
        var button = document.getElementById('orderSyncButton');
        var status = document.getElementById('orderSyncStatus');
        if (button && button.disabled) return;

        if (button) {
            button.disabled = true;
            button.setAttribute('aria-busy', 'true');
            button.textContent = '正在刷新素材…';
        }
        if (status) {
            status.textContent = '正在查询最新素材状态，请稍候。';
            status.hidden = false;
            status.classList.remove('weui-cells__tips_warn');
        }

        window.fetch(syncForm.action, {
            method: 'POST',
            body: new FormData(syncForm),
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        }).then(function (response) {
            return response.json();
        }).then(function (payload) {
            if (!payload || payload.success !== true) {
                throw new Error((payload && (payload.msg || payload.message)) || '同步失败，请稍后重试');
            }
            window.location.reload();
        }).catch(function (error) {
            if (status) {
                status.textContent = (error.message || '同步失败，请稍后重试') + '。订单信息已保留。请稍后刷新素材状态。';
                status.hidden = false;
                status.classList.add('weui-cells__tips_warn');
                if (typeof status.focus === 'function') {
                    try { status.focus({ preventScroll: true }); } catch (e) { try { status.focus(); } catch (e2) {} }
                }
            }
            if (button) {
                button.disabled = false;
                button.setAttribute('aria-busy', 'false');
                button.textContent = '刷新素材状态';
            }
        });
    });
})();
