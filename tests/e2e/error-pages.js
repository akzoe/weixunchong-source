/**
 * E2E: 错误页
 *
 * 覆盖模块：
 *   403  ·  404  ·  500（views/error/）
 *
 * 运行：
 *   TEST_BASE_URL=http://127.0.0.1:8765 node tests/e2e/error-pages.js
 */

'use strict';

const { CookieJar, request, runTest, summarize, assert } = require('./_helpers');

const BASE_URL = process.env.TEST_BASE_URL || 'http://127.0.0.1:8765';
const USER_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 16_0 like Mac OS X) AppleWebKit/605.1.15 MicroMessenger/8.0.38';

const jar = new CookieJar();
let ctx404Body = '';

(async () => {
    await runTest('访问不存在的路径触发 404', async () => {
        const res = await request('GET', `${BASE_URL}/app/nonexistent-page-12345-xyz`, {
            headers: { 'User-Agent': USER_AGENT },
            cookieJar: jar
        });
        assert(res.status === 404, `期望状态码 404，实际 ${res.status}`);
        assert(
            res.body.includes('404') || res.body.includes('找不到') || res.body.includes('页面不存在'),
            '404 页面应包含错误提示'
        );
        assert(
            res.body.includes('首页') || res.body.includes('返回') || res.body.includes('home'),
            '404 页面应包含返回首页链接'
        );
        ctx404Body = res.body;
    });

    await runTest('404 页返回入口可点击且目标可达', async () => {
        assert(ctx404Body, '前一步未捕获 404 页面');
        assert(ctx404Body.includes('href="/app/"'), '404 页须含回首页出口 href="/app/"');
        assert(ctx404Body.includes('href="/app/orders"'), '404 页须含查看订单出口 href="/app/orders"');

        const home = await request('GET', `${BASE_URL}/app/`, {
            headers: { 'User-Agent': USER_AGENT },
            cookieJar: jar
        });
        assert(home.status === 200, `回首页出口目标应 200，实际 ${home.status}`);

        const orders = await request('GET', `${BASE_URL}/app/orders`, {
            headers: { 'User-Agent': USER_AGENT },
            cookieJar: jar
        });
        assert(orders.status === 200 || orders.status === 302, `订单出口目标应 200/302（未登录重定向），实际 ${orders.status}`);
        return '两个出口目标均可达';
    });

    await runTest('受保护 POST 缺少凭证被拒绝', async () => {
        // 先访问前台页面建立 session；未登录会先被账户权限拒绝，已登录缺 CSRF 才返回 403。
        await request('GET', `${BASE_URL}/app/`, {
            headers: { 'User-Agent': USER_AGENT },
            cookieJar: jar
        });

        const res = await request('POST', `${BASE_URL}/app/user/delete`, {
            headers: { 'User-Agent': USER_AGENT, 'Content-Type': 'application/x-www-form-urlencoded' },
            body: '',
            cookieJar: jar
        });
        assert(res.status === 401 || res.status === 403, `期望状态码 401/403，实际 ${res.status}`);
        assert(res.body.includes('未登录') || res.body.includes('CSRF') || res.body.includes('403') || res.body.includes('验证失败'), '响应应说明请求被拒绝');
    });

    await runTest('旧 /app/account 入口已删除并返回 404', async () => {
        const res = await request('GET', `${BASE_URL}/app/account`, {
            headers: { 'User-Agent': USER_AGENT },
            cookieJar: jar
        });
        assert(res.status === 404, `期望状态码 404，实际 ${res.status}`);
        assert(res.body.includes('404') || res.body.includes('找不到'), '旧账户入口应返回 404 提示');
    });

    await runTest('访问错误的路由格式触发 404', async () => {
        const res = await request('GET', `${BASE_URL}/app/invalid/../../../etc/passwd`, {
            headers: { 'User-Agent': USER_AGENT },
            cookieJar: jar
        });
        assert(res.status === 404 || res.status === 400, `期望状态码 404 或 400，实际 ${res.status}`);
    });

    await runTest('POST 到不存在的路径触发 404', async () => {
        const res = await request('POST', `${BASE_URL}/app/nonexistent-api-endpoint`, {
            headers: { 'User-Agent': USER_AGENT, 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'test=data',
            cookieJar: jar
        });
        assert(res.status === 404 || res.status === 405, `期望状态码 404 或 405，实际 ${res.status}`);
    });

    const failed = summarize();
    process.exit(failed > 0 ? 1 : 0);
})().catch((e) => { console.error('未捕获异常：', e); process.exit(1); });
