/**
 * E2E: 历史凭证返回兼容夹具（auto_use=0）；不代替现行物料购买验收
 *
 * 验证 auto_use=0 时支付成功后落到待使用列表，
 * 未使用凭证只能申请退款，卡券发布入口 404。
 *
 * 运行：见 tests/e2e/buy-auto-use.js 顶部说明
 */

'use strict';

const http = require('http');
const { URL } = require('url');
const { spawnSync } = require('./php-runtime-helper');
const path = require('path');

const BASE_URL = process.env.TEST_BASE_URL || 'http://127.0.0.1:8765';
const TEST_OPENID = process.env.TEST_OPENID || 'oTestOpenid0123456789abcdef';
const APP_ROOT = path.resolve(__dirname, '../..');

class CookieJar {
    constructor() { this.jar = new Map(); }
    setFromHeaders(sc) {
        if (!sc) return;
        (Array.isArray(sc) ? sc : [sc]).forEach((raw) => {
            const pair = raw.split(';')[0].trim();
            const eq = pair.indexOf('=');
            if (eq > 0) this.jar.set(pair.slice(0, eq), pair.slice(eq + 1));
        });
    }
    header() {
        return this.jar.size ? [...this.jar.entries()].map(([k, v]) => `${k}=${v}`).join('; ') : '';
    }
    get(name) { return this.jar.get(name) || ''; }
}

function request(method, urlStr, { body = null, headers = {}, cookieJar = null } = {}) {
    return new Promise((resolve, reject) => {
        const u = new URL(urlStr);
        const h = Object.assign({ 'User-Agent': 'Mozilla/5.0 MicroMessenger/8.0' }, headers);
        if (cookieJar) { const c = cookieJar.header(); if (c) h['Cookie'] = c; }
        if (body && !h['Content-Type']) h['Content-Type'] = 'application/x-www-form-urlencoded';
        if (body) h['Content-Length'] = Buffer.byteLength(body);
        const req = http.request({
            method, hostname: u.hostname, port: u.port || 80,
            path: u.pathname + u.search, headers: h,
        }, (res) => {
            const chunks = [];
            res.on('data', (c) => chunks.push(c));
            res.on('end', () => {
                if (cookieJar && res.headers['set-cookie']) cookieJar.setFromHeaders(res.headers['set-cookie']);
                resolve({ status: res.statusCode, headers: res.headers, body: Buffer.concat(chunks).toString('utf8') });
            });
        });
        req.on('error', reject);
        req.setTimeout(15000, () => req.destroy(new Error('timeout')));
        if (body) req.write(body);
        req.end();
    });
}

const encodeForm = (o) => Object.entries(o).map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`).join('&');
const extractCsrf = (html) => { const m = html.match(/<meta\s+name=["']csrf-token["']\s+content=["']([^"']+)["']/i); return m ? m[1] : null; };

const results = [];
async function runTest(name, fn) {
    process.stdout.write(`▶ ${name} ... `);
    try { const d = await fn(); console.log(`✔${d ? '  ' + d : ''}`); results.push({ name, ok: true }); }
    catch (e) { console.log(`✗\n  ${e.message}`); results.push({ name, ok: false, error: e.message }); }
}
const assert = (c, m) => { if (!c) throw new Error(m); };

const ctx = {};

async function step1_pay_without_auto_use() {
    const jar = new CookieJar();
    const home = await request('GET', `${BASE_URL}/app/`, { cookieJar: jar });
    assert(home.status === 200, `GET /app 失败 ${home.status}`);
    const csrf = extractCsrf(home.body);
    assert(csrf, '无 csrf-token');

    const body = encodeForm({
        csrf_token: csrf,
        plan_type: 'standard',
        contact_phone: '13900139000',
        agreement_confirmed: '1',
        // 注意：不传 auto_use
    });
    const res = await request('POST', `${BASE_URL}/app/buy`, { body, cookieJar: jar });
    assert(res.status === 302, `POST /buy/pay 应 302，实际 ${res.status}`);
    const loc = res.headers['location'] || '';
    assert(loc.includes('/app/payment/checkout'), `Location 错误：${loc}`);
    assert(!loc.includes('auto_use=1'), `传统流程 Location 不应含 auto_use=1：${loc}`);

    const checkoutPage = await request('GET', `${BASE_URL}${loc}`, { cookieJar: jar });
    assert(checkoutPage.status === 200, `GET checkout page 失败: ${checkoutPage.status}`);
    const checkoutId = new URL(loc, BASE_URL).searchParams.get('checkout_id');
    assert(checkoutId, 'checkout_id 缺失');
    ctx.jar = jar;
    ctx.csrf = csrf;
    ctx.checkoutId = checkoutId;
    ctx.sessionId = jar.get('WEIXUNCHONG_SESSION');
    return `checkout=${checkoutId}`;
}

async function step2_simulate_callback_no_auto() {
    const r = spawnSync('php', [
        'tests/tools/simulate-callback.php',
        `--checkout_id=${ctx.checkoutId}`,
        `--session_id=${ctx.sessionId}`,
        `--openid=${TEST_OPENID}`,
        '--amount=138',  // standard 套餐
        '--phone=13900139000',
        // 不传 auto_use，验证默认 0
    ], { cwd: APP_ROOT, encoding: 'utf8' });
    if (r.status !== 0) throw new Error(`simulate-callback 失败：${r.stderr}`);
    const payload = JSON.parse(r.stdout.trim().split('\n').pop());
    assert(payload.success, `创建卡券失败：${payload.msg}`);
    assert(!payload.auto_use, `auto_use 应为 0/null，实际 ${payload.auto_use}`);
    ctx.orderNumber = payload.order_number;
    ctx.voucherCode = payload.voucher_code;
    return `voucher=${payload.voucher_code} auto_use=0`;
}

// 交付状态轮询三态与防护（2026-07-03 成功页整改）：
// step1 后（回调未到）→ pending；step2 后（voucher 落库）→ ready；无 checkout proof → 403。
async function step2a_claim_status_pending_before_callback() {
    const res = await request(
        'GET',
        `${BASE_URL}/app/buy/claim-status?checkout_id=${encodeURIComponent(ctx.checkoutId)}`,
        { cookieJar: ctx.jar }
    );
    assert(res.status === 200, `claim-status 应 200，实际 ${res.status}`);
    const payload = JSON.parse(res.body);
    assert(payload.success === true && payload.state === 'pending', `回调前应 pending，实际 ${res.body}`);
    return 'state=pending';
}

async function step2b_claim_status_ready_and_proof_gate() {
    const res = await request(
        'GET',
        `${BASE_URL}/app/buy/claim-status?checkout_id=${encodeURIComponent(ctx.checkoutId)}`,
        { cookieJar: ctx.jar }
    );
    assert(res.status === 200, `claim-status 应 200，实际 ${res.status}`);
    const payload = JSON.parse(res.body);
    assert(payload.success === true && payload.state === 'ready', `回调后应 ready，实际 ${res.body}`);

    // 无 checkout proof 的新会话不得读取交付状态（fail-closed）
    const anonRes = await request(
        'GET',
        `${BASE_URL}/app/buy/claim-status?checkout_id=${encodeURIComponent(ctx.checkoutId)}`,
        { cookieJar: new CookieJar() }
    );
    assert(anonRes.status === 403, `无 proof 会话应 403，实际 ${anonRes.status}`);
    return 'state=ready + 无 proof 403';
}

async function step3_success_redirects_to_pending_use() {
    const res = await request(
        'GET',
        `${BASE_URL}/app/buy/success?checkout_id=${encodeURIComponent(ctx.checkoutId)}`,
        { cookieJar: ctx.jar }
    );
    assert(res.status === 302, `GET /buy/success 应 302（pending 凭证），实际 ${res.status}`);
    const loc = res.headers['location'] || '';
    assert(loc.includes('/app/orders?status=pending_use'), `应跳转待使用列表，实际 ${loc}`);
    return `loc=${loc}`;
}

async function step4_voucher_list_shows_pending() {
    const entry = await request('GET', `${BASE_URL}/app/voucher`, { cookieJar: ctx.jar });
    assert(entry.status === 302, `GET /voucher 无码应 302 待使用订单，实际 ${entry.status}`);
    assert((entry.headers.location || '').includes('/app/orders?status=pending_use'), '无码入口应跳到待使用订单');

    const res = await request('GET', `${BASE_URL}/app/orders?status=pending_use`, { cookieJar: ctx.jar });
    assert(res.status === 200, `GET /orders?status=pending_use 应 200，实际 ${res.status}`);
    assert(res.body.includes(ctx.voucherCode),
        `订单列表 pending_use tab 应包含 ${ctx.voucherCode}`);
    return `voucher=${ctx.voucherCode}`;
}

async function step5_publish_gone_refund_only() {
    const gone = await request('GET', `${BASE_URL}/app/publish?species=cat&voucher_code=${ctx.voucherCode}`, { cookieJar: ctx.jar });
    assert(gone.status === 404, `GET /publish 应 404，实际 ${gone.status}`);

    const page = await request('GET', `${BASE_URL}/app/voucher?code=${encodeURIComponent(ctx.voucherCode)}`, { cookieJar: ctx.jar });
    assert(page.status === 302, `GET /voucher?code 应 302 退款确认，实际 ${page.status}`);
    assert((page.headers.location || '').includes('/app/voucher/refund'), '凭证页应跳到退款确认');
    assert(!page.body.includes('/app/publish'), '凭证页不得再链到发布页');
    return 'publish=404 refund-only';
}

async function main() {
    console.log('--- buy-traditional E2E ---');
    console.log(`BASE_URL:    ${BASE_URL}\n`);

    await runTest('Step 1: POST /buy/pay（无 auto_use）→ 302 checkout', step1_pay_without_auto_use);
    await runTest('Step 1.5: claim-status 回调前 = pending', step2a_claim_status_pending_before_callback);
    await runTest('Step 2: simulate callback（auto_use=0）', step2_simulate_callback_no_auto);
    await runTest('Step 2.5: claim-status 回调后 = ready + 无 proof 403', step2b_claim_status_ready_and_proof_gate);
    await runTest('Step 3: GET /buy/success → 302 /orders?status=pending_use', step3_success_redirects_to_pending_use);
    await runTest('Step 4: GET /voucher 说明入口 → /orders?status=pending_use 含卡券', step4_voucher_list_shows_pending);
    await runTest('Step 5: GET /publish 404 + voucher refund-only', step5_publish_gone_refund_only);

    const failed = results.filter(r => !r.ok);
    console.log(`\n合计：${results.length} 步，失败：${failed.length}`);
    if (failed.length) { for (const f of failed) console.log(`  ✗ ${f.name}: ${f.error}`); process.exit(1); }
    process.exit(0);
}

main().catch((e) => { console.error('未捕获异常：', e); process.exit(1); });
