'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { setImmediate: flush } = require('node:timers/promises');

const source = fs.readFileSync(path.join(__dirname, '../../assets/js/pages/buy-success.js'), 'utf8');
const endpoint = '/app/buy/claim-status';

function processingPage(missing) {
    const attributes = { 'data-poll-endpoint': endpoint, 'data-checkout-id': 'cart+1', 'data-recovery-id': 'a/b' };
    delete attributes[missing];
    const status = { classList: { toggle() {} } };
    const action = { classList: { remove() {} }, removeAttribute() {}, addEventListener() {} };
    const title = {};
    const elements = { deliveryStatus: status, successPrimaryAction: action, successHeroTitle: title };
    let tick;
    const requests = [];
    const location = { href: 'https://example.invalid/app/buy/success?checkout_id=cart%2B1', reloads: 0, reload() { this.reloads++; } };
    vm.runInNewContext(source, {
        document: {
            getElementById: id => elements[id], querySelectorAll: () => [],
            querySelector: selector => selector === '[data-poll-endpoint]' ? { getAttribute: key => attributes[key] } : null,
        },
        window: {
            location,
            fetch(url, options) {
                const request = Promise.withResolvers();
                requests.push({ ...request, url, credentials: options.credentials });
                return request.promise;
            },
        },
        setInterval(callback, ms) { assert.equal(ms, 3000); tick = callback; return 1; },
        clearInterval(id) { if (id === 1) tick = null; },
    });
    return {
        status, title, action, requests, location,
        advance(ticks = 1) { for (let i = 0; i < ticks && tick; i++) tick(); },
        async reply(payload) {
            const request = requests.at(-1);
            if (payload instanceof Error) request.reject(payload);
            else request.resolve({ ok: true, json: async () => payload });
            await flush();
        },
    };
}

test('one outstanding request through 120 seconds, manual refresh at 123 seconds', () => {
    const page = processingPage();
    page.advance(40);
    assert.equal(page.requests.length, 1);
    assert.equal(page.requests[0].url, `${endpoint}?checkout_id=cart%2B1&recovery_id=a%2Fb`);
    assert.equal(page.requests[0].credentials, 'same-origin');
    assert.equal(page.action.href, undefined);
    page.advance();
    assert.match(page.status.textContent, /自动刷新已暂停/);
    assert.equal(page.action.href, page.location.href);
});

for (const state of ['pending', 'ready', 'failed', 'offline']) {
    test(`late ${state} cannot replace the paused page`, async () => {
        const page = processingPage();
        page.advance(41);
        await page.reply(state === 'offline' ? new Error('offline') : { state });
        assert.match(page.status.textContent, /自动刷新已暂停/);
        assert.equal(page.action.href, page.location.href);
        assert.equal(page.location.reloads, 0);
    });
}

test('a response still being decoded counts as pending until pause', async () => {
    const page = processingPage();
    const body = Promise.withResolvers();
    page.advance();
    page.requests[0].resolve({ ok: true, json: () => body.promise });
    await flush();
    page.advance(40);
    assert.equal(page.requests.length, 1);
    body.resolve({ state: 'ready' });
    await flush();
    assert.match(page.status.textContent, /自动刷新已暂停/);
    assert.equal(page.location.reloads, 0);
});

test('pending then ready refreshes once', async () => {
    const page = processingPage();
    page.advance();
    await page.reply({ state: 'pending' });
    assert.match(page.status.textContent, /正在创建凭证/);
    page.advance();
    await page.reply({ state: 'ready' });
    page.advance(40);
    assert.equal(page.requests.length, 2);
    assert.equal(page.location.reloads, 1);
});

test('terminal failure keeps the provided recovery link', async () => {
    const page = processingPage();
    const recoveryUrl = '/app/buy/payment-recovery?recovery_id=example';
    page.advance();
    await page.reply({ state: 'failed', recoveryUrl });
    page.advance();
    assert.equal(page.requests.length, 1);
    assert.equal(page.title.textContent, '凭证生成失败');
    assert.equal(page.action.href, recoveryUrl);
});

test('only three consecutive failures stop automatic refresh', async () => {
    const page = processingPage();
    for (const payload of [new Error(), { state: 'pending' }, new Error(), new Error(), new Error()]) {
        page.advance();
        await page.reply(payload);
    }
    page.advance();
    assert.equal(page.requests.length, 5);
    assert.match(page.status.textContent, /已停止自动刷新/);
    assert.equal(page.action.href, page.location.href);
});

test('missing endpoint or either identifier prevents polling', () => {
    for (const missing of ['data-poll-endpoint', 'data-checkout-id', 'data-recovery-id']) {
        const page = processingPage(missing);
        page.advance(41);
        assert.equal(page.requests.length, 0);
    }
});
