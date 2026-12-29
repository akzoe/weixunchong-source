'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

async function claimResult(status, payload, failure) {
    function element(attributes = {}) {
        return {
            attributes, textContent: '', href: '',
            classList: { remove() {}, toggle() {} },
            getAttribute(name) { return this.attributes[name] || null; },
            setAttribute(name, value) { this.attributes[name] = value; },
            removeAttribute(name) { delete this.attributes[name]; },
            querySelector() { return null; },
            appendChild(child) { this.child = child; },
            addEventListener() {},
        };
    }
    const box = element({ 'data-claim-endpoint': '/app/buy/claim-token', 'data-checkout-id': 'test-checkout' });
    const message = element();
    const action = element({ 'aria-disabled': 'true', 'aria-busy': 'true' });
    const elements = { qrcode: box, claimStatus: message, successPrimaryAction: action };
    let requests = 0;
    const window = {
        location: { href: 'https://example.invalid/app/buy/success?checkout_id=test-checkout' },
        fetch() {
            requests++;
            if (failure === 'network') return Promise.reject(new Error('offline'));
            return Promise.resolve({
                ok: status >= 200 && status < 300, status,
                json: () => failure === 'json' ? Promise.reject(new SyntaxError('invalid JSON')) : Promise.resolve(payload),
            });
        },
    };
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../assets/js/pages/buy-success.js'), 'utf8'), {
        window,
        document: {
            readyState: 'complete',
            getElementById: id => elements[id] || null,
            querySelector: () => null, querySelectorAll: () => [],
            createElement: () => element(),
        },
        FormData: class { append() {} },
    });
    await new Promise(resolve => setImmediate(resolve));
    return { box, message, action, requests, currentUrl: window.location.href };
}

for (const [status, message, orders] of [
    [403, '请从原支付页面查看', true],
    [410, '该订单不需要领取凭证，请在微信里的「我的」查看。', true],
    [409, '领取入口生成失败', false],
    [429, '请求过于频繁，请稍后再试', false],
    [500, '服务暂时不可用', false],
    [200, '领取入口生成失败', false],
]) {
    test(`claim response ${status} preserves business message and recovery action`, async () => {
        const result = await claimResult(status, { success: false, message });
        assert.equal(result.requests, 1);
        assert.equal(result.message.textContent, message);
        assert.equal(result.action.href, orders ? '/app/orders?status=todo' : result.currentUrl);
        assert.equal(result.action.textContent, orders ? '查看我的订单' : '刷新重试');
        assert.equal(result.action.getAttribute('aria-disabled'), null);
        assert.equal(result.box.getAttribute('aria-busy'), 'false');
    });
}
for (const failure of ['network', 'json']) {
    test(`claim ${failure} failure retains network recovery`, async () => {
        const result = await claimResult(403, null, failure);
        assert.equal(result.message.textContent, '网络异常，请刷新页面后重试。');
        assert.equal(result.action.href, result.currentUrl);
        assert.equal(result.action.textContent, '刷新重试');
    });
}
test('CSRF 403 keeps the refresh recovery', async () => {
    const result = await claimResult(403, { success: false, message: 'CSRF验证失败，请刷新页面重试', error_code: 'CSRF_INVALID' });
    assert.equal(result.message.textContent, 'CSRF验证失败，请刷新页面重试');
    assert.equal(result.action.href, result.currentUrl);
    assert.equal(result.action.textContent, '刷新重试');
});
test('non-2xx success-shaped payload cannot activate a claim URL', async () => {
    const result = await claimResult(403, { success: true, claimUrl: '/app/voucher/claim?token=fake', message: '拒绝访问' });
    assert.equal(result.box.getAttribute('data-qr'), null);
    assert.equal(result.action.href, '/app/orders?status=todo');
});
test('successful claim keeps the existing binding action', async () => {
    const result = await claimResult(200, { success: true, claimUrl: '/app/voucher/claim?token=fake' });
    assert.equal(result.box.getAttribute('data-qr'), '/app/voucher/claim?token=fake');
    assert.equal(result.action.href, '/app/voucher/claim?token=fake');
    assert.equal(result.action.textContent, '打开微信完成绑定');
});
