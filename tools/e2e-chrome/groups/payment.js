/**
 * 交互点测 · 支付组（checkout / buy-success ×2）。超时续付在 payment-recovery.js。
 * Q-01 拆分自 interaction-points.js，断言语义与拆分前一致。
 */
'use strict';

const fs = require('fs');
const path = require('path');
const assertClaimTokenFaults = require('../lib/claim-token-faults');
const assertVoucherPolling = require('../lib/voucher-polling');
const visualStateEvidence = require('../lib/visual-state-evidence');

async function register(ctx) {
    const { browser, BASE, FX, harness } = ctx;
    const { page, rec, assert, clickViaLabel, attachCapture, resumeOwnedCheckout, DESKTOP_UA } = harness;

    // ── checkout + buy/success（共享 payCtx，需会话 OPENID）──
    const payCtx = await browser.newContext({
        userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1',
        viewport: { width: 375, height: 812 },
    });
    const pendingCheckout = await resumeOwnedCheckout(payCtx, FX.pendingPayOrder, { base: BASE, method: 'select' });
    await page(browser, 'checkout', pendingCheckout.path, async (p, step) => {
        assert(/\/payment\/checkout/.test(p.url()), `未进入收银台: ${p.url()}`);
        await step('收银台表单渲染', async () => {
            assert((await p.locator('#paymentSelectForm').count()) >= 1 && (await p.locator('#xcPayConfirm').count()) >= 1, '缺表单/按钮');
            assert((await p.locator('h1').count()) === 1, 'checkout h1 不唯一');
            assert((await p.locator('.checkout-back').count()) === 1, '缺稳定返回路径');
            const metrics = await p.evaluate(() => ({
                overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                back: document.querySelector('.checkout-back').getBoundingClientRect(),
                amount: (document.querySelector('.checkout-amount') || {}).textContent || '',
                subject: (document.querySelector('.checkout-summary__subject') || {}).textContent || '',
            }));
            assert(metrics.overflow <= 0, `横向溢出 ${metrics.overflow}px`);
            assert(metrics.back.width >= 44 && metrics.back.height >= 44, `返回热区不足 ${metrics.back.width}x${metrics.back.height}`);
            assert(metrics.amount.trim() !== '' && metrics.subject.trim() !== '', '首屏金额或付款对象缺失');
            return 'ok';
        });
        const methodCount = await p.locator('input[name="pay_method"]').count();
        if (methodCount >= 2) {
            await step('支付方式单选互斥', async () => {
                const radios = p.locator('input[name="pay_method"]');
                await clickViaLabel(radios.nth(0));
                const firstLabel = await p.textContent('#xcPayConfirm');
                await clickViaLabel(radios.nth(1));
                const secondLabel = await p.textContent('#xcPayConfirm');
                assert(!(await radios.nth(0).isChecked()) && (await radios.nth(1).isChecked()), '互斥失败');
                assert(/立即支付\s+¥\d/.test(firstLabel || ''), `首渠道 CTA 缺文案/金额: ${firstLabel}`);
                assert(/立即支付\s+¥\d/.test(secondLabel || '') && firstLabel === secondLabel, `切换后 CTA 文案应保持统一: ${firstLabel}→${secondLabel}`);
                return `methods=${methodCount}; ${firstLabel}→${secondLabel}`;
            });
        } else {
            rec('checkout · 支付方式单选互斥', true, `跳过（methods=${methodCount}）`);
        }
        await step('支付倒计时在走动', async () => {
            const t1 = await p.textContent('#checkoutCountdown');
            // 等倒计时文本变化（事件驱动，替代固定 2.1s）
            await p.waitForFunction((prev) => {
                const el = document.getElementById('checkoutCountdown');
                return !!el && el.textContent !== prev;
            }, t1, { timeout: 5000 });
            return `${t1}→走动`;
        });
        await step('支付网关不预置二次确认半屏', async () => {
            assert((await p.locator('#checkoutGatewayMask,.weui-half-screen-dialog').count()) === 0, '仍存在支付网关半屏');
            return 'no gateway sheet';
        });
        await step('键盘焦点与减少动态效果', async () => {
            await p.emulateMedia({ reducedMotion: 'reduce' });
            await p.locator('.checkout-back').focus();
            const backFocus = await p.locator('.checkout-back').evaluate((el) => ({
                active: document.activeElement === el,
                outlineWidth: getComputedStyle(el).outlineWidth,
            }));
            const reducedMotion = await p.evaluate(() => ({
                matches: matchMedia('(prefers-reduced-motion: reduce)').matches,
                scrollBehavior: getComputedStyle(document.documentElement).scrollBehavior,
            }));
            assert(backFocus.active && parseFloat(backFocus.outlineWidth) >= 2, `返回路径焦点不可见: ${JSON.stringify(backFocus)}`);
            assert(reducedMotion.matches && reducedMotion.scrollBehavior !== 'smooth', `减少动态效果未生效: ${JSON.stringify(reducedMotion)}`);
            return 'focus-visible; reduced-motion';
        });
        await step('主 CTA 键盘焦点可见', async () => {
            await p.locator('#xcPayConfirm').focus();
            const focus = await p.locator('#xcPayConfirm').evaluate((el) => ({
                active: document.activeElement === el,
                outlineWidth: getComputedStyle(el).outlineWidth,
            }));
            assert(focus.active && parseFloat(focus.outlineWidth) >= 3, `主 CTA 焦点不可见: ${JSON.stringify(focus)}`);
            return `${focus.outlineWidth} outline`;
        });
        const evidenceDir = process.env.WXC_CHECKOUT_EVIDENCE_DIR || '';
        if (evidenceDir) {
            fs.mkdirSync(evidenceDir, { recursive: true });
            for (const viewport of [[320, 568], [320, 752], [375, 667], [375, 812], [390, 844], [430, 932], [520, 812], [1024, 768], [1280, 900]]) {
                const [width, height] = viewport;
                await p.setViewportSize({ width, height });
                await p.evaluate(() => window.scrollTo(0, 0));
                const layout = await p.evaluate(() => ({
                    overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                    h1: document.querySelectorAll('h1').length,
                }));
                assert(layout.overflow <= 0 && layout.h1 === 1, `${width}x${height} 响应式失败: ${JSON.stringify(layout)}`);
                await p.screenshot({ path: path.join(evidenceDir, `checkout-${width}x${height}.png`) });
            }
            await p.setViewportSize({ width: 320, height: 752 });
            await p.evaluate(() => window.scrollTo(0, 0));
            await p.addStyleTag({ content: '.checkout-page h1,.checkout-page p,.checkout-page a,.checkout-page button,.checkout-page output,.checkout-page strong{font-size:200%!important}.checkout-page span:not(.checkout-method__label):not(.checkout-method__meta):not(.checkout-method__icon):not(.checkout-method__check){font-size:200%!important}.checkout-method__label{font-size:24px!important;white-space:nowrap!important}.checkout-method__body,.checkout-method__meta{overflow-wrap:anywhere}.checkout-section-heading{flex-wrap:wrap}' });
            const zoomLayout = await p.evaluate(() => {
                window.scrollTo(0, 0);
                const topbar = document.querySelector('.checkout-topbar').getBoundingClientRect();
                const summary = document.querySelector('.checkout-summary').getBoundingClientRect();
                const subject = document.querySelector('.checkout-summary__subject').getBoundingClientRect();
                window.scrollTo(0, document.documentElement.scrollHeight);
                const dock = document.querySelector('.checkout-dock').getBoundingClientRect();
                const lastMethod = Array.from(document.querySelectorAll('.checkout-method')).pop().getBoundingClientRect();
                return {
                    overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                    bottomGap: dock.top - lastMethod.bottom,
                    maxScroll: document.documentElement.scrollHeight - document.documentElement.clientHeight,
                    scrollY: window.scrollY,
                    topbarBottom: topbar.bottom,
                    summaryTop: summary.top,
                    subjectWidth: subject.width,
                };
            });
            assert(zoomLayout.overflow <= 0, `200% 文字缩放横向溢出 ${zoomLayout.overflow}px`);
            assert(zoomLayout.summaryTop >= zoomLayout.topbarBottom, `200% 文字缩放顶部内容重叠: ${JSON.stringify(zoomLayout)}`);
            assert(zoomLayout.subjectWidth > 0, `200% 文字缩放服务对象不可见: ${JSON.stringify(zoomLayout)}`);
            assert(zoomLayout.scrollY >= zoomLayout.maxScroll - 1, `200% 文字缩放未滚动到底: ${JSON.stringify(zoomLayout)}`);
            assert(zoomLayout.bottomGap >= 16, `200% 文字缩放支付方式距固定底栏不足: ${zoomLayout.bottomGap}px`);
            await p.screenshot({ path: path.join(evidenceDir, 'checkout-320x752-text-200.png') });
            const details = p.locator('.checkout-order-more');
            if ((await details.count()) > 0) {
                await details.locator('summary').click();
                await p.waitForTimeout(500);
                const gap = await p.evaluate(() => {
                    const more = document.querySelector('.checkout-order-more').getBoundingClientRect();
                    const dock = document.querySelector('.checkout-dock').getBoundingClientRect();
                    return dock.top - more.bottom;
                });
                assert(gap >= 16, `详情末项距固定底栏仅 ${gap}px`);
                await p.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
                await p.waitForTimeout(50);
                const evidenceGap = await p.evaluate(() => {
                    const more = document.querySelector('.checkout-order-more');
                    const dock = document.querySelector('.checkout-dock');
                    return dock.getBoundingClientRect().top - more.getBoundingClientRect().bottom;
                });
                assert(evidenceGap >= 16, `截图态详情末项距固定底栏仅 ${evidenceGap}px`);
                await p.screenshot({ path: path.join(evidenceDir, 'checkout-320x752-details-open.png') });
            } else {
                rec('checkout · 详情展开与底栏间距', true, '跳过（fixture 无其他信息）');
            }
        }
        await step('订单详情展开态视觉证据', async () => {
            await p.setViewportSize({ width: 390, height: 844 });
            await p.goto(`${BASE}${pendingCheckout.path}`, { waitUntil: 'load' });
            const details = p.locator('.checkout-order-more');
            assert((await details.count()) === 1, 'fixture 收银台缺订单详情折叠区');
            if (!(await details.evaluate((node) => node.open))) {
                await details.locator('summary').click();
            }
            assert(await details.evaluate((node) => node.open), '订单详情未展开');
            return visualStateEvidence.capture(p, 'P03', 'details-open', 'disclosure');
        });
        await step('返回修改进入可编辑首页并恢复同 tab 草稿', async () => {
            const checkoutUrl = p.url();
            const checkoutId = new URL(checkoutUrl).searchParams.get('checkout_id') || '';
            const draftName = '恢复链测试';
            const draftPhoto = '/app/assets/img/logo.png';
            assert(checkoutId !== '', `收银台 URL 缺 checkout proof: ${checkoutUrl}`);
            await p.goto(`${BASE}/app/`, { waitUntil: 'load' });
            const draftScope = await p.evaluate(() => (window.__APP_DATA__ || {}).draftScope || '');
            assert(draftScope !== '', '首页未下发身份绑定的 draft_scope');
            await p.goto(checkoutUrl, { waitUntil: 'load' });
            await p.evaluate(({ petName, scope }) => {
                sessionStorage.setItem('wxc_home_form', JSON.stringify({
                    draft_scope: scope,
                    pet_name: petName,
                    species: 'CAT',
                    plan_type: 'standard',
                    pay_photos: ['/app/assets/img/logo.png'],
                }));
            }, { petName: draftName, scope: draftScope });

            for (const selector of ['.checkout-back']) {
                assert((await p.locator(selector).getAttribute('href')) === '/app/', `${selector} 未指向可编辑首页`);
                assert((await p.locator(selector).getAttribute('referrerpolicy')) === 'no-referrer', `${selector} 可能泄漏 checkout proof`);
            }
            const navigationRequest = p.waitForRequest((request) => {
                const target = new URL(request.url());
                return request.isNavigationRequest() && target.pathname === '/app/';
            });
            await p.locator('.checkout-back').click();
            const request = await navigationRequest;
            await p.waitForLoadState('load');
            const target = new URL(p.url());
            const referer = request.headers().referer || '';
            assert(request.method() === 'GET' && target.pathname === '/app/' && target.search === '', `返回修改落点错误: ${p.url()}`);
            assert(!referer.includes('checkout_id'), `返回修改 Referer 泄漏 checkout proof: ${referer}`);
            assert((await p.locator('[name="pet_name"]').inputValue()) === draftName, '返回修改未恢复首页草稿');
            assert((await p.locator('input[name="pay_photos[]"]').first().inputValue()) === draftPhoto, '返回修改未恢复首页照片');
            await p.goto(checkoutUrl, { waitUntil: 'load' });
            assert(new URL(p.url()).searchParams.get('checkout_id') === checkoutId, '返回修改不应消费 checkout proof');
            assert((await p.locator('#paymentSelectForm').count()) === 1, '返回修改后原 checkout 不可继续支付');
            return 'back + hidden edit link -> /app/; draft restored';
        });
    }, { ctx: payCtx });

    await page(browser, 'buy-success-processing', `/app/buy/success?checkout_id=${encodeURIComponent(pendingCheckout.checkoutId)}`, async (p, step) => {
        await step('渲染处理中成功页（非 302 回订单）', async () => {
            assert(/\/buy\/success/.test(p.url()), `被重定向: ${p.url()}`);
            assert((await p.locator('#successHeroTitle:has-text("凭证正在生成")').count()) === 1, '缺处理中标题');
            assert((await p.locator(`#orderNo, .flow-preview-value:has-text("${FX.pendingPayOrder}")`).count()) >= 1, '订单号未展示');
            await visualStateEvidence.capture(p, 'P04', 'processing', 'loading');
            return 'ok';
        });
        await step('只保留一个主操作', async () => {
            const actions = p.locator('#successPrimaryAction.weui-btn_primary');
            assert((await actions.count()) === 1, '主操作数量不是 1');
            assert((await actions.getAttribute('href')) === `/app/buy/success?checkout_id=${encodeURIComponent(pendingCheckout.checkoutId)}`, '处理中主操作应刷新 proof 保护的结果页');
            assert(((await actions.textContent()) || '').includes('刷新'), '处理中主操作须明确为刷新');
            const exit = p.locator('#successExitAction.weui-btn_default');
            assert((await exit.count()) === 1, '缺独立退出操作');
            assert((await exit.getAttribute('href')) === '/app/', '退出操作未返回首页');
            return 'one primary action + explicit exit';
        });
        await step('交付轮询钩子 + claim-status 三态端点（proof 会话内 pending）', async () => {
            assert((await p.locator('[data-poll-endpoint="/app/buy/claim-status"]').count()) === 1, '缺轮询钩子');
            assert((await p.locator('#deliveryStatus[aria-live="polite"]').count()) === 1, '缺状态播报元素');
            const payload = await p.evaluate(async (checkoutId) => {
                const res = await fetch('/app/buy/claim-status?checkout_id=' + encodeURIComponent(checkoutId), { credentials: 'same-origin' });
                return { status: res.status, body: await res.json() };
            }, pendingCheckout.checkoutId);
            assert(payload.status === 200 && payload.body.success === true, `端点异常: ${JSON.stringify(payload)}`);
            assert(payload.body.state === 'pending', `未支付订单应 pending，实际 ${payload.body.state}`);
            return `state=${payload.body.state}`;
        });
        await step('网络连续失败保留订单并提供刷新恢复', async () => {
            await p.evaluate(() => { window.fetch = () => Promise.reject(new Error('controlled network failure')); });
            await p.waitForFunction(() => document.getElementById('successHeroTitle').textContent === '暂时无法刷新进度', null, { timeout: 15000 });
            assert(((await p.textContent('#successHeroDesc')) || '').includes('请勿重复付款'), '网络失败缺防重复付款提醒');
            assert((await p.locator('#successPrimaryAction').getAttribute('href')) === p.url(), '恢复入口须刷新当前受保护结果页');
            assert(((await p.textContent('#deliveryStatus')) || '').includes('已停止自动刷新。网络恢复后，请刷新本页。'), '连续失败未停止轮询');
            await visualStateEvidence.capture(p, 'P04', 'network-error', 'error-recovery');
            return 'three failures → manual refresh';
        });
        await step('挂起时仅查一次，暂停后可手动刷新，就绪后只刷新一次', async () => {
            const isolated = await browser.newContext({ viewport: p.viewportSize() });
            try {
                const checkout = await resumeOwnedCheckout(isolated, FX.pendingPayOrder, { base: BASE, method: 'select' });
                const resultUrl = `${BASE}/app/buy/success?checkout_id=${encodeURIComponent(checkout.checkoutId)}`;
                return await assertVoucherPolling(await isolated.newPage(), resultUrl, assert);
            } finally {
                await isolated.close();
            }
        });
    }, { ctx: payCtx });

    await resumeOwnedCheckout(payCtx, FX.anonOrder, { base: BASE, method: 'select' });
    await page(browser, 'buy-success-anon', `/app/buy/success?order_number=${FX.anonOrder}`, async (p, step) => {
        await step('渲染匿名领取页（QR + 凭证码）', async () => {
            assert(/\/buy\/success/.test(p.url()), `被重定向: ${p.url()}`);
            assert((await p.locator('#qrcode').count()) >= 1 && (await p.locator('#voucherCode').count()) >= 1, '缺 QR/凭证码');
            return 'ok';
        });
        await step('绑定链接激活唯一主操作', async () => {
            const action = p.locator('#successPrimaryAction.weui-btn_primary');
            assert((await action.count()) === 1, '主操作数量不是 1');
            await p.waitForFunction(() => {
                const node = document.getElementById('successPrimaryAction');
                return !!node && node.getAttribute('aria-disabled') !== 'true' && /\/app\/voucher\/claim\?/.test(node.getAttribute('href') || '');
            }, undefined, { timeout: 3000 });
            const exit = p.locator('#successExitAction.weui-btn_default');
            assert((await exit.count()) === 1, '缺独立退出操作');
            assert((await exit.getAttribute('href')) === '/app/', '退出操作未返回首页');
            await visualStateEvidence.capture(p, 'P04', 'anonymous-success', 'success');
            return 'claim action ready + explicit exit';
        });
        await step('320x568 首屏完整显示主操作', async () => {
            await p.setViewportSize({ width: 320, height: 568 });
            await p.evaluate(() => window.scrollTo(0, 0));
            const metrics = await p.locator('#successPrimaryAction').evaluate((el) => {
                const rect = el.getBoundingClientRect();
                return { top: rect.top, bottom: rect.bottom, height: rect.height, viewport: window.innerHeight };
            });
            assert(metrics.top >= 0 && metrics.bottom <= metrics.viewport && metrics.height >= 44, `主操作未完整进入首屏: ${JSON.stringify(metrics)}`);
            return JSON.stringify(metrics);
        });
        await step('领取入口区分业务拒绝与网络失败并选择可用恢复入口', async () => {
            return assertClaimTokenFaults(p, assert);
        });
    }, { ctx: payCtx });
    await page(browser, 'buy-success-managed-terminal', `/app/buy/success?checkout_id=${(await resumeOwnedCheckout(payCtx, FX.managedClosedOrder, { base: BASE, method: 'select' })).checkoutId}`, async (p, step) => {
        await step('closed 状态明确付款已确认且交付关闭', async () => {
            const body = (await p.textContent('body')) || '';
            assert(body.includes('付款成功') && body.includes('付款已确认，素材交付已关闭'), 'closed 成功页遗漏付款确认或关闭说明');
            assert(await p.locator('[data-poll-endpoint]').count() === 0, '现行素材页不应查询历史凭证');
            const href = (await p.locator('#successPrimaryAction').getAttribute('href')) || '';
            assert(
                /^\/app\/order\?n=[A-Za-z0-9]+$/.test(href)
                    || /^\/app\/orders\?status=in_use$/.test(href)
                    || /^\/app\/user\/materials\?claim_recovery=[a-f0-9]{32}$/.test(href),
                `closed 主入口不符现行契约: ${href}`
            );
            return 'confirmed + private workspace';
        });
    }, { ctx: payCtx });

    await page(browser, 'buy-success-managed-recovered', `/app/buy/success?checkout_id=${(await resumeOwnedCheckout(payCtx, FX.managedRecoveredOrder, { base: BASE, method: 'select' })).checkoutId}`, async (p, step) => {
        await step('recovered 状态明确付款已确认且停止公开', async () => {
            const body = (await p.textContent('body')) || '';
            assert(body.includes('付款成功') && body.includes('付款已确认，寻宠已找回，公开联系人已停止展示'), 'recovered 成功页遗漏付款确认或找回说明');
            const href = (await p.locator('#successPrimaryAction').getAttribute('href')) || '';
            assert(
                /^\/app\/order\?n=[A-Za-z0-9]+$/.test(href)
                    || /^\/app\/orders\?status=in_use$/.test(href)
                    || /^\/app\/user\/materials\?claim_recovery=[a-f0-9]{32}$/.test(href),
                `recovered 主入口不符现行契约: ${href}`
            );
            return 'confirmed + public stopped';
        });
    }, { ctx: payCtx });

    await payCtx.close();

    // ── legacy terminal failure → 同 session 恢复说明；新 session 拒绝 ──
    if (!process.env.IX_ONLY || new RegExp(process.env.IX_ONLY).test('legacy-failure-recovery')) {
        const recoveryCtx = await browser.newContext({ userAgent: DESKTOP_UA, viewport: { width: 390, height: 844 } });
        try {
            const failedCheckout = await resumeOwnedCheckout(recoveryCtx, FX.legacyFailureOrder, { base: BASE, method: 'select' });
            const p = await recoveryCtx.newPage();
            await p.goto(`${BASE}${failedCheckout.path}`, { waitUntil: 'load', timeout: 20000 });
            const recovery = await p.evaluate(async (checkoutId) => {
                const response = await fetch('/app/buy/claim-status?checkout_id=' + encodeURIComponent(checkoutId), {
                    credentials: 'same-origin',
                });
                return { status: response.status, payload: await response.json() };
            }, failedCheckout.checkoutId);
            assert(recovery.status === 200 && recovery.payload.success === true && recovery.payload.state === 'failed', `失败状态异常: ${JSON.stringify(recovery)}`);
            assert(/^\/app\/buy\/payment-recovery\?recovery_id=[a-f0-9]{32}$/.test(recovery.payload.recoveryUrl || ''), `恢复 URL 不安全: ${recovery.payload.recoveryUrl}`);

            await p.goto(`${BASE}${recovery.payload.recoveryUrl}`, { waitUntil: 'load', timeout: 20000 });
            const recoveryPage = await p.evaluate(() => ({
                order: (document.getElementById('recoveryOrderNumber') || {}).textContent || '',
                copy: document.querySelector('[data-copy-target="#recoveryOrderNumber"]') !== null,
                noindex: document.querySelector('meta[name="robots"]')?.getAttribute('content') || '',
                blocked: document.body.textContent || '',
            }));
            assert(recoveryPage.order === FX.legacyFailureOrder && recoveryPage.copy && recoveryPage.noindex === 'noindex,nofollow', `恢复页不完整: ${JSON.stringify(recoveryPage)}`);
            assert(!/13800138007|WX_E2E_LEGACY_FAILED_001|legacy_failure|E2E terminal failure|alipay/.test(recoveryPage.blocked), '恢复页泄露支付或回调私密数据');
            await p.goto(`${BASE}/app/`, { waitUntil: 'load', timeout: 20000 });
            await p.goto(`${BASE}${recovery.payload.recoveryUrl}`, { waitUntil: 'load', timeout: 20000 });
            assert((await p.locator('#recoveryOrderNumber').textContent()) === FX.legacyFailureOrder, '离页后未能同 session 恢复');

            const outsider = await browser.newContext({ userAgent: DESKTOP_UA, viewport: { width: 390, height: 844 } });
            const outsiderPage = await outsider.newPage();
            const blocked = await outsiderPage.goto(`${BASE}${recovery.payload.recoveryUrl}`, { waitUntil: 'load', timeout: 20000 });
            assert(blocked && blocked.status() === 403, `跨 session recovery 未拒绝: ${blocked ? blocked.status() : '?'}`);
            assert(!(await outsiderPage.content()).includes(FX.legacyFailureOrder), '跨 session 错误页泄露订单号');
            await outsider.close();
            await p.close();
            rec('legacy-failure-recovery · 失败页同会话恢复、复制与跨会话拒绝', true, 'session-bound recovery');
        } catch (e) {
            rec('legacy-failure-recovery · 失败页同会话恢复、复制与跨会话拒绝', false, e.message);
        }
        await recoveryCtx.close();
    }

    // Provider handoff 可能创建支付意图并触发真实渠道；interaction 证据严格止于付款前 UI。
    // provider payload 与降级语义由 PaymentGatewayBuildContractTest、PaymentIntentRecordTest、CheckoutHandoffTest 覆盖。
}

module.exports = { register };
