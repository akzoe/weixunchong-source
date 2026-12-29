'use strict';

// Synthetic missing-QR responses; all claim-token requests stay in the browser.
module.exports = async function assertClaimTokenFaults(p, assert) {
    await p.addInitScript(() => {
        const scenario = JSON.parse(sessionStorage.getItem('qaClaimResponse') || 'null');
        if (!scenario) return;
        const originalGetAttribute = Element.prototype.getAttribute;
        let forceClaimRequest = true;
        Element.prototype.getAttribute = function (name) {
            if (forceClaimRequest && this.id === 'qrcode' && name === 'data-qr') {
                forceClaimRequest = false;
                this.removeAttribute('data-qr');
                this.setAttribute('data-claim-endpoint', '/app/buy/claim-token');
                return '';
            }
            return originalGetAttribute.call(this, name);
        };
        const originalFetch = window.fetch;
        window.qaClaimRequests = 0;
        window.fetch = (url, options) => {
            if (!String(url).includes('/buy/claim-token')) return originalFetch(url, options);
            window.qaClaimRequests++;
            if (scenario.failure === 'network') return Promise.reject(new Error('QA offline'));
            return Promise.resolve(new Response(scenario.failure === 'json' ? '{invalid' : JSON.stringify({
                success: false, message: scenario.message,
            }), { status: scenario.status }));
        };
    });
    for (const scenario of [
        { status: 403, message: '请从原支付页面查看', orders: true },
        { status: 410, message: '该订单不需要领取凭证，请在微信里的「我的」查看。', orders: true },
        { status: 409, message: '领取入口生成失败' },
        { status: 429, message: '请求过于频繁，请稍后再试' },
        { status: 200, failure: 'json', message: '网络异常，请刷新页面后重试。' },
        { status: 200, failure: 'network', message: '网络异常，请刷新页面后重试。' },
    ]) {
        await p.evaluate(value => sessionStorage.setItem('qaClaimResponse', JSON.stringify(value)), scenario);
        await p.reload({ waitUntil: 'load' });
        await p.waitForFunction(message => document.getElementById('claimStatus').textContent === message, scenario.message, { timeout: 5000 }).catch(async error => { throw new Error(error.message + ' state=' + JSON.stringify(await p.evaluate(() => ({ requests: window.qaClaimRequests, status: document.getElementById('claimStatus').textContent, endpoint: document.getElementById('qrcode').getAttribute('data-claim-endpoint') })))); });
        assert(await p.evaluate(() => window.qaClaimRequests) === 1, '领取故障替身未命中一次请求');
        assert(await p.locator('#successPrimaryAction').getAttribute('href') === (scenario.orders ? '/app/orders?status=todo' : p.url()), '领取失败恢复入口错误');
        assert(await p.locator('#successPrimaryAction').getAttribute('aria-disabled') !== 'true', '恢复入口仍被禁用');
        assert(await p.locator('#qrcode').getAttribute('aria-busy') === 'false', '加载态未解除');
    }
    await p.evaluate(() => sessionStorage.removeItem('qaClaimResponse'));
    return '403/410 → orders; 409/429 → retry; invalid JSON/offline → network recovery; six intercepted requests';
};
