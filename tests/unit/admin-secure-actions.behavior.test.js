'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

class FakeElement {
    constructor(document, id = '') {
        this.ownerDocument = document;
        this.id = id;
        this.textContent = '';
        this.disabled = false;
        this.hidden = true;
        this.dataset = {};
        this.attributes = new Map();
        this.children = [];
        this.classList = { add() {}, remove() {} };
    }

    setAttribute(name, value) { this.attributes.set(name, String(value)); }
    getAttribute(name) { return this.attributes.get(name) || null; }
    removeAttribute(name) { this.attributes.delete(name); }
    appendChild(child) { this.children.push(child); }
    replaceChildren(...children) { this.children = children; }
    focus() { this.ownerDocument.activeElement = this; }
}

function createHarness() {
    const elements = new Map();
    const timers = [];
    const toasts = [];
    const document = {
        activeElement: null,
        createElement() { return new FakeElement(document); },
        createTextNode(text) {
            var node = new FakeElement(document);
            node.textContent = String(text);
            return node;
        },
        getElementById(id) { return elements.get(id) || null; },
        querySelector(selector) {
            return selector === 'meta[name="csrf-token"]' ? { content: 'csrf-token' } : null;
        },
        contains() { return true; },
    };
    const receipt = new FakeElement(document, 'adminActionReceipt');
    elements.set(receipt.id, receipt);
    const modalReceipt = new FakeElement(document, 'modalReceipt');
    elements.set(modalReceipt.id, modalReceipt);
    const location = {
        search: '',
        assigned: '',
        reloadCount: 0,
        assign(url) { this.assigned = url; },
        reload() { this.reloadCount += 1; },
    };
    const sandbox = {
        AbortController,
        FormData,
        URLSearchParams,
        console,
        document,
        location,
        setTimeout(callback, delay) {
            const timer = { callback, delay };
            timers.push(timer);
            return timer;
        },
        clearTimeout(timer) {
            const index = timers.indexOf(timer);
            if (index >= 0) timers.splice(index, 1);
        },
    };
    sandbox.window = sandbox;
    sandbox.window.location = location;
    sandbox.window.parseJsonOrFallback = async () => ({});
    sandbox.window.shouldRefreshAuth = (response, data) => response.status === 401
        || (response.status === 403 && /权限不足/.test(data.message || ''));
    sandbox.window.showToast = (message, type) => toasts.push({ message, type });
    vm.createContext(sandbox);
    vm.runInContext(
        fs.readFileSync(path.resolve(__dirname, '../../admin/assets/js/secure-actions.js'), 'utf8'),
        sandbox
    );

    return {
        sandbox, elements,
        api: sandbox.window.AdminSecureActions,
        document,
        location,
        receipt,
        modalReceipt,
        timers,
        toasts,
        element(id) { return new FakeElement(document, id); },
        runTimer(delay) {
            const index = timers.findIndex((timer) => timer.delay === delay);
            assert.notEqual(index, -1, `missing ${delay}ms timer`);
            timers.splice(index, 1)[0].callback();
        },
    };
}

test('a delayed refund cannot alter the next refund dialog after dismissal', async () => {
    const { sandbox, elements, document, element, api } = createHarness();
    let finish;
    const service = api.create({ send: () => new Promise(resolve => { finish = resolve; }) });
    api.create = () => service;
    for (const key of ['Modal', 'ModalTitle', 'ModalDesc', 'Confirm', 'Password', 'Error', 'PetName', 'OrderTail', 'Amount']) {
        const node = element('managedRefund' + key);
        elements.set(node.id, node);
        node.addEventListener = (type, fn) => { node[type] = fn; };
    }
    document.addEventListener = (type, fn) => { document[type] = fn; };
    const open = dataset => document.click({ target: { closest: () => ({
        textContent: '核对', dataset: { refundPet: '猫', refundAmount: '138.00', ...dataset }
    }) } });
    vm.runInContext(fs.readFileSync(path.resolve(__dirname, '../../admin/assets/js/pages/managed-refunds.js'), 'utf8'), sandbox);
    const other = { orderTail: 'DEF456', managedRefundId: '2', managedRefundAction: 'verify' };
    open({ orderTail: 'ABC123', managedRefundCase: '1' });
    elements.get('managedRefundPassword').value = 'fixture';
    elements.get('managedRefundConfirm').click();
    document.click({ target: { closest: selector => selector === '[data-managed-refund-cancel]' } });
    open(other);
    assert.equal(elements.get('managedRefundOrderTail').textContent, 'ABC123');
    finish(result(409, { success: false, message: '请核对第一笔' }));
    await new Promise(resolve => setImmediate(resolve));
    open(other);
    assert.equal(elements.get('managedRefundOrderTail').textContent, 'DEF456');
    assert.equal(elements.get('managedRefundConfirm').textContent, '确认查证');
    assert.equal(elements.get('managedRefundError').hidden, true);
    assert.equal(elements.get('managedRefundPassword').value, '');
});

function result(status, data) {
    return { response: { ok: status >= 200 && status < 300, status }, data };
}

test('funds timeout aborts and requires state refresh before retry', async () => {
    const harness = createHarness();
    let release;
    const pending = new Promise((resolve) => { release = resolve; });
    const adapter = new harness.api.ControlledTestAdapter([pending]);
    const action = new harness.api.SecureAdminAction(adapter);
    const trigger = harness.element('refund');
    const sibling = harness.element('sibling');
    const stateScope = {};
    let resultCount = 0;

    const request = action.run({
        url: '/refund', trigger, stateScope, fundsSensitive: true, timeoutMs: 25,
        onResult() { resultCount += 1; },
    });
    harness.runTimer(25);

    await assert.rejects(request, (error) => {
        assert.equal(error.data.outcome, 'timed-out');
        assert.equal(error.data.funds_effect, 'unknown');
        return error.timedOut === true;
    });
    assert.equal(adapter.requests[0].init.signal.aborted, true);

    const retry = await action.run({ url: '/refund', trigger: sibling, stateScope, fundsSensitive: true });
    assert.equal(retry.outcome, 'refresh-required');
    assert.equal(retry.skipped, true);
    assert.equal(adapter.requests.length, 1);

    release(result(200, { success: true, outcome: 'completed' }));
    await Promise.resolve();
    assert.equal(resultCount, 0);
});

test('funds network failure locks the scope but non-funds rejection remains available', async () => {
    const harness = createHarness();
    const adapter = new harness.api.ControlledTestAdapter([
        Promise.reject(new Error('socket reset')),
        result(200, { success: true, outcome: 'completed', next_state: 'rejected' }),
    ]);
    const action = new harness.api.SecureAdminAction(adapter);
    const stateScope = {};

    await assert.rejects(
        action.run({ url: '/approve', trigger: harness.element('approve'), stateScope, fundsSensitive: true }),
        /socket reset/
    );
    const blocked = await action.run({
        url: '/approve', trigger: harness.element('retry'), stateScope, fundsSensitive: true,
    });
    assert.equal(blocked.outcome, 'refresh-required');

    const rejection = await action.run({
        url: '/reject', trigger: harness.element('reject'), stateScope, fundsSensitive: false,
    });
    assert.equal(rejection.next_state, 'rejected');
    assert.equal(adapter.requests.length, 2);
});

test('HTTP safety block preserves server-confirmed funds effect in receipt', async () => {
    const harness = createHarness();
    const action = new harness.api.SecureAdminAction(
        new harness.api.ControlledTestAdapter([result(400, {
            success: false,
            message: '退款已获支付平台成功证据，不能再次发起退款，等待后台收尾',
            outcome: 'external_success_evidence_locked',
            next_state: 'manual-review',
            audit_ref: 'refund-request:72',
            refund_no: 'RF-72',
            funds_effect: '支付平台退款成功，本地状态待后台收尾',
            recommended_next_action: '已停止渠道重派；后台将自动完成本地收尾，仅持续失败或出现告警时人工介入',
        })])
    );

    await assert.rejects(action.run({ url: '/refund' }), (error) => error.handled === true);

    const receiptRows = harness.receipt.children[1].children.map((child) => child.textContent);
    assert.deepEqual(receiptRows, [
        '发生了什么', '退款已获支付平台成功证据，不能再次发起退款，等待后台收尾',
        '资金是否变化', '支付平台退款成功，本地状态待后台收尾',
        '审计引用', 'refund-request:72',
        '下一步', '已停止渠道重派；后台将自动完成本地收尾，仅持续失败或出现告警时人工介入',
    ]);
});

test('HTTP safety block keeps full receipt visible inside the active dialog', async () => {
    const harness = createHarness();
    const action = new harness.api.SecureAdminAction(
        new harness.api.ControlledTestAdapter([result(400, {
            success: false,
            message: '退款渠道结果未知',
            outcome: 'dispatch_outcome_unknown',
            audit_ref: 'refund-request:72',
            funds_effect: '退款渠道结果未知，资金状态待人工核对',
            recommended_next_action: '已停止渠道自动重派；后台仍会巡检并保持隔离',
        })])
    );
    const stateScope = {};

    await assert.rejects(
        action.run({ url: '/refund', receiptTarget: harness.modalReceipt, fundsSensitive: true, stateScope }),
        (error) => error.handled === true
    );
    assert.equal(harness.document.activeElement, harness.modalReceipt);
    assert.equal(harness.receipt.hidden, true);
    assert.equal(harness.receipt.children.length, 0);
    const blocked = await action.run({ url: '/refund', receiptTarget: harness.modalReceipt, fundsSensitive: true, stateScope });
    assert.equal(blocked.outcome, 'refresh-required');
    assert.equal(blocked.skipped, true);

    const receiptRows = harness.modalReceipt.children[1].children.map((child) => child.textContent);
    assert.deepEqual(receiptRows, [
        '发生了什么', '资金结果仍未知，请先刷新当前状态，再决定是否重试。',
        '资金是否变化', '退款结果未知，资金状态待人工核对',
        '审计引用', '请核对审计日志',
        '下一步', '先刷新当前资金状态',
    ]);
    assert.equal(harness.document.activeElement, harness.modalReceipt);
});

test('HTTP 200 deferred funds receipt remains visible without automatic reload', async () => {
    const harness = createHarness();
    const action = new harness.api.SecureAdminAction(
        new harness.api.ControlledTestAdapter([result(200, {
            success: true,
            message: '退款前置校验未通过，后台将自动重试',
            outcome: 'deferred',
            next_state: 'retry',
            audit_ref: 'refund-request:72',
            funds_effect: '未调用退款渠道，资金未变化',
            recommended_next_action: '不要在支付平台手工退款',
        })])
    );

    const stateScope = {};
    const data = await action.run({
        url: '/refund', completionPolicy: 'reload-fallback', refreshDelay: 800, fundsSensitive: true, stateScope,
    });

    assert.equal(data.outcome, 'deferred');
    assert.equal(harness.timers.some((timer) => timer.delay === 800), false);
    const receiptRows = harness.receipt.children[1].children.map((child) => child.textContent);
    const blocked = await action.run({ url: '/refund', fundsSensitive: true, stateScope });
    assert.equal(blocked.outcome, 'refresh-required');
    assert.equal(blocked.skipped, true);
    assert.equal(action.adapter.requests.length, 1);
    assert.deepEqual(receiptRows, [
        '发生了什么', '退款前置校验未通过，后台将自动重试',
        '资金是否变化', '未调用退款渠道，资金未变化',
        '审计引用', 'refund-request:72',
        '下一步', '不要在支付平台手工退款',
    ]);
});

test('receipt localizes funds protocol values and does not claim processing for ordinary HTTP failures', async () => {
    const scenarios = [
        {
            data: { success: false, message: '渠道超时', funds_effect: 'unknown' },
            expected: '退款结果未知，资金状态待人工核对',
        },
        {
            data: { success: false, message: '请求未确认', funds_effect: 'not-confirmed' },
            expected: '请求未确认完成，请刷新状态后再判断',
        },
        {
            data: { success: false, message: '请填写拒绝原因' },
            expected: '请求被拒绝，未确认发生操作',
        },
    ];
    for (const scenario of scenarios) {
        const harness = createHarness();
        const action = new harness.api.SecureAdminAction(
            new harness.api.ControlledTestAdapter([result(400, scenario.data)])
        );
        await assert.rejects(action.run({ url: '/refund' }), (error) => error.handled === true);
        const receiptRows = harness.receipt.children[1].children.map((child) => child.textContent);
        assert.equal(receiptRows[3], scenario.expected);
    }
});

test('auth failure clears sensitive state and only follows a sanitized GET recovery', async () => {
    const harness = createHarness();
    const action = new harness.api.SecureAdminAction(
        new harness.api.ControlledTestAdapter([result(401, {
            success: false,
            message: '权限已变更，请重新登录',
            redirect: '/app/admin/index.php?page=refund&status=pending&selected=RF-72&action=refund_review&dt_k=secret',
        })])
    );
    let sensitiveClearCount = 0;

    await assert.rejects(
        action.run({
            url: '/app/admin/index.php?page=refund_review',
            body: new FormData(),
            onSensitiveClear() { sensitiveClearCount += 1; },
        }),
        (error) => error.handled === true && error.response.status === 401
    );
    assert.equal(sensitiveClearCount, 1);
    harness.runTimer(800);
    assert.equal(harness.location.assigned, '/app/admin/index.php?page=refund&status=pending&selected=RF-72');
    assert.equal(harness.location.reloadCount, 0);
});

test('auth recovery rejects off-path and off-origin redirect values', async () => {
    const harness = createHarness();
    harness.location.search = '?page=orders&keyword=lost&dt_k=secret';
    const action = new harness.api.SecureAdminAction(
        new harness.api.ControlledTestAdapter([result(401, {
            success: false,
            message: '登录已过期',
            redirect: 'https://attacker.example/app/admin/index.php?page=refund',
        })])
    );

    await assert.rejects(action.run({ url: '/refund' }), (error) => error.handled === true);
    harness.runTimer(800);
    assert.equal(harness.location.assigned, '/app/admin/index.php?page=orders&keyword=lost');
});

test('auth recovery matches the server pagination bound', async () => {
    const harness = createHarness();
    const action = new harness.api.SecureAdminAction(
        new harness.api.ControlledTestAdapter([result(401, {
            success: false,
            message: '登录已过期',
            redirect: '/app/admin/index.php?page=orders&p=100001',
        })])
    );

    await assert.rejects(action.run({ url: '/orders' }), (error) => error.handled === true);
    harness.runTimer(800);
    assert.equal(harness.location.assigned, '/app/admin/index.php?page=orders');
});

test('recovery hook failures cannot replace HTTP auth or field-error semantics', async () => {
    for (const scenario of [
        { status: 401, message: 'Session expired', hook: 'onAuthError', toast: 'warning' },
        { status: 400, message: '请填写拒绝原因', hook: 'onFieldError', toast: 'error' },
    ]) {
        const harness = createHarness();
        const action = new harness.api.SecureAdminAction(
            new harness.api.ControlledTestAdapter([result(scenario.status, { success: false, message: scenario.message })])
        );
        const options = { url: '/refund' };
        options[scenario.hook] = () => { throw new Error('presentation failed'); };

        await assert.rejects(
            action.run(options),
            (error) => error.handled === true
                && error.response.status === scenario.status
                && error.data.message === scenario.message
                && error.data.outcome !== 'network-error'
        );
        assert.deepEqual(harness.toasts, [{ message: scenario.message, type: scenario.toast }]);
    }
});
