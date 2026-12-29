'use strict';

const { execFileSync } = require('child_process');
const path = require('path');

async function register(ctx) {
    const { browser, BASE, harness, adminCtx, adminScreenshot } = ctx;
    const { page, assert } = harness;
    const fixture = 'tests/tools/seed-managed-admin-fixtures.php';

    const signIn = await adminCtx.newPage();
    try {
        await signIn.goto(BASE + '/app/admin/', { waitUntil: 'load' });
        if (await signIn.locator('input[name="username"]').count()) {
            await signIn.fill('input[name="username"]', process.env.ADMIN_USERNAME || 'explicit_test_admin');
            await signIn.fill('input[name="password"]', process.env.ADMIN_PASSWORD || 'explicit_test_password');
            await Promise.all([
                signIn.waitForNavigation({ waitUntil: 'load' }),
                signIn.locator('form button[type="submit"]').click(),
            ]);
        }
        assert(!(await signIn.locator('#adminLoginForm').count()), '素材后台测试账号未登录');
    } finally {
        await signIn.close();
    }

    const seed = (args = []) => execFileSync('bash', [path.join(harness.ROOT, 'tools/php74-exec.sh'), fixture, ...args], {
        cwd: harness.ROOT,
        env: process.env,
        encoding: 'utf8',
        timeout: 120000,
    });

    seed();
    try {
        await page(browser, 'managed-aftersales', '/app/admin/index.php?page=aftersales&status=pending', async (p, step) => {
            const postUrls = [];
            p.on('request', (r) => {
                if (r.method() === 'POST' && r.url().includes('page=aftersales')) postUrls.push(r.url());
            });

            await step('P43 队列筛选、状态与表单标签', async () => {
                assert(await p.locator('[data-managed-aftersales-action="claim"]').count() >= 1, '缺待接单夹具');
                for (const state of ['all', 'pending', 'processing', 'resolved']) {
                    await p.selectOption('#managedAfterSalesStatus', state);
                    await Promise.all([
                        p.waitForNavigation({ waitUntil: 'load' }),
                        p.locator('form.admin-search button[type="submit"]').click(),
                    ]);
                    assert(new URL(p.url()).searchParams.get('status') === state, state + ' 筛选未生效');
                    assert(await p.locator('#managedAfterSalesStatus').inputValue() === state, state + ' 选项未保留');
                    assert(await p.locator('section.admin-list[aria-label="素材售后队列"]').count() === 1, state + ' 队列丢失');
                }
                await p.goto(BASE + '/app/admin/index.php?page=aftersales&status=pending');
                return 'all/pending/processing/resolved';
            });

            await step('P43 接单弹窗空密码拦截并取消', async () => {
                await p.locator('[data-managed-aftersales-action="claim"]').first().click();
                const modal = p.locator('#managedAfterSalesModal');
                assert(await modal.evaluate(el => el.open), '接单弹窗未打开');
                assert(await p.locator('#managedAfterSalesPassword').evaluate(el => document.activeElement === el), '二级密码未自动聚焦');
                await p.locator('#managedAfterSalesConfirm').click();
                assert((await p.locator('#managedAfterSalesError').textContent()).includes('二级密码'), '缺二级密码错误');
                assert(postUrls.length === 0, '前端拦截前发生了 POST');
                await p.locator('[data-managed-aftersales-cancel]').click();
                assert(!(await modal.evaluate(el => el.open)), '取消后弹窗未关闭');
                return await adminScreenshot(p, 'P43', 'aftersales-list');
            });

            await step('P43 完成与无法交付双分支仅验证表单，不写业务数据', async () => {
                await p.goto(BASE + '/app/admin/index.php?page=aftersales&status=processing');
                for (const action of ['complete', 'unavailable']) {
                    await p.locator('[data-managed-aftersales-action="' + action + '"]').first().click();
                    assert(await p.locator('#managedAfterSalesReplyField').isVisible(), action + ' 未显示回复');
                    assert(await p.locator('#managedAfterSalesNoteField').isVisible(), action + ' 未显示备注');
                    assert(!(await p.locator('#managedAfterSalesCandidateFields').isVisible()), '非替代版本仍显示候选表单');
                    await p.locator('#managedAfterSalesPassword').fill('not-a-real-secondary-password');
                    await p.locator('#managedAfterSalesConfirm').click();
                    assert((await p.locator('#managedAfterSalesError').textContent()).includes('回复'), action + ' 缺回复校验');
                    await p.locator('#managedAfterSalesReply').fill('测试用户回复');
                    if (action === 'unavailable') {
                        await p.locator('#managedAfterSalesConfirm').click();
                        assert((await p.locator('#managedAfterSalesError').textContent()).includes('依据'), '缺无法交付依据校验');
                    }
                    assert(postUrls.length === 0, action + ' 未完成字段校验前发出 POST');
                    await p.locator('[data-managed-aftersales-cancel]').click();
                }
                return 'complete/unavailable validation, zero POST';
            });

            await step('P43 替代版本授权来源与表单状态必须重置', async () => {
                await p.goto(BASE + '/app/admin/index.php?page=aftersales&status=resolved');
                const candidate = p.locator('[data-managed-aftersales-action="candidate"]').first();
                await candidate.click();
                assert(await p.locator('#managedAfterSalesCandidateFields').isVisible(), '替代版本字段不可见');
                await p.locator('#managedAfterSalesAuthSource').selectOption('owner_immediate_public');
                await p.locator('label.weui-agree').filter({ has: p.locator('#managedAfterSalesImmediate') }).click();
                assert(await p.locator('#managedAfterSalesImmediate').isChecked(), '勾选即时公开授权未生效');
                await p.locator('#managedAfterSalesReplacement').fill('待校验的替代寻宠说明');
                await p.locator('[data-managed-aftersales-cancel]').click();
                await candidate.click();
                assert((await p.locator('#managedAfterSalesAuthSource').inputValue()) === 'owner_ticket', '上次更强的授权来源被带到下一次申请');
                assert(!(await p.locator('#managedAfterSalesImmediate').isChecked()), '即时公开状态未重置');
                assert((await p.locator('#managedAfterSalesReplacement').inputValue()) === '', '替代说明未重置');
                await p.locator('#managedAfterSalesPassword').fill('not-a-real-secondary-password');
                await p.locator('#managedAfterSalesConfirm').click();
                assert((await p.locator('#managedAfterSalesError').textContent()).includes('替代寻宠说明'), '缺替代说明校验');
                assert(postUrls.length === 0, '替代字段未完成时发出 POST');
                await p.locator('[data-managed-aftersales-cancel]').click();
                return 'candidate reset + validation, zero POST';
            });
            await step('P43 三档视口无横向溢出且控件可见', async () => {
                await p.goto(BASE + '/app/admin/index.php?page=aftersales&status=processing');
                for (const width of [320, 390, 1280]) {
                    await p.setViewportSize({ width, height: 844 });
                    const layout = await p.evaluate(() => ({
                        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                        heading: document.querySelectorAll('h1').length,
                    }));
                    assert(layout.overflow <= 0 && layout.heading === 1,
                        width + 'px P43 布局异常 ' + JSON.stringify(layout));
                    assert(await p.locator('#managedAfterSalesStatus').isVisible(), '筛选控件不可见');
                }
                return '320/390/1280';
            });
        }, { ctx: adminCtx });

        await page(browser, 'managed-refunds', '/app/admin/index.php?page=managed-refunds&status=pending_approval', async (p, step) => {
            const postUrls = [];
            p.on('request', (r) => {
                if (r.method() === 'POST' && r.url().includes('page=managed-refunds')) postUrls.push(r.url());
            });

            await step('P44 八种退款状态筛选与单据完整性', async () => {
                const statuses = ['pending_approval', 'approved', 'retry_pending', 'refunding',
                    'reconciliation_required', 'failed_review', 'completed', 'all'];
                for (const status of statuses) {
                    await p.selectOption('#managedRefundStatus', status);
                    await Promise.all([
                        p.waitForNavigation({ waitUntil: 'load' }),
                        p.locator('form.admin-search button[type="submit"]').click(),
                    ]);
                    assert(new URL(p.url()).searchParams.get('status') === status, status + ' 筛选未生效');
                    assert(await p.locator('#managedRefundStatus').inputValue() === status, status + ' 当前筛选未保留');
                }
                await p.goto(BASE + '/app/admin/index.php?page=managed-refunds&status=pending_approval');
                assert(await p.locator('[data-managed-refund-case]').count() >= 1, '缺待审核退款夹具');
                return statuses.length + ' filters';
            });

            await step('P44 金额/订单核对与空二级密码只能本地拒绝', async () => {
                const trigger = p.locator('[data-managed-refund-case]').first();
                await trigger.click();
                const modal = p.locator('#managedRefundModal');
                assert(await modal.evaluate(el => el.open), '退款审核弹窗未打开');
                assert(await p.locator('#managedRefundConfirm').isEnabled(), '完整回执未允许审核动作');
                const amount = (await p.locator('#managedRefundAmount').textContent()) || '';
                const tail = (await p.locator('#managedRefundOrderTail').textContent()) || '';
                assert(/^¥\d+\.\d{2}$/.test(amount), '金额回执格式错误: ' + amount);
                assert(/^[a-z0-9]{6}$/i.test(tail), '订单尾号不合法: ' + tail);
                await p.locator('#managedRefundConfirm').click();
                assert((await p.locator('#managedRefundError').textContent()).includes('二级密码'), '无密码未被拦截');
                assert(postUrls.length === 0, '缺二级密码仍发出了退款 POST');
                await p.locator('[data-managed-refund-cancel]').click();
                assert(!(await modal.evaluate(el => el.open)), '取消退款未关闭弹窗');
                return await adminScreenshot(p, 'P44', 'refunds-list');
            });

            await step('P44 缺失订单尾号必须禁用危险确认', async () => {
                const trigger = p.locator('[data-managed-refund-case]').first();
                const original = await trigger.getAttribute('data-order-tail');
                await trigger.evaluate(el => el.dataset.orderTail = '');
                await trigger.click();
                assert(await p.locator('#managedRefundConfirm').isDisabled(), '缺少身份回执仍可执行审核');
                assert((await p.locator('#managedRefundError').textContent()).includes('信息不完整'), '缺失信息未解释');
                await p.locator('[data-managed-refund-cancel]').click();
                await trigger.evaluate((el, value) => el.dataset.orderTail = value, original);
                assert(postUrls.length === 0, '退款弹窗验证阶段不允许 POST');
                return 'fail closed with invalid receipt';
            });
            await step('P44 三档视口无横向溢出且审核入口可见', async () => {
                for (const width of [320, 390, 1280]) {
                    await p.setViewportSize({ width, height: 844 });
                    const layout = await p.evaluate(() => ({
                        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                        heading: document.querySelectorAll('h1').length,
                    }));
                    assert(layout.overflow <= 0 && layout.heading === 1,
                        width + 'px P44 布局异常 ' + JSON.stringify(layout));
                    assert(await p.locator('[data-managed-refund-case]').first().isVisible(), '审核入口不可见');
                }
                return '320/390/1280';
            });
        }, { ctx: adminCtx });
    } finally {
        seed(['--cleanup']);
    }
}

module.exports = { register };
