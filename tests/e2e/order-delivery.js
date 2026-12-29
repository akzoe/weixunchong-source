/**
 * E2E: 订单 + 素材交付 + 售后
 *
 * 测试订单列表、详情、公开寻宠页、A4 海报、朋友圈预览、PDF 下载、售后申请。
 *
 * 运行：
 *   TEST_BASE_URL=http://127.0.0.1:8765 node tests/e2e/order-delivery.js
 *   TEST_ORDER_NUMBER=20260604000000abcdef01 node tests/e2e/order-delivery.js
 */

'use strict';

const { CookieJar, request, runTest, summarize, assert } = require('./_helpers');
const { ensureOrderFixture, ensureLegacyOrderFixture } = require('./fixture-helper');

const BASE_URL = process.env.TEST_BASE_URL || 'http://127.0.0.1:8765';
const SITE_ROOT_URL = BASE_URL.replace(/\/app\/?$/, '');
let TEST_ORDER_NUMBER = process.env.TEST_ORDER_NUMBER || null;

const ctx = {};

async function step1_mock_login() {
    if (!TEST_ORDER_NUMBER) {
        const fixture = ensureOrderFixture();
        TEST_ORDER_NUMBER = fixture.order_number;
    }

    const jar = new CookieJar();
    const home = await request('GET', `${BASE_URL}/app/`, { cookieJar: jar });
    assert(home.status === 200, `GET /app 失败 ${home.status}`);

    const csrf = home.body.match(/<meta\s+name=["']csrf-token["']\s+content=["']([^"']+)["']/i);
    assert(csrf, '无 csrf-token');

    ctx.jar = jar;
    ctx.csrf = csrf[1];
    return `session 已建立 order=${TEST_ORDER_NUMBER}`;
}

async function step2_order_list() {
    const res = await request('GET', `${BASE_URL}/app/orders`, { cookieJar: ctx.jar });
    assert(res.status === 200 || res.status === 302, `订单列表应返回 200 或 302（未登录），实际 ${res.status}`);

    if (res.status === 200) {
        assert(res.body.includes('订单') || res.body.includes('order'), '订单列表页面内容异常');
        return '订单列表渲染正常';
    } else {
        return '未登录，重定向到登录页';
    }
}

async function step3_order_detail() {
    assert(TEST_ORDER_NUMBER, '订单 fixture 未初始化');

    const res = await request('GET', `${BASE_URL}/app/order?n=${TEST_ORDER_NUMBER}`, { cookieJar: ctx.jar });
    assert(res.status === 200 || res.status === 302 || res.status === 404, `订单详情应返回 200/302/404，实际 ${res.status}`);

    if (res.status === 200) {
        const hasCTA = res.body.includes('公开页') || res.body.includes('A4') || res.body.includes('朋友圈');
        return hasCTA ? '订单详情含 CTA 按钮' : '订单详情渲染（无 CTA）';
    } else if (res.status === 404) {
        return '订单不存在';
    } else {
        return '未登录或无权限';
    }
}

async function step4_public_page() {
    assert(TEST_ORDER_NUMBER, '订单 fixture 未初始化');

    const res = await request('GET', `${SITE_ROOT_URL}/page/${TEST_ORDER_NUMBER}.html`, {});
    assert(res.status === 200 || res.status === 404, `公开寻宠页应返回 200/404，实际 ${res.status}`);

    if (res.status === 200) {
        assert(res.body.includes('<!DOCTYPE html>') || res.body.includes('<html'), '公开页应返回 HTML');
        return '公开寻宠页渲染正常';
    } else {
        return '公开页不存在';
    }
}

async function step5_a4_poster() {
    assert(TEST_ORDER_NUMBER, '订单 fixture 未初始化');

    const res = await request('GET', `${SITE_ROOT_URL}/haibao/a4/${TEST_ORDER_NUMBER}`, { cookieJar: ctx.jar });
    assert(res.status === 200 || res.status === 404 || res.status === 403, `A4 海报应返回 200/404/403，实际 ${res.status}`);

    if (res.status === 200) {
        const isImage = res.headers['content-type'] && res.headers['content-type'].includes('image');
        const isHtml = res.body.includes('<!DOCTYPE html>') || res.body.includes('<html');
        return isImage ? 'A4 海报返回图片' : (isHtml ? 'A4 海报返回 HTML' : 'A4 海报返回未知格式');
    } else if (res.status === 404) {
        return 'A4 海报不存在';
    } else {
        return 'A4 海报无权限';
    }
}

async function step6_wechat_preview() {
    assert(TEST_ORDER_NUMBER, '订单 fixture 未初始化');

    const res = await request('GET', `${SITE_ROOT_URL}/haibao/phone/${TEST_ORDER_NUMBER}`, {
        headers: { 'User-Agent': 'Mozilla/5.0 MicroMessenger/8.0' }
    });
    assert(res.status === 200 || res.status === 404 || res.status === 403, `朋友圈预览应返回 200/404/403，实际 ${res.status}`);

    if (res.status === 200) {
        assert(res.body.includes('<!DOCTYPE html>') || res.body.includes('<html'), '朋友圈预览应返回 HTML');
        return '朋友圈预览渲染正常';
    } else if (res.status === 404) {
        return '朋友圈预览不存在';
    } else {
        return '朋友圈预览无权限';
    }
}

async function step7_wxpreview_public_entry() {
    assert(TEST_ORDER_NUMBER, '订单 fixture 未初始化');

    const res = await request('GET', `${SITE_ROOT_URL}/wxpreview/${TEST_ORDER_NUMBER}`, {
        headers: { 'User-Agent': 'Mozilla/5.0 MicroMessenger/8.0' },
        cookieJar: ctx.jar
    });
    assert([200, 302, 403, 404].includes(res.status), `wxpreview 应返回 200/302/403/404，实际 ${res.status}`);

    if (res.status === 200) {
        assert(res.body.includes('<!DOCTYPE html>') || res.body.includes('<html'), 'wxpreview 应返回 HTML');
        return 'wxpreview 公开入口渲染正常';
    }
    return `wxpreview HTTP ${res.status}`;
}

async function step8_pdf_download_cat() {
    const res = await request('GET', `${BASE_URL}/app/public/ebook/FindMyCat.pdf`, { cookieJar: ctx.jar });
    assert(res.status === 200 || res.status === 403 || res.status === 404, `PDF 下载应返回 200/403/404，实际 ${res.status}`);

    if (res.status === 200) {
        const isPdf = res.headers['content-type'] && res.headers['content-type'].includes('pdf');
        return isPdf ? 'FindMyCat.pdf 可访问' : 'FindMyCat.pdf 返回非 PDF';
    } else if (res.status === 403) {
        return 'FindMyCat.pdf 需要权益验证';
    } else {
        return 'FindMyCat.pdf 不存在';
    }
}

async function step9_pdf_download_dog() {
    const res = await request('GET', `${BASE_URL}/app/public/ebook/FindMyDog.pdf`, { cookieJar: ctx.jar });
    assert(res.status === 200 || res.status === 403 || res.status === 404, `PDF 下载应返回 200/403/404，实际 ${res.status}`);

    if (res.status === 200) {
        const isPdf = res.headers['content-type'] && res.headers['content-type'].includes('pdf');
        return isPdf ? 'FindMyDog.pdf 可访问' : 'FindMyDog.pdf 返回非 PDF';
    } else if (res.status === 403) {
        return 'FindMyDog.pdf 需要权益验证';
    } else {
        return 'FindMyDog.pdf 不存在';
    }
}

async function step10_pdf_download_pet() {
    const res = await request('GET', `${BASE_URL}/app/public/ebook/FindMyPet.pdf`, { cookieJar: ctx.jar });
    assert(res.status === 200 || res.status === 403 || res.status === 404, `PDF 下载应返回 200/403/404，实际 ${res.status}`);

    if (res.status === 200) {
        const isPdf = res.headers['content-type'] && res.headers['content-type'].includes('pdf');
        return isPdf ? 'FindMyPet.pdf 可访问' : 'FindMyPet.pdf 返回非 PDF';
    } else if (res.status === 403) {
        return 'FindMyPet.pdf 需要权益验证';
    } else {
        return 'FindMyPet.pdf 不存在';
    }
}

async function step11_after_sales_apply() {
    assert(TEST_ORDER_NUMBER, '订单 fixture 未初始化');

    const res = await request('GET', `${BASE_URL}/app/aftersales?order_number=${TEST_ORDER_NUMBER}`, { cookieJar: ctx.jar });
    assert(res.status === 200 || res.status === 302 || res.status === 404, `售后申请应返回 200/302/404，实际 ${res.status}`);

    if (res.status === 200) {
        assert(res.body.includes('售后') || res.body.includes('申请') || res.body.includes('退款'), '售后申请页面内容异常');
        return '售后申请页渲染正常';
    } else if (res.status === 404) {
        return '售后申请页不存在';
    } else {
        return '未登录或重定向';
    }
}

async function step12_order_sync_status() {
    assert(TEST_ORDER_NUMBER, '订单 fixture 未初始化');

    const body = `order_number=${encodeURIComponent(TEST_ORDER_NUMBER)}&csrf_token=${encodeURIComponent(ctx.csrf)}`;
    const res = await request('POST', `${BASE_URL}/app/order/sync`, {
        body,
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        cookieJar: ctx.jar
    });

    assert(res.status === 200 || res.status === 400 || res.status === 404, `订单状态同步应返回 200/400/404，实际 ${res.status}`);

    if (res.status === 200) {
        try {
            const json = JSON.parse(res.body);
            return json.success ? '订单状态同步成功' : `订单状态同步失败: ${json.message || '未知错误'}`;
        } catch (e) {
            return '订单状态同步返回非 JSON';
        }
    } else if (res.status === 404) {
        return '订单不存在';
    } else {
        return '订单状态同步请求失败';
    }
}

async function step13_legacy_ten_digit_public_links() {
    const fixture = ensureLegacyOrderFixture();
    let page;
    for (const path of [`/page/${fixture.order_number}.html`, `/haibao/a4/${fixture.order_number}`, `/haibao/phone/${fixture.order_number}`]) {
        const response = await request('GET', `${SITE_ROOT_URL}${path}`);
        assert(response.status === 200 && response.body.includes('雪球'), `十位历史编号未抵达真实页面: ${response.status}`);
        assert(!response.body.includes('img.weixunchong.com/uploads/'), '历史页面不应输出上传源路径');
        if (path.startsWith('/page/')) page = response;
    }
    const image = page.body.match(/<img[^>]+src=["']([^"']*photo=0[^"']*)["']/i);
    assert(image, '历史页面缺少受控照片入口');
    const url = image[1].replace(/&amp;/g, '&');
    const photo = await request('GET', `${SITE_ROOT_URL}${url}`);
    assert(photo.status === 200 && String(photo.headers['content-type']).startsWith('image/png'), `历史照片读取失败: ${photo.status}`);
    assert(photo.body.includes('PNG'), '照片响应不是成品 PNG');
    return '3 个短链接与受控照片实际可达';
}

(async () => {
    console.log('E2E: 订单 + 素材交付 + 售后\n');

    await runTest('1. 模拟登录态', step1_mock_login);
    await runTest('2. 订单列表', step2_order_list);
    await runTest('3. 订单详情', step3_order_detail);
    await runTest('4. 公开寻宠页', step4_public_page);
    await runTest('5. A4 海报', step5_a4_poster);
    await runTest('6. 手机海报外链', step6_wechat_preview);
    await runTest('7. wxpreview 外链', step7_wxpreview_public_entry);
    await runTest('8. PDF 下载 (FindMyCat)', step8_pdf_download_cat);
    await runTest('9. PDF 下载 (FindMyDog)', step9_pdf_download_dog);
    await runTest('10. PDF 下载 (FindMyPet)', step10_pdf_download_pet);
    await runTest('11. 售后申请页', step11_after_sales_apply);
    await runTest('12. 订单状态同步 API', step12_order_sync_status);

    await runTest('13. 十位历史编号的公开短链接与受控照片', step13_legacy_ten_digit_public_links);

    const failed = summarize();
    process.exit(failed > 0 ? 1 : 0);
})();
