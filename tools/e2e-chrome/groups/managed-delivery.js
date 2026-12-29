'use strict';
const fs = require('fs');
const path = require('path');

module.exports.register = async ({browser, BASE, FX, harness}) => {
    const {assert} = harness;
    await harness.page(browser, 'managed-delivery', '/app/user', async (p, step) => {
        const dir = path.join(harness.ROOT, 'tmp/e2e-screenshots/managed-delivery');
        fs.mkdirSync(dir, {recursive: true});
        async function capture(name) {
            await p.screenshot({path: path.join(dir, name + '.png'), fullPage: true});
            fs.writeFileSync(path.join(dir, name + '.json'), JSON.stringify({
                finalUrl: p.url(), title: await p.title(),
                heading: await p.locator('h1').allTextContents(),
                status: (await p.context().request.get(p.url())).status(),
                feature: 'public-delivery', entry: '/app/user'
            }, null, 2));
        }
        async function action(card, name) {
            const form = card.locator('form[data-material-public-form]').filter({has: p.locator(`input[name="action"][value="${name}"]`)});
            const id = await form.getAttribute('id');
            const management = card.locator('details.material-management');
            if (await management.count() && await management.getAttribute('open') === null) {
                await management.locator('summary').click();
            }
            const response = p.waitForResponse(r => r.url().includes('/app/user/materials/public') && r.request().method() === 'POST', {timeout: 15000})
                .then(async r => ({status: r.status(), payload: await r.json()}));
            // Only the application may refresh the stored state. A test-driven
            // goto here would hide stale public links after close/hide/recover.
            const navigation = p.waitForNavigation({waitUntil: 'domcontentloaded', timeout: 10000});
            await card.locator(`button[form="${id}"]`).click();
            const [r] = await Promise.all([response, navigation]);
            assert(r.status === 200 && r.payload.success === true, '公开操作未持久成功');
            assert(/\/app\/order\?n=/.test(p.url()), '操作后未回到本单详情');
        }
        let card;
        await step('从我的进入真实素材工作区', async () => {
            await capture('01-entry-before');
            await p.locator('[data-od-id="account-materials-entry"]').click();
            await p.waitForURL(/\/app\/(order\?n=|orders\?status=in_use)/);
            if (/\/app\/orders/.test(p.url())) {
                await p.locator('a[href*="/app/order?n="]').first().click();
                await p.waitForURL(/\/app\/order\?n=/);
            }
            card = p.locator('[data-material-card]').filter({has: p.locator(`a[href="${FX.publicPath}"]`)});
            assert(await card.count() === 1, '公开素材卡片缺失');
            const guide = card.locator('a[download][href$="FindMyCat.pdf"]');
            assert(await guide.isVisible(), '已付猫咪订单缺少指南');
            const pdf = await p.context().request.get(new URL(await guide.getAttribute('href'), p.url()).href);
            assert(pdf.status() === 200 && (await pdf.body()).subarray(0, 5).toString() === '%PDF-', '指南下载失败');
            await capture('02-workspace-after');
        });
        await step('隐藏电话后公开页立即撤销电话', async () => {
            await action(card, 'hide_contact');
            assert(await card.locator('input[name="action"][value="hide_contact"]').count() === 0, '隐藏后仍显示旧的隐藏操作');
            const publicPage = await p.context().request.get(BASE + FX.publicPath);
            assert(publicPage.status() === 200, '隐藏联系方式不应关闭公开页');
            assert(!(await publicPage.text()).includes('tel:'), '已隐藏电话仍出现在公开HTML');
            await capture('03-contact-hidden-after');
        });
        await step('关闭后旧链接不可访问', async () => {
            card = p.locator('[data-material-card]').filter({has: p.locator(`a[href="${FX.publicPath}"]`)});
            await action(card, 'close');
            const oldPage = await p.context().request.get(BASE + FX.publicPath);
            assert(oldPage.status() === 404, '关闭后的旧链接仍有效');
            assert(await p.locator(`a[href="${FX.publicPath}"]`).count() === 0, '关闭后工作区仍展示旧公开链接');
            await capture('04-closed-after');
        });
        await step('重开生成新链接且旧链接仍失效', async () => {
            card = p.locator('[data-material-card]').filter({hasText: '公开样例猫'});
            const form = card.locator('form[data-material-public-form]').filter({has: p.locator('input[name="action"][value="reopen"]')});
            assert(await form.count() === 1, '已关闭素材未提供重开入口');
            await action(card, 'reopen');
            const oldPage = await p.context().request.get(BASE + FX.publicPath);
            assert(oldPage.status() === 404, '重开重新激活了旧链接');
            const links = await p.locator('[data-material-card] a[href^="/p/"]').evaluateAll(nodes => nodes.map(a => a.getAttribute('href')));
            assert(links.some(href => href !== FX.publicPath && href !== '/p/' + FX.managedRecoveredPublicId), '未取得新公开链接');
            await capture('05-reopened-after');
        });
    }, {ctx: await browser.newContext({viewport: {width: 390, height: 844}})});
};
