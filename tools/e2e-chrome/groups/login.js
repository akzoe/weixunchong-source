/**
 * 交互点测 · 登录组（login 协议门 / login-logged-in）。
 * 协议门需 DEBUG_AUTO_LOGIN=0 的专用 server（LOGIN_BASE_URL，见 run-interaction-e2e.sh）。
 * Q-01 拆分自 interaction-points.js，断言语义与拆分前一致。
 */
'use strict';

async function register(ctx) {
    const { browser, LOGIN_BASE, harness } = ctx;
    const { page, rec, assert } = harness;

    if (!LOGIN_BASE) {
        rec('login · 协议门组', true, '跳过（未设 LOGIN_BASE_URL；全量请用 bash tools/run-interaction-e2e.sh）');
        return;
    }

    await page(browser, 'login', '/app/login?return=/app/orders', async (p, step) => {
        assert(/\/login/.test(p.url()), `未停留在 login: ${p.url()}`);
        await step('协议门初始态（未勾选 → aria-disabled 软禁用）', async () => {
            assert(!(await p.isChecked('#weuiAgree')), '初始不应勾选');
            assert((await p.getAttribute('#authEnter', 'aria-disabled')) === 'true', '初始 aria-disabled 应为 true');
            assert((await p.locator('#authEnter.weui-btn_disabled').count()) === 1, '初始应有视觉禁用类');
            const agreement = await p.locator('label[for="weuiAgree"]').evaluate((label) => {
                const indicator = label.querySelector('.agreement-radio');
                const labelRect = label.getBoundingClientRect();
                const indicatorRect = indicator ? indicator.getBoundingClientRect() : null;
                return {
                    labelHeight: labelRect.height,
                    indicatorVisible: !!indicatorRect && indicatorRect.width > 0 && indicatorRect.height > 0,
                };
            });
            assert(agreement.labelHeight >= 44, `协议 label 高度不足 44px: ${agreement.labelHeight}`);
            assert(agreement.indicatorVisible, '未勾选协议缺少可见 indicator');
            return `gated label=${agreement.labelHeight}px`;
        });
        await step('协议勾选框键盘焦点可见', async () => {
            await p.focus('#weuiAgree');
            const focus = await p.evaluate(() => {
                const checkbox = document.getElementById('weuiAgree');
                const indicator = document.querySelector('label[for="weuiAgree"] .agreement-radio');
                return {
                    active: document.activeElement === checkbox,
                    boxShadow: indicator ? getComputedStyle(indicator).boxShadow : 'none',
                };
            });
            assert(focus.active, '协议 checkbox 未获得键盘焦点');
            assert(focus.boxShadow !== 'none', '协议 indicator 未显示 focus-visible 样式');
            return focus.boxShadow;
        });
        await step('未勾选点击 fail-closed（不导航 + 内联错误 + 聚焦 checkbox）', async () => {
            const before = p.url();
            // force: Playwright 会尊重 aria-disabled 拒发点击；软禁用门要验证的恰是「视觉用户物理点击后有反馈」
            await p.click('#authEnter', { force: true });
            await p.waitForSelector('#weuiAgreeError:not([hidden])', { timeout: 3000 });
            assert(p.url() === before, `发生导航: ${p.url()}`);
            assert((await p.locator('.agreement-field.is-error').count()) >= 1, '协议区未出错误态');
            assert((await p.getAttribute('#weuiAgree', 'aria-invalid')) === 'true', '协议 checkbox 未暴露 aria-invalid');
            assert((await p.locator('.weui-mask_transparent, .weui-toast').count()) === 0, '局部校验不得生成全屏 toast mask');
            assert(await p.evaluate(() => document.activeElement === document.getElementById('weuiAgree')), '校验失败后未聚焦协议 checkbox');
            return '已拦截+内联错误';
        });
        await step('未勾选键盘 Enter 不可绕过', async () => {
            const before = p.url();
            await p.focus('#authEnter');
            await p.keyboard.press('Enter');
            // 负向断言（确认未导航）：click 拦截为同步逻辑，短观察窗口足矣
            await p.waitForTimeout(400);
            assert(p.url() === before, `键盘绕过发生导航: ${p.url()}`);
            return '已拦截';
        });
        await step('勾选后状态切换（aria-disabled=false + 禁用类/错误态摘除）', async () => {
            // 点 label 左上角 checkbox 图标区（label 中心落在协议链接文字上会误触导航）
            await p.locator('label[for="weuiAgree"]').click({ position: { x: 8, y: 8 } });
            assert(await p.isChecked('#weuiAgree'), '勾选失败');
            await p.waitForFunction(() => {
                const b = document.getElementById('authEnter');
                return !!b && b.getAttribute('aria-disabled') === 'false';
            }, undefined, { timeout: 3000 });
            assert((await p.locator('#authEnter.weui-btn_disabled').count()) === 0, '视觉禁用类未摘除');
            assert((await p.locator('.agreement-field.is-error').count()) === 0, '错误态未清除');
            assert((await p.getAttribute('#weuiAgree', 'aria-invalid')) === 'false', '勾选后 aria-invalid 未复位');
            assert(await p.locator('#weuiAgreeError').isHidden(), '勾选后内联错误未隐藏');
            return 'enabled';
        });
        await step('三份协议链接可达', async () => {
            const hrefs = await p.locator('.weui-agree__text a').evaluateAll((as) => as.map((a) => a.getAttribute('href')));
            assert(hrefs.length === 3, `协议链接应 3 份，实测 ${hrefs.length}`);
            for (const h of hrefs) {
                const r = await p.request.get(`${LOGIN_BASE}${h}`);
                assert(r.status() === 200, `${h} -> ${r.status()}`);
            }
            return '3 links 200';
        });
    }, { base: LOGIN_BASE });

    // 已登录（主 server 自动登录态）访问 /app/login：不再展示协议页，直接 302 到 return
    await page(browser, 'login-logged-in', '/app/login?return=/app/orders', async (p, step) => {
        await step('已登录访问 /login 直接跳 return', async () => {
            assert(/\/app\/orders/.test(p.url()), `未跳转 return: ${p.url()}`);
            assert((await p.locator('#authEnter').count()) === 0, '已登录不应再见协议门');
            return 'redirected';
        });
    });
}

module.exports = { register };
