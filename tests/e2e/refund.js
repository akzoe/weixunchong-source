/**
 * E2E: 后台退款审核流程
 *
 * 覆盖：Dashboard 登录 → 种子数据（seed pending refund）→ POST /admin/?page=refund_review
 *      → 验证 reject 分支全流程（CSRF + 二级密码 + DB 状态翻转）
 *
 * 不覆盖：approve 分支（需真实支付网关；由 RefundControllerTest 的 processReview 集成测试 + 人工回归覆盖）
 *
 * 运行：
 *   APP_CONFIG_PATH="$(pwd)/.env.php.test" \
 *   DASHBOARD_CONFIG_PATH="$(pwd)/tests/integration/fixtures/dashboard_config_test.php" \
 *   php -S 127.0.0.1:8765 -t . &
 *   bash tests/tools/reset-db.sh
 *   node tests/e2e/refund.js
 */

'use strict';

const http = require('http');
const { URL } = require('url');
const { spawnSync } = require('./php-runtime-helper');
const path = require('path');
const {
    DEFAULT_ADMIN_USERNAME,
    DEFAULT_ADMIN_PASSWORD,
    assertSafeE2eTarget,
} = require('./admin-auth-helper');

const BASE_URL = process.env.TEST_BASE_URL || 'http://127.0.0.1:8765';
function normalizeDashboardBaseUrl(baseUrl) {
    const raw = String(baseUrl || '').replace(/\/+$/, '');
    if (/\/app\/admin(?:\/|$)/.test(raw)) {
        return `${raw}/`;
    }
    return `${raw}/app/admin/`;
}
const DASHBOARD_BASE = normalizeDashboardBaseUrl(BASE_URL);
const SEC_PASS = 'test_sec_pass';  // 与 fixtures/dashboard_config_test.php 对齐
const APP_ROOT = path.resolve(__dirname, '../..');
const APP_CONFIG_PATH = process.env.TEST_APP_CONFIG_PATH || path.join(APP_ROOT, '.env.php.test');

function phpTestDbBootstrap() {
    const configPath = APP_CONFIG_PATH.replace(/'/g, "'\\''");
    return `
putenv('APP_CONFIG_PATH=${configPath}');
require_once '${APP_ROOT}/core/EnvConfig.php';
spl_autoload_register(function(\$c){ \$f='${APP_ROOT}/core/'.\$c.'.php'; if(is_file(\$f)) require_once \$f; });
\$config = EnvConfig::all();
\$dbName = (string)(\$config['DB_NAME'] ?? '');
if (!preg_match('/_test$/', \$dbName) && getenv('TEST_ALLOW_NON_TEST_DB') !== '1') {
    fwrite(STDERR, 'refuse to run refund e2e against non-test database: ' . \$dbName . PHP_EOL);
    exit(3);
}
\$db = Database::getInstance();
`;
}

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
}

function request(method, urlStr, { body = null, headers = {}, cookieJar = null } = {}) {
    return new Promise((resolve, reject) => {
        const u = new URL(urlStr);
        const h = Object.assign({ 'User-Agent': 'Mozilla/5.0' }, headers);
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
const extractFormCsrf = (html) => {
    const m = html.match(/name=["']csrf_token["']\s+value=["']([^"']+)["']/i);
    return m ? m[1] : null;
};

const results = [];
async function runTest(name, fn) {
    process.stdout.write(`▶ ${name} ... `);
    try { const d = await fn(); console.log(`✔${d ? '  ' + d : ''}`); results.push({ name, ok: true }); }
    catch (e) { console.log(`✗\n  ${e.message}`); results.push({ name, ok: false, error: e.message }); }
}
const assert = (c, m) => { if (!c) throw new Error(m); };

async function loginAdmin() {
    const jar = new CookieJar();
    const login = await request('GET', DASHBOARD_BASE, { cookieJar: jar });
    assert(login.status === 200, `登录页应 200，实际 ${login.status}`);
    const loginCsrf = extractFormCsrf(login.body);
    assert(loginCsrf, '登录页无 csrf_token');

    const res = await request('POST', `${DASHBOARD_BASE}?action=login`, {
        body: encodeForm({
            csrf_token: loginCsrf,
            username: DEFAULT_ADMIN_USERNAME,
            password: DEFAULT_ADMIN_PASSWORD,
        }),
        cookieJar: jar,
    });
    assert(res.status === 302, `账号密码登录失败 status=${res.status}`);
    // 验证登录成功：访问首页应返回 200 + 非登录表单
    const home = await request('GET', DASHBOARD_BASE, { cookieJar: jar });
    assert(home.status === 200 && !/name=["']password["']/.test(home.body), '登录未生效');
    const refundPage = await request('GET', `${DASHBOARD_BASE}?page=refund`, { cookieJar: jar });
    assert(refundPage.status === 200, `退款列表页应 200，实际 ${refundPage.status}`);
    const csrf = extractFormCsrf(refundPage.body) || extractFormCsrf(home.body);
    assert(csrf, '后台页面无 csrf_token');
    return { jar, csrf };
}

/** 通过 PHP 脚本种入一条 pending 退款申请，返回 requestId */
function seedPendingRefund(suffix = 'E2E01', price = 138.00) {
    const voucherCode = 'XC' + String(suffix).toUpperCase().replace(/[^A-Z0-9]/g, '').slice(-8).padStart(8, '0');
    const script = `${phpTestDbBootstrap()}
\$db->executeTestSql("DELETE FROM wx_refund_requests WHERE voucher_code = ?", ['${voucherCode}']);
\$db->executeTestSql("DELETE FROM wx_voucher WHERE voucher_code = ?", ['${voucherCode}']);
\$vid = \$db->insert('wx_voucher', [
    'voucher_code' => '${voucherCode}',
    'user_openid' => 'oTestE2E_${suffix}',
    'user_phone' => '13900139000',
    'plan_type' => 'standard',
    'price' => ${price},
    'status' => 'pending',
    'wx_transaction_id' => 'WX_E2E_${suffix}',
    'out_trade_no' => 'OUT_E2E_${suffix}',
    'purchase_time' => date('Y-m-d H:i:s'),
    'expire_time' => date('Y-m-d H:i:s', strtotime('+30 days')),
]);
\$rid = \$db->insert('wx_refund_requests', [
    'voucher_id' => \$vid,
    'voucher_code' => '${voucherCode}',
    'user_openid' => 'oTestE2E_${suffix}',
    'user_phone' => '13900139000',
    'refund_reason' => 'E2E 测试',
    'refund_amount' => ${price},
    'status' => 'pending',
]);
echo json_encode(['voucher_id' => \$vid, 'request_id' => \$rid]);
`;
    const r = spawnSync('php', ['-r', script], { cwd: APP_ROOT, encoding: 'utf8' });
    if (r.status !== 0) throw new Error(`seed 失败：${r.stderr}`);
    return JSON.parse(r.stdout.trim().split('\n').pop());
}

function queryRefundStatus(requestId) {
    const script = `${phpTestDbBootstrap()}
\$row = \$db->getRow('SELECT status, admin_note, approved_by FROM wx_refund_requests WHERE id = ?', [${requestId}]);
echo json_encode(\$row);
`;
    const r = spawnSync('php', ['-r', script], { cwd: APP_ROOT, encoding: 'utf8' });
    if (r.status !== 0) throw new Error(`query 失败：${r.stderr}`);
    return JSON.parse(r.stdout.trim().split('\n').pop());
}

const ctx = {};

async function step1_login() {
    const { jar, csrf } = await loginAdmin();
    ctx.jar = jar; ctx.csrf = csrf;
    assert(csrf, '登录后无 csrf_token');
    return 'ok';
}

async function step2_seed_refund() {
    const seed = seedPendingRefund('REJ01', 138.00);
    ctx.requestId = seed.request_id;
    return `request_id=${seed.request_id}`;
}

async function step3_reject_without_sec_password() {
    // 二级密码为空 → 应被安全层拒绝
    const body = encodeForm({
        csrf_token: ctx.csrf,
        request_id: String(ctx.requestId),
        action: 'reject',
        admin_note: 'E2E 缺二级密码',
    });
    const res = await request('POST', `${DASHBOARD_BASE}?page=refund_review`, { body, cookieJar: ctx.jar });
    assert(res.status === 400 || res.status === 403 || res.status === 429, `应 400/403/429，实际 ${res.status}`);
    const payload = JSON.parse(res.body);
    assert(!payload.success && payload.message.includes('二级密码'), `应报二级密码错误：${res.body}`);

    // 状态应保持 pending
    const row = queryRefundStatus(ctx.requestId);
    assert(row.status === 'pending', `应保持 pending，实际 ${row.status}`);
    return `rejected-with-${res.status}`;
}

async function step4_reject_with_sec_password_success() {
    const body = encodeForm({
        csrf_token: ctx.csrf,
        request_id: String(ctx.requestId),
        action: 'reject',
        admin_note: 'E2E 拒绝测试',
        sec_password: SEC_PASS,
    });
    const res = await request('POST', `${DASHBOARD_BASE}?page=refund_review`, { body, cookieJar: ctx.jar });
    assert(res.status === 200, `应 200，实际 ${res.status} body=${res.body.slice(0, 200)}`);
    const payload = JSON.parse(res.body);
    assert(payload.success, `reject 失败：${payload.message}`);

    const row = queryRefundStatus(ctx.requestId);
    assert(row.status === 'rejected', `状态应 rejected，实际 ${row.status}`);
    assert(row.admin_note === 'E2E 拒绝测试', `admin_note 错误：${row.admin_note}`);
    const expectedActor = 'password:' + require('crypto').createHash('sha256').update('admin-actor|password|' + DEFAULT_ADMIN_USERNAME).digest('hex').slice(0, 24);
    assert(row.approved_by === expectedActor, `approved_by 应来自后台账号，实际：${row.approved_by}`);
    return 'rejected-ok';
}

async function step5_reject_already_processed() {
    // 再次拒绝同一申请 → 应返回"已处理"
    const body = encodeForm({
        csrf_token: ctx.csrf,
        request_id: String(ctx.requestId),
        action: 'reject',
        admin_note: '重复操作',
        sec_password: SEC_PASS,
    });
    const res = await request('POST', `${DASHBOARD_BASE}?page=refund_review`, { body, cookieJar: ctx.jar });
    assert(res.status === 400, `应 400，实际 ${res.status}`);
    const payload = JSON.parse(res.body);
    assert(payload.message.includes('已处理'), `应提示已处理：${payload.message}`);
    return 'double-reject-blocked';
}

async function cleanup() {
    const script = `${phpTestDbBootstrap()}
\$db->executeTestSql("DELETE FROM wx_refund_requests WHERE refund_reason = 'E2E 测试'");
\$db->executeTestSql("DELETE FROM wx_voucher WHERE wx_transaction_id LIKE 'WX_E2E_%'");
echo 'cleaned';
`;
    const result = spawnSync('php', ['-r', script], { cwd: APP_ROOT, encoding: 'utf8' });
    if (result.status !== 0) {
        throw new Error(`cleanup 失败：${result.stderr || result.stdout}`);
    }
}

async function main() {
    assertSafeE2eTarget(BASE_URL);
    console.log('--- refund E2E ---');
    console.log(`DASHBOARD_BASE: ${DASHBOARD_BASE}\n`);

    await runTest('Step 1: 登录管理后台', step1_login);
    await runTest('Step 2: 种子 pending 退款申请', step2_seed_refund);
    await runTest('Step 3: 缺二级密码 → 400', step3_reject_without_sec_password);
    await runTest('Step 4: reject + 二级密码 → 200 + DB 翻转', step4_reject_with_sec_password_success);
    await runTest('Step 5: 重复 reject → 400 已处理', step5_reject_already_processed);

    await cleanup();
    const failed = results.filter(r => !r.ok);
    console.log(`\n合计：${results.length} 步，失败：${failed.length}`);
    if (failed.length) { for (const f of failed) console.log(`  ✗ ${f.name}: ${f.error}`); process.exit(1); }
    process.exit(0);
}

main().catch((e) => { console.error('未捕获异常：', e); process.exit(1); });
