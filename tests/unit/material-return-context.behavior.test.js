'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');
const code = fs.readFileSync(path.join(__dirname, '../../assets/js/pages/account-materials.js'), 'utf8');

function drive(target, status = 200, endpoint = '/app/user/materials/public', hash = '', current = { path: '/app/other', search: '' }) {
    let submitHandler, sent = 0, focused = false, reloaded = 0;
    const assigned = [];
    const card = { id: 'material-71', querySelector: () => null };
    const button = { tagName: 'BUTTON', disabled: false, textContent: '确认', setAttribute() {} };
    const form = { id: 'test-form', closest: () => card,
        getAttribute: key => key === 'action' ? endpoint : null,
        addEventListener: (name, fn) => { if (name === 'submit') submitHandler = fn; },
        querySelector: () => button };
    const root = { getAttribute: () => target };
    const document = {
        querySelector: selector => selector === '[data-material-return-url]' ? root : button,
        querySelectorAll: selector => selector.includes('[data-material-claim-form]') ? [form] : [],
        getElementById: id => id === 'material-71' ? { focus() { focused = true; } } : null,
    };
    const window = { location: { origin: 'http://127.0.0.1:8788', hash, pathname: current.path, search: current.search,
        assign: url => assigned.push(url), reload: () => { reloaded++; } },
        setTimeout: fn => fn() };
    class Xhr {
        open() {} setRequestHeader() {}
        send() { sent++; this.status = status; this.readyState = 4;
            this.responseText = JSON.stringify(status === 401
                ? { login_url: '/app/login?return=%2Fapp%2Fuser%2Fmaterials' }
                : { success: true, message: '完成' }); this.onreadystatechange(); }
    }
    vm.runInNewContext(code, { document, window, URL, XMLHttpRequest: Xhr, FormData: class {}, navigator: {} });
    submitHandler({ preventDefault() {}, submitter: button });
    return { assigned, sent, focused, disabled: button.disabled, reloaded };
}
const order = '20260604000000abcdef0a';
test('public/update/clue actions preserve the same owned order and focus anchor', () => {
    for (const endpoint of ['public', 'update', 'clue']) {
        const result = drive('/app/order?n=' + order, 200, '/app/user/materials/' + endpoint, '#material-71');
        assert.deepEqual(result.assigned, ['/app/order?n=' + order + '#material-71']);
        assert.equal(result.sent, 1); assert.equal(result.focused, true); assert.equal(result.disabled, false);
    }
});
test('a return target equal to the current page reloads instead of a hash-only assign', () => {
    const result = drive('/app/order?n=' + order, 200, '/app/user/materials/public', '',
        { path: '/app/order', search: '?n=' + order });
    assert.deepEqual(result.assigned, []);
    assert.equal(result.reloaded, 1);
});
test('login recovery preserves only the canonical read route', () => {
    const result = drive('/app/order?n=' + order + '&action=pay', 401);
    assert.deepEqual(result.assigned, ['/app/login?return=' + encodeURIComponent('/app/order?n=' + order)]);
});
test('untrusted origin or invalid order never becomes a recovery redirect', () => {
    for (const target of ['https://evil.invalid/app/order?n=' + order, '/app/order?n=bad', '//evil.invalid/']) {
        assert.deepEqual(drive(target).assigned, ['/app/user/materials#material-71']);
    }
});
