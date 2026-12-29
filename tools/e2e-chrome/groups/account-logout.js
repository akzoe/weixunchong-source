/**
 * 交互点测 · 账户退出组。
 */
'use strict';

async function register({ p, step, BASE, harness, seedBrowserDrafts, assertBrowserDraftsCleared, openReadyAccountAdapter }) {
    const { assert } = harness;
    await step('退出成功前清除三项浏览器草稿', async () => {
        const ready = await openReadyAccountAdapter(p, BASE);
        try {
            await seedBrowserDrafts(ready);
            await ready.evaluate(() => {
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
            await ready.locator('.account-logout-form').evaluate((form) => form.requestSubmit());
            await ready.waitForFunction(() => location.pathname === '/app/orders');
            await assertBrowserDraftsCleared(ready, assert, '退出');
            return 'three keys removed';
        } finally {
            await ready.close();
        }
    });
    await step('退出登录表单带 CSRF', async () => {
        const token = await p.locator('form[action="/app/user/logout"] input[name="csrf_token"]').getAttribute('value');
        assert(token && token.length > 0, 'logout CSRF 缺失');
        return 'csrf ok';
    });
}

module.exports = { register };
