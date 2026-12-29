/**
 * 交互点测 · 海报组（poster-page / poster-a4 / poster-phone）。
 * Q-01 拆分自 interaction-points.js，断言语义与拆分前一致。
 */
'use strict';

async function register(ctx) {
    const { browser, FX, harness } = ctx;
    const { page, assert } = harness;

    await page(browser, 'poster-page', `/app/poster/page/${FX.paidOrder}`, async (p, step) => {
        assert(/\/poster\/page/.test(p.url()), `未停留: ${p.url()}`);
        await step('寻宠信息 + tel + 分享 URL', async () => {
            assert((await p.locator('#poster-page-title.weui-msg__title:has-text("急寻")').count()) >= 1, '缺急寻标题');
            assert((await p.locator('.poster-info .weui-media-box').count()) >= 2, '缺走失时间线或特征信息');
            assert((await p.locator('.poster-info:has-text("最后出现在")').count()) === 1, '缺走失地点');
            assert((await p.locator('a[href^="tel:"]').count()) >= 1, '缺 tel 链接');
            assert((await p.locator('.poster-share__url').count()) >= 1, '缺分享 URL');
            return 'ok';
        });
    });
    await page(browser, 'poster-a4', `/app/poster/a4/${FX.paidOrder}`, async (p, step) => {
        await step('A4 海报渲染', async () => {
            const body = await p.textContent('body');
            assert(body && /急寻|雪球|寻宠|走失/.test(body), '无寻宠内容');
            assert((await p.locator('#a4PublicQr canvas').count()) === 1, '真实公开页二维码未生成');
            const phone = await p.locator('.a4-cta__phone a').evaluate((link) => {
                const style = getComputedStyle(link.parentElement);
                const rect = link.getBoundingClientRect();
                return {
                    height: rect.height,
                    lineHeight: Number.parseFloat(style.lineHeight),
                    scrollWidth: link.parentElement.scrollWidth,
                    clientWidth: link.parentElement.clientWidth,
                };
            });
            assert(phone.height <= phone.lineHeight * 1.25, `电话号码换行: ${JSON.stringify(phone)}`);
            assert(phone.scrollWidth <= phone.clientWidth + 1, `电话号码溢出: ${JSON.stringify(phone)}`);
            return `len=${body.length} qr=canvas phone=single-line`;
        });
        await step('合法最大文案仍打印为单页 A4', async () => {
            await p.evaluate(() => {
                const repeat = (text, length) => text.repeat(length);
                const sheet = document.querySelector('.a4-sheet');
                sheet.classList.add('a4-sheet--dense');
                sheet.setAttribute('data-print-density', 'dense');
                document.querySelector('.a4-banner__urgent').textContent = '急寻猫咪 · ' + repeat('宠', 50);
                document.querySelector('.a4-banner__title').textContent = repeat('宠', 50) + ' · ' + repeat('区', 100) + '走失';
                document.querySelector('.a4-where__value').textContent = repeat('区', 100) + ' ' + repeat('地点', 100);
                document.querySelector('.a4-section__body').textContent = repeat('留言', 250);
                const profile = document.querySelector('.a4-keyinfo');
                const values = [repeat('宠', 50), repeat('品种', 25), '母', '大型', repeat('毛色', 25), '2026-07-23 12:30', '已绝育'];
                while (profile.querySelectorAll('.a4-keyinfo__row').length < values.length) {
                    const row = document.createElement('div');
                    const label = document.createElement('span');
                    const value = document.createElement('span');
                    row.className = 'a4-keyinfo__row';
                    label.className = 'a4-keyinfo__label';
                    label.textContent = '资料';
                    value.className = 'a4-keyinfo__value';
                    row.append(label, value);
                    profile.appendChild(row);
                }
                profile.querySelectorAll('.a4-keyinfo__row').forEach((row, index) => {
                    row.querySelector('.a4-keyinfo__value').textContent = values[index] || '资料';
                });
            });
            const pdf = await p.pdf({ format: 'A4', printBackground: true, preferCSSPageSize: true });
            const pageCount = (pdf.toString('latin1').match(/\/Type\s*\/Page\b/g) || []).length;
            assert(pageCount === 1, `合法最大文案打印为 ${pageCount} 页`);
            return `${pageCount} page`;
        });
    });
    await page(browser, 'poster-phone', `/app/poster/phone/${FX.paidOrder}`, async (p, step) => {
        await step('手机海报渲染', async () => {
            const body = await p.textContent('body');
            assert(body && /急寻|雪球|寻宠|走失/.test(body), '无寻宠内容');
            return `len=${body.length}`;
        });
    });
}

module.exports = { register };
