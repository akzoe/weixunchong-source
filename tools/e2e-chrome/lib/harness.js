/**
 * 交互点测共享基建（Q-01 拆分自 interaction-points.js，2026-07-03）。
 *
 * 持有 BASE/UA 常量与结果状态（results/failed），导出通用工具：
 *   rec/assert/clickViaLabel/attachCapture/page/checkout proof/seedFixtures/summarize。
 * 断言语义与拆分前完全一致（机械搬移）。
 */
'use strict';

const { spawnSync } = require('child_process');
const path = require('path');

const ROOT = path.resolve(__dirname, '../../..');
const BASE = process.env.TEST_BASE_URL || 'http://127.0.0.1:8771';
const BASE_HOST = new URL(BASE).host;
const DESKTOP_UA =
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
const WECHAT_UA =
    'Mozilla/5.0 (iPhone; CPU iPhone OS 16_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MicroMessenger/8.0.40 NetType/WIFI Language/zh_CN';

function seedFixtures() {
    const res = spawnSync('bash', [path.join(ROOT, 'tools/php74-exec.sh'), 'tests/tools/seed-interaction-fixtures.php'], {
        cwd: ROOT,
        encoding: 'utf8',
        env: { ...process.env, APP_CONFIG_PATH: process.env.APP_CONFIG_PATH || path.join(ROOT, '.env.php.test') },
    });
    if (res.status !== 0) {
        throw new Error(`fixture seed 失败:\nSTDOUT:${res.stdout}\nSTDERR:${res.stderr}`);
    }
    return JSON.parse(res.stdout.trim().split('\n').pop());
}

function assertCanonicalCheckoutUrl(rawUrl, baseUrl, method) {
    const url = new URL(rawUrl);
    const expectedMethod = method || 'select';
    const keys = Array.from(url.searchParams.keys()).sort();
    const checkoutId = url.searchParams.get('checkout_id') || '';

    assert(url.origin === new URL(baseUrl).origin, 'checkout resume 跳转到非同源地址');
    assert(url.pathname === '/app/payment/checkout', `checkout resume 路径异常：${url.pathname}`);
    assert(/^[a-f0-9]{32}$/.test(checkoutId), 'checkout resume 未签发 32 位 opaque proof');
    assert(JSON.stringify(keys) === JSON.stringify(['checkout_id', 'method']), 'checkout resume query 超出 proof 白名单');
    assert(url.searchParams.get('method') === expectedMethod, 'checkout resume 支付方式偏离请求');
    assert(!url.searchParams.has('order_number'), 'checkout URL 泄漏订单号');
    assert(!url.searchParams.has('phone'), 'checkout URL 泄漏手机号');
    assert(!url.searchParams.has('agreement_token'), 'checkout URL 泄漏协议 proof');
    return { checkoutId, path: url.pathname + url.search };
}

/**
 * 仅通过已存在的 owner-bound resume HTTP 入口，在传入的同一 BrowserContext 签发 checkout proof。
 * 不构造 token、不写 DB/session，也不提交支付或调起 provider。
 */
async function resumeOwnedCheckout(context, orderNumber, options) {
    options = options || {};
    const baseUrl = options.base || BASE;
    const method = options.method || 'select';
    assert(/^[a-z_]+$/.test(method), 'checkout resume method 非法');

    const p = await context.newPage();
    try {
        const warmup = await p.goto(`${baseUrl}/app/orders`, { waitUntil: 'load', timeout: 20000 });
        assert(warmup && warmup.status() === 200, `checkout resume 身份初始化失败：${warmup ? warmup.status() : '?'}`);

        const query = new URLSearchParams({ order_number: orderNumber, method });
        await p.goto(`${baseUrl}/app/payment/checkout?${query.toString()}`, { waitUntil: 'load', timeout: 20000 });
        const checkout = assertCanonicalCheckoutUrl(p.url(), baseUrl, method);
        assert((await p.locator('#paymentSelectForm').count()) === 1, 'checkout resume 未渲染唯一支付表单');
        assert((await p.locator('#paymentSelectForm input[name="checkout_id"]').inputValue()) === checkout.checkoutId, 'checkout 表单 proof 不一致');
        return { checkoutId: checkout.checkoutId, path: checkout.path, method };
    } finally {
        await p.close();
    }
}

const results = [];
let failed = 0;
function rec(name, ok, note) {
    results.push({ name, ok, note: note || '' });
    if (!ok) failed++;
    console.log(`  ${ok ? '✔' : '✗'} ${name}${note ? '  — ' + note : ''}`);
}
function assert(cond, msg) {
    if (!cond) throw new Error(msg);
}
// WeUI 把原生 radio/checkbox 视觉隐藏，真实点击目标是关联 <label>。
// 常规结构 input 与 label[for] 为兄弟（<input><label>）→ 取 following-sibling；
async function evaluateAgreementLabelAlignment(p, labelFor) {
    return p.locator(`label[for="${labelFor}"]`).evaluate((label) => {
        const indicator = label.querySelector('.agreement-radio') || label.querySelector('.weui-agree__checkbox');
        const text = label.querySelector('.weui-agree__text') || label.querySelector('span:not(.agreement-radio)');
        if (!indicator || !text) {
            return { ok: false, reason: 'indicator 或文字节点缺失' };
        }
        const indicatorRect = indicator.getBoundingClientRect();
        const textRect = text.getBoundingClientRect();
        const labelRect = label.getBoundingClientRect();
        const lineHeight = Number.parseFloat(getComputedStyle(text).lineHeight) || textRect.height;
        const firstLineCenterY = textRect.top + Math.min(lineHeight, textRect.height) / 2;
        const iconCenterY = indicatorRect.top + indicatorRect.height / 2;
        const hit = getComputedStyle(label, '::before');
        return {
            ok: true,
            labelHeight: labelRect.height,
            hitWidth: Number.parseFloat(hit.width) || 0,
            hitHeight: Number.parseFloat(hit.height) || 0,
            indicatorVisible: indicatorRect.width > 0 && indicatorRect.height > 0,
            deltaY: Math.abs(iconCenterY - firstLineCenterY),
            gap: textRect.left - indicatorRect.right,
        };
    });
}

function assertAgreementLabelAlignment(metrics, labelName) {
    assert(metrics && metrics.ok, `${labelName}: ${(metrics && metrics.reason) || '结构不完整'}`);
    assert(metrics.hitWidth >= 44 && metrics.hitHeight >= 44, `${labelName} indicator 触控区不足 44px: ${metrics.hitWidth}x${metrics.hitHeight}`);
    assert(metrics.indicatorVisible, `${labelName} 缺少可见 indicator`);
    assert(metrics.deltaY <= 4, `${labelName} indicator 与首行文字垂直未对齐: Δ${metrics.deltaY.toFixed(1)}px`);
    assert(metrics.gap >= 4 && metrics.gap <= 10, `${labelName} indicator 与文字间距异常: ${metrics.gap.toFixed(1)}px`);
}

// 标准 weui-check 列表结构是 label 包裹 input → 回退 ancestor。
async function clickViaLabel(locator) {
    if ((await locator.getAttribute('type')) === 'hidden') return;
    const sibling = locator.locator('xpath=following-sibling::label[1]');
    if (await sibling.count()) {
        await sibling.click();
        return;
    }
    await locator.locator('xpath=ancestor::label[1]').click();
}

// Prove a physical click reaches the textarea and places the caret at the
// rendered text end. The coordinate follows the control geometry and font,
// so this catches parent-label hit interception without viewport constants.
async function assertTextareaCaretAtTextEnd(p, selector) {
    const value = 'ABCDEFGHIJ';
    const locator = p.locator(selector);
    assert((await locator.count()) === 1, `${selector} textarea 缺失或重复`);
    await locator.scrollIntoViewIfNeeded();

    const probe = await locator.evaluate((textarea, text) => {
        textarea.value = text;
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
        textarea.setSelectionRange(0, 0);
        textarea.blur();

        const style = getComputedStyle(textarea);
        const rect = textarea.getBoundingClientRect();
        const context = document.createElement('canvas').getContext('2d');
        const px = (value) => Number.parseFloat(value) || 0;
        if (!context) throw new Error('Canvas 2D context unavailable');
        context.font = style.font || `${style.fontSize} ${style.fontFamily}`;

        const textWidth = context.measureText(text).width;
        const lineHeight = Number.parseFloat(style.lineHeight) || px(style.fontSize) * 1.2;
        const x = Math.min(
            rect.right - px(style.borderRightWidth) - 2,
            rect.left + px(style.borderLeftWidth) + px(style.paddingLeft) + textWidth + 3
        );
        const y = Math.min(
            rect.bottom - px(style.borderBottomWidth) - 2,
            rect.top + px(style.borderTopWidth) + px(style.paddingTop) + lineHeight / 2
        );
        const hit = document.elementFromPoint(x, y);

        return {
            x,
            y,
            pointerEvents: style.pointerEvents,
            hitIsTextarea: hit === textarea,
            hit: hit ? `${hit.tagName.toLowerCase()}${hit.id ? '#' + hit.id : ''}` : 'null',
        };
    }, value);

    await p.mouse.click(probe.x, probe.y);
    const result = await locator.evaluate((textarea) => ({
        active: document.activeElement === textarea,
        selectionStart: textarea.selectionStart,
        selectionEnd: textarea.selectionEnd,
    }));
    const evidence = `pointer=${probe.pointerEvents} hit=${probe.hit} caret=${result.selectionStart}:${result.selectionEnd}`;

    assert(result.active, `${selector} 点击后未获得焦点；${evidence}`);
    assert(result.selectionStart === value.length && result.selectionEnd === value.length, `${selector} 点击未按落点放置光标；${evidence}`);
    assert(probe.hitIsTextarea, `${selector} elementFromPoint 未命中 textarea；${evidence}`);
    assert(probe.pointerEvents === 'auto', `${selector} pointer-events 非 auto；${evidence}`);
    return evidence;
}

function attachCapture(
    p,
    consoleErrors,
    badResponses,
    host,
    pageErrors,
    isExpectedFailureResponse,
    failedRequests,
    isExpectedConsoleFailure,
    expectedFailures
) {
    const sameHost = host || BASE_HOST;
    const runtimeErrors = pageErrors || consoleErrors;
    const resourceFailures = failedRequests || [];
    const allowedFailures = expectedFailures || [];
    p.on('console', (m) => {
        if (m.type() !== 'error') return;
        const loc = (m.location() && m.location().url) || '';
        const txt = m.text() || '';
        // 过滤外部地图/字体/favicon/生产域图片噪声，仅留同源/脚本真实错误。
        if (/map\.qq\.com|tencent|favicon|gstatic|googleapis|weixunchong\.com/i.test(loc + txt)) return;
        if (/\/track\.php/.test(txt + loc) && /\b429\b|Too Many Requests/i.test(txt)) return;
        if (typeof isExpectedConsoleFailure === 'function' && isExpectedConsoleFailure(m)) return;
        consoleErrors.push(txt.slice(0, 200) + (loc ? ' @' + loc : ''));
    });
    p.on('pageerror', (e) => runtimeErrors.push((e.message || '').slice(0, 200)));
    p.on('requestfailed', (request) => {
        try {
            const url = new URL(request.url());
            if (url.host === sameHost && !/\/favicon|\/track\.php/.test(url.pathname)) {
                resourceFailures.push(`${request.failure()?.errorText || 'request failed'} ${url.pathname}`);
            }
        } catch (_) {
            /* ignore */
        }
    });
    p.on('response', (r) => {
        try {
            const u = new URL(r.url());
            const expectedFailure = typeof isExpectedFailureResponse === 'function'
                ? isExpectedFailureResponse(r, u)
                : null;
            const isExpected = expectedFailure !== null && expectedFailure !== false;
            if (u.host === sameHost && r.status() >= 400 && !isExpected && !/\/favicon|\/track\.php/.test(u.pathname)) {
                badResponses.push(`${r.status()} ${u.pathname}`);
            }
            if (isExpected) {
                allowedFailures.push({
                    kind: 'response',
                    status: r.status(),
                    url: u.href,
                    request: r.request().isNavigationRequest() ? 'navigation' : 'resource',
                });
            }
        } catch (_) {
            /* ignore */
        }
    });
}

/** 在隔离 context（或传入 ctx）内打开一页，捕获 console/404；assertFn 内用 step() 记录断言。opts.base 可指向其它 dev server（如登录页专用 server）。 */
async function page(browser, label, navPath, assertFn, opts) {
    // IX_ONLY=home 只跑 label 匹配的页段（逐页整改快速迭代用；全量验收不设该变量）
    if (process.env.IX_ONLY && !new RegExp(process.env.IX_ONLY).test(label)) {
        return;
    }
    opts = opts || {};
    const baseUrl = opts.base || BASE;
    const ctx = opts.ctx || (await browser.newContext({ userAgent: opts.ua || DESKTOP_UA, viewport: { width: 1280, height: 900 } }));
    const ownCtx = !opts.ctx;
    const p = await ctx.newPage();
    const consoleErrors = [];
    const badResponses = [];
    attachCapture(p, consoleErrors, badResponses, new URL(baseUrl).host);

    async function step(name, fn) {
        try {
            const note = (await fn()) || '';
            rec(`${label} · ${name}`, true, note);
        } catch (e) {
            rec(`${label} · ${name}`, false, e.message);
        }
    }

    try {
        const resp = await p.goto(`${baseUrl}${navPath}`, { waitUntil: 'load', timeout: 20000 });
        rec(`${label} · 抵达`, true, `${resp ? resp.status() : '?'} final=${p.url().replace(baseUrl, '')}`);
        await assertFn(p, step);
    } catch (e) {
        rec(`${label} · 抵达/执行`, false, e.message);
    }

    rec(`${label} · 0 console error`, consoleErrors.length === 0, consoleErrors.join(' | '));
    rec(`${label} · 无同源 4xx/5xx`, badResponses.length === 0, badResponses.join(' | '));

    await p.close();
    if (ownCtx) await ctx.close();
}

function summarize() {
    console.log('\n=== 全前台交互点测汇总 ===');
    console.log(`总计 ${results.length}，失败 ${failed}`);
    if (failed > 0) {
        console.log('\n失败项：');
        results.filter((r) => !r.ok).forEach((r) => console.log(`  ✗ ${r.name} — ${r.note}`));
    }
    process.exit(failed > 0 ? 1 : 0);
}

function hasFailures() {
    return failed > 0;
}

module.exports = {
    ROOT,
    BASE,
    BASE_HOST,
    DESKTOP_UA,
    WECHAT_UA,
    seedFixtures,
    assertCanonicalCheckoutUrl,
    resumeOwnedCheckout,
    rec,
    assert,
    clickViaLabel,
    evaluateAgreementLabelAlignment,
    assertAgreementLabelAlignment,
    assertTextareaCaretAtTextEnd,
    attachCapture,
    page,
    hasFailures,
    summarize,
};
