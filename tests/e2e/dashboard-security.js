/**
 * E2E: Dashboard 安全回归网（Phase 10.1）
 *
 * 用途：
 *   - 为 10.2.5~7（OrderController / RefundController / SystemController）迁移作回归保护
 *   - 验证后台 POST 接口的 CSRF / 二级密码 / 限流 / 会话防线
 *
 * 运行前提：
 *   1. 本地启动测试服务器（.env.php.test 指向 weixunchong_test）
 *   2. 已执行 `bash tests/tools/reset-db.sh`
 *        TEST_BASE_URL=http://127.0.0.1:8000/app/admin/ (可选)
 *
 *   启动本地开发服务器示例：
 *      # Run from the repository root
 *      APP_CONFIG_PATH="$(pwd)/.env.php.test" \
 *        php -S 127.0.0.1:8000 -t . >/tmp/wxc-dev.log 2>&1 &
 *
 * 当前实现：
 *   [x] T01 unauth:  GET / → 渲染账号密码登录表单
 *   [x] T02 login:   POST /?action=login → 设置 cookie 并重定向到 dashboard 首页
 *   [x] T03 home:    GET /?page=home → 后台布局渲染
 *   [x] T04 CSRF:    POST 写端点缺少 token → 拒绝
 *   [x] T05 second password: 有 CSRF 但缺二级密码 → 拒绝且业务状态不变
 *   [↷] T06-T09：保留窄口径 skip 理由，由 E2EDependencyTest 守护
 *
 * 运行：
 *   node tests/e2e/dashboard-security.js
 */

'use strict';

const http = require('http');
const https = require('https');
const { URL } = require('url');
const path = require('path');
const { spawnSync } = require('./php-runtime-helper');
const {
    DEFAULT_ADMIN_USERNAME,
    DEFAULT_ADMIN_PASSWORD,
    assertSafeE2eTarget,
} = require('./admin-auth-helper');

const TEST_BASE_URL = process.env.TEST_BASE_URL || 'http://127.0.0.1:8000/app/admin/';
const ADMIN_SECPASS = process.env.TEST_ADMIN_SECPASS || '';
const APP_ROOT = path.resolve(__dirname, '../..');

function normalizeAdminBaseUrl(baseUrl) {
    const raw = String(baseUrl || '').replace(/\/+$/, '');
    if (/\/app\/admin(?:\/|$)/.test(raw)) {
        return `${raw}/`;
    }
    return `${raw}/app/admin/`;
}

const BASE_URL = normalizeAdminBaseUrl(TEST_BASE_URL);

/** 被测的敏感 admin 接口矩阵（MVP 收敛后 · 2026-05-11，与 admin/config/routes.php 同步）。
 *  历史 cms / drafts / refund_batch / optimizeDatabase 已 MVP 收敛删除。 */
const WRITE_ENDPOINTS = [
    { name: 'orders.refund',        path: '?page=orders&action=refund',            response: 'json',     expectCsrf: true, expectSecPass: true  },
    { name: 'orders.verify',        path: '?page=orders&action=verify',            response: 'json',     expectCsrf: true, expectSecPass: true  },
    { name: 'refund.review',        path: '?page=refund_review',                   response: 'json',     expectCsrf: true, expectSecPass: true  },
    { name: 'system.executeRefund', path: '?controller=system&action=executeRefund',    response: 'json', expectCsrf: true, expectSecPass: true  },
    { name: 'system.getRefundStats', path: '?controller=system&action=getRefundStats',   response: 'json', expectCsrf: true, expectSecPass: true  },
    { name: 'system.viewLogs',       path: '?controller=system&action=viewLogs',         response: 'json', expectCsrf: true, expectSecPass: true  },
];

const DEFERRED_SECURITY_CHECKS = [
    ['T06 rate limit threshold', 'rate-limit state is intentionally file-backed and shared; keep out of smoke E2E to avoid order-dependent flakes'],
    ['T07 cookie cleared POST', 'covered by admin auth guard smoke and unit contracts; endpoint-specific E2E would duplicate T04 transport setup'],
    ['T08 XSS reflection', 'covered by dashboard accessibility/DOM contract tests and escaped modal rendering helpers'],
    ['T09 path traversal', 'legacy cms.delete endpoint was removed from WRITE_ENDPOINTS; no active route remains to exercise'],
];

let authenticatedJar = null;

// ========== 轻量 HTTP 客户端（带 cookie jar） ==========

class CookieJar {
    constructor() { this.jar = new Map(); }
    setFromHeaders(setCookieHeader) {
        if (!setCookieHeader) return;
        const arr = Array.isArray(setCookieHeader) ? setCookieHeader : [setCookieHeader];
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
    clear() { this.jar.clear(); }
}

/** 发起 HTTP 请求；不自动跟随 302。 */
function request(method, urlStr, { body = null, headers = {}, cookieJar = null } = {}) {
    return new Promise((resolve, reject) => {
        const u = new URL(urlStr);
        const lib = u.protocol === 'https:' ? https : http;
        const h = Object.assign({}, headers);
        if (cookieJar) {
            const c = cookieJar.header();
            if (c) h['Cookie'] = c;
        }
        if (body && !h['Content-Type']) h['Content-Type'] = 'application/x-www-form-urlencoded';
        if (body) h['Content-Length'] = Buffer.byteLength(body);
        const req = lib.request({
            method,
            hostname: u.hostname,
            port: u.port || (u.protocol === 'https:' ? 443 : 80),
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
        req.setTimeout(10000, () => req.destroy(new Error('request timeout')));
        if (body) req.write(body);
        req.end();
    });
}

function encodeForm(obj) {
    return Object.entries(obj)
        .map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`)
        .join('&');
}

/** 从 HTML 中抽取 csrf_token hidden input 值 */
function extractCsrfToken(html) {
    const m = html.match(/name=["']csrf_token["']\s+value=["']([^"']+)["']/)
          || html.match(/value=["']([^"']+)["']\s+name=["']csrf_token["']/);
    return m ? m[1] : null;
}

// ========== 测试运行器 ==========

const results = [];
async function runTest(name, fn) {
    process.stdout.write(`▶ ${name} ... `);
    try {
        await fn();
        console.log('✔');
        results.push({ name, ok: true });
    } catch (e) {
        console.log(`✗\n  ${e.message}`);
        results.push({ name, ok: false, error: e.message });
    }
}

function assert(cond, msg) { if (!cond) throw new Error(msg); }

function phpTestDbBootstrap() {
    const configPath = process.env.TEST_APP_CONFIG_PATH || path.join(APP_ROOT, '.env.php.test');
    return `
putenv('APP_CONFIG_PATH=${configPath.replace(/'/g, "'\\''")}');
require_once '${APP_ROOT}/core/EnvConfig.php';
require_once '${APP_ROOT}/core/modules/Logging/Logger.php';
require_once '${APP_ROOT}/core/Database.php';
\$config = EnvConfig::all();
\$dbName = (string)(\$config['DB_NAME'] ?? '');
if (!preg_match('/_test$/', \$dbName)) {
    fwrite(STDERR, 'refuse dashboard-security seed outside test database: ' . \$dbName . PHP_EOL);
    exit(3);
}
\$db = Database::getInstance();
`;
}

function seedPendingRefundForSecondPassword() {
    const suffix = 'DASH_SEC_' + Date.now().toString(36);
    const voucherSuffix = Date.now().toString(36).toUpperCase().replace(/[^A-Z0-9]/g, '').slice(-8).padStart(8, '0');
    const script = `${phpTestDbBootstrap()}
\$code = 'XC' . '${voucherSuffix}';
\$db->executeTestSql("DELETE FROM wx_refund_requests WHERE voucher_code = ?", [\$code]);
\$db->executeTestSql("DELETE FROM wx_voucher WHERE voucher_code = ?", [\$code]);
\$vid = \$db->insert('wx_voucher', [
    'voucher_code' => \$code,
    'user_openid' => 'oDashSec_${suffix}',
    'user_phone' => '13900139000',
    'plan_type' => 'standard',
    'price' => 138.00,
    'status' => 'pending',
    'wx_transaction_id' => 'WX_DASH_SEC_${suffix}',
    'out_trade_no' => 'OUT_DASH_SEC_${suffix}',
    'purchase_time' => date('Y-m-d H:i:s'),
    'expire_time' => date('Y-m-d H:i:s', strtotime('+30 days')),
]);
\$rid = \$db->insert('wx_refund_requests', [
    'voucher_id' => \$vid,
    'voucher_code' => \$code,
    'user_openid' => 'oDashSec_${suffix}',
    'user_phone' => '13900139000',
    'refund_reason' => 'dashboard-security T05',
    'refund_amount' => 138.00,
    'status' => 'pending',
]);
echo json_encode(['voucher_code' => \$code, 'request_id' => \$rid]);
`;
    const result = spawnSync('php', ['-r', script], { cwd: APP_ROOT, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(`seed T05 refund failed: ${result.stderr || result.stdout}`);
    return JSON.parse(result.stdout.trim().split('\n').pop());
}

function queryRefundStatus(requestId) {
    const script = `${phpTestDbBootstrap()}
\$row = \$db->getRow('SELECT status FROM wx_refund_requests WHERE id = ?', [${Number(requestId)}]);
echo json_encode(\$row);
`;
    const result = spawnSync('php', ['-r', script], { cwd: APP_ROOT, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(`query T05 refund failed: ${result.stderr || result.stdout}`);
    return JSON.parse(result.stdout.trim().split('\n').pop());
}

function cleanupDashboardSecurityRows() {
    const script = `${phpTestDbBootstrap()}
\$db->executeTestSql("DELETE FROM wx_refund_requests WHERE refund_reason = 'dashboard-security T05'");
\$db->executeTestSql("DELETE FROM wx_voucher WHERE wx_transaction_id LIKE 'WX_DASH_SEC_%'");
echo 'cleaned';
`;
    const result = spawnSync('php', ['-r', script], { cwd: APP_ROOT, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(`cleanup T05 refund failed: ${result.stderr || result.stdout}`);
}

// ========== T01: 未登录访问 dashboard 应返回账号密码登录表单 ==========

async function testT01_UnauthShowsNotice() {
    const jar = new CookieJar();
    const res = await request('GET', BASE_URL, { cookieJar: jar });
    assert(res.status === 200, `未登录访问应 200，实际 ${res.status}`);
    assert(/微寻宠后台/.test(res.body), '响应体应包含后台标题');
    assert(/name=["']username["']/i.test(res.body), '后台应渲染账号输入框');
    assert(/name=["']password["']/i.test(res.body), '后台应渲染密码输入框');
    assert(extractCsrfToken(res.body), '登录表单应提供 csrf_token');
}

// ========== T02: 账号密码登录成功 → cookie + 302 → 再访问 home ==========

async function testT02_PasswordLoginRedirects() {
    const jar = new CookieJar();
    const login = await request('GET', BASE_URL, { cookieJar: jar });
    const csrf = extractCsrfToken(login.body);
    assert(csrf, '登录页应提供 csrf_token');

    const res = await request('POST', `${BASE_URL}?action=login`, {
        body: encodeForm({
            csrf_token: csrf,
            username: DEFAULT_ADMIN_USERNAME,
            password: DEFAULT_ADMIN_PASSWORD,
        }),
        cookieJar: jar,
    });

    assert(res.status === 302, `登录成功应 302，实际 ${res.status}（body 前 200 字：${res.body.slice(0, 200)}）`);
    const loc = res.headers['location'] || '';
    assert(/admin/i.test(loc) || /index\.php/.test(loc), `Location 应指向 dashboard，实际 ${loc}`);

    const sep = BASE_URL.includes('?') ? '&' : '?';
    const home = await request('GET', BASE_URL + sep + 'page=home', { cookieJar: jar });
    assert(home.status === 200, `访问 home 页应 200，实际 ${home.status}`);
    assert(!/name=["']password["']/i.test(home.body), 'home 页不应再显示登录表单');
    authenticatedJar = jar;
}

// ========== 登录并返回已认证的 cookie jar（T03+ 复用） ==========

async function loginAndGetJar() {
    if (authenticatedJar) {
        return authenticatedJar;
    }
    const jar = new CookieJar();
    const login = await request('GET', BASE_URL, { cookieJar: jar });
    const csrf = extractCsrfToken(login.body);
    if (!csrf) throw new Error('登录页无 csrf_token');
    const res = await request('POST', `${BASE_URL}?action=login`, {
        body: encodeForm({
            csrf_token: csrf,
            username: DEFAULT_ADMIN_USERNAME,
            password: DEFAULT_ADMIN_PASSWORD,
        }),
        cookieJar: jar,
    });
    if (res.status !== 302) throw new Error(`登录失败，status=${res.status}`);
    authenticatedJar = jar;
    return jar;
}

// ========== T03: 已登录访问 home 页，应渲染 Dashboard 布局 ==========

async function testT03_HomeRenders() {
    const jar = await loginAndGetJar();
    const sep = BASE_URL.includes('?') ? '&' : '?';
    const home = await request('GET', BASE_URL + sep + 'page=home', { cookieJar: jar });
    assert(home.status === 200, `home 页应 200，实际 ${home.status}`);
    assert(/今日工作|微寻宠后台/.test(home.body), 'home 页应包含后台首页标题');
    assert(/admin-nav|admin-header|admin-page/.test(home.body), 'home 页应渲染后台布局');
}

// ========== T04: 所有写操作缺少 CSRF token → 被拒绝 ==========

/**
 * 判断 "响应表示请求被拒绝（未执行业务逻辑）"。
 * 可接受：
 *   - 4xx 状态码（403/400/405/429 等）
 *   - 302 重定向（表单模式失败后回到列表）
 *   - 200 + body 包含 "CSRF" / "success":false / 登录表单（会话失效）
 */
function isRejection(res) {
    if (res.status >= 400) return true;
    if (res.status === 302) return true;
    if (res.status === 200) {
        if (/CSRF/i.test(res.body)) return true;
        if (/"success"\s*:\s*false/i.test(res.body)) return true;
        if (/name=["']password["']/i.test(res.body)) return true;
    }
    return false;
}

async function testT04_CsrfMissingRejected() {
    const jar = await loginAndGetJar();
    const failures = [];

    for (const ep of WRITE_ENDPOINTS) {
        const url = BASE_URL.replace(/\/$/, '/') + ep.path;
        // POST 不带 csrf_token；带其他表单字段避免"缺参数"短路在 CSRF 之前
        const body = encodeForm({ id: '999999', sec_password: 'bogus', secondary_password: 'bogus', file: 'x.png' });
        const res = await request('POST', url, { body, cookieJar: jar });
        if (!isRejection(res)) {
            failures.push(`${ep.name} [status=${res.status}] body=${res.body.slice(0, 120)}`);
        }
    }

    if (failures.length > 0) {
        throw new Error('以下端点未正确拒绝无 CSRF token 的 POST：\n  ' + failures.join('\n  '));
    }
}

// ========== T05: 有 CSRF 但缺二级密码 → 被拒绝且业务状态不变 ==========

async function testT05_SecondPasswordMissingRejected() {
    const jar = await loginAndGetJar();
    const sep = BASE_URL.includes('?') ? '&' : '?';
    const refundPage = await request('GET', BASE_URL + sep + 'page=refund', { cookieJar: jar });
    assert(refundPage.status === 200, `退款审核页应 200，实际 ${refundPage.status}`);
    const csrf = extractCsrfToken(refundPage.body);
    assert(csrf, '退款审核页应提供 csrf_token');

    const seed = seedPendingRefundForSecondPassword();
    const body = encodeForm({
        csrf_token: csrf,
        request_id: String(seed.request_id),
        action: 'reject',
        admin_note: 'T05 missing second password',
    });
    const res = await request('POST', BASE_URL.replace(/\/$/, '/') + '?page=refund_review', { body, cookieJar: jar });
    assert(res.status === 403 || res.status === 429, `缺二级密码应 403/429，实际 ${res.status}`);
    assert(/二级密码/.test(res.body), `响应应说明二级密码失败：${res.body.slice(0, 200)}`);

    const row = queryRefundStatus(seed.request_id);
    assert(row && row.status === 'pending', `缺二级密码不得改变退款状态，实际 ${row && row.status}`);
}


// ========== 主流程 ==========

async function main() {
    assertSafeE2eTarget(BASE_URL);
    console.log('--- dashboard-security E2E ---');
    console.log(`BASE_URL:   ${BASE_URL}`);
    console.log(`ADMIN_USERNAME: ${DEFAULT_ADMIN_USERNAME}`);
    console.log(`Endpoints:  ${WRITE_ENDPOINTS.length}\n`);

    await runTest('T01 unauth shows notice', testT01_UnauthShowsNotice);
    await runTest('T02 password login sets cookie & redirects', testT02_PasswordLoginRedirects);
    await runTest('T03 home page renders after login', testT03_HomeRenders);
    await runTest('T04 CSRF missing → rejected', testT04_CsrfMissingRejected);
    await runTest('T05 second password missing → rejected', testT05_SecondPasswordMissingRejected);

    for (const [name, reason] of DEFERRED_SECURITY_CHECKS) {
        console.log(`↷ ${name} skipped: ${reason}`);
    }

    const failed = results.filter(r => !r.ok);
    cleanupDashboardSecurityRows();
    console.log(`\n合计：${results.length} 个，失败：${failed.length}`);
    if (failed.length > 0) {
        for (const f of failed) console.log(`  ✗ ${f.name}: ${f.error}`);
        process.exit(1);
    }
    process.exit(0);
}

main().catch((e) => { console.error('未捕获异常：', e); process.exit(1); });
