/**
 * E2E: GET /payment/check-status HTTP contract
 *
 * Covers real HTTP behavior beyond static source contracts. It only exercises
 * negative/unauthorized paths, so it does not need a live payment gateway.
 *
 * Run:
 *   TEST_BASE_URL=http://127.0.0.1:8765 node tests/e2e/payment-check-status.js
 */
'use strict';

const { request, runTest, summarize, assert } = require('./_helpers');

const BASE_URL = process.env.TEST_BASE_URL || 'http://127.0.0.1:8765';

(async () => {
    await runTest('GET /app/payment/check-status ignores legacy browser parameters without checkout_id', async () => {
        const order = '20260606123456abcdef56';
        const url = `${BASE_URL}/app/payment/check-status?order_number=${order}&phone=13800000000&agreement_token=badtoken`;
        const res = await request('GET', url);
        assert(res.status === 403, `expected 403, got ${res.status}`);
        if (res.status === 403) {
            const json = JSON.parse(res.body);
            assert(json.success === false, 'forbidden response must be success=false');
            assert(String(json.msg || '').includes('原支付页面'), 'forbidden message should require the original checkout');
        }
        return `HTTP ${res.status}`;
    });

    await runTest('GET /app/payment/check-status without checkout_id returns JSON error', async () => {
        const res = await request('GET', `${BASE_URL}/app/payment/check-status`);
        assert(res.status === 403, `expected 403, got ${res.status}`);
        if (res.status === 403) {
            const json = JSON.parse(res.body);
            assert(json.success === false, 'error response must be success=false');
            assert(String(json.msg || '').includes('原支付页面'), 'missing-checkout message should require the original checkout');
        }
        return `HTTP ${res.status}`;
    });

    await runTest('GET /app/payment/check-status rejects an unknown checkout_id', async () => {
        const checkoutId = '0123456789abcdef0123456789abcdef';
        const res = await request('GET', `${BASE_URL}/app/payment/check-status?checkout_id=${checkoutId}`);
        assert(res.status === 403, `expected 403, got ${res.status}`);
        if (res.status === 403) {
            const json = JSON.parse(res.body);
            assert(json.success === false, 'forbidden response must be success=false');
            assert(String(json.msg || '').includes('无权'), 'unknown checkout must be unauthorized');
        }
        return `HTTP ${res.status}`;
    });

    const failed = summarize();
    process.exit(failed > 0 ? 1 : 0);
})().catch((e) => { console.error('未捕获异常：', e); process.exit(1); });
