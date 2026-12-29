/**
 * Dashboard shared UI components — WeUI + common.css runtime (2026-06-10)
 *
 * native HTML5 + WeUI + admin-* 类：
 *  - 模态用 <dialog>（dialog.showModal() 自带 focus trap、Esc、::backdrop）
 *  - Toast 用 <output id="adminFeedback"> live region（在 layout/header.php）
 *
 * Public API:
     *   showModal(opts)
 *   closeModal(id)
 *   showToast(message, type)
 *   window.parseJsonOrFallback(resp)
 *   window.shouldRefreshAuth(resp, data)
 */
(function () {
    'use strict';

    /* ── Shared fetch helpers（orders/refund/system 页共用） ── */

    async function parseJsonOrFallback(resp) {
        var text = await resp.text();
        if (text) { try { return JSON.parse(text); } catch (e) {} }
        return { success: false, message: '请求失败：HTTP ' + resp.status };
    }

    function shouldRefreshAuth(resp, data) {
        var message = data && data.message ? data.message : '';
        return resp.status === 401 || (
            resp.status === 403 && (
                !!(data && data.redirect) ||
                message.indexOf('权限已变更') !== -1 ||
                message.indexOf('权限不足') !== -1 ||
                message.indexOf('会话异常') !== -1
            )
        );
    }

    window.parseJsonOrFallback = parseJsonOrFallback;
    window.shouldRefreshAuth = shouldRefreshAuth;

    /* ── Toast ─────────────────────────────────────── */

    var feedbackTimer = null;
    function showToast(message, type) {
        var slot = document.getElementById('adminFeedback');
        var text = document.getElementById('adminFeedbackText');
        if (!slot || !text) {
            if (window.console) console.log('[admin]', type || 'info', message);
            return { dismiss: function () {} };
        }
        text.textContent = String(message || '');
        slot.setAttribute('aria-live', type === 'error' || type === 'warning' ? 'assertive' : 'polite');
        slot.classList.remove('weui-toptips_warn', 'weui-toptips_visible');
        if (type === 'error' || type === 'warning') slot.classList.add('weui-toptips_warn');
        slot.classList.add('weui-toptips_visible');
        slot.hidden = false;
        if (feedbackTimer) clearTimeout(feedbackTimer);
        feedbackTimer = setTimeout(function () {
            slot.classList.remove('weui-toptips_visible');
            slot.hidden = true;
        }, 4000);
        return {
            dismiss: function () {
                if (feedbackTimer) clearTimeout(feedbackTimer);
                slot.classList.remove('weui-toptips_visible');
                slot.hidden = true;
            }
        };
    }

    /* ── Modal (<dialog> element) ──────────────────── */

    function ensureDialogButtons(dlg) {
        var actions = dlg.querySelector('.admin-dialog__actions');
        if (!actions) return { cancelBtn: null, confirmBtn: null };
        var cancelBtn = actions.querySelector('[data-dialog-action="cancel"]');
        var confirmBtn = actions.querySelector('[data-dialog-action="confirm"]');
        if (!cancelBtn) {
            cancelBtn = document.createElement('button');
            cancelBtn.type = 'button';
            cancelBtn.className = 'admin-btn weui-btn weui-btn_default';
            cancelBtn.dataset.dialogAction = 'cancel';
            cancelBtn.textContent = '取消';
            actions.insertBefore(cancelBtn, confirmBtn || actions.firstChild);
        }
        if (!confirmBtn) {
            confirmBtn = document.createElement('button');
            confirmBtn.type = 'submit';
            confirmBtn.className = 'admin-btn admin-btn--primary weui-btn weui-btn_primary';
            confirmBtn.dataset.dialogAction = 'confirm';
            confirmBtn.textContent = '确认';
            actions.appendChild(confirmBtn);
        }
        return { cancelBtn: cancelBtn, confirmBtn: confirmBtn };
    }

    function ensureDialog(id) {
        var dlg = document.getElementById(id);
        if (dlg && dlg.tagName === 'DIALOG') {
            ensureDialogButtons(dlg);
            return dlg;
        }
        if (dlg) dlg.parentNode.removeChild(dlg);
        dlg = document.createElement('dialog');
        dlg.id = id;
        dlg.setAttribute('aria-labelledby', id + 'Title');
        dlg.setAttribute('aria-describedby', id + 'Body');
        dlg.innerHTML =
            '<form method="dialog">' +
                '<div class="weui-dialog">' +
                    '<div class="weui-dialog__hd"><h2 id="' + id + 'Title"></h2></div>' +
                    '<div class="weui-dialog__bd" id="' + id + 'Body"></div>' +
                    '<div class="weui-dialog__ft admin-dialog__actions">' +
                        '<button type="button" class="weui-dialog__btn weui-dialog__btn_default admin-btn weui-btn weui-btn_default" data-dialog-action="cancel">取消</button>' +
                        '<button type="submit" class="weui-dialog__btn weui-dialog__btn_primary admin-btn admin-btn--primary weui-btn weui-btn_primary" data-dialog-action="confirm">确认</button>' +
                    '</div>' +
                '</div>' +
            '</form>';
        document.body.appendChild(dlg);
        return dlg;
    }

    // 填充对话框内容
    function populateDialog(dlg, id, opts) {
        var titleEl = dlg.querySelector('#' + id + 'Title');
        if (titleEl) titleEl.textContent = opts.title || '';

        var bodyEl = dlg.querySelector('#' + id + 'Body');
        if (bodyEl) {
            if (opts.bodyText !== undefined && opts.bodyText !== null) {
                bodyEl.textContent = opts.bodyText;
            } else if (opts.bodyNode && opts.bodyNode.nodeType === 1) {
                bodyEl.replaceChildren(opts.bodyNode);
            } else {
                bodyEl.textContent = opts.body || '';
            }
        }

        var buttons = ensureDialogButtons(dlg);
        var cancelBtn = buttons.cancelBtn;
        var confirmBtn = buttons.confirmBtn;
        if (cancelBtn) {
            cancelBtn.textContent = opts.cancelText || '取消';
            cancelBtn.hidden = false;
            if (opts.showCancel === false) {
                cancelBtn.remove();
                cancelBtn = null;
            }
        }
        if (confirmBtn) {
            confirmBtn.textContent = opts.confirmText || '确认';
            confirmBtn.hidden = false;
            if (!opts.onConfirm) {
                confirmBtn.remove();
                confirmBtn = null;
            }
        }

        return { cancelBtn: cancelBtn, confirmBtn: confirmBtn };
    }

    // 恢复焦点
    function restoreFocus(previousFocus) {
        if (previousFocus && document.contains(previousFocus) && typeof previousFocus.focus === 'function') {
            previousFocus.focus();
        }
    }

    function showModal(opts) {
        opts = opts || {};
        var id = opts.id || 'dashboardModal';
        var dlg = ensureDialog(id);
        var previousFocus = document.activeElement;
        var buttons = populateDialog(dlg, id, opts);

        function onCancel(e) {
            e && e.preventDefault();
            dlg.open ? dlg.close('cancel') : closeModal(id);
        }
        function onConfirm(e) {
            e && e.preventDefault();
            typeof opts.onConfirm === 'function' && opts.onConfirm();
        }
        function onSubmit(e) {
            e && e.preventDefault();
            if (typeof opts.onConfirm === 'function') {
                onConfirm(e);
                return;
            }
            dlg.open ? dlg.close('programmatic') : closeModal(id);
        }
        function onClose() {
            var returnValue = dlg.returnValue;
            form && form.removeEventListener('submit', onSubmit);
            buttons.cancelBtn && buttons.cancelBtn.removeEventListener('click', onCancel);
            buttons.confirmBtn && buttons.confirmBtn.removeEventListener('click', onConfirm);
            dlg.removeEventListener('close', onClose);
            restoreFocus(previousFocus);
            // Esc（原生 dialog cancel）关闭时 returnValue 是空串而非 'cancel'；
            // 只有 closeModal() 的 'programmatic' 是确认路径，其余一律视为取消，
            // 否则 requestSecondaryPassword 这类 Promise 包装会永远挂起。
            if (returnValue !== 'programmatic' && typeof opts.onCancel === 'function') {
                opts.onCancel();
            }
        }

        var form = dlg.querySelector('form');
        form && form.addEventListener('submit', onSubmit);
        buttons.cancelBtn && buttons.cancelBtn.addEventListener('click', onCancel);
        buttons.confirmBtn && buttons.confirmBtn.addEventListener('click', onConfirm);
        dlg.addEventListener('close', onClose);

        dlg.returnValue = '';
        if (typeof dlg.showModal === 'function') {
            !dlg.open && dlg.showModal();
        } else {
            /* Fallback for ancient browsers */
            dlg.setAttribute('open', '');
        }
    }

    function closeModal(id) {
        id = id || 'dashboardModal';
        var dlg = document.getElementById(id);
        if (!dlg) return;
        if (typeof dlg.close === 'function' && dlg.open) {
            dlg.close('programmatic');
        } else {
            dlg.removeAttribute('open');
        }
    }

    /* ── data-confirm forms ────────────────────────── */

    document.addEventListener('submit', function (e) {
        var form = e.target.closest('form[data-confirm]');
        if (!form || form.dataset.confirmed === '1') return;
        e.preventDefault();
        showModal({
            id: 'dashboardConfirmModal',
            title: form.getAttribute('data-confirm-title') || '确认操作',
            bodyText: form.getAttribute('data-confirm') || '确认继续？',
            confirmText: '确认',
            onConfirm: function () {
                form.dataset.confirmed = '1';
                closeModal('dashboardConfirmModal');
                form.submit();
            }
        });
    });

    /* ── Exports ───────────────────────────────────── */

    window.showModal = showModal;
    window.closeModal = closeModal;
    window.showToast = showToast;
})();
