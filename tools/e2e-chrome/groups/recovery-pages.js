/**
 * E2E · 错误恢复页组（P31–P38）。
 * 静态恢复：404 / 403 静态页、redirect 跳转、内部 sitemap。
 * 动态错误：403 支付恢复门、404 路由缺失、500 友好页（dev probe）。
 */
'use strict';

const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');
const harness = require('../lib/harness');

const BASE = process.env.TEST_BASE_URL || harness.BASE;
const EVIDENCE_DIR =
    process.env.E2E_EVIDENCE_DIR || path.join(harness.ROOT, 'tmp/e2e-screenshots/lane-8');

const WECHAT_UA = harness.WECHAT_UA;

const STATIC_SPECS = [
    {
        id: 'P31',
        label: '404-static',
        path: '/app/public/404.html',
        assert: (s) => {
            harness.assert(s.status === 200, `P31 HTTP ${s.status}`);
            harness.assert(s.errorCode === '404', `P31 error code: ${s.errorCode}`);
            harness.assert(s.headline.includes('找不到这个页面'), `P31 headline: ${s.headline}`);
            harness.assert(s.hasWeuiMsg, 'P31 缺 .flow-card.weui-msg');
            harness.assert(s.primaryHref === '/app/', `P31 primary: ${s.primaryHref}`);
        },
    },
    {
        id: 'P32',
        label: '403-static',
        path: '/app/public/404-cant-visit-others.html',
        assert: (s) => {
            harness.assert(s.status === 200, `P32 HTTP ${s.status}`);
            harness.assert(s.errorCode === '403', `P32 error code: ${s.errorCode}`);
            harness.assert(s.headline.includes('这条信息只对发布者可见'), `P32 headline: ${s.headline}`);
            harness.assert(s.primaryHref === '/app/orders', `P32 primary: ${s.primaryHref}`);
        },
    },
    {
        id: 'P33',
        label: 'redirect-gongyi',
        path: '/app/public/redirect/gongyi.html',
        assert: (s) => {
            harness.assert(s.status === 200, `P33 HTTP ${s.status}`);
            harness.assert(s.body.includes('app-static-page'), `P33 body: ${s.body}`);
            harness.assert(s.goLink === 'https://gongyi.qq.com/', `P33 go-link: ${s.goLink}`);
            harness.assert(!s.hasCountdown, 'P33 不得自动倒计时跳转');
            harness.assert(s.headline.includes('公益'), `P33 headline: ${s.headline}`);
        },
    },
    {
        id: 'P34',
        label: 'redirect-gongzhonghao',
        path: '/app/public/redirect/gongzhonghao.html',
        assert: (s) => {
            harness.assert(s.status === 200, `P34 HTTP ${s.status}`);
            harness.assert(s.body.includes('app-static-page'), `P34 body: ${s.body}`);
            harness.assert(
                s.qrTarget === 'https://weixin.qq.com/r/MRKOlqnEmvTlre3190cj',
                `P34 qr target: ${s.qrTarget}`
            );
            harness.assert(s.instructions !== '', 'P34 缺公众号说明');
        },
    },
    {
        id: 'P35',
        label: 'sitemap',
        path: '/app/sitemap.html',
        assert: (s) => {
            harness.assert(s.status === 200, `P35 HTTP ${s.status}`);
            harness.assert(s.body.includes('sitemap-page'), `P35 body: ${s.body}`);
            harness.assert(s.robots.includes('noindex'), `P35 robots: ${s.robots}`);
            harness.assert(s.title.includes('Admin 路由全览注册表'), `P35 title: ${s.title}`);
            harness.assert(s.legalLinkCount >= 8, `P35 legal links: ${s.legalLinkCount}`);
        },
    },
];

const DYNAMIC_SPECS = [
    {
        id: 'P36',
        label: '403-buy-success-gate',
        path: '/app/buy/success?order_number=20260604000000abcdef99',
        minStatus: 403,
        needsSession: false,
        assert: (s) => {
            harness.assert(s.status >= 403, `P36 HTTP ${s.status}`);
            harness.assert(s.errorCode === '403', `P36 error code: ${s.errorCode}`);
            harness.assert(s.headline.includes('暂时无法确认支付结果'), `P36 headline: ${s.headline}`);
            harness.assert(s.primaryHref === '/app/', `P36 primary: ${s.primaryHref}`);
        },
    },
    {
        id: 'P37',
        label: '404-router',
        path: '/app/__p02_p38_not_found_probe__',
        minStatus: 404,
        needsSession: false,
        assert: (s) => {
            harness.assert(s.status === 404, `P37 HTTP ${s.status}`);
            harness.assert(s.errorCode === '404', `P37 error code: ${s.errorCode}`);
            harness.assert(s.headline.includes('找不到这个页面'), `P37 headline: ${s.headline}`);
            harness.assert(s.hasWeuiMsg, 'P37 缺 .flow-card.weui-msg');
        },
    },
    {
        id: 'P38',
        label: '500-server-error',
        path: '/app/__p02_p38_server_error_probe__',
        minStatus: 500,
        needsSession: false,
        assert: (s) => {
            harness.assert(s.status === 500, `P38 HTTP ${s.status}`);
            harness.assert(s.errorCode === '500', `P38 error code: ${s.errorCode}`);
            harness.assert(s.headline.includes('暂时无法处理请求'), `P38 headline: ${s.headline}`);
            harness.assert(s.hasWeuiMsg, 'P38 缺 .flow-card.weui-msg');
            harness.assert(s.hasRetryAction, 'P38 GET 须保留再试一次');
        },
    },
];

async function collectPageState(page, response) {
    return page.evaluate(() => {
        const errorCodeEl = document.querySelector('.error-code');
        const headlineEl = document.querySelector('.flow-headline');
        const primaryEl = document.querySelector('.flow-btn.weui-btn_primary');
        const goLinkEl = document.getElementById('go-link');
        const qrEl = document.getElementById('qrcode');
        const robots = document.querySelector('meta[name="robots"]');
        const titleEl = document.querySelector('.page-hd-title') || document.querySelector('title');
        const topbarEl = document.querySelector('.flow-title');
        const instructionsEl = document.getElementById('official-account-instructions');
        const retryEl = document.querySelector('a.flow-btn.weui-btn_primary');

        return {
            body: document.body.className,
            errorCode: errorCodeEl ? errorCodeEl.textContent.trim() : '',
            headline: headlineEl ? headlineEl.textContent.trim() : '',
            primaryHref: primaryEl ? primaryEl.getAttribute('href') || '' : '',
            hasWeuiMsg: !!document.querySelector('.flow-card.weui-msg'),
            goLink: goLinkEl ? goLinkEl.getAttribute('href') || '' : '',
            hasCountdown: !!document.getElementById('countdown') || !!document.querySelector('[data-countdown-seconds]'),
            qrTarget: qrEl ? qrEl.getAttribute('data-qr') || '' : '',
            instructions: instructionsEl ? instructionsEl.textContent.trim() : '',
            topbarTitle: topbarEl ? topbarEl.textContent.trim() : '',
            robots: robots ? robots.getAttribute('content') || '' : '',
            title: titleEl ? titleEl.textContent.trim() : '',
            legalLinkCount: document.querySelectorAll('a[href*="/app/public/legal/"]').length,
            hasRetryAction: retryEl ? /再试一次/.test(retryEl.textContent || '') : false,
        };
    }).then((state) => ({
        ...state,
        status: response ? response.status() : 0,
    }));
}

async function exerciseSpec(browser, spec, viewport) {
    const ctx = await browser.newContext({
        userAgent: WECHAT_UA,
        viewport,
    });
    const page = await ctx.newPage();
    const url = `${BASE}${spec.path}`;
    try {
        const response = await page.goto(url, { waitUntil: 'load', timeout: 30000 });
        const status = response ? response.status() : 0;
        if (spec.minStatus && status < spec.minStatus) {
            throw new Error(`${spec.id} HTTP ${status} for ${url}`);
        }
        await page.locator('.flow-card, .flow-header, .sitemap-page, body').first().waitFor({
            state: 'visible',
            timeout: 15000,
        });
        const state = await collectPageState(page, response);
        spec.assert(state);

        const shot = path.join(EVIDENCE_DIR, `${spec.id}-${spec.label}-${viewport.width}x${viewport.height}.png`);
        await page.screenshot({ path: shot, fullPage: true });
        harness.rec(`${spec.id} ${viewport.width}x${viewport.height}`, true, path.basename(shot));
        return { id: spec.id, ok: true, file: shot, status };
    } catch (e) {
        harness.rec(`${spec.id} ${viewport.width}x${viewport.height}`, false, e.message);
        return { id: spec.id, ok: false, error: e.message };
    } finally {
        await ctx.close();
    }
}

async function register(ctx) {
    const browser = ctx.browser || (await chromium.launch({ headless: !process.env.HEAD }));
    fs.mkdirSync(EVIDENCE_DIR, { recursive: true });
    const viewport = { width: 390, height: 844 };

    for (const spec of [...STATIC_SPECS, ...DYNAMIC_SPECS]) {
        await exerciseSpec(browser, spec, viewport);
    }

    if (!ctx.browser) {
        await browser.close();
    }
}

async function runStandalone() {
    if (/weixunchong\.com/i.test(BASE)) {
        console.error('拒绝运行：recovery-pages 仅允许本地 dev server');
        process.exit(2);
    }

    console.log(`[recovery-pages] BASE=${BASE} OUT=${EVIDENCE_DIR}`);
    fs.mkdirSync(EVIDENCE_DIR, { recursive: true });

    const browser = await chromium.launch({ headless: !process.env.HEAD });
    const viewport = { width: 390, height: 844 };
    const results = [];

    for (const spec of [...STATIC_SPECS, ...DYNAMIC_SPECS]) {
        results.push(await exerciseSpec(browser, spec, viewport));
    }

    await browser.close();

    const failed = results.filter((r) => !r.ok).length;
    const manifest = {
        generatedAt: new Date().toISOString(),
        base: BASE,
        outDir: EVIDENCE_DIR,
        total: results.length,
        failed,
        results,
    };
    fs.writeFileSync(path.join(EVIDENCE_DIR, 'manifest.json'), JSON.stringify(manifest, null, 2));
    console.log(`\n=== Lane 8 recovery-pages: ${results.length - failed}/${results.length} OK → ${EVIDENCE_DIR} ===`);
    process.exit(failed > 0 ? 1 : 0);
}

if (require.main === module) {
    runStandalone().catch((e) => {
        console.error('FATAL', e);
        process.exit(2);
    });
}

module.exports = { register, STATIC_SPECS, DYNAMIC_SPECS };
