/**
 * E2E: payment notify HTTP entrypoints
 *
 * Covers real Router + Request + php://input HTTP behavior for negative gateway
 * callbacks. Refuses non-local targets by default so production gateways are never
 * probed accidentally.
 *
 * Run:
 *   TEST_BASE_URL=http://127.0.0.1:8765 node tests/e2e/payment-notify-http.js
 */
'use strict';

const { request, runTest, summarize, assert } = require('./_helpers');
const { URL } = require('url');

const BASE_URL = process.env.TEST_BASE_URL || 'http://127.0.0.1:8765';

function isLocalTarget(baseUrl) {
    const host = new URL(baseUrl).hostname;
    return host === 'localhost' || host === '127.0.0.1' || host === '::1';
}

if (!isLocalTarget(BASE_URL) && process.env.E2E_ALLOW_NOTIFY_NONLOCAL !== '1') {
    console.log('SKIP payment notify HTTP tests: refusing non-local notify target ' + BASE_URL);
    process.exit(2);
}

(async () => {
    await runTest('POST /app/notify/wechat rejects bad V2 signature over HTTP', async () => {
        const body = [
            '<xml>',
            '<return_code><![CDATA[SUCCESS]]></return_code>',
            '<result_code><![CDATA[SUCCESS]]></result_code>',
            '<appid><![CDATA[wx_bad_sig_app]]></appid>',
            '<mch_id><![CDATA[bad_sig_mch]]></mch_id>',
            '<nonce_str><![CDATA[badnonce]]></nonce_str>',
            '<openid><![CDATA[oBAD_NOTIFY_HTTP]]></openid>',
            '<out_trade_no><![CDATA[20260606123456abcdef12]]></out_trade_no>',
            '<transaction_id><![CDATA[TEST_NOTIFY_HTTP_WX_BAD]]></transaction_id>',
            '<total_fee><![CDATA[13800]]></total_fee>',
            '<sign><![CDATA[BAD_SIGNATURE]]></sign>',
            '</xml>'
        ].join('');
        const res = await request('POST', `${BASE_URL}/app/notify/wechat`, {
            headers: { 'Content-Type': 'text/xml; charset=utf-8' },
            body
        });

        assert(res.status === 200, `expected HTTP 200 gateway response, got ${res.status}`);
        assert(/FAIL|fail/.test(res.body), `expected FAIL body for bad WeChat signature, got ${res.body.slice(0, 200)}`);
        return 'bad signature rejected';
    });

    await runTest('POST /app/notify/alipay rejects missing signature over HTTP', async () => {
        const body = new URLSearchParams({
            out_trade_no: '20260606123456abcdef34',
            trade_no: 'TEST_NOTIFY_HTTP_ALI_BAD',
            trade_status: 'TRADE_SUCCESS',
            total_amount: '138.00'
        }).toString();
        const res = await request('POST', `${BASE_URL}/app/notify/alipay`, {
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body
        });

        assert(res.status === 200, `expected HTTP 200 gateway response, got ${res.status}`);
        assert(res.body.trim() === 'fail', `expected fail body for unsigned Alipay notify, got ${res.body.slice(0, 200)}`);
        return 'missing signature rejected';
    });

    const failed = summarize();
    process.exit(failed > 0 ? 1 : 0);
})().catch((e) => { console.error('未捕获异常：', e); process.exit(1); });
