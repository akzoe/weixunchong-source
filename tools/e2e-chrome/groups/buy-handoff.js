/**
 * 交互点测 · 购买交接组（home payload → checkout）。
 */
'use strict';

async function register(ctx) {
    const { browser, harness } = ctx;
    const { page, assert } = harness;

    // ── buy-handoff（首页 payload 直接进入收银台，不再经过已删除的二次确认页）──
    await page(browser, 'buy-handoff', '/app/', async (p, step) => {
        await step('首页脚本未运行时回车触发浏览器必填校验', async () => {
            const before = p.url();
            const homeScript = /\/app\/assets\/js\/pages\/home\.js(?:\?|$)/;
            await p.route(homeScript, (route) => route.fulfill({
                contentType: 'application/javascript',
                body: '',
            }), { times: 1 });
            try {
                await p.reload({ waitUntil: 'load' });
                await p.locator('#homePetName').press('Enter');
                const focusedMissingBreed = await p.evaluate(() => {
                    const field = document.activeElement;
                    return field.id === 'breedSelect' && field.validity.valueMissing;
                });
                assert(focusedMissingBreed && p.url() === before, '回车应留在首页并聚焦空品种');
            } finally {
                await p.goto(before, { waitUntil: 'load' });
            }
        });
        const fx = {
            pet_name: '橘座',
            lost_location: '望京SOHO T1 北门花坛旁',
            contact_name: '张先生',
            contact_phone: '13800138000',
            description: '橘猫，微胖，戴蓝色项圈，见到请联系',
            photo: 'https://img.weixunchong.com/uploads/e2e/confirm-pet.jpg',
        };
        let checkoutUrl = '';
        await step('POST /app/buy 全字段直接签发 checkout', async () => {
            checkoutUrl = await p.evaluate(async (d) => {
                const csrf = document.querySelector('#buyForm input[name="csrf_token"]');
                const body = new URLSearchParams({
                    csrf_token: csrf ? csrf.value : '',
                    agreement_confirmed: '1',
                    plan_type: (document.querySelector('input[name="plan_type"]:checked') || {}).value || 'standard',
                    auto_use: '1',
                    species: 'CAT',
                    pet_name: d.pet_name,
                    breed: '中华田园猫',
                    gender: '公',
                    color: '橘色',
                    size: '中型',
                    lost_date: new Date().toISOString().slice(0, 10),
                    lost_area: '北京市 朝阳区',
                    lost_location: d.lost_location,
                    contact_name: d.contact_name,
                    contact_phone: d.contact_phone,
                    description: d.description,
                });
                body.append('pay_photos[]', d.photo);
                const response = await fetch('/app/buy', { method: 'POST', body, redirect: 'follow' });
                return response.url;
            }, fx);
            assert(new URL(checkoutUrl).pathname === '/app/payment/checkout', `未直接进入收银台: ${checkoutUrl}`);
            await p.goto(checkoutUrl, { waitUntil: 'load' });
            assert((await p.locator('#paymentSelectForm').count()) === 1, '收银台表单未渲染');
            assert((await p.locator('#publishConfirmCard,#editPublishBtn').count()) === 0, '已删除的二次确认 UI 回潮');
            return `checkout=${new URL(checkoutUrl).searchParams.get('checkout_id')}`;
        });
        await step('收银台摘要与原 payload 一致', async () => {
            const subject = ((await p.locator('.checkout-summary__subject').textContent()) || '').replace(/\s+/g, ' ');
            const orderCard = ((await p.locator('.checkout-order-card').textContent()) || '').replace(/\s+/g, ' ');
            assert(subject.includes(fx.pet_name), `金额区缺宠名 ${fx.pet_name}: ${subject}`);
            assert(subject.includes('标准工具包') || subject.includes('工具包'), `金额区缺套餐名: ${subject}`);
            assert(orderCard.includes('138****8000'), `服务信息缺脱敏电话: ${orderCard}`);
            assert(!subject.includes(fx.contact_phone) && !orderCard.includes(fx.contact_phone), '收银台摘要泄漏完整联系电话');
            assert((await p.locator('body').innerText()).includes('本单保持私有'), '未授权订单必须显示私有');
            return 'pet + contact + plan + private preserved';
        });
        await step('修改信息返回首页且 checkout proof 不进 URL', async () => {
            assert((await p.locator('.checkout-back').getAttribute('href')) === '/app/', '修改信息未返回首页');
            await p.locator('.checkout-back').click();
            await p.waitForLoadState('load');
            assert(new URL(p.url()).pathname === '/app/' && new URL(p.url()).search === '', `返回目标错误: ${p.url()}`);
            return 'home';
        });
    });
}

module.exports = { register };
