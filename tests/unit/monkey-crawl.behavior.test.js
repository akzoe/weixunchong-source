'use strict';

const assert = require('node:assert/strict');
const { before, after, test } = require('node:test');
const path = require('node:path');
const { chromium } = require('playwright');

const crawl = require(path.join(__dirname, '../../tools/monkey-crawl.js'));

const BASE = 'http://127.0.0.1:8798';
const ADMIN_PASSWORD = process.env.ADMIN_PASSWORD || 'explicit_test_password';
const CHECKOUT_ID = 'a'.repeat(32);

function html(body, status = 200) {
    return { status, contentType: 'text/html; charset=utf-8', body: '<!doctype html><html><body>' + body + '</body></html>' };
}

const LOGIN_HTML = '<form id="adminLoginForm" action="/app/admin/index.php?action=login" method="post">'
    + '<input name="username"><input type="password" name="password"><button type="submit">登录</button></form>';
const ADMIN_HOME = '<main id="adminMainContent"><button id="homeSafe" type="button">刷新</button></main>';
const ORDER_PAGE = '<a class="admin-skip-link" href="#main">跳到主要内容</a>'
    + '<main id="main">'
    + '<div><button id="dup1" type="button" onclick="document.getElementById(\'dlg1\').showModal()">详情</button></div>'
    + '<div><button id="dup2" type="button" onclick="document.getElementById(\'dlg2\').showModal()">详情</button></div>'
    + '<dialog id="dlg1"><button id="close1" type="button" onclick="this.closest(\'dialog\').close()">关闭</button></dialog>'
    + '<dialog id="dlg2"><button id="close2" type="button" onclick="this.closest(\'dialog\').close()">关闭</button></dialog>'
    + '<details id="more"><summary id="sum">展开</summary><button id="inside" type="button">内部操作</button></details>'
    + '<input type="checkbox" id="agree"><label for="agree">同意</label>'
    + '<button id="submit" type="button" disabled>提交</button>'
    + '<input type="number" id="num">'
    + '<button id="counter" type="button" onclick="window.__clicks=(window.__clicks||0)+1">普通</button>'
    + '<button id="evil" type="button" onclick="fetch(\'/app/payment/checkout/restart\',{method:\'POST\'}).catch(function(){})">继续</button>'
    + '<button id="external" type="button" onclick="location.href=\'https://evil.invalid/steal\'">外跳</button>'
    + '<button id="destroy" type="button">注销账号</button>'
    + '<button id="pay" type="button">立即支付</button>'
    + '<a href="https://evil.invalid/x">外链</a>'
    + '</main><script>document.getElementById("agree").addEventListener("change",function(){'
    + 'document.getElementById("submit").disabled=!this.checked;});</script>';

function fixture() {
    const state = { posts: [], hits: [] };
    const handler = async (route, ctx) => {
        const request = route.request();
        const url = new URL(request.url());
        const method = request.method();
        state.hits.push(method + ' ' + url.pathname + url.search);
        const cookie = request.headers()['cookie'] || '';
        const authenticated = /(?:^|;\s*)sess=ok(?:;|$)/.test(cookie);
        const flowed = /(?:^|;\s*)flow=ok(?:;|$)/.test(cookie);

        if (method === 'POST') {
            const body = new URLSearchParams(request.postData() || '');
            state.posts.push(url.pathname + url.search);
            if (url.pathname === '/app/admin/index.php' && url.searchParams.get('action') === 'login') {
                if (body.get('username') === 'explicit_test_admin' && body.get('password') === ADMIN_PASSWORD) {
                    await ctx.addCookies([{ name: 'sess', value: 'ok', url: BASE }]);
                    return route.fulfill(html(ADMIN_HOME));
                }
                return route.fulfill(html(LOGIN_HTML, 401));
            }
            return route.fulfill({ status: 200, contentType: 'text/plain', body: 'ok' });
        }

        if (url.pathname === '/app/admin/') {
            return route.fulfill(html(authenticated ? ADMIN_HOME : LOGIN_HTML));
        }
        if (url.pathname === '/app/orders') {
            await ctx.addCookies([{ name: 'flow', value: 'ok', url: BASE }]);
            return route.fulfill(html('<main>orders</main>'));
        }
        if (url.pathname === '/app/payment/checkout') {
            if (!flowed) return route.fulfill(html('missing checkout context', 400));
            if (url.searchParams.get('order_number')) {
                // Route-fulfilled 302s bypass Playwright routing, so move to the canonical
                // proof URL in-page; resumeOwnedCheckout still checks the same URL/form contract.
                const canonical = '/app/payment/checkout?checkout_id=' + CHECKOUT_ID + '&method=select';
                return route.fulfill(html('<script>history.replaceState(null,"",' + JSON.stringify(canonical) + ')</script>'
                    + '<form id="paymentSelectForm"><input type="hidden" name="checkout_id" value="' + CHECKOUT_ID + '"></form>'));
            }
            return route.fulfill(html('<form id="paymentSelectForm"><input type="hidden" name="checkout_id" value="'
                + CHECKOUT_ID + '"><button id="pay" type="button">立即支付</button></form>'));
        }
        if (url.pathname === '/app/buy/success') {
            if (!flowed || url.searchParams.get('checkout_id') !== CHECKOUT_ID) {
                return route.fulfill(html('missing checkout proof', 403));
            }
            return route.fulfill(html('<main><button id="successSafe" type="button">查看订单</button></main>'));
        }
        if (url.pathname === '/app/order') return route.fulfill(html(ORDER_PAGE));
        if (url.pathname === '/app/broken') {
            return route.fulfill(html('<main><button id="brokenSafe" type="button">按钮</button>'
                + '<script src="/app/assets/missing.js"></script><script>throw new Error("boom")</script></main>'));
        }
        if (url.pathname === '/app/expected500') {
            return route.fulfill(html('<main><h1>server error</h1><script src="/app/assets/missing.js"></script></main>', 500));
        }
        if (url.pathname === '/app/probe') {
            return route.fulfill(html('<a id="probeFocus" class="admin-skip-link" href="#x">跳到主要内容</a>'
                + '<button id="probeBtn" type="button" onclick="window.__clicks=(window.__clicks||0)+1">按钮</button>'
                + '<input id="probeText"><input id="probeNum" type="number">'
                + '<input id="probeReadonly" readonly onclick="window.__readonly=(window.__readonly||0)+1">'
                + '<input id="probeHiddenAgree" type="checkbox" style="position:absolute;opacity:0;width:0;height:0">'
                + '<label for="probeHiddenAgree">隐藏同意</label>'
                + '<button id="probeDisabled" type="button" disabled onclick="window.__disabled=1">禁用</button>'));
        }
        return route.fulfill(html('not found', 404));
    };
    return { handler, state };
}

let browser;
before(async () => {
    browser = await chromium.launch({ headless: true });
});
after(async () => {
    if (browser) await browser.close();
});

function makeBrowser(fixtureHandler) {
    return {
        newContext: async (options) => {
            const context = await browser.newContext(options);
            await context.route('**/*', (route) => fixtureHandler(route, context));
            return context;
        },
    };
}

test('network observation waits for queued requests and still times out on unfinished work', async () => {
    const { EventEmitter } = require('node:events');
    const page = new EventEmitter();
    const network = crawl.trackNetwork(page);
    const request = {};
    let finished = false;
    const queued = new Promise((resolve) => {
        setImmediate(() => {
            setTimeout(() => {
                page.emit('request', request);
                setTimeout(() => {
                    finished = true;
                    page.emit('requestfailed', request);
                    resolve();
                }, 30);
            }, 20);
        });
    });
    try {
        assert.equal(await network.idle(1000), true);
        assert.equal(finished, true, 'request observation returned before queued blocking completed');
    } finally {
        await queued;
    }
    page.emit('request', request);
    assert.equal(await network.idle(20), false);
    page.emit('requestfinished', request);
    assert.equal(await network.idle(1000), true);
});

test('request policy allows only reads and the explicit admin login write', () => {
    const policy = crawl.createPolicy({ allowLogin: false });
    const login = new URL(BASE + '/app/admin/index.php?action=login');
    assert.equal(crawl.decideRequest(new URL(BASE + '/app/order'), 'GET', policy), 'allow');
    assert.equal(crawl.decideRequest(new URL(BASE + '/app/payment/checkout/restart'), 'POST', policy), 'block-write');
    assert.equal(crawl.decideRequest(login, 'POST', policy), 'block-write');
    assert.equal(crawl.decideRequest(login, 'POST', crawl.createPolicy({ allowLogin: true })), 'allow');
    assert.equal(crawl.decideRequest(new URL('https://evil.invalid/x'), 'GET', policy), 'block-external');
    assert.throws(() => crawl.assertLocalTarget('--base', 'https://example.com'), /loopback/);
    assert.throws(() => crawl.assertLocalTarget('--base', 'http://10.0.0.5:8788'), /loopback/);
    assert.equal(crawl.assertLocalTarget('--base', 'http://127.0.0.1:8788').origin, 'http://127.0.0.1:8788');
});

test('actions really run; duplicate and dynamic controls are covered; dangerous writes never leave the browser', async () => {
    const fx = fixture();
    const state = { adminStorage: undefined, aftersalesHref: null };
    const row = await crawl.visit(makeBrowser(fx.handler), { id: 'ORDER', url: BASE + '/app/order' }, state, crawl.createPolicy({}));
    assert.deepEqual(row.defects, []);
    const byId = (id) => row.actionLog.find((item) => item.selector === '#' + id);
    assert.equal(byId('dup1').result, 'clicked');
    assert.equal(byId('dup2').result, 'clicked');
    assert.notEqual(byId('dup1').identity, byId('dup2').identity);
    assert.equal(byId('close1').result, 'clicked');
    assert.equal(byId('close2').result, 'clicked');
    assert.equal(byId('inside').result, 'clicked');
    assert.equal(byId('submit').result, 'clicked');
    assert.equal(byId('num').result, 'filled-number');
    assert.equal(row.actionLog.find((item) => item.selector === 'a.admin-skip-link' || item.text === '跳到主要内容').result, 'focused');
    assert.equal(byId('evil').result, 'blocked');
    assert.equal(byId('external').result, 'blocked');
    assert.ok(row.blocked.some((item) => item.reason === 'block-write' && item.url.includes('/app/payment/checkout/restart')));
    assert.ok(row.blocked.some((item) => item.reason === 'block-external' && item.url.includes('evil.invalid')));
    assert.ok(!fx.state.posts.some((item) => item.includes('/app/payment/checkout/restart')), 'blocked write reached the fixture');
    assert.ok(!fx.state.hits.some((item) => item.includes('evil.invalid')), 'external request reached the fixture');
    assert.ok(row.skipped.some((item) => item.selector === '#pay' && item.result === 'stop-pay'));
    assert.ok(row.skipped.some((item) => item.selector === '#destroy' && item.result === 'stop-destroy'));
    assert.ok(row.actionLog.every((item) => item.selector !== '#pay' && item.selector !== '#destroy'));
});

test('focus, number fill, click and DOM default input type execute for real', async () => {
    const fx = fixture();
    const context = await browser.newContext();
    await context.route('**/*', (route) => fx.handler(route, context));
    const page = await context.newPage();
    await page.goto(BASE + '/app/probe', { waitUntil: 'load' });
    const elements = await crawl.inventory(page);
    const el = (id) => elements.find((item) => item.id === id);
    assert.equal(el('probeText').type, 'text');

    assert.equal(await crawl.activate(page, el('probeBtn'), { blocked: [] }), 'clicked');
    assert.equal(await page.evaluate(() => window.__clicks), 1);

    assert.equal(await crawl.activate(page, el('probeNum'), { blocked: [] }), 'filled-number');
    assert.equal(await page.locator('#probeNum').inputValue(), '1');

    assert.equal(await crawl.activate(page, el('probeFocus'), { blocked: [] }), 'focused');
    assert.equal(await page.evaluate(() => document.activeElement.id), 'probeFocus');

    assert.equal(crawl.disposition(el('probeReadonly')), 'click');
    assert.equal(await crawl.activate(page, el('probeReadonly'), { blocked: [] }), 'clicked');
    assert.equal(await page.evaluate(() => window.__readonly), 1);

    assert.equal(crawl.disposition(el('probeHiddenAgree')), 'click-via-label');
    assert.equal(await crawl.activate(page, el('probeHiddenAgree'), { blocked: [] }), 'clicked-label');
    assert.equal(await page.locator('#probeHiddenAgree').isChecked(), true);

    assert.equal(crawl.disposition(el('probeDisabled')), 'skip-disabled');
    assert.equal(await page.evaluate(() => window.__disabled), undefined);
    await context.close();
});

test('unexpected console, page errors and resource failures fail the page; only the exact expected status is excused', async () => {
    const fx = fixture();
    const state = { adminStorage: undefined, aftersalesHref: null };
    const browserStub = makeBrowser(fx.handler);

    const broken = await crawl.visit(browserStub, { id: 'BROKEN', url: BASE + '/app/broken' }, state, crawl.createPolicy({}));
    assert.ok(broken.defects.some((item) => item.includes('pageerror boom')));
    assert.ok(broken.defects.some((item) => item.includes('404') && item.includes('/app/assets/missing.js')));
    assert.ok(broken.defects.some((item) => item.startsWith('console ')));

    const expected = await crawl.visit(browserStub, { id: 'EXPECTED500', url: BASE + '/app/expected500', expectStatus: 500 }, state, crawl.createPolicy({}));
    assert.ok(!expected.defects.some((item) => item === 'status 500 expected 500'));
    assert.ok(expected.defects.some((item) => item.includes('404') && item.includes('/app/assets/missing.js')), 'expected 500 masked a subresource 404');
});

test('login is verified by response and admin DOM, and a 200 login gate cannot pass as authenticated', async () => {
    const fx = fixture();
    const browserStub = makeBrowser(fx.handler);
    const state = { adminStorage: undefined, aftersalesHref: null };

    const fresh = await crawl.visit(browserStub, { id: 'P25', url: BASE + '/app/admin/', fresh: true }, state, crawl.createPolicy({ allowLogin: true }));
    assert.deepEqual(fresh.defects, []);
    assert.equal(fresh.status, 200);
    assert.ok(state.adminStorage);
    assert.ok(fresh.actionLog.some((item) => item.selector === '#homeSafe' && item.result === 'clicked'));

    const wrong = await crawl.visit(browserStub, { id: 'P26', url: BASE + '/app/admin/', wrongPassword: true, expectStatus: 401 }, state, crawl.createPolicy({ allowLogin: true }));
    assert.deepEqual(wrong.defects, []);
    assert.equal(wrong.status, 401);

    const authed = await crawl.visit(browserStub, { id: 'P27a', url: BASE + '/app/admin/?page=home', auth: true }, state, crawl.createPolicy({}));
    assert.deepEqual(authed.defects, []);

    const gateState = { adminStorage: undefined, aftersalesHref: null };
    const gate = await crawl.visit(browserStub, { id: 'P27b', url: BASE + '/app/admin/?page=home', auth: true }, gateState, crawl.createPolicy({}));
    assert.ok(gate.defects.some((item) => item.includes('auth gate not passed')), '200 login gate passed as authenticated');
});

test('P04 keeps the checkout proof in the same context and runs the shared interaction path', async () => {
    const fx = fixture();
    const state = { adminStorage: undefined, aftersalesHref: null };
    const row = await crawl.visit(makeBrowser(fx.handler), { id: 'P04', url: BASE + '/app/buy/success', proofOrder: 'pending-1' }, state, crawl.createPolicy({}));
    assert.deepEqual(row.defects, []);
    assert.equal(row.status, 200);
    assert.ok(row.finalUrl.includes('checkout_id=' + CHECKOUT_ID));
    assert.ok(row.elements > 0);
    assert.ok(row.actionLog.some((item) => item.selector === '#successSafe' && item.result === 'clicked'), 'P04 used a load snapshot instead of interactions');
    assert.ok(fx.state.hits.some((item) => item.startsWith('GET /app/orders')));
    assert.ok(fx.state.hits.some((item) => item.includes('order_number=pending-1')));
});
