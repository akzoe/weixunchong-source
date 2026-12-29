/** Legacy voucher after-sales interactions, isolated from claim/refund flows. */
'use strict';

const visualStateEvidence = require('../lib/visual-state-evidence');

async function register(ctx) {
    const { browser, FX, harness } = ctx;
    const { page, assert, clickViaLabel, assertTextareaCaretAtTextEnd } = harness;

    // ── aftersales apply ──
    await page(browser, 'aftersales', `/app/aftersales?order_number=${FX.paidOrder}`, async (p, step) => {
        assert(/\/aftersales/.test(p.url()), `未停留: ${p.url()}`);
        await step('漏选提交后错误摘要优先聚焦，真实选择控件可感知错误', async () => {
            await Promise.all([
                p.waitForNavigation({waitUntil: 'load', timeout: 20000}),
                p.locator('form[action^="/app/aftersales"]').evaluate((form) => form.requestSubmit()),
            ]);
            const summary = p.locator('#aftersalesErrorSummary');
            await summary.waitFor({ state: 'visible', timeout: 10000 });
            assert((await summary.count()) === 1, '漏选后未渲染错误摘要');
            assert(await summary.evaluate((el) => document.activeElement === el), '存在多条错误时焦点未优先落到错误摘要');

            const issueControls = p.locator('input[name="aftersales_issue_type[]"]');
            assert((await issueControls.count()) > 0, '问题类型 checkbox 缺失');
            const issueSemantics = await issueControls.evaluateAll((controls) => controls.map((control) => ({
                invalid: control.getAttribute('aria-invalid'),
                describedby: control.getAttribute('aria-describedby'),
            })));
            assert(issueSemantics.every((item) => item.invalid === 'true' && item.describedby === 'aftersalesIssueTypeError'), `问题类型错误未落到真实 checkbox: ${JSON.stringify(issueSemantics)}`);

            const requestGroup = p.locator('#requestTypeGroup');
            assert((await requestGroup.getAttribute('role')) === 'radiogroup', '处理方式容器不是实际 radiogroup');
            assert((await requestGroup.getAttribute('aria-invalid')) === 'true', '处理方式错误未落到 radiogroup');
            assert((await requestGroup.getAttribute('aria-describedby')) === 'aftersalesRequestTypeError', 'radiogroup 未关联处理方式错误');
            const requestSemantics = await p.locator('input[name="aftersales_request_type"]').evaluateAll((controls) => controls.map((control) => ({
                invalid: control.getAttribute('aria-invalid'),
                describedby: control.getAttribute('aria-describedby'),
            })));
            assert(requestSemantics.every((item) => item.invalid === 'true' && item.describedby === 'aftersalesRequestTypeError'), `处理方式错误未落到真实 radio: ${JSON.stringify(requestSemantics)}`);
            await visualStateEvidence.capture(p, 'P15', 'validation-error', 'validation');
            return 'summary focused + controls invalid/described';
        });
        await step('售后先选择处理方式且客服入口说明真实落地', async () => {
            assert(await p.locator('#aftersalesDetails').evaluate((el) => el.hidden), '未选目的时不应显示详情字段');
            assert(((await p.locator('#aftersalesDetailsStatus').textContent()) || '').includes('请先选择处理方式，再填写说明'), '初始引导须先选择处理方式再填写说明');
            assert((await p.locator('.weui-header-right a[href="/app/user"]:has-text("客服")').count()) === 1, '客服入口未说明落地页或发生重复');
            return 'handling first + explicit support destination';
        });
        await step('首次选择处理方式前资金后果 live region 已开启并完成播报文本更新', async () => {
            const status = p.locator('#aftersalesDetailsStatus');
            assert((await status.getAttribute('role')) === 'status', '资金后果区域缺 status 语义');
            assert((await status.getAttribute('aria-live')) === 'polite', '首次文本变化前 live region 尚未开启');
            const contact = p.locator('input[name="aftersales_request_type"][value="尽快与我联系"]');
            await clickViaLabel(contact);
            await p.waitForFunction(() => document.getElementById('aftersalesDetailsStatus').textContent.includes('不会发起退款'), undefined, { timeout: 3000 });
            assert(((await status.textContent()) || '').includes('不会发起退款'), '首次选择未更新资金后果播报文本');
            return 'aria-live=polite before change + no-refund consequence';
        });
        const initialRequest = p.locator('input[name="aftersales_request_type"]').first();
        await clickViaLabel(initialRequest);
        await p.waitForFunction(() => { const el = document.getElementById('aftersalesDetails'); return !!el && !el.hidden; }, undefined, { timeout: 3000 });
        await step('问题说明点击按落点放置光标', async () => assertTextareaCaretAtTextEnd(p, '#aftersalesDescription'));
        await step('问题类型可多选', async () => {
            const boxes = p.locator('input[name="aftersales_issue_type[]"]');
            assert((await boxes.count()) >= 2, '复选项不足');
            const targets = await boxes.evaluateAll((inputs) => inputs.map((input) => {
                const label = input.labels && input.labels[0];
                const rect = label ? label.getBoundingClientRect() : null;
                return rect ? { width: rect.width, height: rect.height } : null;
            }));
            assert(targets.every((target) => target && target.width >= 44 && target.height >= 44), `问题类型可见 label 不足 44px: ${JSON.stringify(targets)}`);
            await clickViaLabel(boxes.nth(0));
            await clickViaLabel(boxes.nth(1));
            assert((await boxes.nth(0).isChecked()) && (await boxes.nth(1).isChecked()), '多选失败');
            return `labels=${targets.length} min-height=${Math.min(...targets.map((target) => target.height))}px`;
        });
        await step('诉求选「部分退款」揭示金额输入', async () => {
            const partial = p.locator('input[name="aftersales_request_type"][value="部分退款"]');
            assert((await partial.count()) >= 1, '无部分退款选项');
            await clickViaLabel(partial);
            // 等揭示（事件驱动，替代固定 sleep）
            await p.waitForFunction(() => { const el = document.getElementById('partialRefundAmount'); return !!el && !el.hidden; }, undefined, { timeout: 3000 });
            assert(await p.locator('#partialRefundAmount').evaluate((el) => !el.hidden), '金额未揭示');
            await visualStateEvidence.capture(p, 'P15', 'partial-refund', 'conditional-form');
            return '已揭示';
        });
        await step('切回全额退款隐藏金额输入', async () => {
            const others = p.locator('input[name="aftersales_request_type"]');
            const cnt = await others.count();
            let switched = false;
            for (let i = 0; i < cnt; i++) {
                if ((await others.nth(i).getAttribute('value')) !== '部分退款') { await clickViaLabel(others.nth(i)); switched = true; break; }
            }
            assert(switched, '无其它诉求项');
            // 等隐藏（事件驱动，替代固定 sleep）
            await p.waitForFunction(() => { const el = document.getElementById('partialRefundAmount'); return !!el && el.hidden; }, undefined, { timeout: 3000 });
            assert(await p.locator('#partialRefundAmount').evaluate((el) => el.hidden), '金额未隐藏');
            return '已隐藏';
        });
        await step('隐藏的非法金额退出约束校验、切回恢复（#478 三模式回归）', async () => {
            const form = p.locator('form[action^="/app/aftersales"]');
            assert(await form.evaluate((f) => !f.hasAttribute('novalidate')), '表单不得置 novalidate 绕过校验');
            const amount = p.locator('#aftersalesRequestAmount');
            const partial = p.locator('input[name="aftersales_request_type"][value="部分退款"]');
            const contact = p.locator('input[name="aftersales_request_type"][value="尽快与我联系"]');
            const full = p.locator('input[name="aftersales_request_type"][value="全额退款"]');
            const probe = () => amount.evaluate((el) => ({
                disabled: el.disabled,
                willValidate: el.willValidate,
                underflow: el.validity.rangeUnderflow,
                overflow: el.validity.rangeOverflow,
                stepMismatch: el.validity.stepMismatch,
                formValid: el.form.checkValidity(),
            }));

            await clickViaLabel(partial);
            await p.waitForFunction(() => { const el = document.getElementById('partialRefundAmount'); return !!el && !el.hidden; }, undefined, { timeout: 3000 });
            const paidMax = parseFloat((await amount.getAttribute('max')) || '0');

            // 部分退款模式下：0 / 负数 / 超支付额 / 步长错 逐一被原生约束拦截
            await amount.fill('0');
            let s = await probe();
            assert(s.disabled === false && s.willValidate === true && s.underflow === true && s.formValid === false, `0 元未拦截: ${JSON.stringify(s)}`);
            await amount.fill('-5');
            s = await probe();
            assert(s.disabled === false && s.underflow === true && s.formValid === false, `负数未拦截: ${JSON.stringify(s)}`);
            await amount.fill(String(paidMax + 1));
            s = await probe();
            assert(s.disabled === false && s.overflow === true && s.formValid === false, `超支付额未拦截: ${JSON.stringify(s)}`);
            await amount.fill('1.005');
            s = await probe();
            assert(s.disabled === false && s.stepMismatch === true && s.formValid === false, `步长错未拦截: ${JSON.stringify(s)}`);

            // 「尽快与我联系」：金额框退出约束校验，隐藏的 1.005 不得再阻断
            await clickViaLabel(contact);
            await p.waitForFunction(() => document.getElementById('aftersalesRequestAmount').disabled === true, undefined, { timeout: 3000 });
            s = await probe();
            assert(s.disabled === true && s.willValidate === false && s.formValid === true, `联系人工仍被隐藏非法金额阻断: ${JSON.stringify(s)}`);

            // 「全额退款」同样不被隐藏非法金额阻断
            await clickViaLabel(full);
            s = await probe();
            assert(s.disabled === true && s.willValidate === false && s.formValid === true, `全额退款仍被隐藏非法金额阻断: ${JSON.stringify(s)}`);

            // 切回「部分退款」：恢复 min/max/step 校验，遗留非法值重新拦截
            await clickViaLabel(partial);
            await p.waitForFunction(() => document.getElementById('aftersalesRequestAmount').disabled === false, undefined, { timeout: 3000 });
            s = await probe();
            assert(s.disabled === false && s.willValidate === true && s.formValid === false, `切回部分退款后非法金额未恢复拦截: ${JSON.stringify(s)}`);

            await amount.fill('1.00');
            s = await probe();
            assert(s.formValid === true, `合法金额仍被拦截: ${JSON.stringify(s)}`);
            return '0/-5/max+1/1.005 拦截；联系+全额不阻断；切回恢复；合法可提交';
        });
        await step('说明与手机号可填', async () => {
            await p.fill('#aftersalesDescription', '素材有误，请协助处理。');
            await p.fill('#aftersalesContactPhone', '13800138000');
            assert((await p.inputValue('#aftersalesContactPhone')) === '13800138000', '填写失败');
            return 'ok';
        });
        await step('提交同步 busy、disabled 与 loading 语义', async () => {
            await p.evaluate(() => {
                document.querySelector('form[action^="/app/aftersales"]').addEventListener('submit', (event) => event.preventDefault(), { capture: true, once: true });
            });
            await p.click('form[action^="/app/aftersales"] button[type="submit"]');
            await p.waitForFunction(() => {
                const button = document.querySelector('form[action^="/app/aftersales"] button[type="submit"]');
                return button && button.disabled && button.getAttribute('aria-busy') === 'true' && button.getAttribute('aria-disabled') === 'true' && button.classList.contains('weui-btn_loading') && !!button.querySelector('.weui-loading');
            }, undefined, { timeout: 3000 });
            await visualStateEvidence.capture(p, 'P15', 'submit-busy', 'loading');
            return 'busy semantics ✓';
        });
    });

}

module.exports = { register };
