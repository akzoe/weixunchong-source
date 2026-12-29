/**
 * E2E: 卡券模块测试
 *
 * 测试范围：
 * - /voucher 无码入口说明（含 /orders?status=pending_use 恢复路径）
 * - /voucher?code= 待使用凭证页（退款-only）
 * - POST /voucher/redeem 已删除（404）
 * - /voucher/refund 退款页面
 *
 * 运行：
 *   TEST_BASE_URL=http://127.0.0.1:8765 node tests/e2e/voucher.js
 *   TEST_VOUCHER_CODE=XC00000000 node tests/e2e/voucher.js
 */

'use strict';

const { CookieJar, request, runTest, summarize, assert } = require('./_helpers');
const { ensureVoucherFixture, ensureClaimFixture } = require('./fixture-helper');

const BASE_URL = process.env.TEST_BASE_URL || 'http://127.0.0.1:8765';
let TEST_VOUCHER_CODE = process.env.TEST_VOUCHER_CODE || null;
if (TEST_VOUCHER_CODE && !/^XC[A-Z0-9]{8}$/.test(TEST_VOUCHER_CODE)) {
    throw new Error('TEST_VOUCHER_CODE 必须符合 XC[A-Z0-9]{8}，例如 XC00000000');
}

const encodeForm = (o) => Object.entries(o).map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`).join('&');
const extractCsrf = (html) => {
    const m = html.match(/<meta\s+name=["']csrf-token["']\s+content=["']([^"']+)["']/i);
    return m ? m[1] : null;
};

const ctx = {};

async function step1_voucher_entry_explains_recovery() {
    if (!TEST_VOUCHER_CODE) {
        const fixture = ensureVoucherFixture();
        TEST_VOUCHER_CODE = fixture.voucher_code;
    }

    const jar = new CookieJar();
    const res = await request('GET', `${BASE_URL}/app/voucher`, { cookieJar: jar });

    assert(res.status === 302, `GET /voucher 无码应 302 待使用订单，实际 ${res.status}`);
    assert(String(res.headers.location || '').includes('/app/orders?status=pending_use'), '无码入口应跳到待使用订单');

    ctx.jar = jar;
    return '入口说明 + 我的卡券恢复路径';
}

async function step2_orders_pending_use_renders() {
    const res = await request('GET', `${BASE_URL}/app/orders?status=pending_use`, { cookieJar: ctx.jar });

    assert(res.status === 200, `GET /orders?status=pending_use 应 200，实际 ${res.status}`);
    assert(res.body.includes('待填写') || res.body.includes('待使用') || res.body.includes('pending'), '页面应包含待填写状态');

    const csrf = extractCsrf(res.body);
    assert(csrf, '页面应包含 csrf-token');

    ctx.csrf = csrf;
    return 'orders pending_use 页面渲染正常';
}

async function step3_voucher_use_page() {
    assert(TEST_VOUCHER_CODE, '卡券 fixture 未初始化');

    const res = await request(
        'GET',
        `${BASE_URL}/app/voucher?code=${encodeURIComponent(TEST_VOUCHER_CODE)}`,
        { cookieJar: ctx.jar }
    );

    assert(res.status === 302, `GET /voucher?code 应 302 退款确认，实际 ${res.status}`);
    assert((res.headers.location || '').includes('/app/voucher/refund?voucher_code='), '有码入口应跳到退款确认');

    return `voucher_code=${TEST_VOUCHER_CODE}`;
}

async function step4_voucher_redeem_route_gone() {
    assert(TEST_VOUCHER_CODE, '卡券 fixture 未初始化');

    const body = encodeForm({
        voucher_code: TEST_VOUCHER_CODE,
    });

    const res = await request('POST', `${BASE_URL}/app/voucher/redeem`, {
        body,
        cookieJar: ctx.jar,
        headers: {
            'X-Requested-With': 'XMLHttpRequest',
            'Accept': 'application/json',
        },
    });

    assert(res.status === 404, `POST /voucher/redeem 应 404，实际 ${res.status}`);
    return 'redeem route gone';
}

async function step3b_voucher_path_use_page() {
    assert(TEST_VOUCHER_CODE, '卡券 fixture 未初始化');

    const res = await request(
        'GET',
        `${BASE_URL}/app/voucher/${encodeURIComponent(TEST_VOUCHER_CODE)}`,
        { cookieJar: ctx.jar }
    );

    assert(res.status === 302, `GET /voucher/{code} 应 302 退款确认，实际 ${res.status}`);
    assert((res.headers.location || '').includes('/app/voucher/refund?voucher_code='), '路径券码应跳到退款确认');

    return `voucher_path=${TEST_VOUCHER_CODE}`;
}

async function step5_voucher_use_is_refund_only() {
    assert(TEST_VOUCHER_CODE, '卡券 fixture 未初始化');

    const page = await request('GET', `${BASE_URL}/app/voucher?code=${TEST_VOUCHER_CODE}`, { cookieJar: ctx.jar });
    assert(page.status === 302, `GET /voucher?code 应 302 退款确认，实际 ${page.status}`);
    assert((page.headers.location || '').includes('/app/voucher/refund'), '凭证页应跳到退款确认');
    assert(!page.body.includes('/app/publish'), '凭证页不得再链到发布页');
    assert(!page.body.includes('/app/voucher/redeem'), '凭证页不得再提交核销');
    return 'refund-only';
}

async function step6_voucher_refund_page() {
    assert(TEST_VOUCHER_CODE, '卡券 fixture 未初始化');

    const res = await request(
        'GET',
        `${BASE_URL}/app/voucher/refund?voucher_code=${encodeURIComponent(TEST_VOUCHER_CODE)}`,
        { cookieJar: ctx.jar }
    );

    assert(res.status === 200, `GET /voucher/refund 应 200，实际 ${res.status}`);
    assert(res.body.includes(TEST_VOUCHER_CODE), `页面应包含卡券码 ${TEST_VOUCHER_CODE}`);
    assert(res.body.includes('退款') || res.body.includes('refund'), '页面应包含退款相关内容');

    const csrf = extractCsrf(res.body);
    assert(csrf, '退款页应包含 csrf-token');

    return `refund page 渲染正常`;
}

async function step7_refund_form_csrf_protection() {
    assert(TEST_VOUCHER_CODE, '卡券 fixture 未初始化');

    // 测试退款表单的 CSRF 保护（不实际提交退款）
    const page = await request(
        'GET',
        `${BASE_URL}/app/voucher/refund?voucher_code=${TEST_VOUCHER_CODE}`,
        { cookieJar: ctx.jar }
    );

    const csrf = extractCsrf(page.body);
    assert(csrf, '无法获取退款页 CSRF token');

    // 验证表单包含必要字段
    assert(page.body.includes('csrf_token') || page.body.includes('csrf-token'), '表单应包含 CSRF token 字段');
    assert(page.body.includes('voucher_code') || page.body.includes(TEST_VOUCHER_CODE), '表单应包含卡券码');

    return 'CSRF token 存在于退款表单';
}

async function step8_voucher_use_invalid_code() {
    const invalidCode = 'INVALID_CODE_12345';

    const res = await request(
        'GET',
        `${BASE_URL}/app/voucher?code=${encodeURIComponent(invalidCode)}`,
        { cookieJar: ctx.jar }
    );

    assert(res.status === 400, `格式错误的卡券码应返回 400，实际 ${res.status}`);
    assert(res.body.includes('格式不正确'), '格式错误页缺少明确原因');

    return '格式错误 400 + 明确原因';
}

// ── /voucher/claim 领取链路（2026-07-03 卡券领取页整改）──

async function step9_claim_missing_params_rejected() {
    const res = await request('GET', `${BASE_URL}/app/voucher/claim`, { cookieJar: ctx.jar });
    assert(res.status === 400, `无参 claim 应 400，实际 ${res.status}`);
    assert(res.body.includes('链接无效') || res.body.includes('参数缺失'), '应渲染链接无效反馈');
    return '无参 400';
}

async function step10_claim_invalid_token_rejected() {
    const fixture = ensureClaimFixture();
    const res = await request(
        'GET',
        `${BASE_URL}/app/voucher/claim?code=${encodeURIComponent(fixture.voucher_code)}&token=definitely-wrong-token`,
        { cookieJar: ctx.jar }
    );
    assert(res.status === 403, `错 token 应 403，实际 ${res.status}`);
    assert(res.body.includes('已失效') || res.body.includes('链接无效'), '应渲染链接失效反馈');
    return '错 token 403';
}

async function step11_claim_bind_and_idempotent_replay() {
    const fixture = ensureClaimFixture();

    // 确认页：GET 渲染（只读，不产生绑定副作用）
    const page = await request(
        'GET',
        `${BASE_URL}/app/voucher/claim?code=${encodeURIComponent(fixture.voucher_code)}&token=${encodeURIComponent(fixture.claim_token)}`,
        { cookieJar: ctx.jar }
    );
    assert(page.status === 200, `claim 确认页应 200，实际 ${page.status}`);
    assert(page.body.includes(fixture.voucher_code), '确认页应展示凭证码');
    assert(page.body.includes('name="csrf_token"'), '确认表单应带 CSRF hidden');
    const csrf = extractCsrf(page.body);
    assert(csrf, '确认页应含 csrf-token meta');

    // POST 绑定 → 302 到当前主体实际具备能力的目标。该 fixture 没有 submission，因此应到卡券页。
    const body = encodeForm({ csrf_token: csrf, code: fixture.voucher_code, token: fixture.claim_token });
    const bind = await request('POST', `${BASE_URL}/app/voucher/claim`, { body, cookieJar: ctx.jar });
    assert(bind.status === 302, `绑定应 302，实际 ${bind.status} ${bind.body.slice(0, 200)}`);
    const loc = bind.headers['location'] || '';
    assert(loc === `/app/voucher?code=${encodeURIComponent(fixture.voucher_code)}`, `无 submission 时应跳可用卡券页，实际 ${loc}`);
    const target = await request('GET', `${BASE_URL}${loc}`, {cookieJar: ctx.jar});
    assert(target.status === 302 && (target.headers.location || '').startsWith('/app/voucher/refund?'), '已领取历史凭证应进入退款确认');
    const refund = await request('GET', `${BASE_URL}${target.headers.location}`, {cookieJar: ctx.jar});
    assert(refund.status === 200 && refund.body.includes('id="voucherRefundForm"'), '领取后的退款确认表单不可用');

    // 幂等重放：同 payload 再提交（token hash 已清空）→ 仍 302，不产生冲突错误页
    const replay = await request('POST', `${BASE_URL}/app/voucher/claim`, { body, cookieJar: ctx.jar });
    assert(replay.status === 302, `同人重复领取应幂等 302，实际 ${replay.status} ${replay.body.slice(0, 200)}`);
    return `bind→${loc} + 幂等重放 302`;
}

async function main() {
    console.log('--- voucher E2E ---');
    console.log(`BASE_URL: ${BASE_URL}`);
    console.log(`TEST_VOUCHER_CODE: ${TEST_VOUCHER_CODE || '(未设置，部分测试将跳过)'}\n`);

    await runTest('Step 1: GET /voucher 无码入口说明与恢复路径', step1_voucher_entry_explains_recovery);
    await runTest('Step 2: GET /orders?status=pending_use 渲染正常', step2_orders_pending_use_renders);
    await runTest('Step 3: GET /voucher?code 页面渲染', step3_voucher_use_page);
    await runTest('Step 3b: GET /voucher/{code} 页面渲染', step3b_voucher_path_use_page);
    await runTest('Step 4: POST /voucher/redeem 已删除', step4_voucher_redeem_route_gone);
    await runTest('Step 5: GET /voucher?code 只退款', step5_voucher_use_is_refund_only);
    await runTest('Step 6: GET /voucher/refund 页面渲染', step6_voucher_refund_page);
    await runTest('Step 7: 退款表单 CSRF 保护', step7_refund_form_csrf_protection);
    await runTest('Step 8: 无效卡券码处理', step8_voucher_use_invalid_code);
    await runTest('Step 9: GET /voucher/claim 无参 → 400', step9_claim_missing_params_rejected);
    await runTest('Step 10: GET /voucher/claim 错 token → 403', step10_claim_invalid_token_rejected);
    await runTest('Step 11: claim 绑定 302 + 同人幂等重放', step11_claim_bind_and_idempotent_replay);

    const failed = summarize();
    process.exit(failed > 0 ? 1 : 0);
}

main().catch((e) => {
    console.error('未捕获异常：', e);
    process.exit(1);
});
