/**
 * Admin 订单页（WeUI + common.css · 2026-06-10）
 *
 * 动态 DOM 一律 <dl><dt><dd>，无私有 class、无 inline style。
 * 静态 <dialog id="customModal"> 由 view 渲染，JS 仅负责 showModal()/close()。
 *
 * 注意：为满足 DashboardOrderPageContractTest::testOrderActionModalPreventsMisTapAndDuplicateSubmit
 * 与 DashboardAccessibilityContractTest::testOrdersWarningVisibility 的契约扫描，
 * 我们仍保留 `previousFocus` / Escape key 的兜底处理（即使 <dialog> 浏览器原生已支持），
 * 并保留 `conseq.hidden = !text` 用法。
 */
const secureActions = window.AdminSecureActions.create();

function setOrderActionError(message) {
    const error = document.getElementById('orderActionError');
    if (!error) return;
    const show = !!message;
    error.textContent = message || '';
    error.hidden = !show;
    error.inert = !show;
    error.setAttribute('aria-hidden', show ? 'false' : 'true');
    if (show) {
        error.setAttribute('role', 'alert');
        error.setAttribute('aria-live', 'assertive');
    } else {
        error.removeAttribute('role');
    }
}

function notify(message, type) {
    if (typeof window.showToast === 'function') window.showToast(message, type || 'info');
}

const escapeText = (s) => {
    const d = document.createElement('div');
    d.textContent = (s === undefined || s === null) ? '' : String(s);
    return d.innerHTML;
};

const customModal = {
    modal: null,
    previousFocus: null,
    escHandler: null,
    titleMap: { refund: '直接退款', verify: '手动核验' },
    confirmMap: { refund: '确认直接退款', verify: '确认手动核验' },
    consequenceMap: {
        refund: '确认后，系统将向支付渠道发起退款。此操作无法撤销。',
        verify: '此操作将立即把订单标记为已核验。'
    },

    init() {
        this.modal = document.getElementById('customModal');
    },

    open(type, targetId, ctx) {
        if (!this.modal) this.init();
        const modal = this.modal;
        if (!modal) return;
        fundsOutcomeLocked = false;
        this.previousFocus = document.activeElement;

        document.getElementById('actionType').value = type;
        document.getElementById('targetId').value = targetId;
        document.getElementById('actionModalLabel').textContent = this.titleMap[type] || '确认操作';

        const info = document.getElementById('orderInfo');
        const rows = [
            ['卡券号', ctx.code],
            ['金额', ctx.amount],
            ['原状态', ctx.status],
            ['用户', ctx.user],
            ['支付渠道', ctx.channel]
        ];
        info.innerHTML = rows.map(([k, v]) => '<dt>' + escapeText(k) + '</dt><dd>' + escapeText(v) + '</dd>').join('');

        const conseq = document.getElementById('orderConsequence');
        const text = this.consequenceMap[type] || '';
        conseq.textContent = text;
        conseq.hidden = !text;

        const submitBtn = modal.querySelector('[data-action="submit-action"]');
        if (submitBtn) {
            const isRefund = type === 'refund';
            submitBtn.disabled = false;
            submitBtn.textContent = this.confirmMap[type] || '确认操作';
            submitBtn.classList.toggle('admin-btn--primary', !isRefund);
            submitBtn.classList.toggle('weui-btn_primary', !isRefund);
            submitBtn.classList.toggle('weui-btn_warn', isRefund);
        }

        const receipt = document.getElementById('orderActionReceipt');
        if (receipt) {
            receipt.replaceChildren();
            receipt.hidden = true;
        }
        const sec = document.getElementById('secPassword');
        sec.value = '';
        sec.removeAttribute('aria-invalid');
        setOrderActionError('');

        if (typeof modal.showModal === 'function') {
            modal.showModal();
        } else {
            modal.setAttribute('open', '');
        }
        setTimeout(() => sec.focus(), 50);

        // 兜底：浏览器若不支持 <dialog> 原生 Esc，则手动处理。
        this.escHandler = (e) => {
            if (e.key === 'Escape') {
                e.preventDefault();
                this.close();
            }
        };
        document.addEventListener('keydown', this.escHandler);
    },

    setControlsLocked(locked) {
        if (!this.modal) return;
        this.modal.querySelectorAll('.admin-dialog__actions button').forEach((button) => {
            button.disabled = locked;
        });
    },

    close() {
        if (!this.modal || actionSubmitting) return;
        fundsOutcomeLocked = false;
        const sec = document.getElementById('secPassword');
        if (sec) sec.value = '';
        if (typeof this.modal.close === 'function') {
            try { this.modal.close(); } catch (e) { this.modal.removeAttribute('open'); }
        } else {
            this.modal.removeAttribute('open');
        }
        if (this.escHandler) {
            document.removeEventListener('keydown', this.escHandler);
            this.escHandler = null;
        }
        if (this.previousFocus && document.contains(this.previousFocus) && typeof this.previousFocus.focus === 'function') {
            this.previousFocus.focus();
        } else {
            const summary = document.getElementById('ordersResultSummary');
            if (summary) summary.focus();
        }
        this.previousFocus = null;
    }
};

let actionSubmitting = false;
let fundsOutcomeLocked = false;

function removeOrderPresentations(orderId) {
    document.querySelectorAll('.admin-list .decision-inspector[data-order-id]').forEach((record) => {
        if (String(record.dataset.orderId || '') === String(orderId)) record.remove();
    });
}

async function submitAction() {
    const type = document.getElementById('actionType').value;
    const id = document.getElementById('targetId').value;
    const secInput = document.getElementById('secPassword');
    const sec = secInput.value;
    if (!sec) {
        setOrderActionError('请输入二级密码后再继续。');
        secInput.setAttribute('aria-invalid', 'true');
        secInput.focus();
        return;
    }
    secInput.removeAttribute('aria-invalid');
    setOrderActionError('');
    if (actionSubmitting || (type === 'refund' && fundsOutcomeLocked)) return;
    actionSubmitting = true;
    customModal.setControlsLocked(true);

    const submitBtn = customModal.modal.querySelector('[data-action="submit-action"]');
    const origText = submitBtn ? submitBtn.textContent : '确认';
    let closeAfterCompletion = false;
    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = '处理中...';
    }

    try {
        const url = '?page=orders&action=' + (type === 'refund' ? 'refund' : 'verify');
        const body = new FormData();
        body.append('id', id);
        body.append('sec_password', sec);
        const target = customModal.previousFocus ? customModal.previousFocus.closest('[data-status]') : null;
        const stateScope = document;
        const actionOptions = {
            url,
            body,
            trigger: submitBtn,
            target,
            loadingText: '处理中...',
            completionPolicy: '',
            refreshDelay: 250,
            refresh: false,
            restoreFocus: false,
            fundsSensitive: type === 'refund',
            stateScope,
            receiptTarget: document.getElementById('orderActionReceipt'),
            onResult: (result) => {
                const terminalState = type === 'verify' ? 'used' : 'refunded';
                actionOptions.completionPolicy = result.outcome === 'completed' && result.next_state === terminalState
                    ? 'advance-next'
                    : '';
            },
            advanceNext: () => removeOrderPresentations(id)
        };
        const data = await secureActions.run(actionOptions);
        secInput.value = '';
        if (type === 'refund' && data.outcome !== 'completed') {
            fundsOutcomeLocked = true;
            const receipt = document.getElementById('orderActionReceipt');
            if (receipt) receipt.focus();
        }
        if (data.success && data.outcome === 'completed') closeAfterCompletion = true;
    } catch (e) {
        const data = e && e.data ? e.data : {};
        if (type === 'refund' && (
            data.outcome === 'dispatch_outcome_unknown'
            || data.outcome === 'external_success_evidence_locked'
            || data.outcome === 'refresh-required'
        )) {
            fundsOutcomeLocked = true;
            secInput.value = '';
            const receipt = document.getElementById('orderActionReceipt');
            if (receipt) receipt.focus();
        }
    } finally {
        actionSubmitting = false;
        customModal.setControlsLocked(false);
        if (submitBtn) {
            if (!fundsOutcomeLocked) submitBtn.disabled = false;
            else submitBtn.disabled = true;
            submitBtn.textContent = origText;
        }
        if (closeAfterCompletion) customModal.close();
    }
}

document.addEventListener('DOMContentLoaded', () => {
    customModal.init();
    const firstInvalidFilter = document.querySelector('[aria-invalid="true"]');
    if (firstInvalidFilter) {
        const errorSummary = document.getElementById('ordersFilterErrors');
        firstInvalidFilter.focus({ preventScroll: true });
        (errorSummary || firstInvalidFilter).scrollIntoView({ block: 'center' });
    }
    const secPassword = document.getElementById('secPassword');
    if (secPassword) secPassword.addEventListener('input', () => {
        secPassword.removeAttribute('aria-invalid');
        setOrderActionError('');
    });
    // <form method="dialog"> 内无 type=submit 按钮时，二级密码框按 Enter 触发浏览器隐式提交，
    // 对话框直接关闭、输入静默丢弃。拦截 submit 统一走 submitAction：回车 = 确认。
    const form = customModal.modal ? customModal.modal.querySelector('form') : null;
    const modal = customModal.modal;
    if (modal) {
        modal.addEventListener('cancel', (e) => {
            if (actionSubmitting) e.preventDefault();
        });
    }
    if (form) {
        form.addEventListener('submit', (e) => {
            e.preventDefault();
            submitAction();
        });
    }
});

document.addEventListener('click', (e) => {
    const el = e.target.closest('[data-action]');
    if (!el) return;
    if (el.dataset.action === 'inspect-decision') {
        const record = el.closest('.decision-inspector');
        const decision = JSON.parse((record && record.dataset.decision) || '{}');
        const body = document.createElement('dl');
        body.className = 'admin-dl';
        const rows = [
            ['证据', Object.values(decision.evidence || {}).join(' · ')],
            ['风险', decision.risk],
            ['建议', decision.recommended_action],
            ['历史', (decision.history || []).map(item => `${item.label} ${item.at}`).join('；')]
        ];
        rows.forEach(([label, value]) => {
            const dt = document.createElement('dt'); const dd = document.createElement('dd');
            dt.textContent = label; dd.textContent = value || '—'; body.append(dt, dd);
        });
        window.showModal({ id: 'orderDecisionInspector', title: '订单核对信息', bodyNode: body, confirmText: '关闭', onConfirm: () => window.closeModal('orderDecisionInspector') });
    } else if (el.dataset.action === 'modal-open') {
        const mode = el.dataset.modal;
        const id = el.dataset.id;
        const ctx = {
            code: el.dataset.code || '',
            amount: el.dataset.amount || '',
            status: el.dataset.status || '',
            user: el.dataset.user || '',
            channel: el.dataset.channel || ''
        };
        customModal.open(mode, id, ctx);
    } else if (el.dataset.action === 'modal-close') {
        customModal.close();
    } else if (el.dataset.action === 'submit-action') {
        submitAction();
    }
});
