/**
 * Admin 退款审核页（WeUI + common.css · 2026-06-10）
 *
 * 静态 <dialog id="reviewModal"> 在视图中渲染，JS 仅负责 open/close 与提交。
 * 详情视图复用 components.js 的 window.showModal({ bodyNode })。
 */
const secureActions = window.AdminSecureActions.create();

function notify(message, type) {
    if (typeof window.showToast === 'function') window.showToast(message, type || 'info');
}

function infoRow(label, value) {
    const dt = document.createElement('dt');
    const dd = document.createElement('dd');
    dt.textContent = label;
    dd.textContent = (value === undefined || value === null || value === '') ? '—' : String(value);
    return [dt, dd];
}

function appendInfoRow(list, label, value) {
    const row = infoRow(label, value);
    list.appendChild(row[0]);
    list.appendChild(row[1]);
}

const STATUS_NAMES = {
    pending: '待审核', approved: '已批准', rejected: '已拒绝',
    completed: '已完成', failed: '失败', refunding: '退款中'
};

let pendingReview = null;
let previousReviewFocus = null;
let reviewSubmitting = false;
let reviewFundsOutcomeLocked = false;
let focusedIndex = -1;
let focusedScrollY = 0;

function focusedRecords() {
    return Array.from(document.querySelectorAll('.decision-inspector'));
}

function syncFocusedNavigation(records) {
    const previous = document.querySelector('[data-action="focused-previous"]');
    const next = document.querySelector('[data-action="focused-next"]');
    if (previous) {
        previous.disabled = focusedIndex <= 0;
        previous.setAttribute('aria-disabled', previous.disabled ? 'true' : 'false');
    }
    if (next) {
        next.disabled = focusedIndex < 0 || focusedIndex >= records.length - 1;
        next.setAttribute('aria-disabled', next.disabled ? 'true' : 'false');
    }
}

function focusFocusedRecord(index, moveFocus, syncUrl) {
    const records = focusedRecords();
    if (!records.length) return;
    focusedIndex = Math.max(0, Math.min(index, records.length - 1));
    records.forEach((record, i) => record.setAttribute('aria-current', i === focusedIndex ? 'true' : 'false'));
    const record = records[focusedIndex];
    if (moveFocus !== false) {
        record.tabIndex = -1;
        record.focus({ preventScroll: true });
    }
    const decision = JSON.parse(record.dataset.decision || '{}');
    const status = document.getElementById('focusedReviewStatus');
    const boundary = records.length === 1
        ? ' · 当前队列仅此一条'
        : (focusedIndex === 0 ? ' · 已到第一条' : (focusedIndex === records.length - 1 ? ' · 已到最后一条' : ''));
    if (status) status.textContent = `第 ${focusedIndex + 1} / ${records.length} 条 · ${decision.recommended_action || '核对证据后处理'}${boundary}`;
    syncFocusedNavigation(records);
    if (syncUrl !== false) {
        const url = new URL(window.location.href);
        url.searchParams.set('selected', String((decision.safe_payload || {}).id || focusedIndex));
        history.replaceState({ focusedIndex, scrollY: window.scrollY }, '', url);
    }
}

function finishFocusedQueue() {
    focusedIndex = -1;
    const status = document.getElementById('focusedReviewStatus');
    if (status) status.textContent = '符合当前条件的退款已处理完。可查看全部退款，或切换状态。';
    document.querySelectorAll('[data-action="focused-previous"], [data-action="focused-next"]').forEach((button) => {
        button.disabled = true;
    });
    const url = new URL(window.location.href);
    url.searchParams.delete('selected');
    history.replaceState({ focusedIndex: -1, scrollY: window.scrollY }, '', url);
    const receipt = document.getElementById('adminActionReceipt');
    if (receipt) receipt.focus();
}

function removeFocusedRecord(completedId) {
    document.querySelectorAll('.decision-inspector').forEach((record) => {
        const decision = JSON.parse(record.dataset.decision || '{}');
        const recordId = String((decision.safe_payload || {}).id || '');
        if (recordId === completedId) record.remove();
    });
    const records = focusedRecords();
    if (!records.length) {
        finishFocusedQueue();
        return;
    }
    focusFocusedRecord(Math.min(focusedIndex, records.length - 1));
}

function moveFocusedRecord(delta) {
    focusedScrollY = window.scrollY;
    focusFocusedRecord((focusedIndex < 0 ? 0 : focusedIndex) + delta);
    window.scrollTo({ top: focusedScrollY });
}

function clearReviewError(field) {
    const error = document.getElementById('reviewError');
    const inputs = field ? [field] : [document.getElementById('adminNote'), document.getElementById('secPassword')];
    if (error) {
        error.textContent = '';
        error.hidden = true;
        error.inert = true;
        error.setAttribute('aria-hidden', 'true');
        error.removeAttribute('role');
    }
    inputs.forEach((input) => { if (input) input.removeAttribute('aria-invalid'); });
}

function showReviewError(message, field) {
    const error = document.getElementById('reviewError');
    if (error) {
        error.textContent = message;
        error.hidden = false;
        error.inert = false;
        error.setAttribute('aria-hidden', 'false');
        error.setAttribute('role', 'alert');
        error.setAttribute('aria-live', 'assertive');
    }
    if (field) {
        field.setAttribute('aria-invalid', 'true');
        field.focus();
    }
}

function showReviewModal(mode, req, sourceRecord) {
    if (reviewSubmitting) return;
    reviewFundsOutcomeLocked = false;
    const clickedIndex = sourceRecord ? focusedRecords().indexOf(sourceRecord) : -1;
    if (clickedIndex >= 0) focusFocusedRecord(clickedIndex, false);
    pendingReview = { mode, req };
    previousReviewFocus = document.activeElement;
    const modal = document.getElementById('reviewModal');
    if (!modal) return;
    document.getElementById('modalTitle').textContent =
        mode === 'approve' ? '批准退款' : mode === 'reject' ? '拒绝退款' : mode === 'retry' ? '重试退款' : '退款详情';
    const info = document.getElementById('voucherInfo');
    const consequence = mode === 'retry'
        ? '将再次向支付渠道提交退款。请先核对原退款记录，确认可以重试。'
        : mode === 'approve'
            ? '将向用户支付渠道发起退款。'
            : mode === 'reject'
                ? '将拒绝本次退款申请。'
                : '';
    info.replaceChildren();
    appendInfoRow(info, '卡券码', req.voucher_code);
    appendInfoRow(info, '金额', '¥' + Number(req.refund_amount).toFixed(2));
    appendInfoRow(info, '原因', req.refund_reason || '—');
    appendInfoRow(info, '状态', STATUS_NAMES[req.status] || req.status);
    if (consequence) appendInfoRow(info, '影响', consequence);
    const adminNote = document.getElementById('adminNote');
    const secPassword = document.getElementById('secPassword');
    const adminNoteLabel = document.getElementById('adminNoteLabel');
    const rejectNoteRequired = mode === 'reject';
    adminNote.value = '';
    secPassword.value = '';
    adminNote.required = rejectNoteRequired;
    adminNote.setAttribute('aria-required', rejectNoteRequired ? 'true' : 'false');
    adminNote.placeholder = rejectNoteRequired ? '请填写具体拒绝原因' : '审核备注，将记入审计日志';
    if (adminNoteLabel) adminNoteLabel.textContent = rejectNoteRequired ? '拒绝原因（必填）' : '备注（可选）';
    const reviewReceipt = document.getElementById('reviewActionReceipt');
    if (reviewReceipt) {
        reviewReceipt.replaceChildren();
        reviewReceipt.hidden = true;
    }
    clearReviewError();
    const confirmBtn = document.getElementById('confirmBtn');
    const fundsSensitive = mode === 'approve' || mode === 'retry';
    if (confirmBtn) {
        confirmBtn.textContent = mode === 'approve' ? '确认通过' : mode === 'reject' ? '确认拒绝' : mode === 'retry' ? '确认重试' : '确认';
        confirmBtn.classList.toggle('admin-btn--primary', !fundsSensitive);
        confirmBtn.classList.toggle('weui-btn_primary', !fundsSensitive);
        confirmBtn.classList.toggle('weui-btn_warn', fundsSensitive);
    }
    const canAdvance = req.status === 'pending';
    const actions = document.getElementById('reviewActions');
    const existingNext = document.getElementById('reviewNextBtn');
    if (existingNext) existingNext.remove();
    if (canAdvance && actions && confirmBtn) {
        const nextBtn = document.createElement('button');
        nextBtn.id = 'reviewNextBtn';
        nextBtn.type = 'button';
        nextBtn.className = fundsSensitive
            ? 'admin-btn weui-btn weui-btn_warn'
            : 'admin-btn weui-btn weui-btn_default';
        nextBtn.dataset.action = 'confirm-review-next';
        nextBtn.dataset.mode = mode;
        nextBtn.textContent = mode === 'approve' ? '通过并下一条' : '拒绝并下一条';
        actions.insertBefore(nextBtn, confirmBtn);
    }
    if (typeof modal.showModal === 'function') {
        modal.showModal();
    } else {
        modal.setAttribute('open', '');
    }
    document.getElementById('secPassword').focus();
}

function restoreReviewFocus() {
    if (previousReviewFocus && document.contains(previousReviewFocus) && typeof previousReviewFocus.focus === 'function') {
        previousReviewFocus.focus();
    }
    previousReviewFocus = null;
    pendingReview = null;
}

function closeReviewModal(allowDuringSubmission) {
    if (reviewSubmitting && allowDuringSubmission !== true) return;
    const modal = document.getElementById('reviewModal');
    const secPassword = document.getElementById('secPassword');
    if (secPassword) secPassword.value = '';
    reviewFundsOutcomeLocked = false;
    if (!modal) return;
    if (typeof modal.close === 'function') {
        try { modal.close(); } catch (e) { modal.removeAttribute('open'); restoreReviewFocus(); }
    } else {
        modal.removeAttribute('open');
        restoreReviewFocus();
    }
}

async function confirmReview(trigger, requestedMode, advance) {
    if (!pendingReview || reviewSubmitting || reviewFundsOutcomeLocked) return;
    const review = pendingReview;
    const mode = requestedMode || review.mode;
    const adminNote = document.getElementById('adminNote');
    if (mode === 'reject' && String(adminNote.value || '').trim() === '') {
        showReviewError('请填写具体拒绝原因后再继续。', adminNote);
        return;
    }
    const secPassword = document.getElementById('secPassword');
    const sec = secPassword.value;
    if (!sec) {
        showReviewError('请输入二级密码后再确认本次退款决定。', secPassword);
        return;
    }
    clearReviewError();
    const shouldAdvance = advance === true;
    reviewSubmitting = true;
    const btn = trigger || document.getElementById('confirmBtn');
    const orig = btn ? btn.textContent : '确认';
    const riskSubmitControls = Array.from(document.querySelectorAll(
        '#reviewModal [data-action="confirm-review"], #reviewModal [data-action="confirm-review-next"]'
    ));
    const modalControls = riskSubmitControls.concat(Array.from(document.querySelectorAll(
        '#reviewModal [data-action="close-modal"]'
    )));
    const disabledStates = modalControls.map((control) => control.disabled);
    let retainFundsOutcomeLock = false;
    riskSubmitControls.forEach((control) => { control.disabled = true; });
    modalControls.forEach((control) => {
        if (control.dataset.action === 'close-modal') control.disabled = true;
    });
    if (btn) { btn.disabled = true; btn.textContent = '处理中...'; }

    try {
        const body = new FormData();
        const backendAction = mode === 'retry' ? 'approve' : mode;
        body.append('request_id', review.req.id);
        body.append('action', backendAction);
        body.append('admin_note', adminNote.value || '');
        body.append('sec_password', sec);
        const completedId = String(review.req.id);
        const completionPolicy = shouldAdvance ? 'advance-next' : 'update-row';
        const actionOptions = {
            url: '?page=refund_review', body, trigger: btn, loadingText: '处理中...', completionPolicy,
            refresh: false, restoreFocus: false, fundsSensitive: mode !== 'reject', stateScope: document,
            receiptTarget: document.getElementById('reviewActionReceipt'),
            advanceNext: () => removeFocusedRecord(completedId),
            onResult: (result) => {
                const terminal = result.outcome === 'completed'
                    && (result.next_state === 'completed' || result.next_state === 'rejected');
                actionOptions.completionPolicy = terminal
                    ? (shouldAdvance ? 'advance-next' : 'update-row')
                    : '';
            },
            onSensitiveClear: () => { secPassword.value = ''; },
            onFieldError: (context) => {
                const field = context.data && context.data.field;
                const message = (context.data && context.data.message) || '审核未完成';
                showReviewError(message, field === 'admin_note' ? adminNote : (/二级密码/.test(message) ? secPassword : null));
            }
        };
        const data = await secureActions.run(actionOptions);
        secPassword.value = '';
        if (mode !== 'reject' && data.success && data.outcome !== 'completed') {
            // 资金动作已获得非终态回执时，旧弹窗的二级密码和操作语义都可能过期。
            // 保留回执和关闭路径，但禁止在刷新状态前从此弹窗再次提交。
            retainFundsOutcomeLock = true;
            reviewFundsOutcomeLocked = true;
        }
        if (data.success && data.outcome === 'completed' && pendingReview === review) {
            previousReviewFocus = null;
            closeReviewModal(true);
            if (!shouldAdvance) removeFocusedRecord(completedId);
            const refocusCurrentRecord = () => {
                const records = focusedRecords();
                if (!records.length) return;
                const current = records[Math.min(focusedIndex, records.length - 1)];
                if (current && typeof current.focus === 'function') current.focus({ preventScroll: true });
            };
            refocusCurrentRecord();
            window.setTimeout(refocusCurrentRecord, 0);
        }
    } catch (e) {
        const data = e && e.data ? e.data : {};
        if (mode !== 'reject' && (
            data.outcome === 'dispatch_outcome_unknown'
            || data.outcome === 'external_success_evidence_locked'
            || data.outcome === 'refresh-required'
        )) {
            retainFundsOutcomeLock = true;
            reviewFundsOutcomeLocked = true;
        }
        showReviewError('审核未完成：' + e.message + '。请核对当前记录与审计日志后再决定是否重试。', false);
    } finally {
        secPassword.value = '';
        if (!retainFundsOutcomeLock) {
            modalControls.forEach((control, index) => { control.disabled = disabledStates[index]; });
        }
        if (btn) btn.textContent = orig;
        reviewSubmitting = false;
        const modal = document.getElementById('reviewModal');
        if (modal && modal.open) {
            if (adminNote.getAttribute('aria-invalid') === 'true') adminNote.focus();
            else if (secPassword.getAttribute('aria-invalid') === 'true') secPassword.focus();
            else if (retainFundsOutcomeLock) {
                const receipt = document.getElementById('reviewActionReceipt');
                if (receipt) receipt.focus();
            } else if (btn && !btn.disabled) btn.focus();
        }
    }
}

async function retryRefund(id, req) {
    // 重试也走 review modal（mode=retry），由 confirmReview 走统一的二级密码 + 接口路径
    showReviewModal('retry', req || { id });
}

function viewDetail(req) {
    if (typeof window.showModal !== 'function') return;
    const body = document.createElement('dl');
    appendInfoRow(body, '卡券码', req.voucher_code);
    appendInfoRow(body, '金额', '¥' + Number(req.refund_amount).toFixed(2));
    appendInfoRow(body, '状态', STATUS_NAMES[req.status] || req.status);
    appendInfoRow(body, '原因', req.refund_reason || '—');
    appendInfoRow(body, '备注', req.admin_note || '—');
    appendInfoRow(body, '申请时间', req.created_at);
    appendInfoRow(body, '处理时间', req.refund_time || req.approved_at || req.updated_at || '—');
    window.showModal({
        id: 'refundDetailModal',
        title: '退款详情',
        bodyNode: body,
        confirmText: '关闭',
        onConfirm: function () { window.closeModal('refundDetailModal'); }
    });
}

document.addEventListener('click', (e) => {
    const el = e.target.closest('[data-action]');
    if (!el) return;
    const action = el.dataset.action;
    if (action === 'inspect-decision') {
        const record = el.closest('.decision-inspector');
        const decision = JSON.parse((record && record.dataset.decision) || '{}');
        const evidence = decision.evidence || {};
        const body = document.createElement('dl');
        appendInfoRow(body, `原支付 / ${evidence.refund_label || '退款'}`, `${evidence.original_amount || '—'} / ${evidence.refund_amount || '—'}`);
        appendInfoRow(body, '渠道 / 原因', `${evidence.channel || '—'} · ${evidence.reason || '—'}`);
        appendInfoRow(body, '执行口径', evidence.execution_scope || '—');
        if (evidence.partial_claim_hint) appendInfoRow(body, '诉求提示', evidence.partial_claim_hint);
        appendInfoRow(body, '风险', decision.risk);
        appendInfoRow(body, '建议', decision.recommended_action);
        appendInfoRow(body, '审计', decision.audit_summary);
        appendInfoRow(body, '历史', (decision.history || []).map(item => `${item.label} ${item.at}`).join('；'));
        window.showModal({ id: 'refundDecisionInspector', title: '退款决策证据', bodyNode: body, confirmText: '关闭', onConfirm: () => window.closeModal('refundDecisionInspector') });
    } else if (action === 'review') {
        const req = JSON.parse(el.dataset.req);
        showReviewModal(el.dataset.mode, req, el.closest('.decision-inspector'));
    } else if (action === 'retry') {
        var req;
        try { req = JSON.parse(el.dataset.req); } catch (err) { req = { id: el.dataset.id }; }
        retryRefund(el.dataset.id, req);
    } else if (action === 'detail') {
        viewDetail(JSON.parse(el.dataset.req));
    } else if (action === 'close-modal') {
        closeReviewModal();
    } else if (action === 'confirm-review') {
        confirmReview(el);
    } else if (action === 'confirm-review-next') {
        confirmReview(el, el.dataset.mode, true);
    } else if (action === 'focused-previous') {
        moveFocusedRecord(-1);
    } else if (action === 'focused-next') {
        moveFocusedRecord(1);
    }
});

document.addEventListener('DOMContentLoaded', () => {
    const firstInvalidFilter = document.querySelector('[aria-invalid="true"]');
    if (firstInvalidFilter) {
        const errorSummary = document.getElementById('refundFilterErrors');
        firstInvalidFilter.focus({ preventScroll: true });
        (errorSummary || firstInvalidFilter).scrollIntoView({ block: 'center' });
    }
    const modal = document.getElementById('reviewModal');
    if (modal) {
        modal.addEventListener('close', restoreReviewFocus);
        modal.addEventListener('cancel', (e) => {
            if (reviewSubmitting) e.preventDefault();
        });
        // <form method="dialog"> 内无 type=submit 按钮时，二级密码框按 Enter 触发浏览器隐式提交，
        // 对话框直接关闭、输入静默丢弃。拦截 submit 统一走 confirmReview：回车 = 确认。
        const form = modal.querySelector('form');
        if (form) {
            form.addEventListener('submit', (e) => {
                e.preventDefault();
                confirmReview();
            });
        }
        const adminNote = document.getElementById('adminNote');
        if (adminNote) adminNote.addEventListener('input', () => clearReviewError(adminNote));
        const password = document.getElementById('secPassword');
        if (password) password.addEventListener('input', () => clearReviewError(password));
    }
    const selected = new URL(window.location.href).searchParams.get('selected');
    const records = focusedRecords();
    const selectedIndex = records.findIndex((record) => {
        const decision = JSON.parse(record.dataset.decision || '{}');
        return String((decision.safe_payload || {}).id || '') === selected;
    });
    if (records.length) focusFocusedRecord(selectedIndex >= 0 ? selectedIndex : 0, false, selectedIndex >= 0);
});
