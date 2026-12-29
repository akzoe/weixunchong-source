/**
 * E2E: BuyController::successPage 全分支 HTTP 粘合层
 *
 * 覆盖：processing proof gate、主体不匹配 fail-closed、匿名 claim 渲染、
 * auto_use cat/dog/无物种、pending_use、已绑定 openid 非 auto 路径。
 *
 * 运行：WXC_DEV_START_MYSQL=1 bash tools/run-dev-e2e.sh（含本文件）
 * 或：TEST_BASE_URL=http://127.0.0.1:8765 node tests/e2e/buy-success-branches.js
 */
'use strict';

const http = require('http');
const { URL } = require('url');
const { spawnSync } = require('./php-runtime-helper');
const path = require('path');

const BASE_URL = process.env.TEST_BASE_URL || 'http://127.0.0.1:8765';
const TEST_OPENID = process.env.TEST_OPENID || 'oTestOpenid0123456789abcdef';
const OTHER_OPENID = process.env.TEST_OTHER_OPENID || 'oOtherOpenid0123456789abcde0';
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
    header() { return this.jar.size ? [...this.jar.entries()].map(([k, v]) => `${k}=${v}`).join('; ') : ''; }
    get(name) { return this.jar.get(name) || ''; }
}

function request(method, urlStr, { body = null, headers = {}, cookieJar = null } = {}) {
    return new Promise((resolve, reject) => {
        const u = new URL(urlStr);
        const h = Object.assign({ 'User-Agent': 'Mozilla/5.0 MicroMessenger/8.0' }, headers);
        if (cookieJar) { const c = cookieJar.header(); if (c) h['Cookie'] = c; }
        if (body && !h['Content-Type']) h['Content-Type'] = 'application/x-www-form-urlencoded';
        if (body) h['Content-Length'] = Buffer.byteLength(body);
        const req = http.request({ method, hostname: u.hostname, port: u.port || 80, path: u.pathname + u.search, headers: h }, (res) => {
            const chunks = [];
            res.on('data', (c) => chunks.push(c));
            res.on('end', () => {
                if (cookieJar && res.headers['set-cookie']) cookieJar.setFromHeaders(res.headers['set-cookie']);
                resolve({ status: res.statusCode, headers: res.headers, body: Buffer.concat(chunks).toString('utf8') });
            });
        });
        req.on('error', reject);
        req.setTimeout(20000, () => req.destroy(new Error('timeout')));
        if (body) req.write(body);
        req.end();
    });
}

const encodeForm = (o) => Object.entries(o).map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`).join('&');
const extractCsrf = (html) => { const m = html.match(/<meta\s+name=["']csrf-token["']\s+content=["']([^"']+)["']/i); return m ? m[1] : null; };
const assert = (c, m) => { if (!c) throw new Error(m); };
const results = [];
async function runTest(name, fn) {
    process.stdout.write(`▶ ${name} ... `);
    try { const d = await fn(); console.log(`✔${d ? '  ' + d : ''}`); results.push({ name, ok: true }); }
    catch (e) { console.log(`✗\n  ${e.message}`); results.push({ name, ok: false, error: e.message }); }
}

async function bootstrapSession(openidCookie) {
    const jar = new CookieJar();
    const res = await request('GET', `${BASE_URL}/app/`, { cookieJar: jar });
    assert(res.status === 200, `GET /app 失败 ${res.status}`);
    const csrf = extractCsrf(res.body);
    assert(csrf, '无 csrf-token');
    if (openidCookie) jar.jar.set('WEIXUNCHONG_SESSION', openidCookie);
    return { jar, csrf };
}

async function checkoutAndSimulate({ autoUse = '0', species = '', openid = TEST_OPENID, phone = '13800138000' } = {}) {
    const { jar, csrf } = await bootstrapSession(null);
    const payBody = encodeForm({
        csrf_token: csrf,
        plan_type: 'standard',
        contact_phone: phone,
        agreement_confirmed: '1',
        auto_use: autoUse,
        species,
    });
    const pay = await request('POST', `${BASE_URL}/app/buy`, { body: payBody, cookieJar: jar });
    assert(pay.status === 302, `POST /buy 应 302，实际 ${pay.status}`);
    const loc = pay.headers.location || '';
    assert(loc.includes('/app/payment/checkout'), `checkout location 错误: ${loc}`);
    const checkoutId = new URL(loc, BASE_URL).searchParams.get('checkout_id');
    const sessionId = jar.get('WEIXUNCHONG_SESSION');
    assert(checkoutId && sessionId, 'checkout/session 缺失');

    const simArgs = [
        'tests/tools/simulate-callback.php',
        `--checkout_id=${checkoutId}`,
        `--session_id=${sessionId}`,
        `--openid=${openid}`,
        '--amount=138',
        `--phone=${phone}`,
        `--auto_use=${autoUse}`,
    ];
    if (species) simArgs.push(`--species=${species}`);
    const r = spawnSync('php', simArgs, { cwd: APP_ROOT, encoding: 'utf8' });
    if (r.status !== 0) throw new Error(`simulate-callback 失败: ${r.stderr || r.stdout}`);
    const payload = JSON.parse(r.stdout.trim().split('\n').pop());
    assert(payload.success, payload.msg || 'simulate failed');
    return { jar, payload, checkoutId };
}

function locationOf(res) {
    return res.headers.location || '';
}

(async () => {
    await runTest('processing proof gate 无 checkout 时 fail-closed', async () => {
        const orderNumber = `${Date.now()}${Math.random().toString(16).slice(2, 10)}`;
        const res = await request('GET', `${BASE_URL}/app/buy/success?order_number=${encodeURIComponent(orderNumber)}`);
        assert(res.status === 403, `应 403，实际 ${res.status}`);
        assert(!res.body.includes('支付结果确认中'), '无 proof 不得进入 processing 页');
        return '403';
    });

    await runTest('auto_use CAT → /app/orders?status=pending_use', async () => {
        const { jar, payload, checkoutId } = await checkoutAndSimulate({ autoUse: '1', species: 'CAT' });
        const res = await request('GET', `${BASE_URL}/app/buy/success?checkout_id=${encodeURIComponent(checkoutId)}`, { cookieJar: jar });
        assert(res.status === 302, `应 302，实际 ${res.status}`);
        const loc = locationOf(res);
        assert(loc.includes('/app/orders?status=pending_use'), loc);
        return loc;
    });

    await runTest('auto_use DOG → /app/orders?status=pending_use', async () => {
        const { jar, payload, checkoutId } = await checkoutAndSimulate({ autoUse: '1', species: 'DOG' });
        const res = await request('GET', `${BASE_URL}/app/buy/success?voucher_code=${encodeURIComponent(payload.voucher_code)}`, { cookieJar: jar });
        assert(res.status === 302, `应 302，实际 ${res.status}`);
        const loc = locationOf(res);
        assert(loc.includes('/app/orders?status=pending_use'), loc);
        return loc;
    });

    await runTest('auto_use 无 species → /app/orders?status=pending_use', async () => {
        const { jar, payload, checkoutId } = await checkoutAndSimulate({ autoUse: '1', species: '' });
        const res = await request('GET', `${BASE_URL}/app/buy/success?voucher_code=${encodeURIComponent(payload.voucher_code)}`, { cookieJar: jar });
        assert(res.status === 302, `应 302，实际 ${res.status}`);
        const loc = locationOf(res);
        assert(loc.includes('/app/orders?status=pending_use'), loc);
        return loc;
    });

    await runTest('非 auto_use pending → /app/orders?status=pending_use', async () => {
        const { jar, payload, checkoutId } = await checkoutAndSimulate({ autoUse: '0' });
        const res = await request('GET', `${BASE_URL}/app/buy/success?voucher_code=${encodeURIComponent(payload.voucher_code)}`, { cookieJar: jar });
        assert(res.status === 302, `应 302，实际 ${res.status}`);
        const loc = locationOf(res);
        assert(loc.includes('/app/orders?status=pending_use'), loc);
        return loc;
    });

    await runTest('主体不匹配 fail-closed', async () => {
        const seeded = spawnSync('php', ['tests/tools/seed-test-user.php', '--openid=' + OTHER_OPENID], {cwd: APP_ROOT, encoding: 'utf8'});
        assert(seeded.status === 0, '另一主体夹具未建立');
        const { payload } = await checkoutAndSimulate({ autoUse: '0', openid: OTHER_OPENID });
        const other = await bootstrapSession(null);
        const res = await request('GET', `${BASE_URL}/app/buy/success?voucher_code=${encodeURIComponent(payload.voucher_code)}`, { cookieJar: other.jar });
        assert(res.status === 403, `应 403，实际 ${res.status}`);
        return '403';
    });

    await runTest('匿名券渲染 200 + claim 入口', async () => {
        const { jar, payload, checkoutId } = await checkoutAndSimulate({ autoUse: '0', openid: '', phone: '13900005678' });
        const denied = await request('GET', `${BASE_URL}/app/buy/success?voucher_code=${encodeURIComponent(payload.voucher_code)}`);
        assert(denied.status === 403, '仅凭匿名凭证码不得访问结果');
        const res = await request('GET', `${BASE_URL}/app/buy/success?checkout_id=${encodeURIComponent(checkoutId)}`, {cookieJar: jar});
        assert(res.status === 200, `匿名应 200，实际 ${res.status}`);
        assert(res.body.includes('data-claim-endpoint="/app/buy/claim-token"'), '缺 claim POST 入口');
        assert(res.body.includes(payload.voucher_code), '应展示卡券码');
        return payload.voucher_code;
    });

    const failed = results.filter((r) => !r.ok);
    console.log(`\n${results.length - failed.length}/${results.length} passed`);
    if (failed.length) {
        failed.forEach((f) => console.error(`  ✗ ${f.name}: ${f.error}`));
        process.exit(1);
    }
})();
