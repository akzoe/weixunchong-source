/**
 * 交互点测 · admin 组（登录门 fail-closed / 首页指标与快捷键 / 订单筛选与二级密码 dialog /
 * 退款详情 / 系统页统计与日志 AJAX）。凭证由 tools/run-interaction-e2e.sh 注入；只读交互，不提交任何写操作。
 * Q-01 拆分自 interaction-points.js，断言语义与拆分前一致。
 */
'use strict';

const fs = require('fs');
const path = require('path');
const adminOrders = require('./admin-orders');
const visualStateEvidence = require('../lib/visual-state-evidence');
async function register(ctx) {
    const { browser, BASE, FX, harness } = ctx;
    const { page, rec, assert, DESKTOP_UA } = harness;

    const evidenceDir =
        process.env.E2E_EVIDENCE_DIR || path.join(harness.ROOT, 'tmp/e2e-screenshots/admin');
    fs.mkdirSync(evidenceDir, { recursive: true });
    const adminVp = { tag: '390x844', width: 390, height: 844 };

    async function adminScreenshot(p, pageId, suffix) {
        const prior = p.viewportSize();
        await p.setViewportSize({ width: adminVp.width, height: adminVp.height });
        const name = suffix ? `${pageId}-${suffix}` : pageId;
        const file = path.join(evidenceDir, `${name}-${adminVp.tag}.png`);
        await p.screenshot({ path: file, fullPage: true });
        if (prior) {
            await p.setViewportSize({ width: prior.width, height: prior.height });
        }
        assert(fs.existsSync(file), `admin 截图未写入 ${file}`);
        return path.basename(file);
    }

    const ADMIN_USERNAME = process.env.ADMIN_USERNAME || process.env.SNAPSHOT_TEST_USERNAME || 'explicit_test_admin';
    const ADMIN_PASSWORD = process.env.ADMIN_PASSWORD || 'explicit_test_password';
    const ADMIN_SEC_PASSWORD = process.env.ADMIN_SEC_PASSWORD || 'test_sec_pass';
    const adminCtx = await browser.newContext({ userAgent: DESKTOP_UA, viewport: { width: 1280, height: 900 } });

    await page(browser, 'admin-login', '/app/admin/', async (p, step) => {
        await step('P25 登录门 shell + 截图', async () => {
            const shell = await p.evaluate(() => ({
                body: document.body.className,
                login: !!document.querySelector('.admin-login'),
                form: !!document.querySelector('#adminLoginForm'),
                csrf: !!(document.querySelector('input[name="csrf_token"]') || {}).value,
            }));
            assert(shell.body.includes('admin-login-page'), `body 缺 admin-login-page: ${shell.body}`);
            assert(shell.login && shell.form && shell.csrf, `登录门 shell 不完整: ${JSON.stringify(shell)}`);
            return await adminScreenshot(p, 'P25', 'admin-gate');
        });
        await step('登录门渲染（账号/密码/CSRF）', async () => {
            assert((await p.locator('input[name="username"]').count()) === 1, '缺账号输入框');
            assert((await p.locator('input[name="password"]').count()) === 1, '缺密码输入框');
            const csrf = await p.locator('form input[name="csrf_token"]').first().getAttribute('value');
            assert(csrf && csrf.length > 0, '登录表单缺 CSRF');
            return 'ok';
        });
    }, { ctx: adminCtx });

    // 未认证 fetch 必须保留机器可读的 401 语义，不能回退成 200 + 登录页 HTML。
    {
        const label = 'admin-login · 未认证 AJAX fail-closed（401 JSON）';
        try {
            const r = await adminCtx.request.get(`${BASE}/app/admin/index.php?page=orders`, {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json',
                },
            });
            const contentType = r.headers()['content-type'] || '';
            let json = {};
            try { json = await r.json(); } catch (e) { /* 下方断言会拒绝非 JSON 响应 */ }
            const expectedRedirect = '/app/admin/index.php?page=orders';
            const ok = r.status() === 401
                && contentType.includes('application/json')
                && json.success === false
                && json.redirect === expectedRedirect;
            rec(label, ok, `status=${r.status()} content-type=${contentType} redirect=${String(json.redirect || '')}`);
        } catch (e) {
            rec(label, false, e.message);
        }
    }

    // 错误凭证 fail-closed：401 + 继续渲染登录门是预期行为，不走 page() 封装
    //（其 console/4xx 断言会把预期 401 误判为回归）。注意 PHP session cookie 无论
    // 认证成败都会下发，故断言认证态（登录表单仍在 + 无今日工作内容）而非 cookie 有无。
    {
        const p = await adminCtx.newPage();
        try {
            await p.goto(`${BASE}/app/admin/`, { waitUntil: 'load', timeout: 20000 });
            await p.fill('input[name="username"]', ADMIN_USERNAME);
            await p.fill('input[name="password"]', 'definitely-wrong-password');
            const [response] = await Promise.all([
                p.waitForNavigation({ waitUntil: 'load', timeout: 15000 }),
                p.click('form button[type="submit"]'),
            ]);
            const stillGate = (await p.locator('input[name="password"]').count()) >= 1;
            const body = (await p.textContent('body')) || '';
            const status = response ? response.status() : null;
            rec('admin-login · 错误凭证 fail-closed（401 + 仍在登录门）', status === 401 && stillGate && (await p.locator('#todayWorkTitle').count()) === 0, `status=${status} ${stillGate ? '已拒绝' : '登录门消失'}`);
            if (stillGate) {
                await adminScreenshot(p, 'P26', 'auth-error');
            }
        } catch (e) {
            rec('admin-login · 错误凭证 fail-closed（401 + 仍在登录门）', false, e.message);
        }
        await p.close();
    }

    await page(browser, 'admin-home', '/app/admin/', async (p, step) => {
        await step('正确凭证登录 → ADMIN_SESSION(httpOnly) + 后台首页', async () => {
            await p.fill('input[name="username"]', ADMIN_USERNAME);
            await p.fill('input[name="password"]', ADMIN_PASSWORD);
            await Promise.all([
                p.waitForNavigation({ waitUntil: 'load', timeout: 15000 }),
                p.click('form button[type="submit"]'),
            ]);
            const sess = (await p.context().cookies()).find((c) => c.name === 'ADMIN_SESSION');
            assert(sess, '登录后无 ADMIN_SESSION cookie');
            assert(sess.httpOnly, 'ADMIN_SESSION 应 httpOnly');
            assert((await p.locator('input[name="password"]').count()) === 0, '登录后仍见登录表单');
            return 'session ok';
        });
        await step('P27 今日工作 shell + 截图', async () => {
            await p.goto(`${BASE}/app/admin/index.php?page=home`, { waitUntil: 'load' });
            const shell = await p.evaluate(() => ({
                page: document.body.classList.contains('admin-page'),
                shell: !!document.querySelector('.admin-shell'),
                tasks: !!document.querySelector('[aria-labelledby="todayWorkTitle"]'),
                primary: document.querySelectorAll('[data-primary-task]').length,
            }));
            assert(shell.page && shell.shell && shell.tasks, `home shell 不完整: ${JSON.stringify(shell)}`);
            assert(shell.primary <= 1, `home 主任务超过 1: ${shell.primary}`);
            return await adminScreenshot(p, 'P27', 'home');
        });
        await step('取消退出确认不留下虚假 busy 状态', async () => {
            const logout = p.locator('form[data-confirm] button[type="submit"]');
            const before = p.url();
            await logout.click();
            await p.locator('dialog#dashboardConfirmModal[open]').waitFor({ state: 'attached', timeout: 3000 });
            assert((await logout.getAttribute('aria-busy')) !== 'true', '确认前不应把退出标成处理中');
            await p.click('#dashboardConfirmModal [data-dialog-action="cancel"]');
            await p.waitForFunction(() => !document.querySelector('dialog#dashboardConfirmModal[open]'), undefined, { timeout: 3000 });
            assert((await logout.getAttribute('aria-busy')) !== 'true' && await logout.isEnabled(), '取消后退出按钮不可重试');
            assert(p.url() === before, `取消退出后页面漂移: ${p.url()}`);
            return 'cancel keeps session and button operable';
        });
        await step('今日工作只呈现一个最高优先 task interface', async () => {
            const tasks = p.locator('[aria-labelledby="todayWorkTitle"] .weui-cell_access');
            assert((await tasks.count()) >= 1, '今日工作任务队列为空');
            assert((await p.locator('[data-primary-task]').count()) === 1, '最高优先任务必须唯一');
            assert((await p.locator('[aria-label="今日核心指标"]').count()) === 0, '旧 KPI interface 不应回潮');
            return ((await tasks.first().textContent()) || '').trim().slice(0, 28);
        });
        await step('健康严重度使用中文标签与既有 tone', async () => {
            const badges = await p.locator('[aria-label="核心健康信号"] .admin-badge').evaluateAll((nodes) => nodes.map((node) => ({ text: (node.textContent || '').trim(), className: node.className })));
            assert(badges.length >= 1, '健康信号徽标缺失');
            assert(badges.every((badge) => ['正常', '警告', '危险', '未采集'].includes(badge.text)), `出现裸英文严重度: ${JSON.stringify(badges)}`);
            assert(badges.every((badge) => /admin-badge--(success|warning|danger|info)/.test(badge.className)), `健康 tone 未映射: ${JSON.stringify(badges)}`);
            return badges.map((badge) => badge.text).join('/');
        });
        await step('首要任务 route 可进入对应工作区', async () => {
            const href = await p.locator('[data-primary-task]').getAttribute('href');
            assert(href && /page=(orders|refund|system)/.test(href), `首要任务 href 错误: ${href}`);
            const r = await p.goto(`${BASE}/app/admin/index.php${href.replace(/&amp;/g, '&')}`, { waitUntil: 'load' });
            assert(r.status() === 200, `首要任务跳转失败: ${r.status()}`);
            await p.goto(`${BASE}/app/admin/`, { waitUntil: 'load' });
            return href;
        });
        await step('? 快捷键打开帮助 dialog，Esc 关闭', async () => {
            await p.keyboard.press('Shift+Slash');
            await p.locator('dialog#shortcutHelp[open]').waitFor({ state: 'attached', timeout: 3000 });
            await visualStateEvidence.capture(p, 'P27', 'shortcut-dialog', 'modal');
            await p.keyboard.press('Escape');
            await p.waitForFunction(() => !document.querySelector('dialog#shortcutHelp[open]'), undefined, { timeout: 3000 });
            return 'open→esc close';
        });
        await step('g o 快捷键导航到订单页', async () => {
            await p.keyboard.press('g');
            await Promise.all([
                p.waitForNavigation({ waitUntil: 'load', timeout: 10000 }),
                p.keyboard.press('o'),
            ]);
            assert(/page=orders/.test(p.url()), `未到订单页: ${p.url()}`);
            return 'ok';
        });
    }, { ctx: adminCtx });

    await adminOrders.register({ ...ctx, adminCtx, adminScreenshot });

    await page(browser, 'admin-refund', '/app/admin/index.php?page=refund', async (p, step) => {
        await step('P29 退款审核 shell + 截图', async () => {
            await p.goto(`${BASE}/app/admin/index.php?page=refund&status=pending`, { waitUntil: 'load' });
            const shell = await p.evaluate(() => ({
                page: document.body.classList.contains('admin-page'),
                review: !!document.querySelector('[data-focused-review]'),
                search: !!document.querySelector('form[role="search"]'),
            }));
            assert(shell.page && shell.review && shell.search, `refund shell 不完整: ${JSON.stringify(shell)}`);
            return await adminScreenshot(p, 'P29', 'refund');
        });
        await step('待审 fixture 行可见', async () => {
            await p.goto(`${BASE}/app/admin/index.php?page=refund&status=pending`, { waitUntil: 'load' });
            assert(((await p.textContent('body')) || '').includes(FX.refundVoucher), `列表未见 ${FX.refundVoucher}`);
            return FX.refundVoucher;
        });
        await step('focused review 初始化当前记录并显式禁用单条边界', async () => {
            await p.goto(`${BASE}/app/admin/index.php?page=refund&status=pending`, { waitUntil: 'load' });
            assert((await p.locator('[data-focused-review]').count()) === 1, '缺连续审核工作区');
            assert((await p.locator('.decision-inspector[aria-current="true"]').count()) === 1, '默认当前记录不唯一');
            const status = ((await p.textContent('#focusedReviewStatus')) || '').trim();
            assert(/第 1 \/ 1 条/.test(status) && status.includes('当前队列仅此一条'), `单条队列状态异常: ${status}`);
            assert(await p.locator('[data-action="focused-previous"]').isDisabled(), '单条队列上一条应禁用');
            assert(await p.locator('[data-action="focused-next"]').isDisabled(), '单条队列下一条应禁用');
            return status;
        });
        await step('渐进筛选默认折叠且可展开', async () => {
            assert((await p.locator('input[name="keyword"]').count()) >= 1, '默认层缺退款关键词搜索');
            const details = p.locator('details.admin-more-filters');
            assert((await details.count()) === 1 && !(await details.getAttribute('open')), '更多筛选默认应折叠');
            await details.locator('summary').click();
            assert(await details.getAttribute('open') !== null, '更多筛选无法展开');
            assert((await details.locator('input[name="amount_min"]').count()) === 1, '高级金额筛选缺失');
            return 'progressive filters ok';
        });
        await step('退款决策 inspector 展示证据/风险/建议/审计', async () => {
            const button = p.locator('.admin-list article.decision-inspector [data-action="inspect-decision"]').first();
            await button.click();
            await p.locator('dialog#refundDecisionInspector[open]').waitFor({ state: 'attached', timeout: 3000 });
            const text = ((await p.textContent('#refundDecisionInspector')) || '').trim();
            await visualStateEvidence.capture(p, 'P29', 'decision-inspector', 'modal');
            assert(/原支付 \/ 退款/.test(text) && /风险/.test(text) && /建议/.test(text) && /审计/.test(text), `inspector 证据不完整: ${text.slice(0, 80)}`);
            await p.click('#refundDecisionInspector [data-dialog-action="confirm"]');
            return 'decision evidence ok';
        });
        await step('详情按钮开只读 dialog并关闭（rejected 历史行）', async () => {
            await p.goto(`${BASE}/app/admin/index.php?page=refund&status=rejected`, { waitUntil: 'load' });
            // 锚定 fixture 行再取按钮：共享测试库可能有并行任务残留的其它 rejected 行，first() 会撞错行
            const btn = p.locator(`.admin-list article.decision-inspector:has-text("${FX.refundVoucher}") [data-action="detail"]`).first();
            assert((await btn.count()) >= 1, 'rejected 列表无 fixture 行详情按钮（fixture 缺失？）');
            await btn.click();
            await p.locator('dialog#refundDetailModal[open]').waitFor({ state: 'attached', timeout: 3000 });
            const body = (await p.locator('#refundDetailModalBody').textContent()) || '';
            assert(body.includes(FX.refundVoucher), '详情缺卡券码');
            await p.click('#refundDetailModal [data-dialog-action="confirm"]');
            await p.waitForFunction(() => !document.querySelector('dialog#refundDetailModal[open]'), undefined, { timeout: 3000 });
            return 'detail ok';
        });
    }, { ctx: adminCtx });

    await page(browser, 'admin-system', '/app/admin/index.php?page=system&task=compensation', async (p, step) => {
        await step('P30 运维 shell + 截图', async () => {
            await p.goto(`${BASE}/app/admin/index.php?page=system&task=overview`, { waitUntil: 'load' });
            const shell = await p.evaluate(() => ({
                page: document.body.classList.contains('admin-page'),
                nav: document.querySelectorAll('#operationsTasks a').length,
                workspace: !!document.querySelector('[data-operations-workspace]'),
            }));
            assert(shell.page && shell.nav === 4 && shell.workspace, `system shell 不完整: ${JSON.stringify(shell)}`);
            return await adminScreenshot(p, 'P30', 'system');
        });
        await step('system task 每次只渲染当前工作区', async () => {
            for (const task of ['overview', 'compensation', 'logs', 'runtime']) {
                await p.goto(`${BASE}/app/admin/index.php?page=system&task=${task}`, { waitUntil: 'load' });
                assert((await p.locator('[data-operations-workspace]').count()) === 1, `${task} 工作区数量异常`);
                assert((await p.locator('[data-operations-workspace]').getAttribute('data-operations-workspace')) === task, `${task} 当前 workspace 错误`);
                assert((await p.locator('section.admin-panel').count()) === 1 && (await p.locator('[data-primary-task]').count()) === 1 && (await p.locator('[data-primary-task]:is(a,button):visible').count()) === 1, `${task} 必须只渲染当前工作区及一个可见且可操作的真实主任务`);
            }
            return '4 tasks isolated';
        });
        await step('三档 viewport：首页/退款/运维无横向页面溢出并留存截图', async () => {
            const dir = process.env.WXC_ADMIN_EVIDENCE_DIR || '';
            if (dir) fs.mkdirSync(dir, { recursive: true });
            for (const [width, height] of [[390, 844], [768, 1024], [1280, 900]]) {
                await p.setViewportSize({ width, height });
                for (const [name, route] of [['home', 'home'], ['refund', 'refund&status=pending'], ['system', 'system&task=overview']]) {
                    await p.goto(`${BASE}/app/admin/index.php?page=${route}`, { waitUntil: 'load' });
                    const state = await p.evaluate(() => ({ overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth, h1: document.querySelectorAll('h1').length }));
                    assert(state.overflow <= 0 && state.h1 === 1, `${name} ${width}x${height} 布局异常 ${JSON.stringify(state)}`);
                    if (dir) await p.screenshot({ path: path.join(dir, `admin-${name}-${width}x${height}.png`), fullPage: true });
                }
            }
            return 'home/refund/system × 390/768/1280 ✓';
        });
        await step('320px 运维四任务完整可见', async () => {
            await p.setViewportSize({ width: 320, height: 752 });
            await p.goto(`${BASE}/app/admin/index.php?page=system&task=overview`, { waitUntil: 'load' });
            const taskLayout = await p.locator('#operationsTasks').evaluate((nav) => ({
                count: nav.querySelectorAll('a').length,
                firstLeft: nav.firstElementChild.getBoundingClientRect().left,
                lastRight: nav.lastElementChild.getBoundingClientRect().right,
                navLeft: nav.getBoundingClientRect().left,
                navRight: nav.getBoundingClientRect().right,
            }));
            assert(taskLayout.count === 4 && taskLayout.firstLeft >= taskLayout.navLeft - 1 && taskLayout.lastRight <= taskLayout.navRight + 1, JSON.stringify(taskLayout));
            return JSON.stringify(taskLayout);
        });
        await step('统计与日志取消均使用 info toast', async () => {
            for (const [task, action] of [['compensation', 'load-refund-stats'], ['logs', 'load-logs']]) {
                await p.goto(`${BASE}/app/admin/index.php?page=system&task=${task}`, { waitUntil: 'load' });
                await p.click(`[data-action="${action}"]`);
                await p.locator('dialog#secureActionModal[open]').waitFor({ state: 'attached', timeout: 3000 });
                await p.click('#secureActionModal [data-dialog-action="cancel"]');
                await p.waitForFunction(() => /已取消安全确认/.test((document.getElementById('adminFeedback') || {}).textContent || ''), undefined, { timeout: 3000 });
            }
            return 'two info toasts';
        });
        await step('刷新统计：二级密码门 → 统计落地', async () => {
            await p.goto(`${BASE}/app/admin/index.php?page=system&task=compensation`, { waitUntil: 'load' });
            await p.click('[data-action="load-refund-stats"]');
            await p.locator('dialog#secureActionModal[open]').waitFor({ state: 'attached', timeout: 3000 });
            await visualStateEvidence.capture(p, 'P30', 'secure-dialog', 'confirmation');
            await p.locator('dialog#secureActionModal input[type="password"]').fill(ADMIN_SEC_PASSWORD);
            await p.click('#secureActionModal [data-dialog-action="confirm"]');
            await p.waitForFunction(() => {
                const feedback = document.getElementById('statsFeedback');
                const scope = document.getElementById('compensationScope');
                return !!scope && scope.getAttribute('aria-busy') === 'false'
                    && !!feedback && /统计加载完成|加载退款统计失败/.test(feedback.textContent || '');
            }, undefined, { timeout: 8000 });
            const stats = await p.evaluate(() => {
                const text = (id) => (document.getElementById(id) || {}).textContent?.trim() || '';
                return {
                    feedback: text('statsFeedback'),
                    counts: ['pendingCount', 'expiredCount', 'todayCount'].map(text),
                    amounts: ['pendingAmount', 'expiredAmount', 'todayAmount'].map(text),
                };
            });
            assert(stats.feedback.includes('统计加载完成'), stats.feedback);
            assert(stats.counts.every((count) => /^\d+$/.test(count)),
                '统计计数仍未落地: ' + JSON.stringify(stats));
            assert(stats.amounts.every((amount) => /^¥\d+\.\d{2}$/.test(amount)),
                '统计金额仍未落地: ' + JSON.stringify(stats));
            return `pendingCount=${stats.counts[0]} stats=${stats.feedback}`;
        });
        await step('刷新日志：aria-busy 走完并渲染', async () => {
            await p.goto(`${BASE}/app/admin/index.php?page=system&task=logs`, { waitUntil: 'load' });
            await p.click('[data-action="load-logs"]');
            await p.locator('dialog#secureActionModal[open]').waitFor({ state: 'attached', timeout: 3000 });
            await p.locator('dialog#secureActionModal input[type="password"]').fill(ADMIN_SEC_PASSWORD);
            await p.click('#secureActionModal [data-dialog-action="confirm"]');
            await p.waitForFunction(() => {
                const feedback = document.getElementById('logsFeedback');
                return !!feedback && /日志加载完成|暂无操作日志|日志加载失败/.test(feedback.textContent || '');
            }, undefined, { timeout: 8000 });
            const feedback = ((await p.textContent('#logsFeedback')) || '').trim();
            assert(!feedback.includes('加载失败'), feedback);
            await visualStateEvidence.capture(p, 'P30', 'logs-result', 'result');
            return feedback;
        });
    }, { ctx: adminCtx });

    if (!process.env.IX_ONLY || /managed/.test(process.env.IX_ONLY)) {
        await require('./admin-managed').register({ ...ctx, adminCtx, adminScreenshot });
    }
    await adminCtx.close();
}

module.exports = { register };
