'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { setImmediate: flush } = require('node:timers/promises');

const source = fs.readFileSync(path.join(__dirname, '../../assets/js/pages/payment-status-poller.js'), 'utf8');
const endpoint = '/app/payment/check-status?checkout_id=example';
const confirmed = { payment_confirmed: true, voucher_code: 'demo' };

function checkout(t) {
    t.mock.timers.enable({ apis: ['Date', 'setInterval'] });
    const requests = [];
    const paid = [];
    const recoveries = [];
    const statuses = [];
    const window = { setInterval: t.mock.fn(setInterval), clearInterval };
    vm.runInNewContext(source, {
        window, Date,
        fetch(url, options) {
            const request = Promise.withResolvers();
            requests.push({ ...request, at: Date.now(), url, credentials: options.credentials });
            return request.promise;
        },
    });
    const poller = window.WXCPaymentPoller.createStatusPoller({
        checkStatusUrl: endpoint,
        currentStatus: () => statuses.at(-1) ?? '等待付款',
        setStatus: text => statuses.push(text),
        onPaid: code => paid.push(code),
        onRecovery: result => recoveries.push(result.reason),
    });
    return {
        poller, requests, paid, recoveries, statuses,
        timersStarted: () => window.setInterval.mock.callCount(),
        advance: ms => t.mock.timers.tick(ms),
        async reply(body, status = 200, headers = {}) {
            const request = requests.at(-1);
            if (body instanceof Error) request.reject(body);
            else request.resolve({ ok: status === 200, status, headers: new Headers(headers), json: () => body });
            await flush();
        },
    };
}

test('an expired checkout cannot start a timer or check manually', t => {
    const page = checkout(t);
    page.poller.stop();
    page.poller.stop();
    page.poller.start();
    page.poller.poll();
    page.advance(30000);
    assert.equal(page.requests.length, 0);
    assert.equal(page.timersStarted(), 0);
});

test('a confirmation at 9s cannot redirect after stopping at 5s', async t => {
    const page = checkout(t);
    page.poller.start();
    page.poller.poll();
    page.advance(5000);
    page.poller.stop();
    page.advance(4000);
    await page.reply(confirmed);
    assert.deepEqual(page.paid, []);
    page.poller.start();
    page.poller.poll();
    page.advance(8000);
    assert.equal(page.requests.length, 1);
    assert.equal(page.timersStarted(), 1);
});

test('stopping during JSON decoding also discards confirmation', async t => {
    const page = checkout(t);
    const body = Promise.withResolvers();
    page.poller.poll();
    await page.reply(body.promise);
    page.poller.stop();
    body.resolve(confirmed);
    await flush();
    assert.deepEqual(page.paid, []);
});

for (const status of [403, 429, 503]) {
    test(`late HTTP ${status} leaves the expired page alone`, async t => {
        const page = checkout(t);
        page.poller.poll();
        page.poller.stop();
        await page.reply(null, status);
        assert.deepEqual(page.statuses, []);
        assert.deepEqual(page.recoveries, []);
    });
}

test('late network failure cannot replace the expiry message with a retry', async t => {
    const page = checkout(t);
    for (let i = 0; i < 3; i++) {
        page.poller.poll();
        if (i === 2) page.poller.stop();
        await page.reply(new Error('offline'));
    }
    assert.equal(page.requests.length, 3);
    assert.deepEqual(page.statuses, []);
});

for (const seconds of [11, 13]) {
    test(`a valid ${seconds}s confirmation finishes once without overlapping requests`, async t => {
        const page = checkout(t);
        page.poller.start();
        page.poller.start();
        page.poller.poll();
        page.advance(seconds * 1000);
        await page.reply(confirmed);
        page.poller.poll();
        page.poller.start();
        page.advance(30000);
        assert.equal(page.requests.length, 1);
        assert.equal(page.requests[0].url, endpoint);
        assert.equal(page.requests[0].credentials, 'same-origin');
        assert.deepEqual(page.paid, ['demo']);
        assert.equal(page.timersStarted(), 1);
    });
}

test('automatic checks stay four seconds apart and require a boolean confirmation', async t => {
    const page = checkout(t);
    page.poller.start();
    for (let i = 0; i < 7; i++) {
        page.advance(4000);
        await page.reply({ payment_confirmed: 'true', status: 'paid', voucher_code: 'demo' });
    }
    page.advance(2000);
    assert.deepEqual(page.requests.map(r => r.at), [4000, 8000, 12000, 16000, 20000, 24000, 28000]);
    assert.deepEqual(page.paid, []);
    page.advance(2000);
    await page.reply({ payment_confirmed: true });
    assert.deepEqual(page.paid, ['']);
});

test('429 waits for Retry-After even for manual checks, then restores the status', async t => {
    const page = checkout(t);
    page.poller.poll();
    await page.reply(null, 429, { 'Retry-After': '30' });
    page.poller.start();
    page.advance(28000);
    page.poller.poll();
    page.advance(4000);
    assert.deepEqual(page.requests.map(r => r.at), [0, 32000]);
    await page.reply({ payment_confirmed: false });
    assert.match(page.statuses[0], /请求较多/);
    assert.equal(page.statuses.at(-1), '等待付款');
});

for (const [status, attempts, reason] of [[403, 1, 'forbidden'], [503, 3, 'server_error'], [200, 1, 'invalid_payload']]) {
    test(`${status} enters ${reason} recovery once after ${attempts} response(s)`, async t => {
        const page = checkout(t);
        page.poller.start();
        for (let i = 0; i < attempts; i++) {
            page.advance(4000);
            await page.reply({ ...confirmed, success: false }, status);
        }
        page.advance(12000);
        page.poller.poll();
        assert.equal(page.requests.length, attempts);
        assert.deepEqual(page.recoveries, [reason]);
        assert.deepEqual(page.paid, []);
    });
}
