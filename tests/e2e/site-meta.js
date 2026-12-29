/**
 * E2E: 站点元 / 兼容层
 *
 * 测试范围：
 *   - sitemap.xml（XML 格式 + 主要页面 URL）
 *   - sitemap.html（HTML 站点地图）
 *   - robots.txt（User-agent + Disallow 规则）
 *   - 合规协议页面（/public/legal/*.html）
 *   - 外链跳转页面（/public/redirect/{gongyi,gongzhonghao}.html）
 *
 * 运行：node tests/e2e/site-meta.js
 */

'use strict';

const { request, runTest, summarize, assert } = require('./_helpers');

const BASE_URL = process.env.TEST_BASE_URL || 'http://127.0.0.1:8765';
const SITE_ROOT_URL = BASE_URL.replace('/app', '');

(async () => {
    await runTest('访问 sitemap.xml 并验证 XML 格式', async () => {
        const res = await request('GET', `${BASE_URL}/app/sitemap.xml`);
        assert(res.status === 200, `期望 200，实际 ${res.status}`);
        assert(
            res.headers['content-type']?.includes('xml') || res.headers['content-type']?.includes('text'),
            `期望 Content-Type 包含 xml 或 text，实际 ${res.headers['content-type']}`
        );
        assert(res.body.includes('<?xml version="1.0"'), 'XML 声明缺失');
        assert(res.body.includes('<urlset'), 'urlset 根元素缺失');
        assert(res.body.includes('<loc>'), 'loc 元素缺失');
        assert(res.body.includes('weixunchong.com/app/'), '未包含主要页面 URL');
        return `${res.body.split('<url>').length - 1} URLs`;
    });

    await runTest('sitemap.xml 包含公开可索引入口', async () => {
        const res = await request('GET', `${BASE_URL}/app/sitemap.xml`);
        const required = [
            'weixunchong.com/app/',
        ];
        for (const url of required) {
            assert(res.body.includes(url), `缺少核心页面：${url}`);
        }
        return 'OK';
    });

    await runTest('sitemap.xml 不包含 noindex 内部路由注册表', async () => {
        const res = await request('GET', `${BASE_URL}/app/sitemap.xml`);
        assert(!res.body.includes('weixunchong.com/app/sitemap.html'), 'sitemap.html 是 noindex 内部注册表，不应进入公开 XML sitemap');
        return 'OK';
    });

    await runTest('sitemap.xml 包含全部 8 项合规文档', async () => {
        const res = await request('GET', `${BASE_URL}/app/sitemap.xml`);
        const legalFiles = [
            'public/legal/agreement.html',
            'public/legal/privacy.html',
            'public/legal/value-added-service-agreement.html',
            'public/legal/collection-list.html',
            'public/legal/personal-information-protection-guidelines.html',
            'public/legal/privacy/info-table.html',
            'public/legal/privacy/ad-partner.html',
            'public/legal/privacy/android-sdk.html',
        ];
        for (const file of legalFiles) {
            assert(res.body.includes(file), `缺少合规文档：${file}`);
        }
        return 'OK';
    });

    await runTest('sitemap.xml 不包含不可索引的历史 URL', async () => {
        const res = await request('GET', `${BASE_URL}/app/sitemap.xml`);
        const forbidden = [
            '/app/redemption</loc>',
            '/app/redpacket',
            '/app/publish/cat</loc>',
            '/app/publish/dog</loc>',
            '/app/publish?species=cat</loc>',
            '/app/publish?species=dog</loc>',
            '/app/voucher</loc>',
            '/app/auth/login</loc>',
            '/app/user/about</loc>',
            '/app/user/agreements</loc>',
            '/app/aftersales</loc>',
            '/app/aftersales/list</loc>',
        ];
        for (const needle of forbidden) {
            assert(!res.body.includes(needle), `不应包含 legacy URL：${needle}`);
        }
        return 'OK';
    });

    await runTest('访问 sitemap.html 并验证 HTML 格式', async () => {
        const res = await request('GET', `${BASE_URL}/app/sitemap.html`);
        assert(res.status === 200, `期望 200，实际 ${res.status}`);
        assert(res.headers['content-type']?.includes('html'), `期望 Content-Type 包含 html，实际 ${res.headers['content-type']}`);
        assert(res.body.includes('<!DOCTYPE html>'), 'DOCTYPE 缺失');
        assert(res.body.includes('路由全览') || res.body.includes('站点地图'), '标题缺失');
        assert(res.body.includes('noindex'), '内部 sitemap 应声明 noindex');
        assert(res.body.includes('href="/app/'), '未包含站点链接');
        return 'OK';
    });

    await runTest('sitemap.html 包含全部 8 项合规文档链接', async () => {
        const res = await request('GET', `${BASE_URL}/app/sitemap.html`);
        const legalFiles = [
            'public/legal/agreement.html',
            'public/legal/privacy.html',
            'public/legal/value-added-service-agreement.html',
            'public/legal/collection-list.html',
            'public/legal/personal-information-protection-guidelines.html',
            'public/legal/privacy/info-table.html',
            'public/legal/privacy/ad-partner.html',
            'public/legal/privacy/android-sdk.html',
        ];
        for (const file of legalFiles) {
            assert(res.body.includes(`/app/${file}`), `缺少合规文档链接：${file}`);
        }
        return 'OK';
    });

    await runTest('sitemap.html 不声明已删除的 legacy redirect', async () => {
        const res = await request('GET', `${BASE_URL}/app/sitemap.html`);
        const retired = [
            '/app/redemption',
            '/app/redpacket',
            '/app/publish/cat',
            '/app/publish/dog',
            '/app/auth/login',
            '/app/user/about',
            '/app/user/agreements',
        ];
        for (const url of retired) {
            assert(!res.body.includes(`href="${url}"`), `内部全览不应声明已删除且直接 404 的 legacy URL：${url}`);
        }
        assert(res.body.includes('href="/app/voucher"'), '内部全览应保留现行 /app/voucher 入口');
        assert(!res.body.includes('href="/app/publish'), '内部全览不得把已删除的卡券发布入口写成可点链接');
        return 'OK';
    });

    await runTest('sitemap.html 内部全览含 Admin 与用户态路由', async () => {
        const res = await request('GET', `${BASE_URL}/app/sitemap.html`);
        const required = [
            '/app/admin/index.php?page=orders',
            '/app/voucher/refund',
            '/app/orders?status=pending_use',
            '/app/voucher/claim',
        ];
        for (const needle of required) {
            assert(res.body.includes(needle), `内部全览缺少：${needle}`);
        }
        return 'OK';
    });

    await runTest('访问 robots.txt 并验证格式', async () => {
        const res = await request('GET', `${SITE_ROOT_URL}/robots.txt`);
        assert(res.status === 200, `期望 200，实际 ${res.status}`);
        assert(
            res.headers['content-type']?.includes('text/plain') || res.headers['content-type']?.includes('text'),
            `期望 Content-Type 包含 text/plain，实际 ${res.headers['content-type']}`
        );
        assert(res.body.includes('User-agent:'), 'User-agent 规则缺失');
        assert(res.body.includes('Disallow:'), 'Disallow 规则缺失');
        return 'OK';
    });

    await runTest('robots.txt 包含关键 /app/* Disallow 规则', async () => {
        const res = await request('GET', `${SITE_ROOT_URL}/robots.txt`);
        const critical = [
            'Disallow: /app/auth',
            'Disallow: /app/user',
            'Disallow: /app/order',
            'Disallow: /app/voucher',
            'Disallow: /app/payment',
        ];
        for (const rule of critical) {
            assert(res.body.includes(rule), `缺少关键规则：${rule}`);
        }
        return 'OK';
    });

    await runTest('robots.txt 包含 Sitemap 声明', async () => {
        const res = await request('GET', `${SITE_ROOT_URL}/robots.txt`);
        assert(res.body.includes('Sitemap:'), 'Sitemap 声明缺失');
        assert(res.body.includes('weixunchong.com'), 'Sitemap URL 缺失');
        return 'OK';
    });

    await runTest('访问合规协议页面：agreement.html', async () => {
        const res = await request('GET', `${BASE_URL}/app/public/legal/agreement.html`);
        assert(res.status === 200, `期望 200，实际 ${res.status}`);
        assert(res.body.includes('<!DOCTYPE html>') || res.body.includes('<html'), 'HTML 格式缺失');
        assert(res.body.length > 1000, '内容过短，可能未正确渲染');
        return `${Math.round(res.body.length / 1024)}KB`;
    });

    await runTest('访问合规协议页面：privacy.html', async () => {
        const res = await request('GET', `${BASE_URL}/app/public/legal/privacy.html`);
        assert(res.status === 200, `期望 200，实际 ${res.status}`);
        assert(res.body.includes('<!DOCTYPE html>') || res.body.includes('<html'), 'HTML 格式缺失');
        assert(res.body.length > 1000, '内容过短，可能未正确渲染');
        return `${Math.round(res.body.length / 1024)}KB`;
    });

    await runTest('访问合规协议页面：value-added-service-agreement.html', async () => {
        const res = await request('GET', `${BASE_URL}/app/public/legal/value-added-service-agreement.html`);
        assert(res.status === 200, `期望 200，实际 ${res.status}`);
        assert(res.body.includes('<!DOCTYPE html>') || res.body.includes('<html'), 'HTML 格式缺失');
        assert(res.body.length > 1000, '内容过短，可能未正确渲染');
        return `${Math.round(res.body.length / 1024)}KB`;
    });

    await runTest('访问合规协议页面：collection-list.html', async () => {
        const res = await request('GET', `${BASE_URL}/app/public/legal/collection-list.html`);
        assert(res.status === 200, `期望 200，实际 ${res.status}`);
        assert(res.body.includes('<!DOCTYPE html>') || res.body.includes('<html'), 'HTML 格式缺失');
        assert(res.body.length > 1000, '内容过短，可能未正确渲染');
        return `${Math.round(res.body.length / 1024)}KB`;
    });

    await runTest('访问合规协议页面：personal-information-protection-guidelines.html', async () => {
        const res = await request('GET', `${BASE_URL}/app/public/legal/personal-information-protection-guidelines.html`);
        assert(res.status === 200, `期望 200，实际 ${res.status}`);
        assert(res.body.includes('<!DOCTYPE html>') || res.body.includes('<html'), 'HTML 格式缺失');
        assert(res.body.length > 1000, '内容过短，可能未正确渲染');
        return `${Math.round(res.body.length / 1024)}KB`;
    });

    await runTest('访问合规协议页面：privacy/info-table.html', async () => {
        const res = await request('GET', `${BASE_URL}/app/public/legal/privacy/info-table.html`);
        assert(res.status === 200, `期望 200，实际 ${res.status}`);
        assert(res.body.includes('<!DOCTYPE html>') || res.body.includes('<html'), 'HTML 格式缺失');
        return `${Math.round(res.body.length / 1024)}KB`;
    });

    await runTest('访问合规协议页面：privacy/ad-partner.html', async () => {
        const res = await request('GET', `${BASE_URL}/app/public/legal/privacy/ad-partner.html`);
        assert(res.status === 200, `期望 200，实际 ${res.status}`);
        assert(res.body.includes('<!DOCTYPE html>') || res.body.includes('<html'), 'HTML 格式缺失');
        return `${Math.round(res.body.length / 1024)}KB`;
    });

    await runTest('访问合规协议页面：privacy/android-sdk.html', async () => {
        const res = await request('GET', `${BASE_URL}/app/public/legal/privacy/android-sdk.html`);
        assert(res.status === 200, `期望 200，实际 ${res.status}`);
        assert(res.body.includes('<!DOCTYPE html>') || res.body.includes('<html'), 'HTML 格式缺失');
        return `${Math.round(res.body.length / 1024)}KB`;
    });

    await runTest('访问外链跳转页面：gongyi.html', async () => {
        const res = await request('GET', `${BASE_URL}/app/public/redirect/gongyi.html`);
        assert(res.status === 200, `期望 200，实际 ${res.status}`);
        assert(res.body.includes('<!DOCTYPE html>') || res.body.includes('<html'), 'HTML 格式缺失');
        assert(res.body.includes('即将离开') || res.body.includes('跳转'), '跳转提示缺失');
        assert(res.body.includes('gongyi.qq.com') || res.body.includes('腾讯公益'), '目标链接缺失');
        return 'OK';
    });

    await runTest('访问外链跳转页面：gongzhonghao.html', async () => {
        const res = await request('GET', `${BASE_URL}/app/public/redirect/gongzhonghao.html`);
        assert(res.status === 200, `期望 200，实际 ${res.status}`);
        assert(res.body.includes('<!DOCTYPE html>') || res.body.includes('<html'), 'HTML 格式缺失');
        assert(res.body.includes('关注微寻宠公众号') || res.body.includes('微信扫码'), '公众号关注页提示缺失');
        assert(res.body.includes('qrcode') || res.body.includes('QRCode'), '公众号关注页二维码逻辑缺失');
        return 'OK';
    });

    await runTest('公益外链等待用户明确选择且不自动跳转', async () => {
        const res = await request('GET', `${BASE_URL}/app/public/redirect/gongyi.html`);
        assert(!res.body.includes('countdown') && !res.body.includes('setInterval') && !res.body.includes('setTimeout'), '页面不得自动离开本站');
        assert(res.body.includes('id="go-link"') && res.body.includes('https://gongyi.qq.com/'), '缺少显式继续操作');
        return 'explicit choice only';
    });

    const failed = summarize();
    process.exit(failed > 0 ? 1 : 0);
})();
