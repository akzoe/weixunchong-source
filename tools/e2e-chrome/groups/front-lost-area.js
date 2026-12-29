'use strict';
const visualStateEvidence = require('../lib/visual-state-evidence');

async function register(ctx) {
    const { browser, harness } = ctx;
    const { page, assert } = harness;
    await page(browser, 'home-lost-area', '/app/', async (p, step) => {
        await p.evaluate(() => { try { sessionStorage.clear(); } catch (e) {} });
        await p.reload({ waitUntil: 'load' });
        await step('丢失地区可用纯键盘填写，弹层约束焦点并支持 Escape 回滚', async () => {
            const input = p.locator('#lostAreaInput');
            try {
                await input.focus();
            assert((await input.getAttribute('aria-haspopup')) === 'dialog', '地区输入未暴露可激活弹层语义');
            await p.keyboard.press('Enter');
            await p.waitForSelector('.weui-picker-modal[role="dialog"]', { state: 'visible', timeout: 4000 });
            if (typeof p.setViewportSize === 'function') {
                await p.setViewportSize({ width: 390, height: 844 });
            }
            assert((await input.getAttribute('aria-expanded')) === null, '原生 text input 不应伪造 aria-expanded');
            assert((await p.locator('.weui-picker-modal[role="dialog"]').getAttribute('aria-modal')) === 'true', '地区弹层未暴露 aria-modal=true');
            assert(await p.locator('.weui-picker-modal .publish-city-confirm').evaluate((el) => document.activeElement === el), '打开后焦点未进入完成按钮');
            assert((await p.locator('.weui-picker-modal .publish-city-cancel').count()) === 0, '地区弹层不应再有取消按钮');
            assert(await p.locator('#buyForm').evaluate((el) => el.inert || !!el.closest('[inert]')), '弹层打开时背景表单未 inert'); await visualStateEvidence.capture(p, 'P01', 'picker-dialog', 'modal');
            const hit = await p.evaluate(() => {
                const confirm = document.querySelector('.weui-picker-modal .publish-city-confirm').getBoundingClientRect();
                return {
                    confirmW: confirm.width,
                    confirmH: confirm.height,
                };
            });
            assert(hit.confirmW >= 44 && hit.confirmH >= 44, `完成点击边不足 44px: ${hit.confirmW}x${hit.confirmH}`);

            await p.keyboard.press('Tab');
            const firstListbox = p.locator('.weui-picker-modal [role="listbox"]').first();
            assert(await firstListbox.evaluate((el) => document.activeElement === el), '第一次 Tab 未进入地区可选列');
            const listboxLabels = () => p.evaluate(() => Array.from(
                document.querySelectorAll('.weui-picker-modal [role="listbox"]')
            ).map((el) => (el.getAttribute('aria-label') || '').trim()));
            const labelsBefore = await listboxLabels();
            assert(labelsBefore.length === 3 && labelsBefore.every((label) => label !== '')
                && new Set(labelsBefore).size === 3, `省/市/区三列缺少唯一可访问名称: ${JSON.stringify(labelsBefore)}`);
            const pickerSnapshot = async () => firstListbox.evaluate((listbox) => {
                const modal = listbox.closest('.weui-picker-modal');
                const picker = modal && modal.f7Picker;
                const columns = picker && picker.cols ? picker.cols.filter((column) => (
                    column && !column.divider && column.container && column.container[0]
                )) : [];
                const column = columns.find((candidate) => candidate.container[0] === listbox);
                const selected = listbox.querySelector('.picker-item.picker-selected');
                return {
                    mappedByContainer: !!column,
                    activeIndex: column ? column.activeIndex : -1,
                    itemCount: column && column.items ? column.items.length : 0,
                    columnValue: column ? column.value : '',
                    columnDisplayValue: column ? column.displayValue : '',
                    selectedValue: selected ? selected.getAttribute('data-picker-value') : '',
                    selectedAria: selected ? selected.getAttribute('aria-selected') : '',
                    pickerValues: picker && picker.value ? picker.value.slice() : [],
                    pickerDisplayValues: picker && picker.displayValue ? picker.displayValue.slice() : [],
                    inputValue: document.getElementById('lostAreaInput').value,
                };
            });
            const expectedIndex = (key, before) => {
                if (key === 'Home') return 0;
                if (key === 'End') return before.itemCount - 1;
                const delta = key === 'ArrowDown' || key === 'ArrowRight' ? 1 : -1;
                return Math.max(0, Math.min(before.itemCount - 1, before.activeIndex + delta));
            };
            const keyEvidence = [];
            for (const key of ['ArrowDown', 'ArrowRight', 'ArrowUp', 'ArrowLeft', 'End', 'Home']) {
                const before = await pickerSnapshot();
                assert(before.mappedByContainer, `${key} 前无法由 picker.cols[].container 映射真实列`);
                await p.keyboard.press(key);
                const after = await pickerSnapshot();
                const targetIndex = expectedIndex(key, before);
                assert(after.activeIndex === targetIndex, `${key} 未改变真实 column.activeIndex: ${before.activeIndex} -> ${after.activeIndex}`);
                assert(after.selectedValue === after.columnValue && after.selectedAria === 'true', `${key} 显示选项未与真实列同步`);
                assert(after.inputValue === before.inputValue, `${key} 滚轮只是预览，不得写入输入框`);
                assert(after.pickerValues.length === 3 && after.pickerDisplayValues.length === 3, `${key} 未保持省市区三级值`);
                keyEvidence.push(`${key}:${before.activeIndex}->${after.activeIndex}`);
            }
            assert(JSON.stringify(await listboxLabels()) === JSON.stringify(labelsBefore), '切换省份重建列后三列可访问名称丢失或改变');
            await p.keyboard.press('Escape');
            await p.waitForFunction(() => !document.querySelector('.weui-picker-modal.weui-picker-modal-visible'), null, { timeout: 4000 });
            assert((await input.inputValue()) === '', 'Escape 未回滚未确认地区');
            assert(await input.evaluate((el) => document.activeElement === el), '关闭后焦点未恢复到地区触发控件');
            assert(!(await p.locator('#buyForm').evaluate((el) => el.inert || !!el.closest('[inert]'))), '关闭后背景表单仍为 inert');

            await p.keyboard.press('Space');
            await p.waitForSelector('.weui-picker-modal[role="dialog"]', { state: 'visible', timeout: 4000 });
            await p.keyboard.press('Tab');
            await p.keyboard.press('ArrowDown');
            await p.keyboard.press('Shift+Tab');
            await p.keyboard.press('Enter');
            await p.waitForFunction(() => (document.getElementById('lostAreaInput').value || '') !== ''
                && !document.querySelector('.weui-picker-modal.weui-picker-modal-visible'), null, { timeout: 4000 });
            assert((await input.getAttribute('aria-expanded')) === null, '完成后原生 text input 不应出现 aria-expanded');
            assert(await input.evaluate((el) => document.activeElement === el), '完成后焦点未恢复到地区触发控件');
            const area = await input.inputValue();
            assert(!/(\S+)\s+\1(?:\s|$)/.test(area), `直辖市回填不得双写同名市段: '${area}'`);
            return `keys=${keyEvidence.join(' | ')}; area='${area}'`;
            } finally {
                const picker = p.locator('.weui-picker-modal');
                if (await picker.isVisible().catch(() => false)) {
                    await p.keyboard.press('Escape');
                    await p.waitForFunction(() => {
                        const input = document.getElementById('lostAreaInput');
                        const form = document.getElementById('buyForm');
                        return input && !document.querySelector('.weui-picker-modal.weui-picker-modal-visible')
                            && form && !form.inert && !form.closest('[inert]');
                    }, null, { timeout: 4000 });
                }
            }
        });
        await step('遮罩外点击 → 容器真实退场且下个字段可正常操作（#465）', async () => {
            // 回归锚点：打开动画未走完就点遮罩时，WeUI $.closePicker 依赖的
            // transitionend 不派发，.weui-picker-container 残留成全屏遮罩拦截点击。
            // 在 390/320 两个宽度连开连关，断言容器移除 + 背景解 inert + 下个字段可点。
            const input = p.locator('#lostAreaInput');
            for (const width of [390, 320]) {
                if (typeof p.setViewportSize === 'function') {
                    await p.setViewportSize({ width, height: 844 });
                }
                await input.click();
                await p.waitForSelector('.weui-picker-modal.weui-picker-modal-visible', { state: 'visible', timeout: 4000 });
                // 不等打开动画结束，立刻点面板外暗色遮罩区
                await p.mouse.click(10, 400);
                await p.waitForFunction(
                    () => !document.querySelector('.weui-picker-modal.weui-picker-modal-visible'),
                    null,
                    { timeout: 4000 }
                );
                await p.waitForFunction(
                    () => !document.querySelector('.weui-picker-container'),
                    null,
                    { timeout: 2000 }
                ).catch(() => { throw new Error(`width=${width} 遮罩容器残留未退场`); });
                assert(!(await p.locator('#buyForm').evaluate((el) => el.inert || !!el.closest('[inert]'))), `width=${width} 关闭后背景表单仍为 inert`);
                assert(await input.evaluate((el) => document.activeElement === el), `width=${width} 取消后焦点未归位到地区输入`);
                // 不只是读 input 值：真实点击下个字段并确认焦点到位
                await p.locator('#homePetName').click({ timeout: 3000 });
                assert(await p.locator('#homePetName').evaluate((el) => document.activeElement === el), `width=${width} 遮罩残留拦截了下个字段点击`);
            }
            return 'backdrop click → container removed + next field usable @390/320';
        });

        await step('必填校验失败保留地区显示值及完整提交语义', async () => {
            for (const region of [
                ['11', '1101', '110101', '北京市 东城区', '北京市 北京市 东城区'],
                ['12', '1201', '120101', '天津市 和平区', '天津市 天津市 和平区'],
                ['31', '3101', '310101', '上海市 黄浦区', '上海市 上海市 黄浦区'],
                ['50', '5001', '500101', '重庆市 万州区', '重庆市 重庆市 万州区'],
                ['13', '1301', '130102', '河北省 石家庄市 长安区', '河北省 石家庄市 长安区'],
            ]) {
                await p.locator('#lostAreaInput').click();
                await p.waitForSelector('.weui-picker-modal.weui-picker-modal-visible');
                await p.evaluate((codes) => {
                    const picker = document.querySelector('.weui-picker-modal').f7Picker;
                    picker.setValue(codes);
                }, region.slice(0, 3));
                await p.locator('.publish-city-confirm').click();
                await p.waitForFunction(() => !document.querySelector('.weui-picker-container'));
                assert(await p.locator('#lostAreaInput').inputValue() === region[3], '选择后的显示值错误');
                await p.locator('#buyForm button[type="submit"]').click();
                assert(await p.locator('#buyForm').evaluate((el) => el.classList.contains('app-show-required')), '必填校验未失败，后面的地区断言不可信');
                assert(await p.locator('#lostAreaInput').inputValue() === region[3], '校验失败重写了可见地区');
                assert(await p.locator('#lostAreaInput').getAttribute('data-stored-label') === region[4], '完整省市区语义丢失');
            }
            return 'four municipalities + normal province preserve display/canonical labels after rejected submit';
        });

    });
}

module.exports = { register };
