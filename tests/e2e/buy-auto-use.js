/**
 * E2E: 自动核销链路（buy-auto-use）
 *
 * 覆盖：首页一体化表单 → /buy/pay → 302 收银台 → 模拟回调成功 → /buy/success → 302 /orders?status=pending_use
 *      → 未使用凭证只能退款，/app/publish 404
 *
 * 决策：为什么不走完整的 POST /notify/wechat？
 *   - 微信 V3 回调需商户私钥 + 微信平台证书验签，本地稳定复现成本高
 *   - 验签 + AES-GCM 正确性已由 mock-notify.php 往返测试覆盖
 *   - attach 解析 + VoucherService 创建已由集成测试覆盖
 *   - 此 E2E 聚焦 HTTP 粘合层：pay → checkout 跳转、success 跳转判定、待用凭证退款-only
 *   - 中间步骤（回调已验签）通过 tests/tools/simulate-callback.php 直接入库
 *
 * 运行：
 *   # 1. 启动 dev server
 *   APP_CONFIG_PATH="$(pwd)/.env.php.test" php -S 127.0.0.1:8765 -t . >/tmp/wxc.log 2>&1 &
 *   # 2. 重置 DB
 *   bash tests/tools/reset-db.sh
 *   # 3. 跑 E2E
 *   TEST_BASE_URL=http://127.0.0.1:8765 node tests/e2e/buy-auto-use.js
 *
 * 环境变量：
 *   TEST_BASE_URL       （可选，默认 http://127.0.0.1:8765）
 *   TEST_OPENID         （可选，默认来自 .env.php.test 的 TEST_OPENID；这里硬编码）
 */

'use strict';

const http = require('http');
const { URL } = require('url');
const { spawnSync } = require('./php-runtime-helper');
const path = require('path');

const BASE_URL = process.env.TEST_BASE_URL || 'http://127.0.0.1:8765';
const TEST_OPENID = process.env.TEST_OPENID || 'oTestOpenid0123456789abcdef';
const APP_ROOT = path.resolve(__dirname, '../..');

// ========== HTTP 客户端 ==========

class CookieJar {
    constructor() { this.jar = new Map(); }
    setFromHeaders(setCookie) {
        if (!setCookie) return;
        const arr = Array.isArray(setCookie) ? setCookie : [setCookie];
        for (const raw of arr) {
            const pair = raw.split(';')[0].trim();
            const eq = pair.indexOf('=');
            if (eq < 0) continue;
            this.jar.set(pair.slice(0, eq), pair.slice(eq + 1));
        }
    }
    header() {
        if (this.jar.size === 0) return '';
        return [...this.jar.entries()].map(([k, v]) => `${k}=${v}`).join('; ');
    }
    get(name) { return this.jar.get(name) || ''; }
}

function request(method, urlStr, { body = null, headers = {}, cookieJar = null } = {}) {
    return new Promise((resolve, reject) => {
        const u = new URL(urlStr);
        const h = Object.assign({
            'User-Agent': 'Mozilla/5.0 MicroMessenger/8.0',
        }, headers);
        if (cookieJar) {
            const c = cookieJar.header();
            if (c) h['Cookie'] = c;
        }
        if (body && !h['Content-Type']) h['Content-Type'] = 'application/x-www-form-urlencoded';
        if (body) h['Content-Length'] = Buffer.byteLength(body);
        const req = http.request({
            method,
            hostname: u.hostname,
            port: u.port || 80,
            path: u.pathname + u.search,
            headers: h,
        }, (res) => {
            const chunks = [];
            res.on('data', (c) => chunks.push(c));
            res.on('end', () => {
                const buf = Buffer.concat(chunks).toString('utf8');
                if (cookieJar && res.headers['set-cookie']) {
                    cookieJar.setFromHeaders(res.headers['set-cookie']);
                }
                resolve({ status: res.statusCode, headers: res.headers, body: buf });
            });
        });
        req.on('error', reject);
        req.setTimeout(15000, () => req.destroy(new Error('request timeout')));
        if (body) req.write(body);
        req.end();
    });
}

function encodeForm(obj) {
    const pairs = [];
    for (const [k, v] of Object.entries(obj)) {
        if (Array.isArray(v)) {
            for (const item of v) pairs.push(`${encodeURIComponent(k)}=${encodeURIComponent(item)}`);
        } else {
            pairs.push(`${encodeURIComponent(k)}=${encodeURIComponent(v)}`);
        }
    }
    return pairs.join('&');
}

function extractMetaCsrf(html) {
    const m = html.match(/<meta\s+name=["']csrf-token["']\s+content=["']([^"']+)["']/i);
    return m ? m[1] : null;
}

function assertCheckoutPlan(page, price, days) {
    assert(page.status === 200, `GET checkout page 失败: ${page.status}`);
    const amount = page.body.match(/class="checkout-amount[^"]*"><small>¥<\/small>([\d.]+)<\/p>/);
    assert(amount && Number(amount[1]) === price, `收银台金额应为 ¥${price}`);
    const duration = page.body.match(/>服务有效期<\/span>\s*<span class="content">(\d+) 天<\/span>/);
    assert(duration && Number(duration[1]) === days, `收银台服务有效期应为 ${days} 天`);
}

// ========== 测试运行器 ==========

const results = [];
async function runTest(name, fn) {
    process.stdout.write(`▶ ${name} ... `);
    try {
        const detail = await fn();
        console.log(`✔${detail ? '  ' + detail : ''}`);
        results.push({ name, ok: true });
    } catch (e) {
        console.log(`✗\n  ${e.message}`);
        if (e.stack && process.env.DEBUG) console.error(e.stack);
        results.push({ name, ok: false, error: e.message });
    }
}

function assert(cond, msg) { if (!cond) throw new Error(msg); }

// ========== 登录 Session：复用 DEBUG_MODE 下的 TEST_OPENID ==========
// 在 .env.php.test 中 DEBUG_MODE=true + TEST_OPENID=oTestOpenid...
// AuthController 会在首次访问时把 TEST_OPENID 写入 $_SESSION['OPENID']。
// 实际上 EnvDetector::isWechat() 依赖 UA 中 MicroMessenger 关键字——已在 headers 设置。

async function bootstrapSession() {
    const jar = new CookieJar();
    const res = await request('GET', `${BASE_URL}/app/`, { cookieJar: jar });
    if (res.status !== 200) throw new Error(`GET /app 失败 status=${res.status}`);
    const csrf = extractMetaCsrf(res.body);
    if (!csrf) throw new Error('首页无 csrf-token meta');
    return { jar, csrf };
}

// ========== 步骤 1: POST /buy/pay → 302 /payment/checkout ==========

let stepContext = {};

async function testStep1_BuyPay() {
    const { jar, csrf } = await bootstrapSession();

    const body = encodeForm({
        csrf_token: csrf,
        plan_type: 'standard',
        contact_phone: '13800138000',
        agreement_confirmed: '1',
        auto_use: '1',
        species: 'CAT',
    });

    const res = await request('POST', `${BASE_URL}/app/buy`, { body, cookieJar: jar });
    assert(res.status === 302, `POST /buy/pay 应 302，实际 ${res.status}（body 前 200：${res.body.slice(0, 200)}）`);
    const loc = res.headers['location'] || '';
    assert(loc.includes('/app/payment/checkout'), `Location 应到 checkout，实际 ${loc}`);

    const checkoutPage = await request('GET', `${BASE_URL}${loc}`, { cookieJar: jar });
    assertCheckoutPlan(checkoutPage, 138, 3);
    const checkoutId = new URL(loc, BASE_URL).searchParams.get('checkout_id');
    assert(checkoutId, 'checkout_id 缺失');

    stepContext = { jar, csrf, checkoutId, sessionId: jar.get('WEIXUNCHONG_SESSION') };
    return `checkout=${checkoutId}`;
}

// ========== 步骤 2: 模拟回调成功 → 直接创建卡券入库 ==========

async function testStep2_SimulateCallback() {
    const { checkoutId, sessionId } = stepContext;
    assert(checkoutId && sessionId, '前置缺失 checkout session');

    const r = spawnSync('php', [
        'tests/tools/simulate-callback.php',
        `--checkout_id=${checkoutId}`,
        `--session_id=${sessionId}`,
        `--openid=${TEST_OPENID}`,
        '--amount=138',
        '--phone=13800138000',
        '--auto_use=1',
        '--species=CAT',
    ], { cwd: APP_ROOT, encoding: 'utf8' });

    if (r.status !== 0) {
        throw new Error(`simulate-callback 失败：\nSTDOUT: ${r.stdout}\nSTDERR: ${r.stderr}`);
    }
    const last = r.stdout.trim().split('\n').pop();
    const payload = JSON.parse(last);
    assert(payload.success, `创建卡券失败：${payload.msg}`);
    assert(/^XC[A-Z0-9]{8}$/.test(payload.voucher_code), `voucher_code 格式错误：${payload.voucher_code}`);
    assert(payload.auto_use_species === 'CAT', `auto_use_species 未透传：${payload.auto_use_species}`);

    stepContext.orderNumber = payload.order_number;
    stepContext.voucherCode = payload.voucher_code;
    return `voucher=${payload.voucher_code}`;
}

// ========== 步骤 3: GET /buy/success → 302 /orders?status=pending_use ==========

async function testStep3_SuccessRedirect() {
    const { jar, orderNumber } = stepContext;

    const res = await request(
        'GET',
        `${BASE_URL}/app/buy/success?order_number=${encodeURIComponent(orderNumber)}`,
        { cookieJar: jar }
    );
    assert(res.status === 302, `GET /buy/success 应 302（pending 凭证），实际 ${res.status}`);
    const loc = res.headers['location'] || '';
    const u = new URL(loc, BASE_URL);
    assert(u.pathname === '/app/orders', `应跳转 /app/orders，实际 ${loc}`);
    assert(u.searchParams.get('status') === 'pending_use', `应携带 status=pending_use，实际 ${loc}`);
    return `loc=${loc}`;
}

// ========== 步骤 4: 发布面 404，凭证页只退款 ==========

async function testStep4_PublishGoneAndRefundOnly() {
    const { jar, voucherCode } = stepContext;

    const gone = await request('GET', `${BASE_URL}/app/publish?species=cat&voucher_code=${voucherCode}&auto=1`, { cookieJar: jar });
    assert(gone.status === 404, `GET /publish 应 404，实际 ${gone.status}`);

    const submit = await request('POST', `${BASE_URL}/app/publish/submit`, {
        body: encodeForm({ voucher_code: voucherCode }),
        cookieJar: jar,
        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
    });
    assert(submit.status === 404, `POST /publish/submit 应 404，实际 ${submit.status}`);

    const page = await request('GET', `${BASE_URL}/app/voucher?code=${encodeURIComponent(voucherCode)}`, { cookieJar: jar });
    assert(page.status === 302, `GET /voucher?code 应 302 退款确认，实际 ${page.status}`);
    assert((page.headers.location || '').includes('/app/voucher/refund'), '凭证页应跳到退款确认');
    assert(!page.body.includes('/app/publish'), '凭证页不得再链到发布页');
    return 'publish=404 refund-only';
}

// ========== 步骤 5: DB 校验卡券仍待使用 ==========

async function testStep5_DbAssertion() {
    const { voucherCode } = stepContext;

    const script = `
$db = Database::getInstance();
$v = $db->getRow('SELECT status, order_id FROM wx_voucher WHERE voucher_code = ?', ['${voucherCode}']);
echo json_encode(['voucher_status' => $v['status'] ?? null, 'order_id' => $v['order_id'] ?? null]) . "\\n";
`;

    const r = spawnSync('php', ['-r', `
define('APP_ROOT', '${APP_ROOT}');
putenv('APP_CONFIG_PATH=${APP_ROOT}/.env.php.test');
spl_autoload_register(function(\$class) { \$f='${APP_ROOT}/core/'.\$class.'.php'; if(is_file(\$f)) require_once \$f; });
${script}
`], { cwd: APP_ROOT, encoding: 'utf8' });

    if (r.status !== 0) throw new Error(`DB 查询失败：${r.stderr}`);
    const payload = JSON.parse(r.stdout.trim().split('\n').pop());
    assert(payload.voucher_status === 'pending', `卡券状态应 pending，实际 ${payload.voucher_status}`);
    return `voucher=pending`;
}

// ========== 主流程 ==========

async function main() {
    console.log('--- buy-auto-use E2E ---');
    console.log(`BASE_URL:    ${BASE_URL}`);
    console.log(`TEST_OPENID: ${TEST_OPENID}\n`);

    await runTest('高级版新购按配置价格进入收银台', async () => {
        const { jar, csrf } = await bootstrapSession();
        const body = encodeForm({
            csrf_token: csrf, plan_type: 'enhanced', amount: '138', contact_phone: '13800138000', agreement_confirmed: '1',
        });
        const res = await request('POST', `${BASE_URL}/app/buy`, { body, cookieJar: jar });
        const loc = res.headers.location || '';
        assert(res.status === 302 && /^\/app\/payment\/checkout\?checkout_id=[a-f0-9]{32}$/.test(loc), `高级版收银台跳转异常 ${res.status}`);
        const page = await request('GET', `${BASE_URL}${loc}`, { cookieJar: jar });
        assertCheckoutPlan(page, 198, 7);
        return 'enhanced ¥198';
    });
    await runTest('Step 1: POST /buy/pay → 302 /payment/checkout', testStep1_BuyPay);
    await runTest('Step 2: simulate callback → voucher created', testStep2_SimulateCallback);
    await runTest('Step 3: GET /buy/success → 302 /orders?status=pending_use', testStep3_SuccessRedirect);
    await runTest('Step 4: GET /publish 404 + voucher refund-only', testStep4_PublishGoneAndRefundOnly);
    await runTest('Step 5: DB assert voucher still pending', testStep5_DbAssertion);

    const failed = results.filter(r => !r.ok);
    console.log(`\n合计：${results.length} 步，失败：${failed.length}`);
    if (failed.length > 0) {
        for (const f of failed) console.log(`  ✗ ${f.name}: ${f.error}`);
        process.exit(1);
    }
    process.exit(0);
}

main().catch((e) => { console.error('未捕获异常：', e); process.exit(1); });
