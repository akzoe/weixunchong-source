/**
 * Admin 系统页（WeUI + common.css · 2026-06-10）
 *
 * 动态 DOM 一律 <dl><dt><dd> 或 <table class="admin-table">；无 inline style。
 */
const secureActions = window.AdminSecureActions.create();

function setResult(el, success, msg) {
    if (!el) return;
    el.textContent = (success ? '成功：' : '失败：') + msg;
}

function setStat(id, count, amount) {
    const c = document.getElementById(id + 'Count');
    const a = document.getElementById(id + 'Amount');
    if (c) c.textContent = count;
    if (a) a.textContent = '¥' + amount.toFixed(2);
}

function notify(message, type) {
    if (typeof window.showToast === 'function') window.showToast(message, type || 'info');
}

async function fetchJson(url, init) {
    init = init || {};
    return secureActions.run({ url, method: init.method || 'POST', headers: init.headers, body: init.body, trigger: init.trigger || null, loadingText: init.loadingText, feedback: init.feedback === true, completionPolicy: init.completionPolicy, refreshSummary: init.refreshSummary, restoreFocus: false });
}

function requestSecondaryPassword(title, description, confirmText) {
    return new Promise((resolve) => {
        if (typeof window.showModal !== 'function') {
            notify('安全确认组件加载失败，请刷新页面', 'error');
            resolve(null);
            return;
        }
        const inputId = 'securePasswordInput' + Date.now();
        const errorId = inputId + 'Error';
        const body = document.createElement('div');
        const desc = document.createElement('p');
        const field = document.createElement('div');
        const label = document.createElement('label');
        const input = document.createElement('input');
        const error = document.createElement('p');
        desc.textContent = description || '';
        field.className = 'admin-field admin-field--stack';
        label.className = 'admin-field__label weui-label';
        label.setAttribute('for', inputId);
        label.textContent = '二级密码';
        input.id = inputId;
        input.className = 'admin-input weui-input';
        input.type = 'password';
        input.placeholder = '请输入二级密码';
        input.autocomplete = 'off';
        input.setAttribute('aria-label', '二级密码');
        input.setAttribute('aria-describedby', errorId);
        error.id = errorId;
        error.className = 'admin-alert admin-alert--danger';
        error.setAttribute('role', 'alert');
        error.setAttribute('aria-live', 'assertive');
        error.hidden = true;
        field.appendChild(label);
        field.appendChild(input);
        field.appendChild(error);
        body.appendChild(desc);
        body.appendChild(field);
        window.showModal({
            id: 'secureActionModal',
            title,
            bodyNode: body,
            confirmText: confirmText || '确认执行',
            onCancel: () => resolve(null),
            onConfirm: () => {
                const input = document.getElementById(inputId);
                const value = input ? input.value : '';
                if (!value) {
                    error.textContent = '请输入二级密码后再继续。';
                    error.hidden = false;
                    if (input) {
                        input.setAttribute('aria-invalid', 'true');
                        input.focus();
                    }
                    return;
                }
                window.closeModal('secureActionModal');
                resolve(value);
            }
        });
        setTimeout(() => {
            const input = document.getElementById(inputId);
            if (input) input.focus();
        }, 100);
        input.addEventListener('input', () => {
            input.removeAttribute('aria-invalid');
            error.hidden = true;
            error.textContent = '';
        });
    });
}

function requestScopeConfirmation(description) {
    return new Promise((resolve) => {
        if (typeof window.showModal !== 'function') {
            notify('安全确认组件加载失败，请刷新页面', 'error');
            resolve(false);
            return;
        }
        const body = document.createElement('p');
        body.textContent = description;
        window.showModal({
            id: 'secureActionModal',
            title: '执行退款补偿',
            bodyNode: body,
            confirmText: '确认执行退款补偿',
            onCancel: () => resolve(false),
            onConfirm: () => {
                window.closeModal('secureActionModal');
                resolve(true);
            }
        });
    });
}

let compensationScopeReady = false;
let latestCompensationScope = null;
let latestCompensationProof = null;

async function requireReadAccessPassword(confirmText) {
    return requestSecondaryPassword('查看敏感信息', '查看退款统计和最近操作日志需要二级密码。', confirmText);
}

function secureBody(secPassword) {
    const body = new FormData();
    body.append('sec_password', secPassword);
    return body;
}

function setCompensationEnabled(enabled) {
    compensationScopeReady = Boolean(enabled);
    const button = document.getElementById('retryRefundBtn');
    if (button) button.disabled = !compensationScopeReady;
}

function renderCompensationScope(scopeData) {
    const container = document.getElementById('compensationScope');
    if (!container) return false;
    container.replaceChildren();
    if (!scopeData || typeof scopeData !== 'object') {
        latestCompensationScope = null;
        container.textContent = '处理范围未采集，不能执行资金补偿。请刷新退款统计后重试。';
        return false;
    }

    const selectedCount = Number(scopeData.selected_count || 0);
    const codes = Array.isArray(scopeData.voucher_codes) ? scopeData.voucher_codes.filter(Boolean) : [];
    const details = document.createElement('dl');
    details.className = 'admin-dl';
    appendDefinition(details, '匹配条件', 'status=' + (scopeData.status || '未知') + '，按最早过期时间优先');
    appendDefinition(details, '全部候选', Number(scopeData.eligible_count || 0) + ' 条 / ¥' + Number(scopeData.eligible_amount || 0).toFixed(2));
    appendDefinition(details, '本批次范围', selectedCount + ' 条 / ¥' + Number(scopeData.selected_amount || 0).toFixed(2) + '（上限 ' + Number(scopeData.batch_limit || 0) + ' 条）');
    appendDefinition(details, '卡券号', codes.length > 0 ? codes.join('、') : '无');
    appendDefinition(details, '采集时间', scopeData.generated_at || '未采集');
    container.appendChild(details);
    latestCompensationScope = selectedCount > 0 && scopeData.scope_token ? {
        selected_count: selectedCount,
        selected_amount: Number(scopeData.selected_amount || 0),
        voucher_codes: codes,
        scope_token: String(scopeData.scope_token)
    } : null;
    latestCompensationProof = latestCompensationScope && scopeData.authorization_proof
        ? String(scopeData.authorization_proof)
        : null;
    return latestCompensationScope !== null && latestCompensationProof !== null;
}

async function loadRefundStats(trigger) {
    const secPassword = await requireReadAccessPassword('确认查看');
    if (!secPassword) {
        // 取消提示走 toast，不占用资金动作的专属反馈区，
        // 驻留的取消文案会在统计后续加载成功后仍挂在页面上误导。
        notify('已取消安全确认', 'info');
        return;
    }

    setCompensationEnabled(false);
    const scopeContainer = document.getElementById('compensationScope');
    if (scopeContainer) {
        scopeContainer.setAttribute('aria-busy', 'true');
        scopeContainer.textContent = '正在刷新资金补偿范围…';
    }
    const statsFeedback = document.getElementById('statsFeedback');
    if (statsFeedback) statsFeedback.textContent = '正在刷新退款统计…';
    try {
        const data = await fetchJson('?controller=system&action=getRefundStats', {
            method: 'POST',
            body: secureBody(secPassword), trigger: trigger, loadingText: '加载中...', feedback: false
        });
        if (!data.success) return;
        const s = data.stats;
        setStat('pending', s.pending_refund.count, s.pending_refund.amount);
        setStat('expired', s.expired_retry.count, s.expired_retry.amount);
        setStat('today', s.today_refunded.count, s.today_refunded.amount);
        const canExecute = renderCompensationScope(data.execution_scope);
        setCompensationEnabled(canExecute);
        setResult(document.getElementById('statsFeedback'), true, canExecute ? '统计加载完成，可核对范围后执行资金补偿' : '统计加载完成，当前没有可执行的资金补偿');
    } catch (e) {
        latestCompensationProof = null;
        renderCompensationScope(null);
        setCompensationEnabled(false);
        setResult(document.getElementById('statsFeedback'), false, '加载退款统计失败: ' + e.message);
        const statsFeedback = document.getElementById('statsFeedback');
        if (statsFeedback) statsFeedback.textContent += '。请检查网络后重新刷新退款统计';
    } finally {
        if (scopeContainer) scopeContainer.setAttribute('aria-busy', 'false');
    }
}

function compensationNextStep(detail) {
    if (detail.next_step) return detail.next_step;
    if (detail.status === 'success') return '无需操作；可按退款号复核';
    if (detail.status === 'skipped') return detail.refund_no ? '后台继续处理；请按退款号复核后再决定是否重试' : '刷新统计并核对当前状态';
    return '查看审计日志；确认状态后再重试';
}

function compensationEvidence(detail) {
    const evidence = [];
    if (detail.refund_no) evidence.push('退款号：' + detail.refund_no);
    if (detail.message) evidence.push('结果：' + detail.message);
    return evidence.length > 0 ? evidence.join('；') : '未提供';
}

function appendDefinition(dl, name, value) {
    const dt = document.createElement('dt');
    const dd = document.createElement('dd');
    dt.textContent = name;
    dd.textContent = String(value);
    dl.appendChild(dt);
    dl.appendChild(dd);
}

function createResultCards(rows, fields, ariaLabel) {
    const list = document.createElement('section');
    list.className = 'admin-list';
    list.setAttribute('aria-label', ariaLabel);
    rows.forEach(row => {
        const article = document.createElement('article');
        const hd = document.createElement('div');
        const bd = document.createElement('div');
        article.className = 'admin-list__item weui-form-preview';
        hd.className = 'weui-form-preview__hd';
        bd.className = 'weui-form-preview__bd';
        fields.forEach((field, index) => {
            const item = document.createElement('div');
            const label = document.createElement('label');
            const value = document.createElement(index === 0 ? 'em' : 'span');
            item.className = 'weui-form-preview__item';
            label.className = 'weui-form-preview__label';
            label.textContent = field[0];
            value.className = 'weui-form-preview__value';
            value.textContent = String(field[1](row));
            item.append(label, value);
            (index === 0 ? hd : bd).appendChild(item);
        });
        article.append(hd, bd);
        list.appendChild(article);
    });
    return list;
}

function renderCompensationOutcome(data, failureMessage) {
    const summary = document.getElementById('compensationSummary');
    const details = document.getElementById('compensationDetails');
    const recovery = document.getElementById('compensationRecovery');
    if (!summary || !details || !recovery) return;
    summary.replaceChildren();
    details.replaceChildren();

    if (failureMessage) {
        appendDefinition(summary, '结果', failureMessage);
        recovery.textContent = '请勿重复执行。先刷新退款统计，再查审计日志，确认后台是否仍在处理。';
        return;
    }

    const stats = data.stats || {};
    const rows = Array.isArray(data.details) ? data.details : (Array.isArray(stats.details) ? stats.details : []);
    ['total', 'success', 'failed', 'skipped'].forEach(key => appendDefinition(summary, key, Number(stats[key] || 0)));
    if (rows.length === 0) {
        details.textContent = '本批次无逐笔结果。';
    } else {
        details.appendChild(createResultCards(rows, [
            ['卡券号', detail => detail.voucher_code || '未知'],
            ['状态', detail => detail.status || '未知'],
            ['退款号 / 失败原因', compensationEvidence],
            ['下一步', compensationNextStep]
        ], '资金补偿逐笔结果'));
    }
    const requiresReview = Number(stats.failed || 0) + Number(stats.skipped || 0) > 0;
    recovery.textContent = requiresReview
        ? '下一步：不要立即重复执行；先查看审计日志并核对逐笔结果，再手动刷新退款统计。'
        : '下一步：' + (data.recommended_next_action || '刷新退款统计复核结果');
}

async function executeRefund(_modeIgnored) {
    const btn = document.getElementById('retryRefundBtn');
    const result = document.getElementById('compensationFeedback');
    let keepCompensationLocked = true;
    if (!compensationScopeReady) {
        setResult(result, false, '处理范围未加载或已过期，请先刷新退款统计');
        return;
    }
    const scope = latestCompensationScope;
    if (!scope || !latestCompensationProof) {
        setCompensationEnabled(false);
        setResult(result, false, '处理范围已失效，请重新刷新退款统计');
        return;
    }
    const scopeDescription = '本批次将处理 ' + scope.selected_count + ' 条，合计 ¥' + scope.selected_amount.toFixed(2)
        + '；卡券号：' + scope.voucher_codes.join('、') + '。执行时将校验签名范围；范围变化则拒绝。';
    if (!await requestScopeConfirmation(scopeDescription)) {
        setResult(result, false, '已取消资金补偿，未发生资金变化');
        return;
    }

    const origText = btn.textContent;
    setCompensationEnabled(false);
    btn.textContent = '执行中...';
    try {
        const body = new FormData();
        body.append('type', 'manual');
        body.append('authorization_proof', latestCompensationProof);
        body.append('scope_token', latestCompensationScope.scope_token);
        latestCompensationProof = null;

        const completionPolicy = 'refresh-summary';
        const data = await fetchJson('?controller=system&action=executeRefund', {
            method: 'POST', body, trigger: btn, loadingText: '执行中...', feedback: false, completionPolicy
        });
        renderCompensationOutcome(data);
        const resultStats = data.stats || {};
        const reviewCount = Number(resultStats.failed || 0) + Number(resultStats.skipped || 0);
        const resultMessage = reviewCount > 0 ? data.message + '，' + reviewCount + ' 条结果需要复核' : data.message;
        setResult(result, data.success && reviewCount === 0, resultMessage);
        if (data.success) {
            await loadRefundStats();
            if (reviewCount > 0) {
                setCompensationEnabled(false);
                setResult(document.getElementById('statsFeedback'), false, '批次含需复核结果；执行保持禁用，请核对后手动刷新退款统计');
            } else {
                keepCompensationLocked = false;
            }
            loadLogs();
        }
    } catch (e) {
        const failureKind = e && e.response ? '硬失败' : '网络失败';
        renderCompensationOutcome(e && e.data ? e.data : {}, failureKind + '：' + e.message);
        setResult(result, false, failureKind + ': ' + e.message);
    } finally {
        if (keepCompensationLocked) setCompensationEnabled(false);
        btn.textContent = origText;
    }
}

function renderLogResults(logs, container) {
    container.replaceChildren(createResultCards(logs, [
        ['时间', log => log.timestamp || '未记录'],
        ['操作', log => log.operation || '未记录'],
        ['详情', log => log.details || '未记录']
    ], '最近操作日志'));
}

async function loadLogs(trigger) {
    const container = document.getElementById('logContainer');
    const logsFeedback = document.getElementById('logsFeedback');
    if (!container) return;
    const secPassword = await requireReadAccessPassword('确认加载');
    if (!secPassword) {
        container.setAttribute('aria-busy', 'false');
        notify('已取消安全确认', 'info');
        return;
    }

    container.setAttribute('aria-busy', 'true');
    container.textContent = '加载中…';
    try {
        const body = secureBody(secPassword);
        body.append('type', 'operation');
        body.append('limit', '10');
        const data = await fetchJson('?controller=system&action=viewLogs', {
            method: 'POST',
            body, trigger: trigger, loadingText: '加载中...', feedback: false
        });
        if (data.success && data.logs.length > 0) {
            container.setAttribute('aria-busy', 'false');
            renderLogResults(data.logs, container);
            if (logsFeedback) setResult(logsFeedback, true, '日志加载完成');
            return;
        }
        container.setAttribute('aria-busy', 'false');
        container.textContent = '暂无操作日志';
        if (logsFeedback) setResult(logsFeedback, true, '暂无操作日志');
    } catch (e) {
        container.setAttribute('aria-busy', 'false');
        container.textContent = '加载失败: ' + e.message;
        container.textContent += '。请检查网络后重新刷新日志。';
        if (logsFeedback) setResult(logsFeedback, false, '日志加载失败: ' + e.message + '。请重新刷新日志');
    }
}

document.addEventListener('DOMContentLoaded', () => {
    const container = document.getElementById('logContainer');
    if (container) {
        container.setAttribute('aria-busy', 'false');
        container.textContent = '点击“刷新日志”后输入二级密码查看。';
    }
});

document.addEventListener('click', (e) => {
    const el = e.target.closest('[data-action]');
    if (!el) return;
    switch (el.dataset.action) {
        case 'load-refund-stats': loadRefundStats(el); break;
        case 'execute-refund':    executeRefund(el.dataset.mode); break;
        case 'load-logs':         loadLogs(el); break;
    }
});
