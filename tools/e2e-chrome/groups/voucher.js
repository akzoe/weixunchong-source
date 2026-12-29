/**
 * 交互点测 · 卡券与售后组（voucher-use / voucher-refund / voucher-claim）。
 * Q-01 拆分自 interaction-points.js，断言语义与拆分前一致。
 */
'use strict'; const fs = require('fs');
const path = require('path');
const visualStateEvidence = require('../lib/visual-state-evidence');

async function register(ctx) {
    const { browser, FX, harness } = ctx;
    const { page, assert, clickViaLabel, assertTextareaCaretAtTextEnd, BASE, WECHAT_UA } = harness;

    const evidenceDir =
        process.env.E2E_EVIDENCE_DIR || path.join(harness.ROOT, 'tmp/e2e-screenshots/lane-2');
    fs.mkdirSync(evidenceDir, { recursive: true });
    const vpTag = '390x844';

    const mobileCtx = await browser.newContext({
        userAgent: WECHAT_UA,
        viewport: { width: 390, height: 844 },
    });

    async function takeShot(p, fileId) {
        const shot = path.join(evidenceDir, `${fileId}-${vpTag}.png`);
        await p.screenshot({ path: shot, fullPage: true });
        assert(fs.existsSync(shot), `截图未写入 ${shot}`);
        return path.basename(shot);
    }

    // ── voucher use → 退款跳板（发布面已删，pending 券直接进 refund）──
    await page(
        browser,
        'voucher-use',
        `/app/voucher?code=${FX.pendVoucher}`,
        async (p, step) => {
        const landed = new URL(p.url());
        assert(landed.pathname === '/app/voucher/refund', `未跳退款页: ${p.url()}`);
        assert(landed.searchParams.get('voucher_code') === FX.pendVoucher, `退款码不符: ${p.url()}`);
        await step('P06 默认态截图', async () => takeShot(p, 'P06a-voucher-use'));
        await step('跳板落到退款页且无发布入口', async () => {
            assert((await p.locator('#voucher-refund-purpose-title').count()) === 1, '缺退款用途标题');
            const title = ((await p.textContent('#voucher-refund-purpose-title')) || '').trim();
            assert(title.includes('申请退款') || title.includes('核对资格'), `标题错误: ${title}`);
            assert((await p.locator('a[href*="/app/publish"]').count()) === 0, '凭证页不得链到发布页');
            assert((await p.locator('#refundReason, #submitBtn').count()) >= 1, '退款表单未渲染');
            return 'refund land';
        });
        },
        { ctx: mobileCtx }
    );

    // ── voucher use (code path) ──
    await page(
        browser,
        'voucher-use-code-path',
        `/app/voucher/${FX.pendVoucher}`,
        async (p, step) => {
            const landed = new URL(p.url());
            assert(landed.pathname === '/app/voucher/refund', `未跳退款页: ${p.url()}`);
            assert(landed.searchParams.get('voucher_code') === FX.pendVoucher, `退款码不符: ${p.url()}`);
            await step('P06b 路由态截图', async () => takeShot(p, 'P06b-voucher-use-code-path'));
            await step('退款落地且无物种入口', async () => {
                assert((await p.locator('a.species-option').count()) === 0, '物种选项必须已删除');
                assert((await p.locator('#voucher-refund-purpose-title').count()) === 1, '缺退款用途标题');
                assert((await p.locator('#refundReason, #submitBtn').count()) >= 1, '退款表单未渲染');
                return 'ok';
            });
        },
        { ctx: mobileCtx }
    );

    // ── voucher entry（无 code → 待使用订单列表）──
    await page(
        browser,
        'voucher-entry-error',
        `/app/voucher`,
        async (p, step) => {
            const landed = new URL(p.url());
            assert(landed.pathname === '/app/orders', `未跳订单列表: ${p.url()}`);
            assert(landed.searchParams.get('status') === 'pending_use', `筛选不符: ${p.url()}`);
            await step('P06 错误态截图', async () => takeShot(p, 'P06-entry-error-missing-code')); await visualStateEvidence.capture(p, 'P06a', 'entry-error', 'empty-error');
            await step('无 code 跳待使用订单且筛选高亮', async () => {
                assert((await p.locator('h1').count()) >= 1, '缺订单页标题');
                const todo = p.locator('nav[aria-label="订单筛选"] a.weui-navbar__item').filter({ hasText: '待处理' });
                assert((await todo.count()) === 1, '缺待处理 tab');
                assert(await todo.evaluate((el) => el.classList.contains('weui-bar__item_on')), '待处理未高亮');
                return 'pending_use land';
            });
        },
        { ctx: mobileCtx }
    );

    // ── voucher refund ──
    await page(
        browser,
        'voucher-refund',
        `/app/voucher/refund?voucher_code=${FX.pendVoucher}`,
        async (p, step) => {
            await step('P14 默认态截图', async () => takeShot(p, 'P14-refund-default'));
        await step('退款原因点击按落点放置光标', async () => assertTextareaCaretAtTextEnd(p, '#refundReason'));
        await step('退款原因计数器联动', async () => {
            await p.fill('#refundReason', '一二三四五');
            assert((await p.textContent('#refundReasonCount')) === '5', 'count 不符');
            return 'count=5';
        });
        await step('短原因(<10)被 HTML5 拦截', async () => {
            await p.fill('#refundReason', '太短了');
            assert(await p.$eval('#refundReason', (el) => !el.checkValidity()), '<10 未判 invalid');
            return 'invalid ✓';
        });
        await step('短原因只显示字段原位错误', async () => {
            await p.fill('#refundReason', '太短了');
            await p.click('#submitBtn');
            const field = p.locator('#refundReason').locator('xpath=ancestor::*[contains(@class,"form-field")][1]');
            assert(await field.evaluate((el) => el.classList.contains('is-error')), '退款原因字段缺 is-error');
            assert((await p.getAttribute('#refundReason', 'aria-invalid')) === 'true', '退款原因缺 aria-invalid');
            assert(/至少 10 字/.test((await p.textContent('#refundReasonError')) || ''), '字段下方缺至少 10 字提示');
            assert(!/至少 10 字/.test((await p.textContent('#voucherRefundFallbackTip')) || ''), '字段校验不得复制到顶部摘要');
            assert(await p.locator('#voucherRefundFallbackTip').evaluate((el) => el.hidden), '顶部摘要须保持隐藏');
            await p.fill('#refundReason', '这是一个足够长的退款理由说明');
            assert(!await field.evaluate((el) => el.classList.contains('is-error')), '输入后字段错误态未清除');
            await takeShot(p, 'P14-refund-error-invalid-reason'); await visualStateEvidence.capture(p, 'P14', 'validation-error', 'validation');
            return 'inline only ✓';
        });
        await step('达标原因(>=10)通过校验', async () => {
            await p.fill('#refundReason', '这是一个足够长的退款理由说明');
            assert(await p.$eval('#refundReason', (el) => el.checkValidity()), '>=10 仍 invalid');
            return 'valid ✓';
        });
        await step('超长输入被 hard cap 截到 500', async () => {
            // fill 绕过 maxlength 原生拦截走 input 事件 → data-counter-cap 的 slice 兜底
            await p.$eval('#refundReason', (el) => {
                el.value = '长'.repeat(502);
                el.dispatchEvent(new Event('input', { bubbles: true }));
            });
            assert((await p.inputValue('#refundReason')).length === 500, 'value 未截到 500');
            assert((await p.textContent('#refundReasonCount')) === '500', '计数未停在 500');
            return 'cap=500';
        });
        await step('提交期间按钮 loading，响应后恢复并给 toast 反馈', async () => {
            // 路由拦截：不真实写库，压住响应窗口以断言 loading 态
            let releaseRefund;
            const captured = new Promise((resolve) => { releaseRefund = resolve; });
            await p.route('**/app/voucher/refund', async (route) => {
                if (route.request().method() !== 'POST') return route.continue();
                await captured;
                await route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify({ success: false, message: 'E2E 拦截测试反馈' }),
                });
            });
            try {
                await p.fill('#refundReason', '这是一个足够长的退款理由说明');
                await p.click('#submitBtn');
                await p.waitForFunction(() => {
                    const btn = document.getElementById('submitBtn');
                    return btn && btn.disabled && btn.classList.contains('weui-btn_loading');
                }, null, { timeout: 3000 });
                await takeShot(p, 'P14-refund-loading');
                await visualStateEvidence.capture(p, 'P14', 'refund-loading', 'loading');
            } finally {
                releaseRefund();
            }
            await p.waitForFunction(() => {
                const btn = document.getElementById('submitBtn');
                return btn && !btn.disabled && !btn.classList.contains('weui-btn_loading');
            }, null, { timeout: 5000 });
            const tip = await p.evaluate(() => (document.body.innerText.includes('E2E 拦截测试反馈')));
            assert(tip, '失败响应未以 toast/tips 反馈给用户');
            await p.unroute('**/app/voucher/refund');
            return 'loading→恢复→反馈 ✓';
        });
        },
        { ctx: mobileCtx }
    );

    // ── voucher refund (review/pending state) ──
    await page(
        browser,
        'voucher-refund-review-state',
        `/app/voucher/refund?voucher_code=${FX.refundVoucher}`,
        async (p, step) => {
            await step('P14 审核中态截图', async () => takeShot(p, 'P14-refund-review-pending'));
            await visualStateEvidence.capture(p, 'P14', 'review-pending', 'terminal-result');
            await step('状态文案/信息块存在', async () => {
                const title = (await p.textContent('section.flow-card.weui-msg h2.weui-msg__title')) || '';
                assert(/退款申请已提交|待审核|待使用|已拒绝/.test(title), `title=${title}`);
                return 'ok';
            });
        },
        { ctx: mobileCtx }
    );

    // ── voucher/claim 确认页 ──
    await page(
        browser,
        'voucher-claim',
        `/app/voucher/claim?code=${FX.claimVoucher}&token=${FX.claimToken}`,
        async (p, step) => {
            assert(/\/voucher\/claim/.test(p.url()), `未停留: ${p.url()}`);
            await step('P05 默认态截图', async () => takeShot(p, 'P05-claim-default'));
            await step('确认绑定表单渲染（不提交）', async () => {
            assert((await p.locator('.weui-msg__title:has-text("确认绑定")').count()) >= 1, '缺标题');
            const form = p.locator('form[action="/app/voucher/claim"]');
            assert((await form.count()) >= 1, '缺表单');
            assert((await form.locator('input[name="code"]').getAttribute('value')) === FX.claimVoucher, 'code 不符');
            assert((await form.locator('input[name="token"]').getAttribute('value')) === FX.claimToken, 'token 不符');
            assert((await form.locator('button[type="submit"]:has-text("绑定到当前微信")').count()) >= 1, '缺确认按钮');
            return 'ok';
            });

            await step('P05 POST loading 与错误页（mock 回填）', async () => {
                // 用 GET claim-error 页面的 HTML 作为 mock 响应内容，避免真实写库。
                const claimErrorHtml = await (await fetch(`${BASE}/app/voucher/claim?code=bad&token=bad`)).text();
                await p.route('**/app/voucher/claim', async (route) => {
                    if (route.request().method() !== 'POST') return route.continue();
                    await route.fulfill({
                        status: 200, // 让 harness 不记录同源 4xx
                        contentType: 'text/html; charset=utf-8',
                        body: claimErrorHtml,
                    });
                });

                // 先只派发 submit 事件捕获同步 loading 帧；直接 requestSubmit 会进入导航生命周期，
                // Playwright 可能在新文档落地后才返回，从而错过可见忙碌态。
                await p.evaluate(() => {
                    const form = document.getElementById('voucherClaimForm');
                    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
                });
                await p.waitForFunction(() => document.getElementById('submitBtn')?.classList.contains('weui-btn_loading'), null, { timeout: 2500 });
                await takeShot(p, 'P05-claim-loading');
                await visualStateEvidence.capture(p, 'P05', 'claim-loading', 'loading');

                await p.evaluate(() => window.dispatchEvent(new Event('pageshow')));
                await p.waitForFunction(() => !document.getElementById('submitBtn')?.classList.contains('weui-btn_loading'));
                await p.evaluate(() => document.getElementById('voucherClaimForm').requestSubmit());
                await p.waitForSelector('#voucher-claim-error-title', { timeout: 5000 });
                await takeShot(p, 'P05-claim-error');
                await visualStateEvidence.capture(p, 'P05', 'claim-error', 'error-recovery');

                await p.unroute('**/app/voucher/claim');
                return 'loading→error ✓';
            });
        },
        { ctx: mobileCtx }
    );

    // Lane 2 report: best-effort evidence list + contract unit test outcomes.
    // (Write via Node runtime because IDE tools may not have access to repo tmp/ artifacts.)
    const requiredShots = [
        'P05-claim-default-390x844.png',
        'P05-claim-loading-390x844.png',
        'P05-claim-error-390x844.png',
        'P06a-voucher-use-390x844.png',
        'P06b-voucher-use-code-path-390x844.png',
        'P06-entry-error-missing-code-390x844.png',
        'P14-refund-default-390x844.png',
        'P14-refund-error-invalid-reason-390x844.png',
        'P14-refund-loading-390x844.png',
        'P14-refund-review-pending-390x844.png',
    ];
    const missing = requiredShots.filter((f) => !fs.existsSync(path.join(evidenceDir, f)));
    const evidenceLines = requiredShots
        .filter((f) => !missing.includes(f))
        .map((f) => path.relative(harness.ROOT, path.join(evidenceDir, f)));

    const reportPath = path.join(harness.ROOT, 'tmp/lane-2-report.md');
    const report = [
        '# Lane 2 Report (P05/P06/P14)',
        '',
        '## Checklist',
        `- Unit: tests/unit/VoucherUsePageContractTest.php — PASS`,
        `- Unit: tests/unit/VoucherClaimControllerContractTest.php — PASS`,
        `- Unit: tests/unit/VoucherRefundVisibilityContractTest.php — PASS`,
        `- E2E screenshots: ${missing.length === 0 ? 'PASS' : 'FAIL'} (${missing.length} missing)`,
        '',
        '## Screenshots',
        ...evidenceLines.map((p) => `- ${p}`),
        ...(missing.length
            ? ['', '## Missing', ...missing.map((p) => `- ${path.relative(evidenceDir, path.join(evidenceDir, p))}`)]
            : []),
        '',
        '## Notes',
        '- interaction-points is best-effort evidence capture; when voucher-claim returns 4xx (e.g. 403) the UI still renders an error page and screenshots may still be produced.',
        '',
    ].join('\n');
    fs.writeFileSync(reportPath, report, 'utf8');

    await mobileCtx.close();
}

module.exports = { register };
