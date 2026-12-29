/**
 * 交互点测 · 支付确认、提交防重复、超时续付。
 */
'use strict';

const visualStateEvidence = require('../lib/visual-state-evidence');

async function register(ctx) {
    if (process.env.IX_ONLY && !new RegExp(process.env.IX_ONLY).test('checkout-restart-pending|checkout-submit-pending|buy-success-network|checkout-timeout')) return;

    const { browser, BASE, FX, harness } = ctx;
    const { rec, attachCapture, resumeOwnedCheckout, DESKTOP_UA } = harness;
    let submitContext = null;
    let confirmationContext = null;
    const consoleErrors = [];
    const badResponses = [];
    async function checkPendingSubmit() {
        submitContext = await browser.newContext({ userAgent: DESKTOP_UA, viewport: { width: 1280, height: 900 } });
        const submitCheckout = await resumeOwnedCheckout(submitContext, FX.pendingPayOrder, { base: BASE, method: 'select' });
        const submitPending = await submitContext.newPage();
        await submitPending.clock.install();
        attachCapture(submitPending, consoleErrors, badResponses);
        await submitPending.goto(`${BASE}${submitCheckout.path}`, { waitUntil: 'load', timeout: 20000 });
        await submitPending.evaluate(() => {
            document.getElementById('paymentSelectForm').addEventListener('submit', (event) => event.preventDefault(), true);
        });
        await submitPending.click('#xcPayConfirm');
        await submitPending.clock.runFor(15100);
        const submitPendingState = await submitPending.evaluate(() => ({
            disabled: document.getElementById('xcPayConfirm').disabled,
            text: document.getElementById('xcPayConfirm').textContent || '',
            tip: document.getElementById('paymentSelectFallbackTip').textContent || '',
        }));
        rec(
            'checkout-submit-pending · 首个 POST 未决时不开放重复提交',
            submitPendingState.disabled && /正在打开/.test(submitPendingState.text) && submitPendingState.tip === '',
            JSON.stringify(submitPendingState)
        );
        await visualStateEvidence.capture(submitPending, 'P03', 'submit-pending', 'loading');
        await submitPending.close();
        await submitContext.close();
        submitContext = null;
    }

    try {
        if (!process.env.IX_ONLY || new RegExp(process.env.IX_ONLY).test('checkout-submit-pending')) {
            await checkPendingSubmit();
        }
        confirmationContext = await browser.newContext({ userAgent: DESKTOP_UA, viewport: { width: 1280, height: 900 } });
        const checkout = await resumeOwnedCheckout(confirmationContext, FX.pendingPayOrder, { base: BASE, method: 'select' });
        const p = await confirmationContext.newPage();
        attachCapture(p, consoleErrors, badResponses);
        await p.goto(`${BASE}${checkout.path}`, { waitUntil: 'load', timeout: 20000 });
        // 与 payment-checkout.js openTimeoutPopup 对齐：去掉 hidden/inert，再标可见。
        await p.evaluate(() => {
            const popup = document.getElementById('checkoutTimeoutPopup');
            popup.hidden = false;
            popup.inert = false;
            popup.setAttribute('aria-hidden', 'false');
            popup.classList.add('weui-popup__container--visible');
            const page = document.querySelector('.checkout-page');
            if (page) page.inert = true;
            document.getElementById('checkoutRestartButton').focus();
        });
        await p.locator('#checkoutTimeoutPopup').waitFor({ state: 'visible', timeout: 5000 });
        await visualStateEvidence.capture(p, 'P03', 'restart-uncertain', 'error-recovery');
        // 续付可能 303 回同一 checkout_id；监听 restart 请求（含跟随前的 3xx），再等 load。
        await Promise.all([
            p.waitForResponse((res) => /\/app\/payment\/checkout\/restart(?:\?|$)/.test(new URL(res.url()).pathname), { timeout: 15000 }),
            p.click('#checkoutRestartButton', { force: true }),
        ]);
        await p.waitForLoadState('load');
        const pendingState = await p.evaluate(() => {
            const countdown = document.getElementById('checkoutCountdown');
            return {
                pathname: window.location.pathname,
                hasCheckoutId: new URL(window.location.href).searchParams.has('checkout_id'),
                remaining: parseInt(countdown && countdown.getAttribute('data-remaining-seconds') || '0', 10),
                restartCount: document.querySelectorAll('#checkoutRestartButton').length,
            };
        });
        rec(
            'checkout-restart-pending · 超时弹层重新打开收银台延长窗口并留在收银台',
            pendingState.pathname === '/app/payment/checkout'
                && pendingState.hasCheckoutId
                && pendingState.remaining >= 290
                && pendingState.restartCount === 1,
            JSON.stringify(pendingState)
        );

        await p.close();
        await confirmationContext.close();
        confirmationContext = null;

        const providerContext = await browser.newContext({ userAgent: DESKTOP_UA, viewport: { width: 1280, height: 900 } });
        const providerPage = await providerContext.newPage();
        try {
            await providerPage.setContent(`
                <p id="wechatGatewayStatus"></p>
                <a id="mwebPayButton" href="https://provider.example/wechat">打开微信支付</a>
                <p id="alipayStatus"></p>
                <button id="submitAlipayForm" type="button">打开支付宝支付</button>
                <div id="alipayFormContainer"><form id="alipayProviderForm"></form></div>
                <script>
                    window.WXCCheckoutReturn = {
                        wasAwaitingOnLoad: function () { return false; },
                        markAwaiting: function () { window.__markedAwaiting = true; }
                    };
                    window.WXCGatewayHandoff = { has: function () { return true; } };
                    window.__alipaySubmits = 0;
                    document.getElementById('alipayProviderForm').submit = function () { window.__alipaySubmits += 1; };
                </script>
            `);
            await providerPage.addScriptTag({ path: require.resolve('../../../assets/js/pages/payment-wechat.js') });
            await providerPage.addScriptTag({ path: require.resolve('../../../assets/js/pages/payment-alipay.js') });
            const providerState = await providerPage.evaluate(() => {
                const mweb = document.getElementById('mwebPayButton');
                const alipay = document.getElementById('submitAlipayForm');
                const mwebAllowed = mweb.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
                alipay.click();
                return {
                    mwebAllowed: mwebAllowed,
                    mwebDisabled: mweb.getAttribute('aria-disabled'),
                    alipayDisabled: alipay.disabled,
                    alipaySubmits: window.__alipaySubmits,
                };
            });
            rec(
                'provider-return-pending · H5 与支付宝恢复态不能再次调起付款',
                providerState.mwebAllowed === false
                    && providerState.mwebDisabled === 'true'
                    && providerState.alipayDisabled === true
                    && providerState.alipaySubmits === 0,
                JSON.stringify(providerState)
            );
        } catch (e) {
            rec('provider-return-pending · H5 与支付宝恢复态不能再次调起付款', false, e.message);
        } finally {
            await providerPage.close();
            await providerContext.close();
        }

        rec('checkout-restart-pending · 0 console error', consoleErrors.length === 0, consoleErrors.join(' | '));
        rec('checkout-restart-pending · 无同源 4xx/5xx', badResponses.length === 0, badResponses.join(' | '));
    } catch (e) {
        rec('checkout-restart-pending · 安全确认链路', false, e.message);
    } finally {
        if (submitContext) await submitContext.close();
        if (confirmationContext) await confirmationContext.close();
    }

    if (!process.env.IX_ONLY || new RegExp(process.env.IX_ONLY).test('checkout-timeout')) {
        const tctx = await browser.newContext({ userAgent: DESKTOP_UA, viewport: { width: 1280, height: 900 } });
        const timeoutErrors = [];
        const timeoutBad = [];
        try {
            const timeoutCheckout = await resumeOwnedCheckout(tctx, FX.pendingPayOrder, { base: BASE, method: 'select' });
            const p = await tctx.newPage();
            await p.clock.install();
            attachCapture(p, timeoutErrors, timeoutBad);
            await p.goto(`${BASE}${timeoutCheckout.path}`, { waitUntil: 'load', timeout: 20000 });

            const remainingAttr = await p.locator('#checkoutCountdown').getAttribute('data-remaining-seconds');
            const remainingSecs = parseInt(remainingAttr || '1800', 10) || 1800;
            await p.clock.runFor((remainingSecs + 2) * 1000);
            const popup = p.locator('#checkoutTimeoutPopup');
            await popup.waitFor({ state: 'visible', timeout: 5000 });
            const popupShown = await popup.evaluate(
                (el) => el.getAttribute('aria-hidden') === 'false' && el.classList.contains('weui-popup__container--visible')
            );
            rec('checkout-timeout · 倒计时归零弹出确认弹层', popupShown, '');
            const timeoutCopy = await popup.innerText();
            rec('checkout-timeout · 先查账单再决定是否重开收银台', timeoutCopy.includes('先核对账单') && timeoutCopy.includes('请勿重复付款') && !timeoutCopy.includes('重新支付') && (await p.locator('#checkoutRestartButton').innerText()) === '重新打开收银台', timeoutCopy);
            await p.waitForTimeout(100);
            const timeoutFocus = await p.evaluate(() => ({
                restartFocused: document.activeElement === document.getElementById('checkoutRestartButton'),
                backgroundInert: !!document.querySelector('.checkout-page').inert,
                restartOutlineWidth: getComputedStyle(document.getElementById('checkoutRestartButton')).outlineWidth,
            }));
            rec('checkout-timeout · 焦点进入重新打开收银台按钮且背景 inert', timeoutFocus.restartFocused && timeoutFocus.backgroundInert && parseFloat(timeoutFocus.restartOutlineWidth) >= 3, JSON.stringify(timeoutFocus));
            rec(
                'checkout-timeout · 确认支付按钮转已超时禁用',
                await p.locator('#xcPayConfirm').evaluate((el) => el.disabled && /已超时/.test(el.textContent || '')),
                ''
            );
            rec('checkout-timeout · 提供重新打开收银台入口', (await p.locator('#checkoutRestartButton').count()) === 1, '');

            // 浏览器模拟时钟已快进半小时；重启窗口由服务器实时时钟签发。
            await p.clock.setSystemTime(Date.now());
            await Promise.all([
                p.waitForResponse((res) => /\/app\/payment\/checkout\/restart(?:\?|$)/.test(new URL(res.url()).pathname) && res.status() >= 300 && res.status() < 400, { timeout: 15000 }),
                p.click('#checkoutRestartButton'),
            ]);
            await p.waitForLoadState('load');
            const afterRestart = await p.evaluate(() => {
                const countdown = document.getElementById('checkoutCountdown');
                const popupEl = document.getElementById('checkoutTimeoutPopup');
                const remaining = parseInt(countdown && countdown.getAttribute('data-remaining-seconds') || '0', 10);
                return {
                    pathname: window.location.pathname,
                    remaining,
                    popupHidden: !popupEl || popupEl.getAttribute('aria-hidden') === 'true',
                    payEnabled: !document.getElementById('xcPayConfirm').disabled,
                };
            });
            rec(
                'checkout-timeout · 重新打开收银台延长支付窗口并留在收银台',
                afterRestart.pathname === '/app/payment/checkout'
                    && afterRestart.remaining >= 290
                    && afterRestart.popupHidden
                    && afterRestart.payEnabled,
                JSON.stringify(afterRestart)
            );
            rec('checkout-timeout · 0 console error', timeoutErrors.length === 0, timeoutErrors.join(' | '));
            rec('checkout-timeout · 无同源 4xx/5xx', timeoutBad.length === 0, timeoutBad.join(' | '));
        } catch (e) {
            rec('checkout-timeout · 安全确认链路', false, e.message);
        }
        await tctx.close();
    }
}

module.exports = { register };
