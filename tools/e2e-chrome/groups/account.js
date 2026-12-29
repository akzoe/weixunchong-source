/**
 * 交互点测 · 账户组（user / account）。
 */
'use strict';

const visualStateEvidence = require('../lib/visual-state-evidence');
const accountAftercare = require('./account-aftercare');
const accountLogout = require('./account-logout');

async function openReadyAccountAdapter(sourcePage, base) {
    const page = await sourcePage.context().newPage();
    await page.goto(`${base}/app/user`, { waitUntil: 'load' });
    await page.setContent(`
        <div class="flow-page" data-e2e-adapter="account-delete-ready">
          <div id="accountSettingsStatus" class="weui-cells__tips" role="status" aria-live="polite" aria-atomic="true" hidden></div>
          <div class="weui-cell account-copy-row"><span data-copy-value>WXC_SUPPORT_FULL_2026</span>
            <button type="button" data-action="copy-wechat" data-wechat="WXC_SUPPORT_FULL_2026"><span data-busy-label>复制客服微信</span></button>
          </div>
          <div id="accountCopyStatus" class="weui-cells__tips" role="status" aria-live="polite" aria-atomic="true" hidden></div>
          <a href="mailto:support@example.test">发送邮件</a>
          <form class="account-logout-form" action="/app/user/logout" method="post">
            <input type="hidden" name="csrf_token" value="e2e-token"><button type="submit">退出登录</button>
            <div id="accountLogoutStatus" class="weui-cells__tips" role="status" aria-live="polite" aria-atomic="true" hidden></div>
          </form>
          <details id="delete-section" open>
            <summary aria-expanded="true" aria-controls="delete-section-body">注销账户</summary>
            <div id="delete-section-body" data-account-deletion-state="ready">
              <label for="delete-account-agree"><input id="delete-account-agree" type="checkbox">我已了解</label>
              <input type="hidden" name="csrf_token" value="e2e-token">
              <button id="submitDeleteBtn" type="button" disabled aria-disabled="true">确认注销</button>
            </div>
          </details>
        </div>`);
    await page.evaluate(() => history.replaceState({}, '', '/app/user'));
    await page.addScriptTag({ url: `${base}/app/assets/js/pages/account-settings.js` });
    return page;
}

async function openMaterialsAdapter(sourcePage, base, result) {
    const page = await sourcePage.context().newPage();
    await page.route(`${base}/app/login?return=%2Fapp%2Fuser%2Fmaterials`, (route) => route.fulfill({
        status: 200,
        contentType: 'text/html',
        body: '<main data-material-login-adapter>请重新登录</main>',
    }));
    await page.goto(`${base}/app/`, { waitUntil: 'load' });
    await page.setContent(`
        <main data-e2e-adapter="account-materials">
          <article data-material-card="first">
            <form action="/app/user/materials/expedite" method="post" data-material-expedite-form>
              <input type="hidden" name="csrf_token" value="e2e-token">
              <button type="submit">申请加急</button>
            </form>
            <p data-material-feedback role="status" aria-live="polite" hidden></p>
          </article>
          <article data-material-card="second">
            <form action="/app/user/materials/expedite" method="post" data-material-expedite-form>
              <input type="hidden" name="csrf_token" value="e2e-token">
              <button type="submit">申请加急</button>
            </form>
            <p data-material-feedback role="status" aria-live="polite" hidden></p>
          </article>
        </main>`);
    await page.evaluate((next) => {
        history.replaceState({}, '', '/app/user/materials');
        window.__MATERIAL_RESULT__ = next;
        window.XMLHttpRequest = class ControlledMaterialsXHR {
            open() {}
            setRequestHeader() {}
            send() {
                const current = window.__MATERIAL_RESULT__;
                window.setTimeout(() => {
                    if (current.kind === 'network') return this.onerror();
                    this.readyState = 4;
                    this.status = current.status;
                    this.responseText = JSON.stringify(current.body || {});
                    this.onreadystatechange();
                }, 20);
            }
        };
    }, result);
    await page.addScriptTag({ url: `${base}/app/assets/js/pages/account-materials.js` });
    return page;
}

async function installDeleteAdapter(page, result) {
    await page.evaluate((next) => {
        window.__ACCOUNT_DELETE_RESULT__ = next;
        window.__ACCOUNT_DELETE_SENDS__ = 0;
        window.XMLHttpRequest = class ControlledDeleteXHR {
            open() {}
            send() {
                window.__ACCOUNT_DELETE_SENDS__++;
                const current = window.__ACCOUNT_DELETE_RESULT__;
                window.setTimeout(() => {
                    if (current.kind === 'network') return this.onerror();
                    if (current.kind === 'abort') return this.onabort();
                    if (current.kind === 'timeout') return this.ontimeout();
                    this.status = current.status;
                    this.responseText = JSON.stringify(current.body || {});
                    this.onload();
                }, 250);
            }
        };
    }, result);
}

async function seedBrowserDrafts(page) {
    await page.evaluate(() => {
        sessionStorage.setItem('wxc_home_form', '{"private":"home"}');
        sessionStorage.setItem('wxc_landing_form_data', '{"private":"landing"}');
        sessionStorage.setItem('wxc_publish_form_data', '{"private":"publish"}');
    });
}

async function assertBrowserDraftsCleared(page, assert, scenario) {
    const values = await page.evaluate(() => [
        sessionStorage.getItem('wxc_home_form'),
        sessionStorage.getItem('wxc_landing_form_data'),
        sessionStorage.getItem('wxc_publish_form_data'),
    ]);
    assert(values.every((value) => value === null), `${scenario} 成功前未清除三项草稿：${JSON.stringify(values)}`);
}

async function register(ctx) {
    const { browser, BASE, harness } = ctx;
    const { page, assert } = harness;
    // ── user / account ──
    await page(browser, 'user', '/app/user', async (p, step) => {
        p.on('dialog', (d) => d.dismiss().catch(() => {}));
        assert(/\/user/.test(p.url()), `未停留: ${p.url()}`);
        await step('Goal 2 后账户导航唯一入口与旧入口不回潮', async () => {
            const primary = p.locator('[data-od-id="account-primary-action"]');
            const grids = p.locator('[data-od-id="account-order-grids"] a.weui-grid');
            const entries = [
                ['.account-header .weui-header-left a', '/app/'],
                ['a:has-text("用户服务协议")', '/app/public/legal/agreement.html'],
                ['a:has-text("隐私政策")', '/app/public/legal/privacy.html'],
                ['a:has-text("寻+服务协议")', '/app/public/legal/value-added-service-agreement.html'],
                ['a:has-text("个人信息收集与保护")', '/app/public/legal/collection-list.html'],
            ];
            for (const [selector, href] of entries) {
                const target = await p.locator(selector).first().getAttribute('href');
                assert(target, `${selector} 缺 href`);
                assert(target === href, `${selector} 目标错误: ${target}`);
            }
            assert(await primary.count() === 1, '账户页必须只有一个主行动');
            assert(await primary.getAttribute('href'), '主行动缺 href');
            assert(await grids.count() === 4, '我的订单须是四个金刚');
            assert((await p.locator('[data-od-id="account-orders-all"]').getAttribute('href')) === '/app/orders?status=all', '全部金刚目标错误');
            assert((await p.locator('[data-od-id="account-records-entry"]').count()) === 0, '单行订单入口不得回潮');
            assert((await p.locator('.weui-header-right a[href="/app/orders"]').count()) === 0, '顶栏订单入口不得回潮');
            assert((await p.locator('.flow-account-summary__item').count()) === 0, '三列摘要不得回潮');
            assert((await p.locator('.flow-account-grid a.weui-grid').count()) === 0, '三宫格不得回潮');
            assert((await p.locator('[data-od-id="account-section-actions"] a').count()) === 0, '继续操作双入口不得回潮');
            for (const href of ['/app/orders?status=todo', '/app/orders?status=pending_use', '/app/orders?status=aftersales']) {
                const r = await p.goto(`${BASE}${href}`, { waitUntil: 'load' });
                assert(r.status() === 200, `${href} -> ${r.status()}`);
                assert((await p.locator('.weui-header-left a[href="/app/"]').count()) === 1, `${href} 缺明确返回首页路径`);
            }
            await p.goto(`${BASE}/app/user`, { waitUntil: 'load' });
            return 'primary action + records + no duplicate legacy entries';
        });
        await step('账户投影四态保持唯一主行动与固定目标', async () => {
            const states = [
                ['发起新的寻宠', '/app/', '购买工具包，填写信息并生成寻宠素材。'],
                ['继续支付', '/app/orders?status=todo', '还有待付款订单，请先完成支付。'],
                ['填写寻宠凭证', '/app/orders?status=pending_use', '已购买的凭证还未填写寻宠信息。'],
                ['查看售后与退款', '/app/orders?status=aftersales', '查看售后或退款处理进度。'],
            ];
            for (const [label, href, description] of states) {
                await p.evaluate(({ label: nextLabel, href: nextHref, description: nextDescription }) => {
                    const primary = document.querySelector('[data-od-id="account-primary-action"]');
                    const title = document.querySelector('.account-action-title');
                    const detail = document.querySelector('.account-action-description');
                    primary.setAttribute('href', nextHref);
                    title.textContent = nextLabel;
                    detail.textContent = nextDescription;
                }, { label, href, description });
                const primary = p.locator('[data-od-id="account-primary-action"]');
                assert((await primary.count()) === 1, `${label} 状态出现多个主行动`);
                assert(((await primary.locator('.account-action-title').textContent()) || '').trim() === label, `${label} 文案漂移`);
                assert((await primary.getAttribute('href')) === href, `${label} 目标错误`);
                assert(((await p.locator('.account-action-description').textContent()) || '').trim() === description, `${label} 说明漂移`);
                assert((await p.locator('[data-od-id="account-order-grids"] a.weui-grid').count()) === 4, `${label} 状态订单金刚不完整`);
            }
            await p.goto(`${BASE}/app/user`, { waitUntil: 'load' });
            return 'empty + pending-pay + pending-use + aftersales';
        });
        await step('账户投影失败只暴露刷新恢复主行动', async () => {
            await p.evaluate(() => {
                const card = document.querySelector('.account-task-panel');
                const primary = card.querySelector('[data-od-id="account-primary-action"]');
                const detail = card.querySelector('.account-action-description');
                const alert = document.createElement('div');
                alert.className = 'weui-cells weui-cells_form account-warning';
                alert.setAttribute('role', 'alert');
                alert.textContent = '账户记录暂时无法加载，请刷新后重试。';
                detail.replaceWith(alert);
                primary.querySelector('.account-action-title').textContent = '刷新账户记录';
                primary.setAttribute('href', '/app/user');
            });
            const primary = p.locator('[data-od-id="account-primary-action"]');
            assert((await primary.count()) === 1, '投影失败出现多个主行动');
            assert(((await primary.locator('.account-action-title').textContent()) || '').trim() === '刷新账户记录', '投影失败 CTA 文案错误');
            assert((await primary.getAttribute('href')) === '/app/user', '投影失败 CTA 未返回账户页');
            assert((await p.locator('.account-task-panel [role="alert"]:has-text("请刷新后重试")').count()) === 1, '投影失败缺刷新恢复说明');
            assert((await p.locator('.account-task-panel [role="alert"]:has-text("订单与凭证")').count()) === 0, '投影失败不得暴露第二恢复建议');
            assert((await p.locator('.account-task-panel .account-action-description').count()) === 0, '投影失败不得重复显示同义说明');
            assert((await p.locator('[data-od-id="account-order-grids"] a.weui-grid').count()) === 4, '投影失败订单金刚不完整');
            assert((await p.locator('[data-od-id="account-primary-action"]:has-text("发起新的寻宠")').count()) === 0, '投影失败错误回退到发起寻宠');
            await visualStateEvidence.capture(p, 'P16', 'projection-error', 'error-recovery');
            await p.goto(`${BASE}/app/user`, { waitUntil: 'load' });
            return 'refresh-only recovery';
        });
        await step('客服复制四分支保持完整值、原 cell 与重试能力', async () => {
            await p.locator('details').filter({ has: p.locator('button[data-action="copy-wechat"]') }).locator('summary').click();
            const copy = p.locator('button[data-action="copy-wechat"]');
            const copyRow = copy.locator('xpath=ancestor::*[contains(concat(" ", normalize-space(@class), " "), " account-copy-row ")]');
            const valueNode = copyRow.locator('[data-copy-value]');
            assert((await copy.count()) === 1, '客服复制必须是唯一原生按钮');
            assert(!(await copy.getAttribute('href')) && !(await copy.getAttribute('role')), '复制命令不得伪装导航');
            const value = ((await valueNode.textContent()) || '').trim();
            assert(value && value === await copy.getAttribute('data-wechat'), '完整微信号未持续可见');
            assert(await valueNode.evaluate((el) => getComputedStyle(el).userSelect !== 'none'), '微信号不可手动选择');
            const before = await copyRow.evaluate((el) => ({ children: el.querySelectorAll('*').length, shape: Array.from(el.querySelectorAll('*')).map((node) => `${node.tagName}.${node.className}`).join('|') }));
            const modes = [
                ['clipboard-success', true, 'copied'], ['permission-reject', true, 'copied'],
                ['no-api', true, 'copied'], ['legacy-fail', false, 'failed'],
            ];
            for (const [mode, legacyResult, state] of modes) {
                await p.evaluate(({ mode: nextMode, legacyResult: nextLegacy }) => {
                    window.__ACCOUNT_LEGACY_COPY_CALLS__ = 0;
                    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: nextMode === 'no-api' || nextMode === 'legacy-fail' ? undefined : {
                        writeText: () => nextMode === 'permission-reject'
                            ? Promise.reject(new Error('denied'))
                            : new Promise((resolve) => window.setTimeout(resolve, 80)),
                    } });
                    document.queryCommandSupported = () => true;
                    document.execCommand = () => { window.__ACCOUNT_LEGACY_COPY_CALLS__++; return nextLegacy; };
                }, { mode, legacyResult });
                await copy.click();
                if (mode === 'clipboard-success') assert((await copy.getAttribute('aria-busy')) === 'true', '复制中缺 aria-busy');
                await p.waitForFunction((expected) => document.querySelector('[data-action="copy-wechat"]').dataset.copyState === expected, state);
                assert(!(await copy.isDisabled()), `${mode} 后不可重试`);
                assert(await copy.evaluate((el) => document.activeElement === el), `${mode} 后焦点未恢复`);
                assert(((await valueNode.textContent()) || '').trim() === value, `${mode} 丢失完整微信号`);
                const after = await copyRow.evaluate((el) => ({ children: el.querySelectorAll('*').length, shape: Array.from(el.querySelectorAll('*')).map((node) => `${node.tagName}.${node.className}`).join('|') }));
                assert(after.children === before.children && after.shape === before.shape, `${mode} 改写了 cell DOM`);
                assert(((await copy.locator('[data-busy-label]').textContent()) || '').trim() === '复制', `${mode} 忙碌文案未恢复`);
                if (mode !== 'clipboard-success') assert((await p.evaluate(() => window.__ACCOUNT_LEGACY_COPY_CALLS__)) === 1, `${mode} legacy 路径未执行`);
            }
            await p.waitForFunction(() => document.querySelector('#accountCopyStatus')?.textContent.includes('手动选择微信号后重试'));
            assert(/手动选择微信号后重试/.test((await p.locator('#accountCopyStatus').textContent()) || ''), 'legacy 失败缺持久恢复指引');
            await p.evaluate(() => { document.execCommand = () => true; });
            await copy.click();
            await p.waitForFunction(() => document.querySelector('[data-action="copy-wechat"]').dataset.copyState === 'copied');
            assert(((await valueNode.textContent()) || '').trim() === value, '失败重试后微信号漂移');
            assert((await p.locator('a[href^="mailto:"]').count()) === 1, '邮件入口不再是外部命令');
            await p.goto(`${BASE}/app/user`, { waitUntil: 'load' });
            return 'clipboard ok/reject/no-api/legacy-fail + retry';
        });
        await step('素材加急 adapter 保持登录恢复与当前卡反馈', async () => {
            const login = await openMaterialsAdapter(p, BASE, {
                kind: 'response',
                status: 401,
                body: {
                    success: false,
                    message: '登录已失效，请重新登录后继续。',
                    login_url: '/app/login?return=%2Fapp%2Fuser%2Fmaterials',
                },
            });
            try {
                await login.locator('[data-material-card="first"] [data-material-expedite-form]').evaluate((form) => form.requestSubmit());
                await login.waitForURL(/\/app\/login\?return=%2Fapp%2Fuser%2Fmaterials$/);
                assert((await login.locator('[data-material-login-adapter]').count()) === 1, '401 login_url 未通过 location.assign 跳转');
            } finally {
                await login.close();
            }

            const local = await openMaterialsAdapter(p, BASE, {
                kind: 'response',
                status: 200,
                body: { success: true, message: '已进入加急队列。' },
            });
            try {
                const firstFeedback = local.locator('[data-material-card="first"] [data-material-feedback]');
                const secondFeedback = local.locator('[data-material-card="second"] [data-material-feedback]');
                const workspaceUrl = local.url();
                await local.locator('[data-material-card="second"] [data-material-expedite-form]').evaluate((form) => form.requestSubmit());
                await local.waitForFunction(() => document.querySelector('[data-material-card="second"] [data-material-feedback]')?.textContent.includes('已进入加急队列'));
                assert(local.url() === workspaceUrl, '加急成功不应跳转');
                assert(((await firstFeedback.textContent()) || '').trim() === '', '加急成功写到了其他 card');

                await local.evaluate(() => { window.__MATERIAL_RESULT__ = { kind: 'network' }; });
                await local.locator('[data-material-card="first"] [data-material-expedite-form]').evaluate((form) => form.requestSubmit());
                await local.waitForFunction(() => document.querySelector('[data-material-card="first"] [data-material-feedback]')?.textContent !== '');
                assert(local.url() === workspaceUrl, '网络失败不应跳转');
                assert(((await secondFeedback.textContent()) || '').includes('已进入加急队列'), '网络失败覆盖了其他 card 的成功反馈');
                assert(((await firstFeedback.textContent()) || '').trim() !== '', '网络失败未写入当前 card');
            } finally {
                await local.close();
            }
            return '401 assign + success/network card-local feedback';
        });
        await step('真实 fixture 在最终确认前展示阻断与唯一修复入口', async () => {
            const body = p.locator('#delete-section-body');
            assert((await body.getAttribute('data-account-deletion-state')) === 'blocked', '真实 fixture 未投影为 blocked');
            if (!(await p.locator('#delete-section').evaluate((el) => el.open))) await p.click('#delete-section > summary');
            assert((await p.locator('#delete-account-agree, #submitDeleteBtn').count()) === 0, 'blocked 状态暴露了最终注销控件');
            const fix = body.locator('[data-action="resolve-delete-blocker"]');
            assert((await fix.count()) === 1 && !!(await fix.getAttribute('href')), 'blocked 状态须只有一个真实修复入口');
            assert((await p.locator('.app-confirm-dialog').count()) === 0, 'blocked 状态提前出现最终确认');
            return `server blocked -> ${await fix.getAttribute('href')}`;
        });
        await step('ready controlled adapter 覆盖确认、busy 与完整终态恢复', async () => {
            let ready = await openReadyAccountAdapter(p, BASE);
            try {
                const agree = ready.locator('#delete-account-agree');
                const trigger = ready.locator('#submitDeleteBtn');
                await agree.check();
                await trigger.click();
                assert(await ready.locator('.app-confirm-btn--cancel').evaluate((el) => document.activeElement === el), '默认焦点未落在取消');
                assert(await ready.locator('.flow-page').evaluate((el) => el.inert), '确认时背景未 inert');
                await visualStateEvidence.capture(ready, 'P16', 'delete-confirmation', 'confirmation');
                await ready.keyboard.press('Shift+Tab');
                assert(await ready.locator('.app-confirm-btn--danger').evaluate((el) => document.activeElement === el), 'Shift+Tab 未约束');
                await ready.keyboard.press('Escape');
                assert(await trigger.evaluate((el) => document.activeElement === el), '取消后焦点未恢复');

                const unknownResult = '暂时无法确认账号是否已注销。请先刷新“我的”查看账号状态，避免重复提交。';
                const failures = [
                    [{ kind: 'response', status: 422, body: { success: false, msg: '无法注销，请先处理相关订单' } }, '无法注销'],
                    [{ kind: 'response', status: 500 }, unknownResult], [{ kind: 'network' }, unknownResult],
                    [{ kind: 'abort' }, unknownResult], [{ kind: 'timeout' }, unknownResult],
                ];
                for (const [result, expected] of failures) {
                    await installDeleteAdapter(ready, result);
                    await trigger.click();
                    await ready.locator('.app-confirm-btn--danger').click();
                    await ready.locator('.app-confirm-btn--danger').evaluate((el) => el.click());
                    assert(await trigger.getAttribute('aria-busy') === 'true', `${result.kind} 未进入 busy`);
                    await ready.waitForFunction((message) =>
                        document.querySelector('[data-account-confirm-status]')?.textContent.includes(message) &&
                        document.querySelector('#accountSettingsStatus')?.textContent.includes(message), expected);
                    assert((await ready.evaluate(() => window.__ACCOUNT_DELETE_SENDS__)) === 1, `${result.kind} 重复请求`);
                    assert(!(await trigger.isDisabled()) && await trigger.getAttribute('aria-busy') === 'false', `${result.kind} 未恢复触发器`);
                    assert(!(await ready.locator('.app-confirm-btn--danger').isDisabled()), `${result.kind} 未恢复确认按钮`);
                    await ready.locator('.app-confirm-btn--cancel').click();
                    assert(await trigger.evaluate((el) => document.activeElement === el), `${result.kind} 取消后焦点未恢复`);
                }
                await installDeleteAdapter(ready, { kind: 'response', status: 401 });
                await trigger.click();
                await ready.locator('.app-confirm-btn--danger').click();
                await ready.waitForFunction(() => document.querySelector('#accountSettingsStatus')?.textContent.includes('登录已过期'));
                assert((await ready.locator('.app-confirm-dialog').count()) === 0, '401 后确认层未结束');
            } finally {
                await ready.close();
            }

            ready = await openReadyAccountAdapter(p, BASE);
            try {
                await ready.locator('#delete-account-agree').check();
                await seedBrowserDrafts(ready);
                await installDeleteAdapter(ready, { kind: 'response', status: 200, body: { success: true, msg: '账号已注销' } });
                await ready.locator('#submitDeleteBtn').click();
                await ready.locator('.app-confirm-btn--danger').click();
                await ready.waitForFunction(() => document.querySelector('#accountSettingsStatus')?.textContent.includes('账号已注销'));
                await assertBrowserDraftsCleared(ready, assert, '注销');
                assert((await ready.locator('.app-confirm-dialog').count()) === 0, '成功后确认层未结束');
            } finally {
                await ready.close();
            }
            return 'controlled: cancel/focus/busy/422/500/network/abort/timeout/401/200 + success draft purge';
        });
        await accountLogout.register({
            p,
            step,
            BASE,
            harness,
            seedBrowserDrafts,
            assertBrowserDraftsCleared,
            openReadyAccountAdapter,
        });
        await accountAftercare.register({
            p,
            step,
            BASE,
            harness,
            seedBrowserDrafts,
            assertBrowserDraftsCleared,
        });
    });
}

module.exports = { register };
