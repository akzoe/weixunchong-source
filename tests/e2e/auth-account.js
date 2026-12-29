/**
 * E2E: 登录 + 账户模块
 *
 * 测试范围：
 * - 微信 OAuth 登录入口与回调
 * - 领取链接入口（取代旧手机号绑定流程）
 * - 账户页访问
 * - 登出
 * - 删除账户页面
 *
 * 运行：TEST_BASE_URL=http://127.0.0.1:8765 node tests/e2e/auth-account.js
 */

'use strict';

const { CookieJar, request, runTest, summarize, assert } = require('./_helpers');

const BASE_URL = process.env.TEST_BASE_URL || 'http://127.0.0.1:8765';
const encodeForm = (o) => Object.entries(o).map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`).join('&');
const extractCsrf = (html) => {
    const m = html.match(/<meta\s+name=["']csrf-token["']\s+content=["']([^"']+)["']/i);
    if (m) return m[1];
    const m2 = html.match(/<input[^>]+name=["']csrf_token["'][^>]+value=["']([^"']+)["']/i);
    return m2 ? m2[1] : null;
};

const ctx = {};

(async () => {
    await runTest('访问登录入口 /login', async () => {
        const jar = new CookieJar();
        const res = await request('GET', `${BASE_URL}/app/login`, { cookieJar: jar });
        assert(res.status === 200 || res.status === 302, `状态码应为 200 或 302，实际 ${res.status}`);

        if (res.status === 302) {
            const loc = res.headers['location'] || '';
            assert(loc.includes('open.weixin.qq.com') || loc.includes('weixunchong.com') || loc === '/app/' || loc.includes('/app/'), `重定向目标异常：${loc}`);
            ctx.jar = jar;
            return `重定向到 ${loc.substring(0, 50)}...`;
        } else {
            assert(res.body.includes('登录') || res.body.includes('微信'), '页面应包含登录相关内容');
            ctx.jar = jar;
            return '渲染登录页';
        }
    });

    await runTest('访问登录入口 /login/start', async () => {
        const jar = new CookieJar();
        const res = await request('GET', `${BASE_URL}/app/login/start`, { cookieJar: jar });
        assert(res.status === 200 || res.status === 302, `状态码应为 200 或 302，实际 ${res.status}`);

        if (res.status === 302) {
            const loc = res.headers['location'] || '';
            assert(loc.includes('open.weixin.qq.com') || loc.includes('weixunchong.com'), `重定向目标异常：${loc}`);
            return `重定向到微信 OAuth`;
        } else {
            return '渲染登录页';
        }
    });

    await runTest('测试登录回调端点 /login/callback', async () => {
        const jar = new CookieJar();
        const testCode = 'test_auth_code_' + Date.now();
        const testState = 'test_state_' + Date.now();
        const res = await request('GET', `${BASE_URL}/app/login/callback?code=${testCode}&state=${testState}`, { cookieJar: jar });

        // 测试环境可能返回 400/401（无效 code）或 302（重定向到错误页/登录页）
        assert(
            res.status === 400 || res.status === 401 || res.status === 302 || res.status === 200,
            `状态码应为 400/401/302/200，实际 ${res.status}`
        );

        if (res.status === 302) {
            const loc = res.headers['location'] || '';
            return `重定向到 ${loc}`;
        } else if (res.status === 400 || res.status === 401) {
            return `返回 ${res.status}（预期：测试 code 无效）`;
        } else {
            return `返回 200`;
        }
    });

    await runTest('访问领取入口 /voucher/claim', async () => {
        const jar = new CookieJar();
        const res = await request('GET', `${BASE_URL}/app/voucher/claim`, { cookieJar: jar });

        assert(res.status === 400 || res.status === 302, `领取入口缺少参数时应返回 400 或登录重定向，实际 ${res.status}`);

        if (res.status === 302) {
            const loc = res.headers['location'] || '';
            return `重定向到 ${loc}`;
        }
        assert(res.body.includes('链接无效') || res.body.includes('领取链接'), '缺少参数时应提示领取链接无效');
        return '领取入口缺少参数时被拒绝';
    });

    await runTest('访问账户页 /user', async () => {
        const jar = new CookieJar();
        const res = await request('GET', `${BASE_URL}/app/user`, { cookieJar: jar });

        // 未登录重定向到登录页，已登录渲染账户页
        assert(res.status === 200 || res.status === 302, `状态码应为 200 或 302，实际 ${res.status}`);

        if (res.status === 302) {
            const loc = res.headers['location'] || '';
            assert(loc.includes('login') || loc.includes('auth'), `重定向应到登录页，实际：${loc}`);
            return `重定向到登录页（未登录）`;
        } else {
            assert(
                res.body.includes('账户') || res.body.includes('用户') || res.body.includes('个人'),
                '页面应包含账户相关内容'
            );
            const csrf = extractCsrf(res.body);
            if (csrf) {
                ctx.userCsrf = csrf;
                ctx.userJar = jar;
            }
            return '渲染账户页';
        }
    });

    await runTest('测试登出 POST /user/logout', async () => {
        const jar = ctx.userJar || new CookieJar();

        if (!ctx.userCsrf) {
            const home = await request('GET', `${BASE_URL}/app/`, { cookieJar: jar });
            ctx.userCsrf = extractCsrf(home.body);
        }

        assert(ctx.userCsrf, '无法获取 csrf_token');

        const body = encodeForm({
            csrf_token: ctx.userCsrf,
        });

        const res = await request('POST', `${BASE_URL}/app/user/logout`, {
            body,
            cookieJar: jar,
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        });

        // 应返回 302 重定向到首页或登录页
        assert(res.status === 302 || res.status === 200, `状态码应为 302 或 200，实际 ${res.status}`);

        if (res.status === 302) {
            const loc = res.headers['location'] || '';
            return `重定向到 ${loc}`;
        } else {
            return `返回 200`;
        }
    });

    await runTest('测试注销账户 POST /user/delete 缺少 CSRF 被拒绝', async () => {
        const jar = new CookieJar();
        const res = await request('POST', `${BASE_URL}/app/user/delete`, {
            body: encodeForm({}),
            cookieJar: jar,
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        });

        assert(res.status === 401 || res.status === 403, `状态码应为 401 或 403，实际 ${res.status}`);
        return `注销接口返回 ${res.status}，未执行注销`;
    });

    await runTest('退出登录不会调用注销接口语义', async () => {
        const jar = new CookieJar();
        const page = await request('GET', `${BASE_URL}/app/`, { cookieJar: jar });
        const csrf = extractCsrf(page.body);
        assert(csrf, '无法获取 csrf_token');

        const res = await request('POST', `${BASE_URL}/app/user/logout`, {
            body: encodeForm({ csrf_token: csrf }),
            cookieJar: jar,
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        });
        assert(res.status === 302 || res.status === 200, `logout 状态码异常：${res.status}`);
        assert(!/账号已注销|待使用的凭证|进行中的订单/.test(res.body), 'logout 不应返回注销语义文案');
        return `logout=${res.status}`;
    });

    await runTest('注销阻断返回准确 fix_url（显式测试 fixture）', async () => {
        if (process.env.E2E_ACCOUNT_DELETE_BLOCK_FIXTURE !== '1') {
            return 'skip: set E2E_ACCOUNT_DELETE_BLOCK_FIXTURE=1 only for a seeded blocking account';
        }
        const jar = new CookieJar();
        const page = await request('GET', `${BASE_URL}/app/user`, { cookieJar: jar });
        assert(page.status === 200, `/app/user status=${page.status}`);
        const csrf = extractCsrf(page.body);
        assert(csrf, '无法获取 csrf_token');

        const res = await request('POST', `${BASE_URL}/app/user/delete`, {
            body: encodeForm({ csrf_token: csrf }),
            cookieJar: jar,
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        });
        assert(res.status === 422, `blocking fixture must return 422, actual ${res.status}`);
        const payload = JSON.parse(res.body || '{}');
        assert(payload.success === false, '阻断响应 success 应为 false');
        assert(
            payload.fix_url === '/app/orders?status=pending_use' || payload.fix_url === '/app/orders',
            `阻断 fix_url 不在允许范围：${payload.fix_url}`
        );
        assert(payload.fix_label, '阻断响应应有 fix_label');
        return `blocked=${payload.fix_url}`;
    });

    const failed = summarize();
    process.exit(failed > 0 ? 1 : 0);
})();
