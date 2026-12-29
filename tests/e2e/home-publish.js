/**
 * E2E: 首页 intake + 草稿 API
 *
 * 覆盖模块：
 *   /  →  POST /buy  →  /payment/checkout
 *   卡券发布入口已删除：GET /app/publish 404
 *   首页：物种选择 + intake 表单 + 套餐橱窗
 *   依赖 API：/api/draft/{save,get,preview}  ·  /upload/{image,h5}  ·  /api/upload
 *            /api/{validate,location}
 *
 * 运行：
 *   TEST_BASE_URL=http://127.0.0.1:8765 node tests/e2e/home-publish.js
 */

'use strict';

const { CookieJar, request, runTest, summarize, assert } = require('./_helpers');

const BASE_URL = process.env.TEST_BASE_URL || 'http://127.0.0.1:8765';
const WECHAT_UA = 'Mozilla/5.0 (Linux; Android 12) AppleWebKit/537.36 MicroMessenger/8.0.37';

const jar = new CookieJar();
let csrfToken = null;
let draftId = null;

function extractCsrfToken(html) {
    const metaMatch = html.match(/<meta\s+name=["']csrf-token["']\s+content=["']([^"']+)["']/i);
    if (metaMatch) return metaMatch[1];
    const inputMatch = html.match(/<input[^>]+name=["']csrf_token["'][^>]+value=["']([^"']+)["']/i);
    if (inputMatch) return inputMatch[1];
    return null;
}

const encodeForm = (o) => Object.entries(o).map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`).join('&');

(async () => {
    await runTest('访问首页并验证物种选择和套餐橱窗', async () => {
        const res = await request('GET', `${BASE_URL}/app/`, { headers: { 'User-Agent': WECHAT_UA }, cookieJar: jar });
        assert(res.status === 200, `首页状态码应为 200，实际 ${res.status}`);
        assert(res.body.includes('猫') || res.body.includes('狗') || res.body.includes('物种'), '首页应包含物种选择');
        assert(res.body.includes('工具包') || res.body.includes('套餐') || res.body.includes('¥'), '首页应包含工具包橱窗');
        csrfToken = extractCsrfToken(res.body);
        assert(csrfToken, '首页应包含 CSRF token');
    });


    await runTest('访问 /publish 返回 404', async () => {
        const res = await request('GET', `${BASE_URL}/app/publish?species=cat`, { headers: { 'User-Agent': WECHAT_UA }, cookieJar: jar });
        assert(res.status === 404, `发布页应 404，实际 ${res.status}`);
    });

    await runTest('测试草稿保存 API /api/draft/save', async () => {
        const draftData = {
            species: 'cat',
            pet_name: '小花',
            contact_phone: '13900139000',
            lost_area: '北京市朝阳区'
        };
        const res = await request('POST', `${BASE_URL}/app/api/draft/save`, {
            body: encodeForm({
                csrf_token: csrfToken,
                pet_type: 'cat',
                template_id: 'default',
                data: JSON.stringify(draftData)
            }),
            headers: { 'User-Agent': WECHAT_UA, 'Content-Type': 'application/x-www-form-urlencoded' },
            cookieJar: jar
        });
        assert(res.status === 200 || res.status === 401, `草稿保存状态码应为 200 或 401（未登录），实际 ${res.status}`);
        if (res.status === 401) {
            return '未登录，草稿保存需要登录态';
        }
        let data;
        try {
            data = JSON.parse(res.body);
        } catch (e) {
            throw new Error('草稿保存响应应为 JSON');
        }
        assert(data.success === true, '草稿保存应返回 success=true');
        assert(data.data && data.data.draft_id, '草稿保存应返回 data.draft_id');
        draftId = data.data.draft_id;
    });

    await runTest('测试草稿获取 API /api/draft/get', async () => {
        const url = draftId ? `${BASE_URL}/app/api/draft/get?draft_id=${draftId}` : `${BASE_URL}/app/api/draft/get`;
        const res = await request('GET', url, { headers: { 'User-Agent': WECHAT_UA }, cookieJar: jar });
        assert(res.status === 200 || res.status === 401 || res.status === 404, `草稿获取状态码应为 200/401/404，实际 ${res.status}`);
        if (res.status !== 200) {
            return `草稿获取返回 ${res.status}`;
        }
        let data;
        try {
            data = JSON.parse(res.body);
        } catch (e) {
            throw new Error('草稿获取响应应为 JSON');
        }
        if (draftId) {
            assert(data.success === true, '草稿获取应返回 success=true');
            assert(data.data && data.data.data && data.data.data.species === 'cat', '草稿应包含正确的物种');
        }
    });

    await runTest('测试表单验证 API /api/validate', async () => {
        const validationData = {
            type: 'phone',
            value: '13900139000'
        };
        const res = await request('POST', `${BASE_URL}/app/api/validate`, {
            body: encodeForm(Object.assign({ csrf_token: csrfToken }, validationData)),
            headers: { 'User-Agent': WECHAT_UA, 'Content-Type': 'application/x-www-form-urlencoded' },
            cookieJar: jar
        });
        assert(res.status === 200, `表单验证状态码应为 200，实际 ${res.status}`);
        let data;
        try {
            data = JSON.parse(res.body);
        } catch (e) {
            throw new Error('表单验证响应应为 JSON');
        }
        assert(data.valid === true, '有效手机号应返回 valid=true');
        assert(data.type === 'phone', '表单验证应返回规范化 type=phone');
    });

    await runTest('测试无效手机号验证', async () => {
        const validationData = {
            type: 'contact_phone',
            value: '123'
        };
        const res = await request('POST', `${BASE_URL}/app/api/validate`, {
            body: encodeForm(Object.assign({ csrf_token: csrfToken }, validationData)),
            headers: { 'User-Agent': WECHAT_UA, 'Content-Type': 'application/x-www-form-urlencoded' },
            cookieJar: jar
        });
        assert(res.status === 200, `无效手机号验证状态码应为 200，实际 ${res.status}`);
        let data;
        try {
            data = JSON.parse(res.body);
        } catch (e) {
            throw new Error('无效手机号验证响应应为 JSON');
        }
        assert(data.valid === false, '无效手机号应返回 valid=false');
        assert(data.type === 'phone', 'contact_phone 别名应规范化为 phone');
    });

    await runTest('无照片草稿预览明确失败且不伪报完成', async () => {
        if (!draftId) {
            console.log('  ⚠ 跳过：无 draft_id');
            return;
        }
        const res = await request('POST', `${BASE_URL}/app/api/draft/preview`, {
            body: encodeForm({ csrf_token: csrfToken, draft_id: draftId }),
            headers: { 'User-Agent': WECHAT_UA, 'Content-Type': 'application/x-www-form-urlencoded' },
            cookieJar: jar
        });
        assert(res.status === 400, `无照片预览应拒绝，实际 ${res.status}`);
        let data;
        try {
            data = JSON.parse(res.body);
        } catch (e) {
            throw new Error('草稿预览响应应为 JSON');
        }
        assert(data.success === false, '无照片预览不得返回成功');
        assert(typeof data.message === 'string' && data.message.length > 0, '预览失败应有明确反馈');
    });

    const failed = summarize();
    process.exit(failed > 0 ? 1 : 0);
})().catch((e) => { console.error('未捕获异常：', e); process.exit(1); });
