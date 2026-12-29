/**
 * E2E: H5 非微信浏览器身份流程
 *
 * 覆盖：非 MicroMessenger UA → 购卡（手机号）→ 回调 attach 携带 phone
 *      → 卡券 user_phone 字段正确入库（user_openid 为空/非微信标识）
 *
 * 关注点：
 *   BuyController::pay 在非微信环境下依然接受手机号
 *   PaymentMetadataCodec callback root 正确保留 phone
 *   VoucherService::createVoucher 写入 user_phone 而非 user_openid
 *
 * 运行：见 tests/e2e/buy-auto-use.js 顶部说明
 */

'use strict';

const http = require('http');
const { URL } = require('url');
const { spawnSync } = require('./php-runtime-helper');
const path = require('path');

const BASE_URL = process.env.TEST_BASE_URL || 'http://127.0.0.1:8765';
const APP_ROOT = path.resolve(__dirname, '../..');
// 非微信 UA（Safari on iOS）
const H5_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 16_0 like Mac OS X) AppleWebKit/605.1.15 Safari/604.1';
// H5 匿名用户（无 openid）；通过 user_phone + payment_channel='alipay' 关联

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
        const h = Object.assign({ 'User-Agent': H5_UA }, headers);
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
const TEST_PHONE = '13811138000';

async function step1_h5_pay() {
    const jar = new CookieJar();
    const home = await request('GET', `${BASE_URL}/app/`, { cookieJar: jar });
    assert(home.status === 200, `GET /app 失败 ${home.status}`);
    const csrf = extractCsrf(home.body);
    assert(csrf, '无 csrf-token');

    const body = encodeForm({
        csrf_token: csrf,
        plan_type: 'standard',
        contact_phone: TEST_PHONE,
        agreement_confirmed: '1',
        payment_method: 'alipay',  // H5 非微信 → 支付宝
    });
    const res = await request('POST', `${BASE_URL}/app/buy`, { body, cookieJar: jar });
    assert(res.status === 302, `POST /buy/pay 应 302，实际 ${res.status}`);
    const loc = res.headers['location'] || '';
    assert(loc.includes('/app/payment/checkout'), `Location 错误：${loc}`);

    const checkoutPage = await request('GET', `${BASE_URL}${loc}`, { cookieJar: jar });
    assert(checkoutPage.status === 200, `GET checkout page 失败: ${checkoutPage.status}`);
    const checkoutId = new URL(loc, BASE_URL).searchParams.get('checkout_id');
    assert(checkoutId, 'checkout_id 缺失');
    ctx.jar = jar; ctx.checkoutId = checkoutId; ctx.sessionId = jar.get('WEIXUNCHONG_SESSION');
    return `checkout=${checkoutId}`;
}

async function step2_simulate_alipay_callback() {
    // 支付宝回调匿名场景：不传 openid，让 wx_voucher.user_openid 留 NULL
    const r = spawnSync('php', [
        'tests/tools/simulate-callback.php',
        `--checkout_id=${ctx.checkoutId}`,
        `--session_id=${ctx.sessionId}`,
        '--amount=138',
        `--phone=${TEST_PHONE}`,
        '--source=alipay',
    ], { cwd: APP_ROOT, encoding: 'utf8' });
    if (r.status !== 0) throw new Error(`simulate-callback 失败：${r.stderr}`);
    const payload = JSON.parse(r.stdout.trim().split('\n').pop());
    assert(payload.success, `创建卡券失败：${payload.msg}`);
    ctx.orderNumber = payload.order_number;
    ctx.voucherCode = payload.voucher_code;
    return `voucher=${payload.voucher_code}`;
}

async function step3_db_assert_phone_persisted() {
    const script = `
putenv('APP_CONFIG_PATH=${APP_ROOT}/.env.php.test');
spl_autoload_register(function(\$c){ \$f='${APP_ROOT}/core/'.\$c.'.php'; if(is_file(\$f)) require_once \$f; });
\$db = Database::getInstance();
\$v = \$db->getRow('SELECT user_openid, user_phone, payment_channel, status, price FROM wx_voucher WHERE voucher_code = ?', ['${ctx.voucherCode}']);
echo json_encode(\$v);
`;
    const r = spawnSync('php', ['-r', script], { cwd: APP_ROOT, encoding: 'utf8' });
    if (r.status !== 0) throw new Error(`DB 查询失败：${r.stderr}`);
    const v = JSON.parse(r.stdout.trim().split('\n').pop());
    assert(v.user_phone === TEST_PHONE, `user_phone 未入库：${v.user_phone}`);
    assert(v.user_openid === null, `user_openid 应为 NULL（H5 匿名）：${v.user_openid}`);
    assert(v.payment_channel === 'alipay', `payment_channel 应为 alipay：${v.payment_channel}`);
    assert(v.status === 'pending', `状态应 pending，实际 ${v.status}`);
    assert(parseFloat(v.price) === 138.00, `价格错误：${v.price}`);
    return `phone=${v.user_phone} channel=${v.payment_channel}`;
}

async function step4_voucher_list_by_phone() {
    // H5 用户访问卡包，需要 session['user_phone']
    // 简化验证：直接 DB 层按 user_phone 查询能否找到
    const script = `
putenv('APP_CONFIG_PATH=${APP_ROOT}/.env.php.test');
spl_autoload_register(function(\$c){ \$f='${APP_ROOT}/core/'.\$c.'.php'; if(is_file(\$f)) require_once \$f; });
\$db = Database::getInstance();
\$rows = \$db->getAll('SELECT voucher_code FROM wx_voucher WHERE user_phone = ? ORDER BY created_at DESC', ['${TEST_PHONE}']);
echo json_encode(['count' => count(\$rows), 'codes' => array_column(\$rows, 'voucher_code')]);
`;
    const r = spawnSync('php', ['-r', script], { cwd: APP_ROOT, encoding: 'utf8' });
    if (r.status !== 0) throw new Error(`DB 查询失败：${r.stderr}`);
    const payload = JSON.parse(r.stdout.trim().split('\n').pop());
    assert(payload.count >= 1, `手机号查询应返回 ≥1 张卡券，实际 ${payload.count}`);
    assert(payload.codes.includes(ctx.voucherCode), `卡券码应在列表中：${ctx.voucherCode} not in ${payload.codes}`);
    return `count=${payload.count}`;
}

async function main() {
    console.log('--- h5-non-wechat E2E ---');
    console.log(`BASE_URL: ${BASE_URL}`);
    console.log(`UA:       ${H5_UA.slice(0, 50)}...\n`);

    await runTest('Step 1: H5 UA + 手机号 → POST /buy/pay → 302', step1_h5_pay);
    await runTest('Step 2: simulate alipay callback → voucher created (anonymous)', step2_simulate_alipay_callback);
    await runTest('Step 3: DB 断言 user_phone 入库 + user_openid IS NULL + payment_channel=alipay', step3_db_assert_phone_persisted);
    await runTest('Step 4: 按手机号可查到卡券', step4_voucher_list_by_phone);

    const failed = results.filter(r => !r.ok);
    console.log(`\n合计：${results.length} 步，失败：${failed.length}`);
    if (failed.length) { for (const f of failed) console.log(`  ✗ ${f.name}: ${f.error}`); process.exit(1); }
    process.exit(0);
}

main().catch((e) => { console.error('未捕获异常：', e); process.exit(1); });
