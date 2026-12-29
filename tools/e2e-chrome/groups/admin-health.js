/**
 * 交互点测 · admin 健康信号 deep link（补偿队列 → system/queue_pending）。
 */
'use strict';

async function register(ctx) {
    const { browser, BASE, harness } = ctx;
    const { page, assert, DESKTOP_UA } = harness;
    const adminCtx = await browser.newContext({ userAgent: DESKTOP_UA, viewport: { width: 1280, height: 900 } });
    const ADMIN_USERNAME = process.env.ADMIN_USERNAME || process.env.SNAPSHOT_TEST_USERNAME || 'explicit_test_admin';
    const ADMIN_PASSWORD = process.env.ADMIN_PASSWORD || 'explicit_test_password';

    await page(browser, 'admin-health-links', '/app/admin/', async (p, step) => {
        await step('登录后台首页', async () => {
            await p.fill('input[name="username"]', ADMIN_USERNAME);
            await p.fill('input[name="password"]', ADMIN_PASSWORD);
            await Promise.all([
                p.waitForNavigation({ waitUntil: 'load', timeout: 15000 }),
                p.click('form button[type="submit"]'),
            ]);
            assert((await p.locator('#todayWorkTitle').count()) === 1, '登录后应进入后台首页');
            assert((await p.textContent('body')).includes('今日确认购买额（未扣退款）'), '后台首页须明确购买额统计口径');
            return 'ok';
        });
        await step('健康信号按严重度呈现安全下一步', async () => {
            const signal = p.locator('[aria-label="核心健康信号"] > .weui-cell').filter({ hasText: '补偿队列待处理' });
            assert((await signal.count()) === 1, '补偿队列健康信号缺失或重复');

            const detail = signal;
            const severity = ((await detail.locator('.admin-badge').textContent()) || '').trim();
            const link = detail.locator('a[href*="task=queue_pending"]');
            if (severity === '正常') {
                assert((await link.count()) === 0, '正常补偿队列不应伪装为待处理操作');
                assert(/无需处理/.test((await detail.textContent()) || ''), '正常补偿队列缺少无需处理说明');
                return 'normal → no action';
            }

            assert((await link.count()) === 1, `异常补偿队列缺 deep link: ${severity}`);
            const href = (await link.getAttribute('href')) || '';
            assert(/page=system&task=queue_pending/.test(href.replace(/&amp;/g, '&')), `补偿信号 href 错误: ${href}`);
            const r = await p.goto(`${BASE}/app/admin/index.php${href.replace(/&amp;/g, '&')}`, { waitUntil: 'load' });
            assert(r.status() === 200, `补偿工作区跳转失败: ${r.status()}`);
            assert(/page=system/.test(p.url()) && /task=queue_pending/.test(p.url()), `未到凭证补发队列: ${p.url()}`);
            return `${severity} → ${href}`;
        });
    }, { ctx: adminCtx });
}

module.exports = { register };
