'use strict';
/**
 * P01–P38 历史脚本名；现覆盖 P01–P44 的实际可见页（Playwright + Chromium）。
 *
 * 前置：测试库 dev server（推荐 bash tools/run-p02-p38-screenshots.sh）。
 * 环境：TEST_BASE_URL（默认 http://127.0.0.1:8771）、LOGIN_BASE_URL（默认 8772 协议门）。
 *
 * 截图本身不是通过证据：每个结果都记录并验证 HTTP、必需页面状态、交互观察、
 * console/page error、同源失败资源和截图校验值。
 */
const { execFileSync } = require('child_process');
const { chromium } = require('playwright');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');
const harness = require('./lib/harness');
const { EXPECTED: EXPECTED_VISUAL_STATES } = require('./lib/visual-state-evidence');

const ROOT = harness.ROOT;
const BASE = process.env.TEST_BASE_URL || 'http://127.0.0.1:8771';
const LOGIN_BASE = process.env.LOGIN_BASE_URL || 'http://127.0.0.1:8772';
const OUT = process.env.E2E_EVIDENCE_DIR || path.join(ROOT, 'tmp/e2e-screenshots/p02-p38');
const WECHAT_UA = harness.WECHAT_UA;
const DESKTOP_UA = harness.DESKTOP_UA;
const GIT_SHA = execFileSync('git', ['rev-parse', 'HEAD'], { cwd: ROOT, encoding: 'utf8' }).trim();
const MANIFEST = path.join(OUT, 'manifest.json');
const STATE_MANIFEST = process.env.WXC_STATE_MANIFEST
    || path.join(ROOT, 'tmp/e2e-screenshots/state-evidence/manifest.json');

const VIEWPORTS = [
    { tag: '390x844', width: 390, height: 844 },
    { tag: '1280x900', width: 1280, height: 900 },
];

function shotPath(id, tag, suffix) {
    return path.join(OUT, `${id}-${tag}${suffix ? '-' + suffix : ''}.png`);
}

function hashFile(file) {
    return crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
}

function verifySupplementalStateEvidence() {
    if (!fs.existsSync(STATE_MANIFEST)) {
        throw new Error(`缺补充状态 manifest：${STATE_MANIFEST}`);
    }
    const report = JSON.parse(fs.readFileSync(STATE_MANIFEST, 'utf8'));
    const expectedKeys = EXPECTED_VISUAL_STATES.map(([pageId, state, kind]) => `${pageId}:${state}:${kind}`);
    if (report.gitSha !== GIT_SHA
        || report.total !== expectedKeys.length
        || report.succeeded !== expectedKeys.length
        || report.failed !== 0) {
        throw new Error(`补充状态证据未绑定当前版本或不完整：${report.gitSha || '<none>'} ${report.succeeded}/${report.total} failed=${report.failed}`);
    }
    if (!Array.isArray(report.results) || report.results.length !== report.total) {
        throw new Error('补充状态 manifest results 数量异常');
    }
    const actualKeys = report.results.map(({ pageId, state, kind }) => `${pageId}:${state}:${kind}`);
    if (new Set(actualKeys).size !== actualKeys.length
        || actualKeys.some((key, index) => key !== expectedKeys[index])) {
        throw new Error('补充状态 manifest 身份、顺序或唯一性异常');
    }
    for (const result of report.results) {
        const file = path.join(ROOT, result.file || '');
        if (result.gitSha !== GIT_SHA || result.ok !== true || !fs.existsSync(file) || hashFile(file) !== result.sha256) {
            throw new Error(`补充状态证据校验失败：${result.pageId || '?'}:${result.state || '?'}`);
        }
    }
    return {
        manifest: path.relative(ROOT, STATE_MANIFEST),
        gitSha: report.gitSha,
        total: report.total,
        succeeded: report.succeeded,
        failed: report.failed,
    };
}

function redactUrl(rawUrl) {
    const url = new URL(rawUrl);
    for (const key of ['token', 't', 'csrf', 'csrf_token', 'password', 'sec_password', 'checkout_id', 'claim_checkout', 'claim_recovery']) {
        if (url.searchParams.has(key)) url.searchParams.set(key, '[redacted]');
    }
    return url.toString();
}

function expectedFailureDefinitions(spec, targetUrl) {
    const target = new URL(targetUrl);
    const expectedStatus = spec.expectedStatus || 200;
    const failures = [];
    if (expectedStatus >= 400) {
        failures.push({ url: target.href, status: expectedStatus, navigation: true });
    }
    for (const failure of spec.expectedInteractionFailures || []) {
        const url = new URL(failure.path, target.origin);
        failures.push({
            url: url.href,
            path: url.pathname,
            allowQuery: failure.allowQuery === true,
            consoleUrl: failure.consolePath ? new URL(failure.consolePath, target.origin).href : '',
            status: failure.status,
            navigation: typeof failure.navigation === 'boolean' ? failure.navigation : null,
        });
    }
    return failures;
}

function expectedFailureResponse(definitions) {
    return (response, responseUrl) => definitions.find((failure) => (responseUrl.href === failure.url
            || (failure.allowQuery && responseUrl.pathname === failure.path))
        && response.status() === failure.status
        && (failure.navigation === null || response.request().isNavigationRequest() === failure.navigation));
}

function expectedConsoleFailure(definitions) {
    return (message) => {
        const location = (message.location() && message.location().url) || '';
        const text = message.text() || '';
        return definitions.some((failure) => (location === failure.url || location === failure.consoleUrl)
            && new RegExp(`\\b${failure.status}\\b`).test(text));
    };
}

function expectedFailureObservationMatches(definition, observation) {
    const actual = new URL(observation.url);
    return observation.status === definition.status
        && (actual.href === definition.url || (definition.allowQuery && actual.pathname === definition.path))
        && (definition.navigation === null || observation.request === (definition.navigation ? 'navigation' : 'resource'));
}

function finalUrlMatches(spec, requestedUrl, finalUrl) {
    if (typeof spec.assertFinalUrl === 'function') return spec.assertFinalUrl(new URL(finalUrl));
    return finalUrl === requestedUrl;
}

async function ensureSession(page) {
    const response = await page.goto(`${BASE}/app/orders`, { waitUntil: 'load', timeout: 30000 });
    if (!response || response.status() !== 200 || new URL(page.url()).pathname !== '/app/orders') {
        throw new Error('未进入订单列表，无法确认登录状态');
    }
    await page.locator('nav[aria-label="订单筛选"]').waitFor({ state: 'visible', timeout: 5000 });
}

function needsSession(spec) {
    if (spec.base === 'login' || spec.needsSession === false) return false;
    const p = spec.path;
    if (p.startsWith('/app/public/') || p.startsWith('/app/admin/') || p.startsWith('/app/sitemap')) return false;
    if (p.startsWith('/page/') || p.startsWith('/haibao/')) return false;
    return true;
}

async function capture(page, spec, vp) {
    const targetBase = spec.base === 'login' ? LOGIN_BASE : BASE;
    const consoleErrors = [];
    const pageErrors = [];
    const sameOriginFailedResources = [];
    const failedRequests = [];
    const observedExpectedFailures = [];
    let requestedUrl = '';
    let expectedFailures = [];
    const evidence = {
        id: spec.id,
        viewport: { tag: vp.tag, width: vp.width, height: vp.height },
        fixture: spec.fixture || { name: 'none' },
        requestedUrl: '',
        finalUrl: '',
        httpStatus: 0,
        expectedHttpStatus: spec.expectedStatus || 200,
        contentType: '',
        requiredState: { selector: spec.waitSelector || 'body', visible: false, observations: {} },
        interactionAssertions: [],
        consoleErrors,
        pageErrors,
        sameOriginFailedResources,
        failedRequests,
        expectedFailures,
        observedExpectedFailures,
        screenshot: { captured: false, file: '', sha256: '' },
        gitSha: GIT_SHA,
        ok: false,
    };

    try {
        if (needsSession(spec)) {
            await ensureSession(page);
        }
        const checkout = spec.ownedCheckoutOrder
            ? await harness.resumeOwnedCheckout(page.context(), spec.ownedCheckoutOrder, { base: targetBase, method: 'select' })
            : null;
        const paymentReturn = spec.paymentReturnOrder
            ? await harness.resumeOwnedCheckout(page.context(), spec.paymentReturnOrder, {base: targetBase, method: 'select'})
            : null;
        let entryLink = null;
        let navigationPath = paymentReturn
            ? '/app/buy/success?' + new URLSearchParams({checkout_id: paymentReturn.checkoutId}).toString()
            : (checkout ? checkout.path : spec.path);
        if (spec.entryPath && spec.entryLink) {
            const arrival = await page.goto(`${targetBase}${spec.entryPath}`, { waitUntil: 'load', timeout: 30000 });
            if (!arrival || arrival.status() !== 200) throw new Error(`${spec.id} 工作区入口不可达`);
            entryLink = page.locator(spec.entryLink).first();
            await entryLink.waitFor({ state: 'visible', timeout: 15000 });
            const linkUrl = new URL(await entryLink.getAttribute('href'), targetBase);
            if (linkUrl.origin !== new URL(targetBase).origin) throw new Error('工作区链接必须同源');
            navigationPath = linkUrl.pathname + linkUrl.search;
            evidence.entry = { path: spec.entryPath, selector: spec.entryLink, href: redactUrl(linkUrl.href) };
        }
        requestedUrl = `${targetBase}${navigationPath}`;
        expectedFailures = expectedFailureDefinitions(spec, requestedUrl);
        evidence.requestedUrl = redactUrl(requestedUrl);
        evidence.expectedFailures = expectedFailures;
        harness.attachCapture(
            page,
            consoleErrors,
            sameOriginFailedResources,
            new URL(targetBase).host,
            pageErrors,
            expectedFailureResponse(expectedFailures),
            failedRequests,
            expectedConsoleFailure(expectedFailures),
            observedExpectedFailures
        );
        const response = entryLink
            ? (await Promise.all([page.waitForNavigation({ waitUntil: 'load', timeout: 30000 }), entryLink.click()]))[0]
            : await page.goto(requestedUrl, { waitUntil: 'load', timeout: 30000 });
        const status = response ? response.status() : 0;
        evidence.httpStatus = status;
        evidence.finalUrl = redactUrl(page.url());
        evidence.contentType = response ? (response.headers()['content-type'] || '') : '';
        const expectedStatus = spec.expectedStatus || 200;
        if (!finalUrlMatches(spec, requestedUrl, page.url())) {
            throw new Error(`${spec.id} 最终 URL 偏离请求 URL`);
        }
        if (status !== expectedStatus) {
            throw new Error(`${spec.id} HTTP ${status}，预期 ${expectedStatus}`);
        }
        if (!/^text\/html\b/i.test(evidence.contentType)) {
            throw new Error(`${spec.id} 主文档 Content-Type 非 HTML：${evidence.contentType || '<empty>'}`);
        }
        if (spec.waitSelector) {
            await page.locator(spec.waitSelector).first().waitFor({ state: 'visible', timeout: 15000 });
            evidence.requiredState.visible = true;
        } else {
            evidence.requiredState.visible = true;
        }
        if (typeof spec.assertState === 'function') {
            evidence.requiredState.observations = await spec.assertState(page);
        }
        if (typeof spec.assertInteractions === 'function') {
            evidence.interactionAssertions = await spec.assertInteractions(page);
            if (!evidence.interactionAssertions.every((result) => result.ok === true)) {
                throw new Error(`${spec.id} 交互断言失败`);
            }
        }
        await page.waitForTimeout(spec.settleMs || 300);
        if (expectedFailures.length > 0 && !expectedFailures.every((definition) => observedExpectedFailures
            .some((observation) => expectedFailureObservationMatches(definition, observation)))) {
            throw new Error(`${spec.id} 未观察到全部预期失败响应`);
        }
        if (consoleErrors.length || pageErrors.length || failedRequests.length || sameOriginFailedResources.length) {
            throw new Error(`${spec.id} 运行时错误、请求失败或同源失败资源`);
        }
        evidence.layout = await page.evaluate(async () => {
            await document.fonts.ready;
            const root = document.documentElement;
            const titles = Array.from(document.querySelectorAll('.weui-header-title, #home-hero-title'));
            const logo = document.querySelector('.app-home-top .app-home-logo');
            const title = document.getElementById('home-hero-title');
            return {
                overflow: Math.max(0, root.scrollWidth - root.clientWidth),
                clippedTitles: titles.filter(el => el.clientWidth && (
                    el.scrollWidth > el.clientWidth + 1 || el.scrollHeight > el.clientHeight + 1
                )).length,
                heroLoaded: logo && logo.complete && logo.naturalWidth > 0 && logo.clientWidth > 0
                    && logo.clientHeight > 0 && getComputedStyle(logo).visibility === 'visible'
                    && title && title.innerText.trim() === '制作寻宠启事'
                    && title.clientHeight > 0 && getComputedStyle(title).textAlign === 'center'
                    && getComputedStyle(logo.closest('.app-home-top')).backgroundImage === 'none'
                    && document.querySelectorAll('main.app-page #buyForm').length === 1
                    && !document.querySelector('.app-home-hero-card img'),
            };
        });
        if (evidence.layout.overflow > 1 || evidence.layout.clippedTitles) {
            throw new Error(`${spec.id} 页面横向溢出或标题被截断 ${JSON.stringify(evidence.layout)}`);
        }
        if (spec.id === 'P01' && !evidence.layout.heroLoaded) {
            throw new Error('P01 首页品牌标志、WeUI 页头或居中标题异常');
        }
        const file = shotPath(spec.id, vp.tag, spec.suffix || '');
        await page.screenshot({ path: file, fullPage: spec.fullPage !== false });
        evidence.screenshot = {
            captured: true,
            file: path.relative(ROOT, file),
            sha256: hashFile(file),
        };
        evidence.ok = true;
        return evidence;
    } catch (error) {
        evidence.finalUrl = evidence.finalUrl || redactUrl(page.url());
        evidence.error = error.message;
        throw Object.assign(error, { evidence });
    }
}

function recordResult(results, evidence) {
    results.push(evidence);
    if (evidence.ok) {
        console.log(`  ✔ ${evidence.id} ${evidence.viewport.tag} → ${path.basename(evidence.screenshot.file)} (${evidence.httpStatus})`);
    } else {
        console.log(`  ✗ ${evidence.id} ${evidence.viewport.tag} — ${evidence.error}`);
    }
}

function failedEvidence(spec, vp, error) {
    return error.evidence || {
        id: spec.id,
        viewport: { tag: vp.tag, width: vp.width, height: vp.height },
        fixture: spec.fixture || { name: 'none' },
        requestedUrl: '',
        finalUrl: '',
        httpStatus: 0,
        expectedHttpStatus: spec.expectedStatus || 200,
        contentType: '',
        requiredState: { selector: spec.waitSelector || 'body', visible: false, observations: {} },
        interactionAssertions: [],
        consoleErrors: [],
        pageErrors: [],
        sameOriginFailedResources: [],
        failedRequests: [],
        screenshot: { captured: false, file: '', sha256: '' },
        gitSha: GIT_SHA,
        ok: false,
        error: error.message,
    };
}

async function captureViewport(browser, spec, vp) {
    let ctx;
    try {
        ctx = await browser.newContext({
            userAgent: spec.userAgent || WECHAT_UA,
            viewport: { width: vp.width, height: vp.height },
            storageState: spec.storageState,
        });
        return await capture(await ctx.newPage(), spec, vp);
    } catch (error) {
        return failedEvidence(spec, vp, error);
    } finally {
        if (ctx) await ctx.close();
    }
}

async function captureForViewports(browser, specs, results) {
    for (const spec of specs) {
        if (spec.storageState || spec.ownedCheckoutOrder || spec.paymentReturnOrder || spec.assertInteractions) {
            for (const vp of VIEWPORTS) {
                recordResult(results, await captureViewport(browser, spec, vp));
            }
        } else {
            const pair = await Promise.all(VIEWPORTS.map(vp => captureViewport(browser, spec, vp)));
            for (const evidence of pair) recordResult(results, evidence);
        }
    }
}

function requireFixture(FX, key) {
    const value = FX[key];
    if (typeof value !== 'string' || value === '') {
        throw new Error(`fixture seed 未返回必需字段：${key}`);
    }
    return value;
}

async function main() {
    if (/weixunchong\.com/i.test(BASE)) {
        throw new Error('拒绝：仅允许本地测试 server');
    }

    if (fs.existsSync(MANIFEST)) fs.unlinkSync(MANIFEST);
    fs.mkdirSync(OUT, { recursive: true });
    // Fixture 无法建立时，截图不具备状态真值，必须失败而不是退回硬编码值。
    const FX = harness.seedFixtures();
    const paidOrder = requireFixture(FX, 'paidOrder');
    const refundableVoucher = requireFixture(FX, 'refundEligibleVoucher');
    const pendingPayOrder = requireFixture(FX, 'pendingPayOrder');
    const publicOrder = requireFixture(FX, 'publicOrder');
    const publicId = requireFixture(FX, 'publicId');
    const claimVoucher = requireFixture(FX, 'claimVoucher');
    const claimToken = requireFixture(FX, 'claimToken');
    const claimQs = `?code=${encodeURIComponent(claimVoucher)}&token=${encodeURIComponent(claimToken)}`;

    const specs = [
        {
            id: 'P01',
            path: '/app/',
            needsSession: false,
            waitSelector: '#buyForm',
            assertState: async (page) => {
                const state = await page.evaluate(() => ({
                    finalActions: document.querySelectorAll('#buyForm button[type="submit"]').length,
                    speciesRows: [...document.querySelectorAll('#homeStepSpecies .app-selector-card')].map(row => {
                        const { top, bottom } = row.getBoundingClientRect();
                        return { top, bottom };
                    }),
                    subtitle: document.querySelector('.app-home-brand p')?.innerText.trim(),
                    introduction: document.querySelector('.app-home-hero-copy p')?.innerText.trim(),
                    clientWidth: document.documentElement.clientWidth,
                    scrollWidth: document.documentElement.scrollWidth,
                }));
                const [dog, cat] = state.speciesRows;
                if (state.speciesRows.length !== 2 || dog.bottom <= dog.top || cat.top < dog.bottom || cat.bottom <= cat.top) {
                    throw new Error('P01 猫狗选项应按两行纵向排列');
                }
                if (state.subtitle !== '同城寻猫寻狗AI工具' || !state.introduction?.includes('寻宠网页、手机海报与 A4 传单')) {
                    throw new Error('P01 品牌副标题或素材说明缺失');
                }
                if (state.finalActions !== 1 || state.scrollWidth > state.clientWidth + 1) {
                    throw new Error('P01 首页基线异常：finalActions=' + state.finalActions
                        + ', width=' + state.scrollWidth + '/' + state.clientWidth);
                }
                return state;
            },
            assertInteractions: async (page) => {
                const opener = page.locator('.app-plan-cmp__row--info').first();
                await opener.click();
                await page.locator('#planSheet.weui-popup__container--visible').waitFor({ state: 'visible', timeout: 4000 });
                await page.waitForFunction(
                    () => document.activeElement === document.getElementById('planSheet'),
                    null,
                    { timeout: 4000 }
                );
                const opened = await page.evaluate(() => ({
                    focusInside: document.activeElement === document.getElementById('planSheet'),
                    backgroundInert: Array.from(document.querySelectorAll('.app-home-top,.app-home-main,.app-home-footer,#homeToast'))
                        .every((node) => node.hasAttribute('inert')),
                    ariaHidden: document.getElementById('planSheet').getAttribute('aria-hidden'),
                }));
                await page.keyboard.press('Escape');
                await page.waitForFunction(
                    () => document.getElementById('planSheet').getAttribute('aria-hidden') === 'true'
                        && Array.from(document.querySelectorAll('.app-home-top,.app-home-main,.app-home-footer,#homeToast'))
                            .every((node) => !node.hasAttribute('inert')),
                    null,
                    { timeout: 4000 }
                );
                const closed = await opener.evaluate((node) => ({
                    focusReturned: document.activeElement === node,
                    expanded: node.getAttribute('aria-expanded'),
                }));
                return [{
                    name: '首页权益说明焦点与背景状态闭环',
                    ok: opened.focusInside && opened.backgroundInert && opened.ariaHidden === 'false'
                        && closed.focusReturned && closed.expanded === 'false',
                }];
            },
        },
        { id: 'P02', base: 'login', path: '/app/login?return=/app/orders', waitSelector: '#authEnter' },
        {
            id: 'P03',
            path: '/app/payment/checkout',
            ownedCheckoutOrder: pendingPayOrder,
            fixture: { name: 'pendingPayOrder', orderNumber: pendingPayOrder },
            assertFinalUrl: (url) => url.pathname === '/app/payment/checkout'
                && /^[a-f0-9]{32}$/.test(url.searchParams.get('checkout_id') || '')
                && url.searchParams.get('method') === 'select'
                && Array.from(url.searchParams.keys()).length === 2,
            waitSelector: '#xcPayConfirm, #checkoutRestartButton',
        },
        { id: 'P04', path: '/app/buy/success', fixture: { name: 'pendingPayOrder', orderNumber: pendingPayOrder }, paymentReturnOrder: pendingPayOrder, waitSelector: '#successPrimaryAction' },
        { id: 'P05', path: `/app/voucher/claim${claimQs}`, fixture: { name: 'claimVoucher', voucherCode: claimVoucher }, waitSelector: '#submitBtn' },
        { id: 'P06a', path: '/app/voucher?code=INVALID', expectedStatus: 400, waitSelector: '.weui-msg' },
        { id: 'P08', path: '/app/orders', waitSelector: '.orders-page, .weui-cells' },
        { id: 'P09', path: `/app/order?n=${paidOrder}`, fixture: { name: 'paidOrder', orderNumber: paidOrder }, waitSelector: '.order-detail-page, .weui-form-preview' },
        { id: 'P10', path: `/page/${paidOrder}.html`, fixture: { name: 'paidOrder', orderNumber: paidOrder }, waitSelector: '.poster-page, .weui-article' },
        { id: 'P11', path: `/haibao/a4/${paidOrder}`, fixture: { name: 'paidOrder', orderNumber: paidOrder }, waitSelector: 'body', fullPage: true },
        { id: 'P12', path: `/haibao/phone/${paidOrder}`, fixture: { name: 'paidOrder', orderNumber: paidOrder }, waitSelector: 'body', fullPage: true },
        { id: 'P13', path: `/wxpreview/${paidOrder}`, fixture: { name: 'paidOrder', orderNumber: paidOrder }, waitSelector: 'body', fullPage: true },
        {
            id: 'P14',
            path: `/app/voucher/refund?voucher_code=${encodeURIComponent(refundableVoucher)}`,
            fixture: { name: 'refundableVoucher', voucherCode: refundableVoucher, expectedVoucherStatus: 'pending' },
            waitSelector: '#voucherRefundForm',
            assertState: async (page) => {
                const formLocator = page.locator('#voucherRefundForm');
                const formCount = await formLocator.count();
                if (formCount !== 1) throw new Error(`P14 退款表单数量异常：${formCount}`);
                const state = await formLocator.evaluate((form) => ({
                    id: form.id,
                    method: form.getAttribute('method'),
                    action: form.getAttribute('action'),
                    voucherCode: form.querySelector('input[name="voucher_code"]')?.value || '',
                    reasonVisible: !!form.querySelector('#refundReason'),
                    submitEnabled: !form.querySelector('button[type="submit"]')?.disabled,
                }));
                if (state.voucherCode !== refundableVoucher) throw new Error('P14 退款表单未绑定 fixture 卡券');
                if (state.method !== 'post' || state.action !== '/app/voucher/refund' || !state.reasonVisible || !state.submitEnabled) {
                    throw new Error('P14 未观察到可提交的真实退款表单');
                }
                return state;
            },
            assertInteractions: async (page) => [{
                name: '退款提交动作可达',
                ok: await page.locator('#voucherRefundForm #submitBtn').isVisible(),
            }],
        },
        { id: 'P15', path: `/app/aftersales?order_number=${paidOrder}`, fixture: { name: 'paidOrder', orderNumber: paidOrder }, waitSelector: '#after-sales-purpose-title, #aftersalesRequestTypeTitle' },
        { id: 'P16', path: '/app/user', waitSelector: '.account-page, .weui-cells' },
        { id: 'P17', path: '/app/public/legal/agreement.html', waitSelector: 'article.weui-article' },
        { id: 'P18', path: '/app/public/legal/privacy.html', waitSelector: 'article.weui-article' },
        { id: 'P19', path: '/app/public/legal/value-added-service-agreement.html', waitSelector: 'article.weui-article' },
        { id: 'P20', path: '/app/public/legal/collection-list.html', waitSelector: 'article.weui-article' },
        { id: 'P21', path: '/app/public/legal/personal-information-protection-guidelines.html', waitSelector: 'article.weui-article' },
        { id: 'P22', path: '/app/public/legal/privacy/info-table.html', waitSelector: 'article.weui-article' },
        { id: 'P23', path: '/app/public/legal/privacy/ad-partner.html', waitSelector: 'article.weui-article' },
        { id: 'P24', path: '/app/public/legal/privacy/android-sdk.html', waitSelector: 'article.weui-article' },
        { id: 'P25', path: '/app/admin/', needsSession: false, waitSelector: '.admin-login, .admin-page', suffix: 'admin-gate' },
        { id: 'P31', path: '/app/public/404.html', needsSession: false, waitSelector: '.weui-msg' },
        { id: 'P32', path: '/app/public/404-cant-visit-others.html', needsSession: false, waitSelector: '.weui-msg' },
        { id: 'P33', path: '/app/public/redirect/gongyi.html', needsSession: false, waitSelector: 'body' },
        { id: 'P34', path: '/app/public/redirect/gongzhonghao.html', needsSession: false, waitSelector: 'body' },
        { id: 'P35', path: '/app/sitemap.html', needsSession: false, waitSelector: '.sitemap-page, .page-hd-title' },
        { id: 'P37', path: '/app/__p02_p38_not_found_probe__', needsSession: false, expectedStatus: 404, waitSelector: '.weui-msg, .flow-card' },
        { id: 'P38', path: '/app/__p02_p38_server_error_probe__', needsSession: false, expectedStatus: 500, waitSelector: '.weui-msg, .flow-card' },
        {
            id: 'P39',
            path: '/app/user/materials',
            fixture: { name: 'publicOrder', orderNumber: publicOrder },
            assertFinalUrl: (url) => url.href === new URL('/app/order?n=' + encodeURIComponent(publicOrder), BASE).href,
            waitSelector: `[data-material-card] a[href="/p/${publicId}"]`,
        },
        { id: 'P40', path: `/p/${publicId}`, needsSession: false, waitSelector: '.poster-photo' },
        { id: 'P41', path: `/p/${requireFixture(FX, 'managedRecoveredPublicId')}`, needsSession: false, waitSelector: '#recovered-title' },
        { id: 'P42', path: '/app/delivery/aftersales', entryPath: '/app/user/materials', entryLink: 'a[href^="/app/delivery/aftersales?t="]', waitSelector: '#managed-aftersales-title' },
        {
            id: 'P36',
            path: '/app/buy/success?order_number=20260604000000abcdef99',
            needsSession: false,
            expectedStatus: 403,
            waitSelector: '.weui-msg, .flow-card',
            assertState: async (page) => {
                const headline = ((await page.locator('.flow-headline').textContent()) || '').trim();
                if (headline !== '暂时无法确认支付结果') {
                    throw new Error(`P36 headline: ${headline}`);
                }
                return { headline };
            },
        },
    ];

    const browser = await chromium.launch({ headless: !process.env.HEAD });
    const results = [];
    try {
        await captureForViewports(browser, specs, results);

        const ADMIN_USER = process.env.SNAPSHOT_TEST_USERNAME || 'explicit_test_admin';
        const ADMIN_PASS = process.env.ADMIN_PASSWORD || 'explicit_test_password';
        const adminCtx = await browser.newContext({ userAgent: DESKTOP_UA, viewport: { width: 1280, height: 900 } });
        const adminPage = await adminCtx.newPage();
        await adminPage.goto(`${BASE}/app/admin/`, { waitUntil: 'load', timeout: 20000 });
        await adminPage.waitForSelector('#adminLoginForm, form', { timeout: 20000 });
        await adminPage.fill('input[name="username"]', ADMIN_USER);
        await adminPage.fill('input[name="password"]', ADMIN_PASS);
        await adminPage.click('#adminLoginForm button[type="submit"], form button[type="submit"]');
        await adminPage.waitForSelector('.admin-shell', { state: 'visible', timeout: 20000 });
        const adminStorageState = await adminCtx.storageState();
        await adminCtx.close();

        await captureForViewports(browser, [
            { id: 'P27', path: '/app/admin/?page=home', needsSession: false, suffix: 'home', userAgent: DESKTOP_UA, storageState: adminStorageState, waitSelector: '.admin-page, .admin-shell' },
            { id: 'P28', path: '/app/admin/?page=orders', needsSession: false, suffix: 'orders', userAgent: DESKTOP_UA, storageState: adminStorageState, waitSelector: '.admin-page, .admin-shell' },
            { id: 'P29', path: '/app/admin/?page=refund', needsSession: false, suffix: 'refund', userAgent: DESKTOP_UA, storageState: adminStorageState, waitSelector: '.admin-page, .admin-shell' },
            { id: 'P30', path: '/app/admin/?page=system', needsSession: false, suffix: 'system', userAgent: DESKTOP_UA, storageState: adminStorageState, waitSelector: '.admin-page, .admin-shell' },
            { id: 'P43', path: '/app/admin/?page=aftersales', needsSession: false, suffix: 'aftersales', userAgent: DESKTOP_UA, storageState: adminStorageState, waitSelector: '.admin-page, .admin-shell' },
            { id: 'P44', path: '/app/admin/?page=managed-refunds', needsSession: false, suffix: 'managed-refunds', userAgent: DESKTOP_UA, storageState: adminStorageState, waitSelector: '.admin-page, .admin-shell' },
        ], results);

        const p26 = {
            id: 'P26',
            path: '/app/admin/',
            needsSession: false,
            suffix: 'auth-error',
            userAgent: DESKTOP_UA,
            waitSelector: '#adminLoginForm, form',
            expectedInteractionFailures: [{
                path: '/app/admin/index.php',
                consolePath: '/app/admin/index.php?action=login',
                allowQuery: true,
                status: 401,
            }],
            assertInteractions: async (page) => {
                await page.fill('input[name="username"], #adminUsername', 'wrong_user');
                await page.locator('input[type="password"]').first().fill('wrong_pass');
                await page.locator('button[type="submit"], .weui-btn_primary').first().click();
                const error = page.locator('#adminLoginError, [role="alert"]').first();
                await error.waitFor({ state: 'visible', timeout: 5000 });
                const hasError = await error.isVisible();
                return [{ name: '错误凭证显示登录反馈', ok: hasError }];
            },
        };
        await captureForViewports(browser, [p26], results);
    } finally {
        await browser.close();
    }

    const failed = results.filter((result) => !result.ok).length;
    const supplementalStateEvidence = verifySupplementalStateEvidence();
    const report = {
        generatedAt: new Date().toISOString(),
        gitSha: GIT_SHA,
        base: BASE,
        loginBase: LOGIN_BASE,
        outDir: path.relative(ROOT, OUT),
        fixtureSeeded: true,
        supplementalStateEvidence,
        total: results.length,
        succeeded: results.length - failed,
        failed,
        results,
    };
    fs.writeFileSync(MANIFEST, JSON.stringify(report, null, 2));
    console.log(`\n=== P01–P38 截图完成：${report.succeeded}/${results.length} OK → ${OUT} ===`);
    process.exit(failed > 0 ? 1 : 0);
}

if (require.main === module) {
    main().catch((error) => {
        console.error('FATAL', error.message || error);
        process.exit(2);
    });
}

module.exports = { capture, captureForViewports, main, redactUrl, requireFixture };
