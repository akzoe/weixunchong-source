'use strict'; const visualStateEvidence = require('../lib/visual-state-evidence'); async function register(ctx) { // 交互点测 · 前台表单组（home）。
    const { browser, FX, harness } = ctx;
    const { page, rec, assert, clickViaLabel, assertTextareaCaretAtTextEnd, evaluateAgreementLabelAlignment, assertAgreementLabelAlignment } = harness;
    await page(browser, 'home', '/app/', async (p, step) => {
        await p.evaluate(() => { try { sessionStorage.clear(); } catch (e) {} });
        await p.reload({ waitUntil: 'load' });
        await step('空必填提交被拦截（不跳转+出错）', async () => {
            const before = p.url();
            await p.locator('#homePetName').press('Enter');
            await p.waitForFunction(() => document.querySelectorAll('#buyForm .app-is-error, #buyForm [aria-invalid="true"]').length > 0, null, { timeout: 3000 });
            assert(p.url().split('#')[0] === before.split('#')[0], `页面发生导航：${p.url()}`); await visualStateEvidence.capture(p, 'P01', 'validation-error', 'validation');
            return '已拦截';
        });
        await step('缺照片提交 → 照片区 section 级错误可见', async () => {
            // 回归锚点：data-od-id 曾被污染成 "photos-section pass"，home.js 的
            // querySelector 命不中 → markSectionError 静默失效，缺照片时无任何红框文案。
            const panelError = await p.locator('[data-od-id="photos-section"] .app-uploader-panel.app-is-error').count();
            const errText = ((await p.locator('[data-od-id="photos-section"] .app-section-error').textContent().catch(() => '')) || '').trim();
            assert(panelError >= 1, '缺照片提交后 uploader-panel 无 is-error（section 错误提示失效）');
            assert(errText.includes('照片'), `section-error 文案缺失：'${errText}'`);
            return errText;
        });
        await step('物种卡片单选互斥 + is-active', async () => {
            assert((await p.locator('#sizeSelect option:not([value=""])').allTextContents()).join('|') === '小型（不足 10 公斤）|中型（10 至 25 公斤）|大型（超过 25 公斤）', '狗狗体型范围错误');
            await p.click('[data-toggle-group="species"] [data-toggle-item]:has(input[value="CAT"])');
            assert((await p.isChecked('input[name="species"][value="CAT"]')) && !(await p.isChecked('input[name="species"][value="DOG"]')), '互斥失败');
            const active = await p.locator('[data-toggle-group="species"] [data-toggle-item]:has(input[value="CAT"])').evaluate((el) => el.classList.contains('app-is-active'));
            assert(active, 'CAT 卡片缺 is-active');
            return 'CAT 选中';
        });
        await step('物种切换联动品种/毛色/体型选项', async () => {
            const breeds = await p.locator('#breedSelect option').evaluateAll((els) => els.map((e) => e.value));
            assert(breeds.includes('狸花猫') && !breeds.includes('金毛'), `品种未联动 CAT：${breeds.slice(0, 4).join(',')}…`);
            const ranges = await p.locator('#sizeSelect option:not([value=""])').allTextContents();
            assert(ranges.join('|') === '小型（不足 3 公斤）|中型（3 至 6 公斤）|大型（超过 6 公斤）', `体型文案未联动 CAT：${ranges}`);
            return '品种/体型已联动';
        });
        await step('单选卡组键盘可达：Tab 进组/方向键切换/焦点环可见（#466）', async () => {
            // 回归锚点：weuix .weui-form-checkbox 是 visibility:hidden 0×0，Tab 全组跳过。
            // 恢复不可见实盒焦点后，Tab 每组只停靠选中项，方向键原生切换且联动不回归。
            for (const width of [390, 320]) {
                await p.setViewportSize({ width, height: 844 });
                await p.click('label[for="homeSpeciesDog"]');
                await p.locator('#homePetName').focus();
                await p.keyboard.press('Shift+Tab');
                const speciesFocus = await p.evaluate(() => ({
                    name: document.activeElement.name, checked: document.activeElement.checked,
                }));
                assert(speciesFocus.name === 'species' && speciesFocus.checked, `w=${width} Shift+Tab 未停靠 species 组选中项`);
                const outline = await p.evaluate(() => {
                    const card = document.activeElement.closest('.app-selector-card');
                    const cs = card ? getComputedStyle(card) : null;
                    return cs ? `${cs.outlineStyle} ${cs.outlineWidth}` : 'none';
                });
                assert(outline.includes('solid') && !outline.includes('0px'), `w=${width} 单选卡焦点环不可见：${outline}`);
                await p.keyboard.press('ArrowDown');
                assert(await p.locator('.app-selector-card.app-is-active #homeSpeciesCat:checked:focus').count() === 1,
                    `w=${width} ArrowDown 未切到猫或焦点与选中样式不同步`);
                const price = async () => ((await p.textContent('.app-home-submit-price')) || '').trim();
                const before = await price();
                await p.locator('#homeDescription').focus();
                await p.keyboard.press('Tab');
                assert(await p.locator('#homePlanstandard:checked:focus').count() === 1, `w=${width} Tab 未停靠标准版`);
                await p.keyboard.press('ArrowDown');
                assert(await p.locator('.app-plan-card.app-is-active #homePlanenhanced:checked:focus').count() === 1,
                    `w=${width} 高级版焦点或选中样式异常`);
                const after = await price();
                assert(before === '¥138' && after === '¥198', `w=${width} 工具包价格联动异常：${before} -> ${after}`);
                await p.click('label[for="homeSpeciesDog"]');
                await p.click('label[for="homePlanstandard"]');
            }
            await p.setViewportSize({ width: 1280, height: 900 });
            return 'tab->checked stop, arrows switch, ring visible, price syncs @390/320';
        });
        await step('照片上传 → 计数/缩略图/隐藏域三联动', async () => {
            let observedRequest = false;
            const uploadAdapter = async (route) => {
                const request = route.request();
                const headers = request.headers();
                const body = request.postData() || '';
                assert(request.method() === 'POST', `上传 method=${request.method()}`);
                assert(new URL(request.url()).pathname === '/app/upload/h5', `上传 URL=${request.url()}`);
                assert((headers['content-type'] || '').includes('multipart/form-data'), `上传 Content-Type=${headers['content-type'] || ''}`);
                assert((headers['x-csrf-token'] || '') !== '', '上传缺 X-CSRF-Token');
                assert(body.includes('name="csrf_token"') && body.includes(headers['x-csrf-token']), 'multipart 缺 CSRF body 字段');
                assert(body.includes('name="imgbase64"') && body.includes('data:image/'), 'multipart 缺非空 imgbase64 data URI');
                const uploadTokenMatch = body.match(/name="upload_token"\r?\n\r?\n([^\r\n]+)/);
                assert(uploadTokenMatch && uploadTokenMatch[1].trim().split('.').length === 3, 'multipart 缺有效形状的签名 upload_token');
                observedRequest = true;
                await route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify({ src: 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADElEQVR42mNk+M/wHwAF/gL+pcpWAAAAAElFTkSuQmCC' }),
                });
            };
            await p.route('**/app/upload/h5', uploadAdapter);
            const png = Buffer.from(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
                'base64'
            );
            try {
                await p.setInputFiles('#photoInput', { name: 'pet.png', mimeType: 'image/png', buffer: png });
                await p.waitForFunction(() => document.getElementById('photoCount').textContent === '1', null, { timeout: 8000 });
                assert(observedRequest, '上传 controlled adapter 未观察到请求');
                assert((await p.locator('#uploaderFiles .weui-uploader__file').count()) === 1, '缩略图未渲染');
                const hidden = await p.locator('#photoHiddenFields input[name="pay_photos[]"]').evaluateAll((els) => els.map((e) => e.value));
                assert(hidden.length === 1 && hidden[0] !== '', '隐藏域 pay_photos[] 未同步');
                return `src=${hidden[0].slice(0, 40)}`;
            } finally {
                await p.unroute('**/app/upload/h5', uploadAdapter);
            }
        });
        await step('form12 缩略图确认删除 → 取消 → 查看大图 → 删除回零', async () => {
            const thumb = p.locator('#uploaderFiles li[data-index]');
            await thumb.click();
            await p.click('#photoRemoveDialog[open] [data-photo-action=cancel]');
            assert(await thumb.evaluate(el => el === document.activeElement) && (await p.textContent('#photoCount')) === '1', '取消应保留照片和焦点');
            await thumb.press('Enter');
            await p.click('#photoRemoveDialog[open] [data-photo-action=preview]');
            await p.waitForSelector('.app-gallery', { timeout: 3000 });
            const galleryCoversViewport = await p.evaluate(() => {
                const r = document.getElementById('photoGallery').getBoundingClientRect();
                return r.x <= 0 && r.y <= 0 && r.width >= window.innerWidth && r.height >= window.innerHeight;
            });
            assert(galleryCoversViewport, '照片预览层打开后未全屏覆盖视口');
            await p.click('.app-gallery-delete');
            await p.click('#photoRemoveDialog[open] [data-photo-action=delete]');
            await p.waitForFunction(() => document.getElementById('photoCount').textContent === '0', null, { timeout: 4000 });
            assert((await p.locator('#photoHiddenFields input').count()) === 0, '删除后隐藏域未清空');
            const draftPhotos = await p.evaluate(() => JSON.parse(sessionStorage.getItem('wxc_home_form')).pay_photos);
            assert(Array.isArray(draftPhotos) && draftPhotos.length === 0, '删除后草稿仍有照片');
            await p.reload({ waitUntil: 'load' });
            assert((await p.locator('#uploaderFiles li, #photoHiddenFields input').count()) === 0 && (await p.textContent('#photoCount')) === '0', '刷新后已删除的照片被回填');
            assert(await p.isVisible('.weui-uploader__input-box'), '删除后不能继续选图');
            return '删除联动 OK';
        });
        for (const [name, mimeType] of [['notes.txt', 'text/plain'], ['broken.jpg', 'image/jpeg']]) {
            await step(name + ' 不得停在上传中', async () => {
                await p.setInputFiles('#photoInput', { name, mimeType, buffer: Buffer.from('not a picture') });
                await p.waitForFunction(() => {
                    const failed = document.querySelector('#uploaderFiles .weui-uploader__file.app-is-upload-failed');
                    const uploading = document.querySelector('#uploaderFiles .weui-uploader__file.app-is-uploading');
                    const count = document.getElementById('photoCount');
                    return !!failed && !uploading && count && count.textContent === '0';
                }, null, { timeout: 4000 });
                const failed = p.locator('#uploaderFiles .weui-uploader__file.app-is-upload-failed');
                const label = (await failed.getAttribute('aria-label')) || '';
                assert(/失败/.test(label), `失败说明缺失：${label}`);
                assert((await p.locator('#photoHiddenFields input[name="pay_photos[]"]').count()) === 0, '失败项不得写入提交照片字段');
                await failed.locator('.app-uploader-status').click();
                assert((await p.locator('#photoGallery[open], #photoRemoveDialog[open]').count()) === 0, '失败项不应打开预览或删除确认框');
                await p.click('#uploaderFiles .app-file-clear');
                await p.waitForFunction(() => document.querySelectorAll('#uploaderFiles .weui-uploader__file').length === 0, null, { timeout: 3000 });
                return name + ' failed and removed';
            });
        }
        await step('手机号非法输入 blur → 字段级错误', async () => {
            await p.fill('#homeContactPhone', '123');
            await p.locator('#homeContactPhone').blur();
            const hasErr = await p.locator('#homeContactPhone').evaluate((el) => el.closest('.app-form-field').classList.contains('app-is-error'));
            assert(hasErr, '非法手机号 blur 后无 is-error');
            await p.fill('#homeContactPhone', '');
            return 'is-error ✓';
        });
        await step('手机号粘贴带空格/+86 在截断前归一化为 11 位（#467）', async () => {
            const pastePhone = async (text) => {
                await p.fill('#homeContactPhone', '');
                await p.locator('#homeContactPhone').evaluate((el, value) => {
                    el.focus();
                    const event = new Event('paste', { bubbles: true, cancelable: true });
                    Object.defineProperty(event, 'clipboardData', {
                        value: { getData: () => value },
                    });
                    el.dispatchEvent(event);
                }, text);
            };
            await pastePhone('138 0013 8000');
            assert((await p.inputValue('#homeContactPhone')) === '13800138000', '空格粘贴未归一化为 11 位');
            await pastePhone('+86 138-0013-8000');
            assert((await p.inputValue('#homeContactPhone')) === '13800138000', '+86 粘贴未归一化为 11 位');
            await p.fill('#homeContactPhone', '13800138000');
            assert((await p.inputValue('#homeContactPhone')) === '13800138000', '直接输入 11 位被改写');
            await p.fill('#homeContactPhone', '');
            return 'paste normalize keeps 11 digits';
        });
        await step('照片上传框键盘焦点环可见（#468）', async () => {
            await p.locator('#photoInput').focus();
            const ring = await p.evaluate(() => {
                const box = document.querySelector('.app-home-page .weui-uploader__input-box');
                const input = document.getElementById('photoInput');
                if (!box || !input) return 'missing';
                const cs = getComputedStyle(box);
                return {
                    focusVisible: input.matches(':focus-visible'),
                    outline: `${cs.outlineStyle} ${cs.outlineWidth} ${cs.outlineColor}`,
                };
            });
            assert(ring.focusVisible, `photoInput 未进入 :focus-visible：${JSON.stringify(ring)}`);
            assert(ring.outline.includes('solid') && !ring.outline.includes('0px'), `上传卡焦点环不可见：${JSON.stringify(ring)}`);
            return 'uploader focus-within ring visible';
        });
        await step('正文计数器联动', async () => {
            await p.fill('#homeDescription', '走失猫咪');
            assert((await p.textContent('#descriptionCount')) === '4', 'count 不符');
            return 'count=4';
        });
        await step('单页全部区块可见且草稿刷新保持', async () => {
            const hiddenSections = await p.locator('#buyForm > .app-home-form-section[hidden]').count();
            assert(hiddenSections === 0, `仍有 ${hiddenSections} 个表单区块被分步隐藏`);
            await p.evaluate(() => {
                const field = document.getElementById('homePetName');
                field.value = '单页保留测试';
                field.dispatchEvent(new Event('input', { bubbles: true }));
            });
            await p.reload({ waitUntil: 'load' });
            assert(!/#step-/.test(p.url()), `单页不应写入步骤 hash: ${p.url()}`);
            assert((await p.inputValue('#homePetName')) === '单页保留测试', '刷新后草稿字段丢失');
            return 'all sections visible + draft preserved';
        });
        const planCount = await p.locator('[data-toggle-group="plan_type"] [data-toggle-item]').count();
        await step('标准版和高级版新购，区分服务期与公开期', async () => {
            const text = await p.innerText('#homeStepPlan');
            assert(planCount === 2 && await p.isChecked('#homePlanstandard'), '应提供两档并默认标准版');
            assert(text.includes('¥138') && text.includes('高级版') && text.includes('¥198'), '售价与开放版本不符');
            assert(text.includes('服务期 3 天') && text.includes('服务期 7 天') && text.includes('自公开起 30 天'), '期限说明不完整');
            await p.click('label[for="homePlanenhanced"]');
            assert(await p.textContent('.app-home-submit-price') === '¥198', '点击高级版后价格未更新');
            await p.reload({ waitUntil: 'load' });
            assert(await p.isChecked('#homePlanenhanced') && await p.textContent('.app-home-submit-price') === '¥198', '刷新后高级版或价格丢失');
            await p.click('label[for="homePlanstandard"]');
            assert(await p.isChecked('#homePlanstandard') && await p.textContent('.app-home-submit-price') === '¥138', '切回标准版后价格未恢复');
            return 'standard ¥138 / enhanced ¥198';
        });
        await step('旧草稿中的未知套餐不能清空默认选择', async () => {
            await p.evaluate(() => {
                const draft = JSON.parse(sessionStorage.getItem('wxc_home_form'));
                draft.plan_type = 'retired';
                sessionStorage.setItem('wxc_home_form', JSON.stringify(draft));
            });
            await p.reload({ waitUntil: 'load' });
            assert(await p.isChecked('#homePlanstandard') && await p.textContent('.app-home-submit-price') === '¥138', '未知草稿套餐应保留默认标准版');
            assert(await p.inputValue('#homePetName') === '单页保留测试', '未知套餐不应丢弃其他字段');
        });
        const infoRowCount = await p.locator('.app-plan-cmp__row--info').count();
        assert(infoRowCount > 0, '首页缺少权益说明按钮');
        if (infoRowCount >= 1) {
            await step('权益说明 planSheet 弹层开合 + aria-expanded', async () => {
                const row = p.locator('.app-plan-cmp__row--info').first();
                await row.click();
                await p.waitForSelector('#planSheet.weui-popup__container--visible', { timeout: 4000 });
                assert((await row.getAttribute('aria-expanded')) === 'true', '展开行未同步 aria-expanded=true');
                const body = ((await p.textContent('#planSheetBody')) || '').trim();
                assert(body !== '', '弹层正文为空'); await visualStateEvidence.capture(p, 'P01', 'benefits-dialog', 'modal');
                await p.click('#planSheet .close-popup');
                await p.waitForFunction(
                    () => !document.getElementById('planSheet').classList.contains('weui-popup__container--visible'),
                    null,
                    { timeout: 4000 }
                );
                await p.waitForFunction(
                    () => Array.from(document.querySelectorAll('.app-plan-cmp__row--info')).every((r) => r.getAttribute('aria-expanded') !== 'true'),
                    null,
                    { timeout: 4000 }
                ).catch(() => { throw new Error('关闭后 aria-expanded 未复位'); });
                return body.slice(0, 24);
            });
            await step('权益说明弹层连续开关不残留可见态（#469）', async () => {
                const rows = p.locator('.app-plan-cmp__row--info');
                const count = await rows.count();
                const closeBtn = p.locator('#planSheet .close-popup');
                const waitClosed = async () => {
                    await p.waitForFunction(
                        () => {
                            const sheet = document.getElementById('planSheet');
                            return sheet && sheet.hidden && sheet.inert
                                && !sheet.classList.contains('weui-popup__container--visible');
                        },
                        null,
                        { timeout: 4000 }
                    );
                };
                const assertClosed = async (label) => {
                    const state = await p.evaluate(() => {
                        const sheet = document.getElementById('planSheet');
                        return {
                            hidden: !sheet || sheet.hidden,
                            inert: !sheet || sheet.inert === true,
                            visibleClass: !!(sheet && sheet.classList.contains('weui-popup__container--visible')),
                        };
                    });
                    assert(state.hidden && state.inert && !state.visibleClass, `${label} 关闭后残留：${JSON.stringify(state)}`);
                };
                for (let i = 0; i < Math.min(count, 12); i += 1) {
                    await rows.nth(i).click();
                    await closeBtn.waitFor({ state: 'visible', timeout: 4000 });
                    await closeBtn.click();
                    await waitClosed();
                }
                await assertClosed('paced');
                for (let i = 0; i < 12; i += 1) {
                    await rows.nth(i % count).click();
                    await closeBtn.waitFor({ state: 'visible', timeout: 4000 });
                    await closeBtn.click();
                    await waitClosed();
                }
                await assertClosed('rapid');
                return '12 paced + 12 rapid close without leftover visible sheet';
            });
        } else {
            rec('home · 权益说明 planSheet 弹层开合', true, `跳过（info 行=${infoRowCount}）`);
        }
        await step('漏填条数字等于列出的项且含协议', async () => {
            await p.evaluate(() => {
                const fill = (id, value) => {
                    const el = document.getElementById(id);
                    if (!el) return;
                    el.value = value;
                    el.dispatchEvent(new Event('input', { bubbles: true }));
                    el.dispatchEvent(new Event('change', { bubbles: true }));
                };
                const pickFirst = (id) => {
                    const el = document.getElementById(id);
                    if (!el) return;
                    const option = Array.from(el.options).find((item) => item.value);
                    if (option) el.value = option.value;
                    el.dispatchEvent(new Event('change', { bubbles: true }));
                };
                fill('homePetName', '豆包');
                pickFirst('breedSelect');
                pickFirst('homeGenderSelect');
                pickFirst('colorSelect');
                pickFirst('sizeSelect');
                fill('homeLostLocation', '朝阳公园北门');
                fill('homeContactName', '张先生');
                fill('homeContactPhone', '13800138000');
                fill('homeDescription', '走失猫咪请联系');
                const agreement = document.getElementById('agreementConfirmed');
                if (agreement) agreement.checked = false;
                const publicAuth = document.getElementById('autoPublicAuthorized');
                if (publicAuth) publicAuth.checked = false;
            });
            await p.click('#lostAreaInput');
            await p.locator('.weui-picker-modal[role="dialog"]').waitFor({ state: 'visible' });
            await p.locator('.weui-picker-modal .publish-city-confirm').click();
            await p.waitForFunction(() => document.getElementById('lostAreaInput').value !== '' && !document.querySelector('.weui-picker-modal.weui-picker-modal-visible'));
            assert((await p.textContent('#photoCount')) === '0', '本步须在零张成功照片下提交');
            const before = p.url();
            await p.locator('#buyForm').evaluate((form) => form.requestSubmit());
            const banner = await p.waitForFunction(() => {
                const tip = document.querySelector('.weui-toptips');
                return tip && (tip.textContent || '').trim() ? (tip.textContent || '').trim() : null;
            }, null, { timeout: 3000 });
            const text = await banner.jsonValue();
            const countMatch = text.match(/^请检查以下 (\d+) 项。/);
            assert(countMatch, `多项错误须显示总数：${text}`);
            const listed = text.slice(countMatch[0].length).split('、').filter(Boolean);
            const count = Number(countMatch[1]);
            assert(count === listed.length, `漏填条数字 ${count} 与列出的 ${listed.length} 项不一致：${text}`);
            assert(listed.some((item) => item.includes('协议')), `未勾协议时清单须含协议：${text}`);
            assert(listed.some((item) => item.includes('照片')), `零张照片时清单须含照片：${text}`);
            assert(!listed.some((item) => item.includes('公开')), `可选公开授权不得进入漏填清单：${text}`);
            assert(p.url().split('#')[0] === before.split('#')[0], `漏填后离开了首页：${p.url()}`);
            await p.locator('label[for="agreementConfirmed"]').click({ position: { x: 8, y: 8 } });
            await p.locator('#buyForm').evaluate((form) => form.requestSubmit());
            const afterAgree = await p.waitForFunction(() => {
                const tip = document.querySelector('.weui-toptips');
                const text = tip ? (tip.textContent || '').trim() : '';
                return text && !text.includes('协议') ? text : null;
            }, null, { timeout: 3000 });
            const photoOnly = await afterAgree.jsonValue();
            assert(photoOnly.includes('照片') && !photoOnly.includes('请检查以下'), `勾协议后应只剩照片：${photoOnly}`);
            await p.locator('label[for="agreementConfirmed"]').click({ position: { x: 8, y: 8 } });
            assert(!(await p.isChecked('#agreementConfirmed')), '下一步仍需从未经勾选的协议开始');
            return text;
        });
        await step('协议勾选可切换', async () => {
            if (await p.isChecked('#agreementConfirmed')) {
                await p.locator('label[for="agreementConfirmed"]').click({ position: { x: 8, y: 8 } });
            }
            assert(!(await p.isChecked('#agreementConfirmed')), '协议切换测试必须从未勾选开始');
            const publicAlign = await evaluateAgreementLabelAlignment(p, 'autoPublicAuthorized');
            assertAgreementLabelAlignment(publicAlign, '自动公开协议');
            const consentAlign = await evaluateAgreementLabelAlignment(p, 'agreementConfirmed');
            assertAgreementLabelAlignment(consentAlign, '已阅读并同意');
            await p.focus('#agreementConfirmed');
            await p.keyboard.press('Tab');
            await p.keyboard.press('Shift+Tab');
            assert(await p.locator('#agreementConfirmed').evaluate((checkbox) => document.activeElement === checkbox), '键盘未回到首页协议 checkbox');
            const focusOutline = await p.locator('#agreementConfirmed').evaluate((input) => getComputedStyle(input).outlineStyle);
            assert(focusOutline === 'solid', '首页协议 indicator 未显示 focus-visible 样式');
            await p.locator('label[for="agreementConfirmed"]').click({ position: { x: 8, y: 8 } });
            assert(await p.isChecked('#agreementConfirmed'), '协议未勾选');
            return `public Δ${publicAlign.deltaY.toFixed(1)}px consent Δ${consentAlign.deltaY.toFixed(1)}px`;
        });
    });
}
module.exports = { register };
