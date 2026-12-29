'use strict';

const assert = require('node:assert/strict');
const { test } = require('node:test');
const { captureForViewports } = require('../../tools/e2e-chrome/p02-p38-screenshots');

async function probe(t, spec) {
    const results = [];
    let active = 0;
    let peak = 0;
    const browser = {
        async newContext({ viewport }) {
            peak = Math.max(peak, ++active);
            return {
                async newPage() {
                    if (viewport.width === 390) await new Promise(resolve => setImmediate(resolve));
                    throw new Error('fixture-' + viewport.width);
                },
                async close() { active--; },
            };
        },
    };
    // Node 24.15 can misread interleaved fixture stdout as test-runner data.
    // Assert both expected diagnostics here instead of writing them to the runner.
    const log = t.mock.method(console, 'log', () => {});
    try {
        await captureForViewports(browser, [spec], results);
    } finally {
        log.mock.restore();
    }
    assert.deepEqual(log.mock.calls.map(call => call.arguments), [
        [`  ✗ ${spec.id} 390x844 — fixture-390`],
        [`  ✗ ${spec.id} 1280x900 — fixture-1280`],
    ]);
    assert.equal(active, 0);
    assert.deepEqual(results.map(r => [r.ok, r.viewport.width, r.error]), [
        [false, 390, 'fixture-390'],
        [false, 1280, 'fixture-1280'],
    ]);
    return peak;
}

test('independent captures overlap but report both failures in viewport order', async t => {
    assert.equal(await probe(t, { id: 'P17' }), 2);
});

test('shared sessions, payment and interaction captures remain serial', async t => {
    for (const spec of [
        { id: 'P27', storageState: {} },
        { id: 'P03', ownedCheckoutOrder: 'fixture' },
        { id: 'P04', paymentReturnOrder: 'fixture' },
        { id: 'P26', assertInteractions() {} },
    ]) {
        assert.equal(await probe(t, spec), 1);
    }
});
