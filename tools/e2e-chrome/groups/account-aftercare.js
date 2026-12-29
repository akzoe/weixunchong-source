/**
 * 交互点测 · 账户组后续操作。
 */
'use strict';

async function register({ p, step, BASE, harness, seedBrowserDrafts, assertBrowserDraftsCleared }) {
    const { assert } = harness;
    await step('WeUI 身份 + 记录 + 帮助 + 协议 + 安全', async () => {
        assert((await p.locator('#account-identity-title').count()) === 1, '身份标题缺失');
        assert((await p.locator('.weui-avatar-circle').count()) >= 1, '圆形头像缺失');
        assert((await p.locator('[data-od-id="account-order-grids"] a.weui-grid').count()) === 4, '订单金刚缺失');
        assert((await p.locator('h2:has-text("我的订单")').count()) === 1, '我的订单标题缺失');
        assert((await p.locator('h2:has-text("帮助与支持")').count()) === 1, '帮助与支持分组缺失');
        assert((await p.locator('summary:has-text("协议与合规")').count()) === 1, '协议与合规分组缺失');
        assert((await p.locator('[data-od-id="account-contact-us"]').count()) === 1, '联系我们入口缺失');
        assert((await p.locator('h2:has-text("账户与安全")').count()) === 1, '账户与安全分组缺失');
        await p.locator('[data-od-id="account-orders-all"]').click();
        assert(/\/app\/orders(?:\?|$)/.test(p.url()), '点击全部未进入订单页');
        await p.goto(`${BASE}/app/user`, { waitUntil: 'load' });
        return 'identity + records + support + legal + security';
    });
    await step('退出登录成功清除草稿并离开账户页', async () => {
        await seedBrowserDrafts(p);
        await p.evaluate(() => {
            window.XMLHttpRequest = class ControlledLogoutXHR {
                open() {}
                setRequestHeader() {}
                send() {
                    window.setTimeout(() => {
                        this.status = 200;
                        this.responseText = JSON.stringify({ success: true, redirect: '/app/orders' });
                        this.onload();
                    }, 50);
                }
            };
        });
        await p.locator('form.account-logout-form').evaluate((form) => form.requestSubmit());
        await p.waitForFunction(() => location.pathname === '/app/orders');
        await assertBrowserDraftsCleared(p, assert, '退出');
        return 'three keys removed + redirected';
    });
}

module.exports = { register };
