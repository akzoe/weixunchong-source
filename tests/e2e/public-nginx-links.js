/**
 * E2E: production nginx public links
 *
 * This deliberately targets the public URL shapes that nginx rewrites before PHP:
 *   /page/{order}.html, /haibao/{a4|phone}/{order}, /wxpreview/{order}
 * It is opt-in because php -S does not emulate nginx rewrite locations.
 *
 * Run:
 *   TEST_PUBLIC_BASE_URL=https://www.weixunchong.com \
 *   TEST_PUBLIC_ORDER_NUMBER=20260731123045abcdef1234567890 \
 *   node tests/e2e/public-nginx-links.js
 *
 * Synthetic/missing-order smoke (validates rewrite reaches PHP and no warnings):
 *   TEST_PUBLIC_ALLOW_MISSING_ORDER=1 ...
 */
'use strict';

const { request, runTest, summarize, assert } = require('./_helpers');

const PUBLIC_BASE_URL = (process.env.TEST_PUBLIC_BASE_URL || '').replace(/\/+$/, '');
const ORDER = process.env.TEST_PUBLIC_ORDER_NUMBER || process.env.TEST_ORDER_NUMBER || '';
const ALLOW_MISSING_ORDER = process.env.TEST_PUBLIC_ALLOW_MISSING_ORDER === '1';

if (!PUBLIC_BASE_URL || !ORDER) {
    console.log('SKIP public nginx link tests: set TEST_PUBLIC_BASE_URL and TEST_PUBLIC_ORDER_NUMBER');
    process.exit(2);
}

function assertNoPhpLeak(res, label) {
    const body = String(res.body || '');
    assert(!/Unknown modifier|preg_match\(\):|<b>Warning<\/b>|\/www\/wwwroot\//i.test(body), `${label} leaked PHP warning/path`);
}

function assertHtmlBodyWhenPresent(res, label) {
    if (res.status === 302 || res.status === 301) return;
    assert(res.body.includes('<html') || res.body.includes('<!DOCTYPE html>'), `${label} should return HTML body`);
}

function assertExpectedStatus(res, strictStatuses, missingOrderStatuses, label) {
    const accepted = ALLOW_MISSING_ORDER ? missingOrderStatuses : strictStatuses;
    assert(accepted.includes(res.status), `expected ${label} HTTP ${accepted.join('/')}, got ${res.status}`);
}

async function assertPublicOrderPathRejected(path, label) {
    const res = await request('GET', `${PUBLIC_BASE_URL}${path}`);
    assert(res.status === 404, `${label} should return HTTP 404, got ${res.status}`);
    assertNoPhpLeak(res, label);
    return `${label} HTTP 404`;
}

(async () => {
    await runTest('GET /page/{order}.html uses production public URL', async () => {
        const res = await request('GET', `${PUBLIC_BASE_URL}/page/${encodeURIComponent(ORDER)}.html`);
        assertExpectedStatus(res, [200], [200, 404], 'public page');
        assertNoPhpLeak(res, 'public page');
        assertHtmlBodyWhenPresent(res, 'public page');
        return `public page HTTP ${res.status}`;
    });

    await runTest('GET /haibao/a4/{order} uses production public URL', async () => {
        const res = await request('GET', `${PUBLIC_BASE_URL}/haibao/a4/${encodeURIComponent(ORDER)}`);
        assertExpectedStatus(res, [200], [200, 404], 'A4 poster');
        assertNoPhpLeak(res, 'A4 poster');
        assertHtmlBodyWhenPresent(res, 'A4 poster');
        return `A4 HTTP ${res.status}`;
    });

    await runTest('GET /haibao/phone/{order} uses production public URL', async () => {
        const res = await request('GET', `${PUBLIC_BASE_URL}/haibao/phone/${encodeURIComponent(ORDER)}`);
        assertExpectedStatus(res, [200], [200, 404], 'phone poster');
        assertNoPhpLeak(res, 'phone poster');
        assertHtmlBodyWhenPresent(res, 'phone poster');
        return `phone poster HTTP ${res.status}`;
    });

    await runTest('GET /wxpreview/{order} hits legacy public preview route', async () => {
        const res = await request('GET', `${PUBLIC_BASE_URL}/wxpreview/${encodeURIComponent(ORDER)}`);
        assertExpectedStatus(res, [200, 302, 403], [200, 302, 400, 403, 404], 'wxpreview');
        if (res.status === 404) {
            assert(res.body.includes('wxpreview-error') && res.body.includes('未找到订单'),
                'missing order must reach the preview controller, not a generic 404');
        }
        assertNoPhpLeak(res, 'wxpreview');
        assertHtmlBodyWhenPresent(res, 'wxpreview');
        return `HTTP ${res.status}`;
    });

    await runTest('GET /page/{refund}.html rejects RF identifier', async () => {
        return assertPublicOrderPathRejected('/page/RF20260731123045abcdef12.html', 'RF public page');
    });

    await runTest('GET /haibao/{kind}/{redpacket} rejects RP identifier', async () => {
        return assertPublicOrderPathRejected('/haibao/phone/RP20260731123045abcdef1234567890', 'RP poster');
    });

    await runTest('GET public poster path rejects malformed suffix', async () => {
        return assertPublicOrderPathRejected('/haibao/a4/20260731123045abcdef1g', 'malformed poster');
    });

    const failed = summarize();
    process.exit(failed > 0 ? 1 : 0);
})().catch((e) => { console.error('未捕获异常：', e); process.exit(1); });
