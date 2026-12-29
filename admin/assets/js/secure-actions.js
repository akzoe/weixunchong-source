(function () {
    'use strict';

    var DEFAULT_TIMEOUT_MS = 15000;

    function csrf() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.content : '';
    }

    function safeAdminContextUrl(candidate) {
        var path = '/app/admin/index.php';
        var query = window.location.search || '';
        if (typeof candidate === 'string'
            && candidate.indexOf(path) === 0
            && (candidate.length === path.length || candidate.charAt(path.length) === '?')
            && candidate.indexOf('#') === -1) {
            query = candidate.slice(path.length);
        }
        var source = new URLSearchParams(query);
        var target = new URLSearchParams();
        var page = source.get('page');
        if (['home', 'orders', 'refund', 'aftersales', 'system'].indexOf(page) !== -1) target.set('page', page);
        ['status', 'keyword', 'task', 'selected', 'date_from', 'date_to', 'amount_min', 'amount_max', 'channel', 'subject'].forEach(function (key) {
            var value = source.get(key);
            if (value !== null && value.length <= 120) target.set(key, value);
        });
        var pageNumber = source.get('p');
        if (/^[1-9][0-9]{0,5}$/.test(pageNumber || '') && Number(pageNumber) <= 100000) target.set('p', pageNumber);
        var query = target.toString();
        return '/app/admin/index.php' + (query ? '?' + query : '');
    }

    function ticket(url) {
        var params = new URLSearchParams(window.location.search || '');
        var keys = ['dt_k', 'dt_t', 'dt_s'];
        var pairs = keys.filter(function (key) { return params.has(key); })
            .map(function (key) { return key + '=' + encodeURIComponent(params.get(key)); });
        if (pairs.length !== keys.length || url.indexOf('dt_k=') !== -1) return url;
        return url + (url.indexOf('?') === -1 ? '?' : '&') + pairs.join('&');
    }

    class ProductionFetchAdapter {
        async send(request) {
            var response = await fetch(ticket(request.url), request.init);
            var data = await window.parseJsonOrFallback(response);
            return { response: response, data: data };
        }
    }

    class ControlledTestAdapter {
        constructor(results) { this.results = results || []; this.requests = []; }
        async send(request) {
            this.requests.push(request);
            if (!this.results.length) throw new Error('ControlledTestAdapter has no queued result');
            return this.results.shift();
        }
    }

    class AdminActionConfirmation {
        constructor(spec) {
            spec = spec || {};
            this.action = spec.action || '';
            this.risk = spec.risk || '';
            this.subject = spec.subject || '';
            this.consequence = spec.consequence || '';
            this.confirmText = spec.confirmText || '确认执行';
            this.completionPolicy = spec.completionPolicy || 'update-row';
        }
    }

    class AdminActionOutcome {
        constructor(data) {
            data = data || {};
            this.outcome = data.outcome || (data.success === false ? 'failed' : 'completed');
            this.next_state = data.next_state || '';
            this.audit_ref = data.audit_ref || '';
            this.funds_effect = data.funds_effect || '';
            this.recommended_next_action = data.recommended_next_action || '';
        }
    }

    function timeoutOutcome(fundsSensitive) {
        return {
            success: false,
            timed_out: true,
            outcome: 'timed-out',
            funds_effect: fundsSensitive ? 'unknown' : 'not-confirmed',
            message: fundsSensitive
                ? '请求已超时，资金结果未知。请先刷新当前状态，再决定是否重试。'
                : '请求已超时，操作结果尚未确认。请先刷新当前状态后再试。',
            recommended_next_action: fundsSensitive
                ? '刷新当前资金状态后再决定是否重试'
                : '刷新当前状态后再试'
        };
    }

    function timeoutError(fundsSensitive) {
        var data = timeoutOutcome(fundsSensitive);
        return Object.assign(new Error(data.message), {
            name: 'AdminActionTimeoutError',
            code: 'ADMIN_ACTION_TIMEOUT',
            timedOut: true,
            handled: true,
            data: data
        });
    }

    function refreshRequiredOutcome() {
        return {
            success: false,
            skipped: true,
            outcome: 'refresh-required',
            funds_effect: 'unknown',
            message: '资金结果仍未知，请先刷新当前状态，再决定是否重试。',
            recommended_next_action: '先刷新当前资金状态'
        };
    }

    function networkFailureOutcome(fundsSensitive) {
        return {
            success: false,
            outcome: 'network-error',
            funds_effect: fundsSensitive ? 'unknown' : 'not-confirmed',
            message: fundsSensitive
                ? '网络连接失败，资金结果未知。请先刷新当前状态，再决定是否重试。'
                : '网络连接失败，操作结果尚未确认。请先刷新当前状态后再试。',
            recommended_next_action: fundsSensitive
                ? '刷新当前资金状态后再决定是否重试'
                : '刷新当前状态后再试'
        };
    }

    function fundsOutcomeRequiresStateRefresh(data) {
        if (!data || typeof data !== 'object') return false;
        var outcome = String(data.outcome || '');
        if (outcome === 'dispatch_outcome_unknown' || outcome === 'external_success_evidence_locked') return true;
        return data.success !== false && outcome !== '' && outcome !== 'completed';
    }

    function runRecoveryHook(options, hookName, context) {
        if (typeof options[hookName] !== 'function') return;
        try {
            options[hookName](context);
        } catch (_error) {
            // 恢复界面的异常不能覆盖已经确定的传输结果。
        }
    }

    function receiptTarget(target) {
        if (!target) return null;
        return typeof target === 'string' ? document.getElementById(target) : target;
    }

    function displayFundsEffect(value) {
        if (value === 'unknown') return '退款结果未知，资金状态待人工核对';
        if (value === 'not-confirmed') return '请求未确认完成，请刷新状态后再判断';
        return value;
    }

    function setButtonLoading(trigger, loadingText) {
        if (!trigger) return;
        trigger.dataset.adminOriginalText = trigger.textContent || '';
        trigger.disabled = true;
        trigger.setAttribute('aria-busy', 'true');
        if (trigger.classList) trigger.classList.add('weui-btn_loading');
        if (loadingText) {
            trigger.replaceChildren();
            var loading = document.createElement('i');
            loading.className = 'weui-loading';
            loading.setAttribute('aria-hidden', 'true');
            trigger.appendChild(loading);
            trigger.appendChild(document.createTextNode(' ' + loadingText));
        }
    }

    function restoreButton(trigger) {
        if (!trigger) return;
        trigger.disabled = false;
        trigger.removeAttribute('aria-busy');
        if (trigger.classList) trigger.classList.remove('weui-btn_loading');
        if (Object.prototype.hasOwnProperty.call(trigger.dataset, 'adminOriginalText')) {
            trigger.textContent = trigger.dataset.adminOriginalText;
            delete trigger.dataset.adminOriginalText;
        }
    }

    function renderReceiptInto(slot, data, errorMessage, focus) {
        if (!slot) return;
        data = data || {};
        var failed = Boolean(errorMessage) || data.success === false;
        var title = document.createElement('h2');
        var details = document.createElement('dl');
        var moneyState = displayFundsEffect(data.funds_effect) || (data.next_state === 'completed' || data.next_state === 'refunded'
            ? '资金状态已更新'
            : (data.next_state === 'rejected' || data.next_state === 'used' ? '未发生资金变化'
                : (failed ? '请求被拒绝，未确认发生操作' : '资金结果处理中，请按状态复核')));
        var rows = failed ? [
            ['发生了什么', errorMessage || data.message || '操作未完成'],
            ['资金是否变化', moneyState],
            ['审计引用', data.audit_ref || data.refund_no || '请核对审计日志'],
            ['下一步', data.recommended_next_action || '核对当前记录与审计日志后重试']
        ] : [
            ['发生了什么', data.message || '操作已完成'],
            ['资金是否变化', moneyState],
            ['审计引用', data.audit_ref || data.refund_no || '已记录'],
            ['下一步', data.recommended_next_action || '继续处理当前任务']
        ];
        title.textContent = failed ? '操作未完成' : '操作结果';
        details.className = 'weui-form-preview__bd admin-dl';
        rows.forEach(function (row) {
            var dt = document.createElement('dt');
            var dd = document.createElement('dd');
            dt.textContent = row[0];
            dd.textContent = row[1];
            details.appendChild(dt);
            details.appendChild(dd);
        });
        slot.replaceChildren(title, details);
        slot.hidden = false;
        if (focus && typeof slot.focus === 'function') slot.focus();
    }

    function renderPersistentReceipt(data, errorMessage, target) {
        var pageSlot = document.getElementById('adminActionReceipt');
        var activeSlot = receiptTarget(target);
        if (activeSlot !== null && activeSlot !== pageSlot) {
            if (pageSlot) {
                pageSlot.replaceChildren();
                pageSlot.hidden = true;
            }
            renderReceiptInto(activeSlot, data, errorMessage, true);
            return;
        }
        renderReceiptInto(pageSlot, data, errorMessage, true);
    }

    function applyCompletionPolicy(policy, options, data) {
        var target = options.target || (options.trigger && options.trigger.closest ? options.trigger.closest('[data-status]') : null);
        if (policy === 'update-row' && target && data.next_state) target.dataset.status = data.next_state;
        if (policy === 'remove-from-queue' && target) target.remove();
        if (policy === 'advance-next' && typeof options.advanceNext === 'function') options.advanceNext(data);
        if (policy === 'refresh-summary' && typeof options.refreshSummary === 'function') options.refreshSummary(data);
        if (policy === 'reload-fallback') setTimeout(function () { location.reload(); }, options.refreshDelay || 800);
    }

    class SecureAdminAction {
        constructor(adapter) {
            this.adapter = adapter || new ProductionFetchAdapter();
            this.busy = new WeakSet();
            this.refreshRequiredScopes = new WeakSet();
        }

        stateScope(options, trigger) {
            var scope = options.stateScope || trigger;
            return scope && (typeof scope === 'object' || typeof scope === 'function') ? scope : null;
        }

        requiresStateRefresh(options, trigger) {
            if (options.fundsSensitive !== true) return false;
            var scope = this.stateScope(options, trigger);
            return Boolean(
                (scope && this.refreshRequiredScopes.has(scope)) ||
                (trigger && trigger.dataset && trigger.dataset.adminStateRefreshRequired === 'true')
            );
        }

        markStateRefreshRequired(options, trigger) {
            var scope = this.stateScope(options, trigger);
            if (scope) this.refreshRequiredScopes.add(scope);
            if (trigger && trigger.dataset) trigger.dataset.adminStateRefreshRequired = 'true';
        }

        async run(options) {
            options = options || {};
            var trigger = options.trigger || null;
            if (this.requiresStateRefresh(options, trigger)) {
                var refreshRequired = refreshRequiredOutcome();
                renderPersistentReceipt(refreshRequired, refreshRequired.message, options.receiptTarget);
                if (options.feedback !== false) window.showToast(refreshRequired.message, 'warning');
                return refreshRequired;
            }
            if (trigger && this.busy.has(trigger)) return { skipped: true };
            var previousFocus = document.activeElement;
            var timeoutHandle = null;
            var controller = typeof AbortController === 'function' ? new AbortController() : null;
            if (trigger) {
                this.busy.add(trigger);
                setButtonLoading(trigger, options.loadingText);
            }
            var body = options.body || new FormData();
            if (body instanceof FormData) {
                if (!body.has('csrf_token')) body.append('csrf_token', csrf());
                if (options.secPassword && !body.has('sec_password')) body.append('sec_password', options.secPassword);
            }
            try {
                var timeoutMs = Number(options.timeoutMs) > 0 ? Number(options.timeoutMs) : DEFAULT_TIMEOUT_MS;
                var request = {
                    url: options.url,
                    init: {
                        method: options.method || 'POST',
                        headers: Object.assign({
                            'X-Requested-With': 'XMLHttpRequest',
                            'Accept': 'application/json',
                            'X-CSRF-Token': csrf()
                        }, options.headers || {}),
                        body: body,
                        signal: controller ? controller.signal : undefined
                    }
                };
                var timeout = new Promise(function (_resolve, reject) {
                    timeoutHandle = setTimeout(function () {
                        reject(timeoutError(options.fundsSensitive === true));
                        if (controller) controller.abort();
                    }, timeoutMs);
                });
                var result = await Promise.race([this.adapter.send(request), timeout]);
                var response = result.response;
                var data = result.data || {};
                if (window.shouldRefreshAuth(response, data)) {
                    var authMessage = data.message || '登录已过期，请重新登录后继续当前任务';
                    var authContext = { kind: 'auth', response: response, data: data };
                    runRecoveryHook(options, 'onSensitiveClear', authContext);
                    runRecoveryHook(options, 'onAuthError', authContext);
                    renderPersistentReceipt(data, authMessage, options.receiptTarget);
                    if (options.feedback !== false) window.showToast(authMessage, 'warning');
                    setTimeout(function () {
                        var redirect = safeAdminContextUrl(data.redirect);
                        if (redirect && typeof location.assign === 'function') {
                            location.assign(redirect);
                            return;
                        }
                        location.reload();
                    }, 800);
                    throw Object.assign(new Error(authMessage), { handled: true, response: response, data: data });
                }
                if (!response.ok) {
                    var errorMessage = data.message || ('请求失败：HTTP ' + response.status);
                    var fieldContext = { kind: 'field', response: response, data: data };
                    runRecoveryHook(options, 'onSensitiveClear', fieldContext);
                    renderPersistentReceipt(data, errorMessage, options.receiptTarget);
                    runRecoveryHook(options, 'onFieldError', fieldContext);
                    if (options.fundsSensitive === true && fundsOutcomeRequiresStateRefresh(data)) {
                        this.markStateRefreshRequired(options, trigger);
                    }
                    if (options.feedback !== false) window.showToast(errorMessage, 'error');
                    throw Object.assign(new Error(errorMessage), { handled: true, response: response, data: data });
                }
                var outcome = new AdminActionOutcome(data);
                data.outcome = outcome.outcome;
                data.next_state = outcome.next_state;
                data.audit_ref = outcome.audit_ref;
                data.funds_effect = outcome.funds_effect;
                data.recommended_next_action = outcome.recommended_next_action;
                renderPersistentReceipt(data, '', options.receiptTarget);
                if (options.feedback !== false) window.showToast(data.message || options.successMessage || '操作成功', data.success === false ? 'error' : 'success');
                if (typeof options.onResult === 'function') await options.onResult(data, response);
                if (options.fundsSensitive === true && fundsOutcomeRequiresStateRefresh(data)) {
                    this.markStateRefreshRequired(options, trigger);
                }
                if (data.success !== false && data.outcome === 'completed' && options.completionPolicy) applyCompletionPolicy(options.completionPolicy, options, data);
                if (data.success !== false && data.outcome === 'completed' && options.refresh === 'page') applyCompletionPolicy('reload-fallback', options, data);
                return data;
            } catch (error) {
                if (error.timedOut) {
                    if (options.fundsSensitive === true) this.markStateRefreshRequired(options, trigger);
                    renderPersistentReceipt(error.data, error.data.message, options.receiptTarget);
                    if (options.feedback !== false) window.showToast(error.data.message, 'warning');
                } else if (!error.handled) {
                    var networkFailure = networkFailureOutcome(options.fundsSensitive === true);
                    if (options.fundsSensitive === true) this.markStateRefreshRequired(options, trigger);
                    error.data = networkFailure;
                    renderPersistentReceipt(networkFailure, networkFailure.message, options.receiptTarget);
                    if (options.feedback !== false) window.showToast('网络错误：' + error.message, 'error');
                }
                if (typeof options.onError === 'function') options.onError(error);
                throw error;
            } finally {
                if (timeoutHandle !== null) clearTimeout(timeoutHandle);
                if (trigger) {
                    this.busy.delete(trigger);
                    restoreButton(trigger);
                }
                if (options.restoreFocus !== false && previousFocus && document.contains(previousFocus) && typeof previousFocus.focus === 'function') previousFocus.focus();
            }
        }
    }

    window.AdminSecureActions = {
        ProductionFetchAdapter: ProductionFetchAdapter,
        ControlledTestAdapter: ControlledTestAdapter,
        AdminActionConfirmation: AdminActionConfirmation,
        AdminActionOutcome: AdminActionOutcome,
        SecureAdminAction: SecureAdminAction,
        create: function (adapter) { return new SecureAdminAction(adapter); },
        defaultTimeoutMs: DEFAULT_TIMEOUT_MS,
        csrf: csrf,
        ticket: ticket
    };
})();
