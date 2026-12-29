'use strict';

async function checkExpiredWechatPage(browser, channel, expiresIn, assert) {
    const p = await browser.newPage({ serviceWorkers: 'block' });
    const start = Date.now();
    const url = 'https://payment.invalid/app/payment/checkout';
    const native = channel === 'native';
    const requests = [];
    try {
        await p.route('**/*', route => {
            requests.push(route.request().url());
            return route.fulfill({ contentType: 'text/html', body: '<!doctype html><body></body>' });
        });
        await p.clock.install({ time: start });
        await p.clock.pauseAt(start + 1000);
        await p.goto(url);
        await p.evaluate(({ native, expiresIn }) => {
            document.body.innerHTML = '<span id="countdownText"></span>' + (native
                ? '<span id="statusText"></span><div id="qrcode" data-code-url="demo" data-check-status-url="/app/payment/check-status"></div>'
                : '<span id="statusAnnouncement"></span><button id="payNowButton"></button><template id="wechatJsapiPaymentData"></template>');
            if (native) window.qrcanvas = { qrcanvas: () => document.createElement('canvas') };
            else document.getElementById('wechatJsapiPaymentData').content.textContent = JSON.stringify({
                jsApiParameters: {}, deadlineMs: Date.now() + expiresIn,
            });
            window.checks = [];
            window.fetch = url => new Promise(resolve => window.checks.push({ url, resolve }));
        }, { native, expiresIn });
        await p.addScriptTag({ path: require.resolve('../../../assets/js/pages/payment-status-poller.js') });
        await p.addScriptTag({ path: native ? require.resolve('../../../assets/js/pages/payment-wechat.js')
            : require.resolve('../../../assets/js/pages/payment-wechat-jsapi.js') });
        await p.clock.runFor(expiresIn + 4000);
        const status = p.locator(native ? '#statusText' : '#statusAnnouncement');
        const expired = await status.innerText();
        assert(expired.includes('请勿重复付款'), '未显示到期提示');
        const checks = await p.evaluate(() => window.checks.map(check => check.url));
        assert(checks.length === (expiresIn ? 1 : 0) && checks.every(url => url === '/app/payment/check-status'), '过期后仍在查询或丢失在途请求');
        await p.evaluate(() => window.checks.forEach(check => check.resolve(Response.json({ payment_confirmed: true }))));
        await p.clock.runFor(2000);
        assert(requests.length === 1 && p.url() === url, '迟到的确认触发了跳转');
        assert(await status.innerText() === expired, '迟到的确认覆盖了到期提示');
    } finally {
        await p.close();
    }
}

async function register({ browser, harness }) {
    if (process.env.IX_ONLY && !new RegExp(process.env.IX_ONLY).test('wechat-poll-expiry')) return;
    for (const [channel, expiresIn] of [['jsapi', 0], ['jsapi', 5000], ['native', 300000]]) {
        const label = `wechat-poll-expiry · ${channel} ${expiresIn / 1000} 秒后到期`;
        try {
            await checkExpiredWechatPage(browser, channel, expiresIn, harness.assert);
            harness.rec(label, true, '保留到期提示，无跳转');
        } catch (e) {
            harness.rec(label, false, e.message);
        }
    }
}

module.exports = { register };
