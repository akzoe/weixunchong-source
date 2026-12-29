/**
 * 交互点测 · 收银台支付方式 context 矩阵（PC / mobile / 微信 / 支付宝）。
 */
'use strict';

async function register(ctx) {
    const { browser, BASE, FX, harness } = ctx;
    const { page, assert, resumeOwnedCheckout, DESKTOP_UA, WECHAT_UA } = harness;
    const MOBILE_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';
    const ALIPAY_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 AlipayClient/10.5.0';
    const checkoutContexts = [
        {
            name: 'pc',
            ua: DESKTOP_UA,
            viewport: { width: 1280, height: 900 },
            context: 'pc',
            methods: ['wechat_native', 'alipay'],
            selected: 'wechat_native',
        },
        {
            name: 'mobile',
            ua: MOBILE_UA,
            viewport: { width: 375, height: 812 },
            context: 'mobile',
            methods: ['alipay', 'wechat_h5'],
            selected: 'alipay',
        },
        {
            name: 'wechat',
            ua: WECHAT_UA,
            viewport: { width: 375, height: 812 },
            context: 'wechat_inapp',
            methods: ['wechat_jsapi'],
            selected: 'wechat_jsapi',
        },
        {
            name: 'alipay',
            ua: ALIPAY_UA,
            viewport: { width: 375, height: 812 },
            context: 'alipay_inapp',
            methods: ['alipay'],
            selected: 'alipay',
        },
    ];

    for (const expected of checkoutContexts) {
        const label = `checkout-context-${expected.name}`;
        if (process.env.IX_ONLY && !new RegExp(process.env.IX_ONLY).test(label)) continue;
        const context = await browser.newContext({ userAgent: expected.ua, viewport: expected.viewport });
        try {
            const checkout = await resumeOwnedCheckout(context, FX.pendingPayOrder, { base: BASE, method: 'select' });
            await page(browser, label, checkout.path, async (p, step) => {
                await step('支付方式与当前环境一致', async () => {
                    const actual = await p.locator('input[name="pay_method"]').evaluateAll((inputs) => inputs.map((input) => input.value));
                    const selected = await p.locator('input[name="pay_method"]').evaluateAll((inputs) => inputs
                        .filter((input) => input.type === 'hidden' || input.checked)
                        .map((input) => input.value));
                    const pageContext = await p.locator('.checkout-page').getAttribute('data-checkout-context');
                    assert(JSON.stringify(actual) === JSON.stringify(expected.methods), `方式不匹配: ${JSON.stringify(actual)}`);
                    assert(JSON.stringify(selected) === JSON.stringify([expected.selected]), `默认项不匹配: ${JSON.stringify(selected)}`);
                    assert(pageContext === expected.context, `context 不匹配: ${pageContext}`);
                    assert((await p.locator('.checkout-section-hint').count()) === 0, '支付方式区不应再展示环境提示');
                    return `${pageContext}: ${actual.join(',')}; default=${selected[0]}`;
                });
                await step('表单提交值受可见方式约束', async () => {
                    const values = await p.locator('#paymentSelectForm input[name="pay_method"]').evaluateAll((inputs) => inputs.map((input) => input.value));
                    assert(JSON.stringify(values) === JSON.stringify(expected.methods), `提交值越出可见方式: ${JSON.stringify(values)}`);
                    return values.join(',');
                });
            }, { ctx: context });
        } finally {
            await context.close();
        }
    }
}

module.exports = { register };
