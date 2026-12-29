/**
 * 交互点测 · 订单与账户组（orders / order-detail / user）。
 * Q-01 拆分自 interaction-points.js，断言语义与拆分前一致。
 */
'use strict';

const fs = require('fs');
const path = require('path');
const visualStateEvidence = require('../lib/visual-state-evidence');

async function register(ctx) {
    const { browser, BASE, FX, harness } = ctx;
    const { page, assert } = harness;
    const evidenceBase = process.env.E2E_EVIDENCE_DIR || path.join(harness.ROOT, 'tmp/e2e-screenshots');
    const evidenceDir = path.join(evidenceBase, 'lane-3');
    fs.mkdirSync(evidenceDir, { recursive: true });

    // ── orders + tabs ──
    await page(browser, 'orders', '/app/orders', async (p, step) => {
        await step('P08 GET /app/orders 截图（390x844）', async () => {
            await p.setViewportSize({ width: 390, height: 844 });
            await p.waitForSelector('.orders-page, .weui-cells', { timeout: 5000 });
            const shot = path.join(evidenceDir, 'P08-orders-390x844.png');
            await p.screenshot({ path: shot, fullPage: true });
            assert(fs.existsSync(shot), `截图未写入 ${shot}`);
            return path.basename(shot);
        });

        await step('4 行动 tab 导航', async () => {
            for (const t of ['all', 'todo', 'in_use', 'finished']) {
                const r = await p.goto(`${BASE}/app/orders?status=${t}`, { waitUntil: 'load' });
                assert(r.status() === 200, `${t} -> ${r.status()}`);
                const activeTab = p.locator('.weui-navbar__item.weui-bar__item_on').first();
                const active = await activeTab.getAttribute('href');
                const activeWeight = await activeTab.evaluate((el) => Number.parseInt(getComputedStyle(el).fontWeight, 10));
                assert(active && active.includes(`status=${t}`), `${t} 高亮错误`);
                assert(activeWeight >= 600, `${t} 激活 tab 字重被压平: ${activeWeight}`);
            }
            return '4 tab 全部 200 + 高亮';
        });
        await step('pending_use 待使用卡片', async () => {
            await p.goto(`${BASE}/app/orders?status=pending_use`, { waitUntil: 'load' });
            assert((await p.locator('.weui-media-box_text').count()) >= 1, '无卡片');
            assert((await p.locator('a.weui-form-preview__btn_primary[href*="/app/voucher/refund"]').count()) >= 1, '缺申请退款按钮');
            assert((await p.locator('a[href*="/app/publish"]').count()) === 0, '待使用卡不得再链到发布页');
            await visualStateEvidence.capture(p, 'P08', 'pending-use', 'collection-state');
            return 'ok';
        });
        await step('320–390px 退款按钮保持 44px 热区且不溢出', async () => {
            for (const width of [320, 375, 390]) {
                await p.setViewportSize({ width, height: 760 });
                await p.goto(`${BASE}/app/orders?status=pending_use`, { waitUntil: 'load' });
                const layout = await p.locator('.weui-media-box_text:has(.weui-form-preview__ft .weui-form-preview__btn)').first().evaluate((card) => {
                    const actions = card.querySelector('.weui-form-preview__ft');
                    const buttons = Array.from(actions.querySelectorAll('.weui-form-preview__btn'));
                    const cardRect = card.getBoundingClientRect();
                    const actionRect = actions.getBoundingClientRect();
                    return {
                        heights: buttons.map((button) => button.getBoundingClientRect().height),
                        actionLeft: actionRect.left,
                        actionRight: actionRect.right,
                        cardLeft: cardRect.left,
                        cardRight: cardRect.right,
                        pageOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                    };
                });
                assert(layout.heights.every((height) => height >= 44), `${width}px 按钮不足 44px: ${JSON.stringify(layout)}`);
                assert(layout.actionLeft >= layout.cardLeft - 1 && layout.actionRight <= layout.cardRight + 1 && layout.pageOverflow <= 0, `${width}px 按钮挤压/溢出: ${JSON.stringify(layout)}`);
            }
            return '320/375/390 ✓';
        });
        await step('凭证退款域可见（2026-07-02 修复：钱不蒸发）', async () => {
            // fixture refundVoucher（pending 凭证 + pending 退款单）：售后 tab 显示「退款审核中」、
            // 无「去填写/申请退款」按钮；且不再出现在待填写 tab。
            await p.goto(`${BASE}/app/orders?status=aftersales`, { waitUntil: 'load' });
            const card = p.locator(`.weui-media-box_text:has-text("${FX.refundVoucher.slice(-6)}")`);
            assert((await card.count()) === 1, '退款审核中凭证未出现在售后 tab');
            const badge = ((await card.locator('.flow-status').textContent()) || '').trim();
            assert(badge === '退款审核中', `徽章错误: ${badge}`);
            assert((await card.locator('.weui-form-preview__btn').count()) === 0, '退款域凭证不应有动作按钮');
            await visualStateEvidence.capture(p, 'P08', 'aftersales', 'collection-state');
            await p.goto(`${BASE}/app/orders?status=pending_use`, { waitUntil: 'load' });
            assert((await p.locator(`.weui-media-box_text:has-text("${FX.refundVoucher.slice(-6)}")`).count()) === 0, '退款审核中凭证不应出现在待填写 tab');
            return `badge=${badge}`;
        });
    });

    // ── order detail ──
    await page(browser, 'order-detail', `/app/order?n=${FX.paidOrder}`, async (p, step) => {
        assert(/\/order/.test(p.url()), `未停留: ${p.url()}`);
        await step('P09 GET /app/order 截图（390x844）', async () => {
            await p.setViewportSize({ width: 390, height: 844 });
            await p.waitForSelector('.order-detail-page, .weui-form-preview', { timeout: 5000 });
            const shot = path.join(evidenceDir, 'P09-order-detail-390x844.png');
            await p.screenshot({ path: shot, fullPage: true });
            assert(fs.existsSync(shot), `截图未写入 ${shot}`);
            return path.basename(shot);
        });

        await step('状态区 + 信息预览', async () => {
            assert((await p.locator('.status-banner .weui-msg__title').count()) >= 1 && (await p.locator('.weui-form-preview').count()) >= 1, '渲染不全');
            return 'ok';
        });
        await step('返回/客服导航', async () => {
            assert((await p.locator('.weui-header-left a[href="/app/orders"]').count()) === 1 && (await p.locator('.bottom-bar a[href="/app/user"]').count()) === 1, '缺导航');
            return 'ok';
        });
        await step('素材 timeline + 进度条（2026-07-02 重设计）', async () => {
            await p.locator('#benefits-timeline > summary').click();
            const items = await p.locator('.flow-benefit-timeline .timeline-item').count();
            assert(items >= 3, `timeline 节点过少: ${items}`);
            // 进度条宽度由 CSS-var 驱动：computed width 须与 aria-valuenow 同步（>0 时不得为 0px）
            const bar = p.locator('.flow-progress-fill');
            assert((await bar.count()) === 1, '缺进度条');
            const now = Number(await p.locator('[role="progressbar"]').getAttribute('aria-valuenow'));
            const width = await bar.evaluate((el) => parseFloat(getComputedStyle(el).width));
            assert(Number.isFinite(now) && now >= 0, `aria-valuenow 异常: ${now}`);
            assert(now === 0 ? width === 0 : width > 0, `进度宽度未生效: now=${now} width=${width}`);
            await visualStateEvidence.capture(p, 'P09', 'benefits-expanded', 'disclosure');
            return `nodes=${items} progress=${now}%`;
        });
        await step('交付物逐项门控且主行动跟随当前状态', async () => {
            const ready = p.locator('[data-od-id="order-detail-section-3"] a.flow-row:has(.status-done)');
            const processing = p.locator('[data-od-id="order-detail-section-3"] .flow-row:has(.status-processing)');
            assert((await ready.count()) >= 1, '已有可用素材时缺可用链接');
            assert((await processing.count()) >= 1, '生成中素材未独立展示');
            assert((await processing.locator('a').count()) === 0, '生成中素材不得带可用链接');
            const deliveryStates = await p.locator('[data-od-id="order-detail-section-3"] .flow-status').evaluateAll((nodes) => nodes.map((node) => node.getAttribute('data-status')));
            assert(deliveryStates.every((state) => ['pending', 'active', 'done', 'cancelled', 'refunded'].includes(state)), `素材徽标未消费统一状态: ${JSON.stringify(deliveryStates)}`);
            const primary = p.locator('.bottom-bar .weui-btn_primary');
            assert(((await primary.textContent()) || '').trim() === `打开${((await ready.first().locator('.weui-media-box__title').textContent()) || '').replace(/可用\s*$/, '').trim()}`, `主行动错误: ${((await primary.textContent()) || '').trim()}`);
            assert((await p.locator('a:has-text("查看客服联系方式")').count()) >= 1, '客服动作未说明真实落地');
            return `ready=${await ready.count()} processing=${await processing.count()}`;
        });
    });

}

module.exports = { register };
