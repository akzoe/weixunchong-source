/**
 * 交互点测 · 后台订单工作台组。由 admin façade 传入已认证上下文。
 */
'use strict';

const fs = require('fs');
const path = require('path');
const visualStateEvidence = require('../lib/visual-state-evidence');

async function register(ctx) {
    const { browser, BASE, harness, adminCtx, adminScreenshot } = ctx;
    const { page, assert } = harness;

    await page(browser, 'admin-orders', '/app/admin/index.php?page=orders', async (p, step) => {
        await step('P28 订单工作台 shell + 截图', async () => {
            await p.goto(`${BASE}/app/admin/index.php?page=orders&status=pending`, { waitUntil: 'load' });
            const shell = await p.evaluate(() => ({
                page: document.body.classList.contains('admin-page'),
                search: !!document.querySelector('form[role="search"]'),
                list: !!document.querySelector('.admin-list .weui-form-preview'),
                nav: !!document.querySelector('.admin-nav__cells'),
            }));
            assert(shell.page && shell.search && shell.list && shell.nav, `orders shell 不完整: ${JSON.stringify(shell)}`);
            return await adminScreenshot(p, 'P28', 'orders');
        });
        await step('状态筛选 select 服务端选中', async () => {
            for (const s of ['pending', 'used']) {
                const r = await p.goto(`${BASE}/app/admin/index.php?page=orders&status=${s}`, { waitUntil: 'load' });
                assert(r.status() === 200, `${s} -> ${r.status()}`);
                const selected = await p.locator('#ordersStatus').inputValue();
                assert(selected === s, `${s} 选中错误: ${selected}`);
            }
            return 'pending/used selected ✓';
        });
        await step('动作 accessible name 包含卡券号', async () => {
            await p.goto(`${BASE}/app/admin/index.php?page=orders&status=pending`, { waitUntil: 'load' });
            const buttons = p.locator('.admin-list [data-action="modal-open"]');
            assert((await buttons.count()) >= 2, 'pending 列表动作不足');
            const names = await buttons.evaluateAll((nodes) => nodes.map((node) => node.getAttribute('aria-label') || ''));
            assert(names.every((name) => /：\S+/.test(name)), `动作缺订单上下文: ${JSON.stringify(names)}`);
            return names.slice(0, 2).join(' / ');
        });
        await step('反向范围显示持久错误并标记字段', async () => {
            await p.goto(`${BASE}/app/admin/index.php?page=orders&date_from=2026-07-23&date_to=2026-07-01&amount_min=200&amount_max=100`, { waitUntil: 'load' });
            const error = ((await p.textContent('#ordersFilterErrors')) || '').trim();
            assert(/开始日期不能晚于结束日期/.test(error) && /最低金额不能高于最高金额/.test(error), error);
            assert((await p.locator('[aria-invalid="true"]').count()) === 4, '四个范围字段未全部标错');
            assert(((await p.textContent('.admin-empty__title')) || '').includes('请先修正'), '错误被伪装为空结果');
            await visualStateEvidence.capture(p, 'P28', 'filter-error', 'validation');
            return error;
        });
        await step('/ 快捷键聚焦搜索框', async () => {
            await p.goto(`${BASE}/app/admin/index.php?page=orders&status=pending`, { waitUntil: 'load' });
            await p.locator('.admin-list .decision-inspector').first().focus();
            await p.keyboard.press('/');
            const focused = await p.evaluate(() => document.activeElement && document.activeElement.name === 'keyword');
            assert(focused, '搜索框未聚焦');
            await p.keyboard.press('Escape');
            return 'focused';
        });
        await step('退款按钮开 dialog（二级密码 + 取消关闭，不提交）', async () => {
            await p.goto(`${BASE}/app/admin/index.php?page=orders&status=pending`, { waitUntil: 'load' });
            const btn = p.locator('.admin-list [data-action="modal-open"][data-modal="refund"]').first();
            assert((await btn.count()) >= 1, 'pending 列表无退款按钮（fixture 缺失？）');
            await btn.click();
            await p.locator('dialog#customModal[open]').waitFor({ state: 'attached', timeout: 3000 });
            assert(await p.locator('#secPassword').isVisible(), '二级密码框不可见');
            await p.click('#customModal [data-action="modal-close"]');
            await p.waitForFunction(() => !document.querySelector('dialog#customModal[open]'), undefined, { timeout: 3000 });
            return 'open→cancel close';
        });
        await step('退款模态渲染订单信息与资金后果预览', async () => {
            const btn = p.locator('.admin-list [data-action="modal-open"][data-modal="refund"]').first();
            await btn.click();
            await p.locator('dialog#customModal[open]').waitFor({ state: 'attached', timeout: 3000 });
            const info = ((await p.textContent('#orderInfo')) || '').trim();
            assert(info.includes('¥'), `orderInfo 未渲染订单要素：'${info.slice(0, 40)}'`);
            const conseq = ((await p.textContent('#orderConsequence')) || '').trim();
            assert(/退款|不可撤销/.test(conseq), `后果预览文案缺失：'${conseq}'`);
            assert(await p.locator('#orderConsequence').isVisible(), '后果预览必须可见');
            const submit = p.locator('#customModal [data-action="submit-action"]');
            assert(((await submit.textContent()) || '').trim() === '确认直接退款', '退款确认按钮文案不明确');
            assert(await submit.evaluate((el) => el.classList.contains('weui-btn_warn') && !el.classList.contains('weui-btn_primary')), '退款确认按钮缺危险 tone');
            await visualStateEvidence.capture(p, 'P28', 'refund-dialog', 'confirmation');
            return conseq.slice(0, 20);
        });
        await step('遮罩点击不误关（风险弹窗防误触）', async () => {
            // <dialog> backdrop 区域点击：风险确认弹窗不得因误触关闭
            await p.mouse.click(8, 8);
            assert((await p.locator('dialog#customModal[open]').count()) === 1, '遮罩点击不应关闭风险弹窗');
            return '仍打开 ✓';
        });
        await step('Escape 关闭模态', async () => {
            await p.keyboard.press('Escape');
            await p.waitForFunction(() => !document.querySelector('dialog#customModal[open]'), undefined, { timeout: 3000 });
            return 'esc close ✓';
        });
        await step('核验按钮开 verify 模态（标题/后果切换）', async () => {
            const btn = p.locator('.admin-list [data-action="modal-open"][data-modal="verify"]').first();
            assert((await btn.count()) >= 1, 'pending 列表无核验按钮');
            await btn.click();
            await p.locator('dialog#customModal[open]').waitFor({ state: 'attached', timeout: 3000 });
            assert(((await p.textContent('#actionModalLabel')) || '').includes('核验'), 'verify 模态标题未切换');
            assert(/已核验/.test((await p.textContent('#orderConsequence')) || ''), 'verify 后果文案未切换');
            const submit = p.locator('#customModal [data-action="submit-action"]');
            assert(((await submit.textContent()) || '').trim() === '确认手动核验', '核验确认按钮文案不明确');
            assert(await submit.evaluate((el) => el.classList.contains('weui-btn_primary') && !el.classList.contains('weui-btn_warn')), '核验确认按钮缺主色 tone');
            await p.keyboard.press('Escape');
            await p.waitForFunction(() => !document.querySelector('dialog#customModal[open]'), undefined, { timeout: 3000 });
            return 'verify modal ✓';
        });
        await step('空二级密码错误留在 dialog 并关联输入', async () => {
            const btn = p.locator('.admin-list [data-action="modal-open"][data-modal="refund"]').first();
            await btn.click();
            await p.click('#customModal [data-action="submit-action"]');
            assert((await p.locator('dialog#customModal[open]').count()) === 1, '空密码后 dialog 被关闭');
            const error = p.locator('#orderActionError');
            assert(await error.isVisible() && /请输入二级密码/.test((await error.textContent()) || ''), '持久错误不可见');
            assert((await p.locator('#secPassword').getAttribute('aria-invalid')) === 'true', '密码输入未 aria-invalid');
            await p.keyboard.press('Escape');
            return 'persistent dialog error';
        });
        await step('缺二级密码的退款 POST 被拒绝（绕过用例）', async () => {
            // 走 request context（共享登录 cookie、不经页面网络栈）：预期 4xx 不得污染页级 0-console/无-4xx 断言
            const token = await p.evaluate(() => (document.querySelector('meta[name="csrf-token"]') || {}).content || '');
            const btnId = await p.locator('[data-action="modal-open"][data-modal="refund"]').first().getAttribute('data-id');
            const ticket = new URLSearchParams(new URL(p.url()).search);
            const dt = ['dt_k', 'dt_t', 'dt_s'].filter((k) => ticket.has(k)).map((k) => `&${k}=${encodeURIComponent(ticket.get(k))}`).join('');
            const r = await p.context().request.post(`${BASE}/app/admin/index.php?page=orders&action=refund${dt}`, {
                form: { csrf_token: token, id: String(btnId || 0) },
                headers: { 'X-CSRF-Token': token },
            });
            let json = {};
            try { json = await r.json(); } catch (e) { /* html 响应也算拒绝形态之一 */ }
            assert(json.success !== true, `缺二级密码必须拒绝：${r.status()} ${JSON.stringify(json)}`);
            assert(/密码/.test(json.message || '') || r.status() >= 400, `拒绝形态异常：${r.status()} ${JSON.stringify(json)}`);
            return `status=${r.status()} msg=${String(json.message || '').slice(0, 18)}`;
        });
        await step('无果搜索 → 摘要计数 0 + 空状态回退', async () => {
            await p.goto(`${BASE}/app/admin/index.php?page=orders&keyword=__ix_none__`, { waitUntil: 'load' });
            const summary = ((await p.textContent('#ordersResultSummary')) || '').trim();
            assert(/(?:共\s*)?0 条/.test(summary), `摘要计数不符：'${summary}'`);
            assert(((await p.textContent('body')) || '').includes('未找到符合条件的订单'), '空状态缺失');
            assert((await p.locator('.admin-empty a:has-text("查看全部订单")').count()) >= 1, '空状态缺回退入口');
            await visualStateEvidence.capture(p, 'P28', 'empty-results', 'empty');
            return '0 条 + 空状态 ✓';
        });
        await step('三档 viewport：订单无横向页面溢出并留存截图', async () => {
            const dir = process.env.WXC_ADMIN_EVIDENCE_DIR || '';
            if (dir) fs.mkdirSync(dir, { recursive: true });
            for (const [width, height] of [[390, 844], [768, 1024], [1280, 900]]) {
                await p.setViewportSize({ width, height });
                await p.goto(`${BASE}/app/admin/index.php?page=orders&status=pending`, { waitUntil: 'load' });
                const overflow = await p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
                assert(overflow <= 0, `${width}x${height} 订单页横向溢出 ${overflow}px`);
                if (dir) await p.screenshot({ path: path.join(dir, `admin-orders-${width}x${height}.png`), fullPage: true });
            }
            return '390/768/1280 ✓';
        });
    }, { ctx: adminCtx });
}

module.exports = { register };
