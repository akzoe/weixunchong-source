'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');
const code = fs.readFileSync(path.join(__dirname, '../../assets/js/pages/account-materials.js'), 'utf8');
const base = '/app/user/materials/recover/';

test('independent recovery posts the original phone and only opens the verified order', () => {
    const handlers = {}, requests = [], redirects = [], feedback = {};
    const control = () => ({ tagName: 'BUTTON', disabled: false, setAttribute() {},
        addEventListener(name, handler) { handlers[name] = handler; } });
    const send = control(), verify = control();
    const order = '20261216121212abcdef1234567890';
    const fields = { order_number: order, phone: '13800138000', otp: '123456', csrf_token: 'test-token' };
    const attrs = { 'data-recovery-request': base + 'request', action: base + 'verify' };
    const form = { ...control(), closest: () => null,
        elements: { order_number: { reportValidity: () => true }, phone: { reportValidity: () => true }, otp: { focus() {} } },
        querySelector: selector => selector.includes('submit') ? verify : send,
        getAttribute: name => attrs[name], setAttribute: (name, value) => { attrs[name] = value; } };
    const document = { getElementById: () => feedback, querySelector: () => null,
        querySelectorAll: selector => selector.includes('[data-material-claim-form]') ? [form] : [] };
    const window = { location: { assign: url => redirects.push(url) }, setTimeout: fn => fn() };
    class FormData extends Map {
        constructor(node) { assert.equal(node, form); super(Object.entries(fields)); }
    }
    class XMLHttpRequest {
        open(method, url) { assert.equal(method, 'POST'); this.url = url; }
        setRequestHeader() {}
        send(data) { this.data = data; requests.push(this); }
        finish(status, payload) {
            this.status = status; this.responseText = JSON.stringify(payload); this.readyState = 4; this.onreadystatechange();
        }
    }
    vm.runInNewContext(code, { document, window, XMLHttpRequest, FormData });
    const submit = () => handlers.submit({ type: 'submit', submitter: verify, preventDefault() {} });
    assert.equal(typeof handlers.click, 'function');
    handlers.click({ type: 'click', preventDefault() {} });
    submit();
    assert.equal(requests.length, 1);
    assert.equal(requests[0].url, base + 'request');
    assert.equal(requests[0].data.has('otp'), false);
    assert.equal(requests[0].data.get('phone'), fields.phone);
    requests[0].finish(200, { success: true, message: '请查看短信' });
    assert.equal(feedback.textContent, '请查看短信');
    submit();
    assert.equal(requests[1].url, base + 'verify');
    assert.deepEqual(Object.fromEntries(requests[1].data), fields);
    requests[1].finish(422, { success: false, message: '请核对信息' });
    assert.equal(feedback.textContent, '请核对信息');
    assert.deepEqual(redirects, []);
    submit();
    fields.order_number = 'changed';
    requests[2].finish(200, { success: true });
    assert.deepEqual(redirects, ['/app/order?n=' + order]);
    submit();
    requests[3].finish(401, { login_url: '/app/login?return=%2Fapp%2Fuser%2Fmaterials' });
    assert.equal(redirects[1], '/app/login?return=%2Fapp%2Fuser');
});
