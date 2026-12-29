'use strict';

const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..');
require(path.join(ROOT, '.cursor/skills/verify-weixunchong/scripts/playwright-env.js'));
const { chromium } = require('playwright');
const { attachCapture, clickViaLabel, resumeOwnedCheckout } = require(path.join(ROOT, 'tools/e2e-chrome/lib/harness.js'));

const MOBILE_UA =
    'Mozilla/5.0 (iPhone; CPU iPhone OS 16_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MicroMessenger/8.0.40 NetType/WIFI Language/zh_CN';
const DESKTOP_UA =
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

function arg(name, fallback) {
    const i = process.argv.indexOf(name);
    if (i === -1 || !process.argv[i + 1]) return fallback;
    return process.argv[i + 1];
}

function loadFixtures(file) {
    const raw = fs.readFileSync(file, 'utf8').trim();
    const line = raw.split('\n').filter((row) => row.startsWith('{')).pop();
    if (!line) throw new Error('fixtures file has no JSON object: ' + file);
    return JSON.parse(line);
}

function pages(base, loginBase, fx) {
    const paid = fx.paidOrder;
    const claim = '/app/voucher/claim?code=' + encodeURIComponent(fx.claimVoucher) + '&token=' + encodeURIComponent(fx.claimToken);
    const front = [
        { id: 'P01', url: base + '/app/' },
        { id: 'P02', url: loginBase + '/app/login?return=/app/orders' },
        { id: 'P03', url: base + '/app/payment/checkout?order_number=' + encodeURIComponent(fx.pendingPayOrder) + '&method=select', resume: true },
        { id: 'P04', url: base + '/app/buy/success', proofOrder: fx.pendingPayOrder },
        { id: 'P05', url: base + claim },
        { id: 'P06a', url: base + '/app/voucher?code=INVALID', expectStatus: 400 },
        { id: 'P08', url: base + '/app/orders' },
        { id: 'P09', url: base + '/app/order?n=' + encodeURIComponent(paid) },
        { id: 'P10', url: base + '/page/' + encodeURIComponent(paid) + '.html' },
        { id: 'P11', url: base + '/haibao/a4/' + encodeURIComponent(paid) },
        { id: 'P12', url: base + '/haibao/phone/' + encodeURIComponent(paid) },
        { id: 'P13', url: base + '/wxpreview/' + encodeURIComponent(paid) },
        { id: 'P14', url: base + '/app/voucher/refund?voucher_code=' + encodeURIComponent(fx.refundEligibleVoucher || fx.pendVoucher) },
        { id: 'P15', url: base + '/app/aftersales?order_number=' + encodeURIComponent(paid) },
        { id: 'P16', url: base + '/app/user' },
        { id: 'P17', url: base + '/app/public/legal/agreement.html' },
        { id: 'P18', url: base + '/app/public/legal/privacy.html' },
        { id: 'P19', url: base + '/app/public/legal/value-added-service-agreement.html' },
        { id: 'P20', url: base + '/app/public/legal/collection-list.html' },
        { id: 'P21', url: base + '/app/public/legal/personal-information-protection-guidelines.html' },
        { id: 'P22', url: base + '/app/public/legal/privacy/info-table.html' },
        { id: 'P23', url: base + '/app/public/legal/privacy/ad-partner.html' },
        { id: 'P24', url: base + '/app/public/legal/privacy/android-sdk.html' },
        { id: 'P31', url: base + '/app/public/404.html' },
        { id: 'P32', url: base + '/app/public/404-cant-visit-others.html' },
        { id: 'P33', url: base + '/app/public/redirect/gongyi.html' },
        { id: 'P34', url: base + '/app/public/redirect/gongzhonghao.html' },
        { id: 'P35', url: base + '/app/sitemap.html' },
        { id: 'P36', url: base + '/app/buy/success?order_number=20260604000000abcdef99', expectStatus: 403 },
        { id: 'P37', url: base + '/app/__p02_p38_not_found_probe__', expectStatus: 404 },
        { id: 'P38', url: base + '/app/__p02_p38_server_error_probe__', expectStatus: 500 },
        { id: 'P39', url: base + '/app/user/materials' },
        { id: 'P40', url: base + '/p/' + fx.publicId },
        { id: 'P41', url: base + '/p/' + fx.managedRecoveredPublicId },
        { id: 'P42', url: base + '/app/delivery/aftersales', discoverFrom: 'P39' },
    ];
    const admin = [
        { id: 'P25', url: base + '/app/admin/', fresh: true },
        { id: 'P26', url: base + '/app/admin/', wrongPassword: true, expectStatus: 401 },
        { id: 'P27', url: base + '/app/admin/?page=home', auth: true },
        { id: 'P28', url: base + '/app/admin/?page=orders', auth: true },
        { id: 'P29', url: base + '/app/admin/?page=refund', auth: true },
        { id: 'P30', url: base + '/app/admin/?page=system', auth: true },
        { id: 'P43', url: base + '/app/admin/?page=aftersales', auth: true },
        { id: 'P44', url: base + '/app/admin/?page=managed-refunds', auth: true },
    ];
    return { front, admin };
}

function isLoopbackHostname(hostname) {
    const host = String(hostname || '').toLowerCase().replace(/\.$/, '');
    return host === 'localhost' || host === '::1' || host === '[::1]' || /^127(?:\.\d{1,3}){3}$/.test(host);
}

function assertLocalTarget(label, raw) {
    let url;
    try {
        url = new URL(raw);
    } catch (_) {
        throw new Error(label + ' is not a valid URL: ' + raw);
    }
    if (url.protocol !== 'http:' && url.protocol !== 'https:') {
        throw new Error(label + ' must be http(s), got ' + url.protocol);
    }
    if (!isLoopbackHostname(url.hostname)) {
        throw new Error(label + ' must point to a loopback test server, got ' + url.origin);
    }
    return url;
}

function createPolicy(opts) {
    return { allowLogin: !!(opts && opts.allowLogin), blocked: [] };
}

// All mutating application routes are POST (config/routes/*.php); only the admin
// password login may write, and only after --base passed the loopback check.
function decideRequest(url, method, policy) {
    if (url.protocol !== 'http:' && url.protocol !== 'https:') return 'allow';
    if (!isLoopbackHostname(url.hostname)) return 'block-external';
    if (method === 'GET' || method === 'HEAD') return 'allow';
    const adminLogin = method === 'POST'
        && /\/app\/admin\/index\.php$/.test(url.pathname)
        && url.searchParams.get('action') === 'login';
    if (policy && policy.allowLogin && adminLogin) return 'allow';
    return 'block-write';
}

function installRequestGuard(context, policy) {
    context.route('**/*', async (route) => {
        const request = route.request();
        let url;
        try {
            url = new URL(request.url());
        } catch (_) {
            return route.fallback();
        }
        const decision = decideRequest(url, request.method(), policy);
        if (decision === 'allow') return route.fallback();
        policy.blocked.push({ method: request.method(), url: request.url().slice(0, 300), reason: decision });
        return route.abort('blockedbyclient');
    });
}

function disposition(el) {
    const blob = [el.id, el.name, el.text, el.href, el.type].join(' ');
    if (el.disabled) return 'skip-disabled';
    if (el.tag === 'input' && el.type === 'file') return 'file-input';
    if (el.tag === 'input' && (el.type === 'hidden' || el.type === 'password')) return 'skip-secret';
    if (el.skipLink) return 'focus';
    if (el.labelClickable) return 'click-via-label';
    if (el.ariaHidden || !el.visible) return 'skip-hidden';
    if (el.id === 'xcPayConfirm' || /立即支付/.test(blob)) return 'stop-pay';
    if (/注销|删除账号|永久删除/.test(blob)) return 'stop-destroy';
    if (/退出/.test(blob) && (el.tag === 'button' || el.type === 'submit' || el.tag === 'a')) return 'open-cancel';
    if (/(退款|核销|批准|驳回|二级密码)/.test(blob) && (el.tag === 'button' || el.type === 'submit')) return 'stop-fund';
    if (/^https?:/i.test(el.href) && !el.href.startsWith(el.origin)) return 'external';
    if (el.readonly) return 'click';
    if (el.tag === 'input' && el.type === 'number') return 'fill-number';
    return 'activate';
}

async function inventory(page) {
    return page.evaluate((withSelector) => {
        const sel = 'a[href], button, input, select, textarea, summary, [role="button"], [role="tab"]';
        const origin = location.origin;
        const scope = document.querySelector('dialog[open]') || document;
        const SEQ_KEY = '__monkeyCrawlSeq';
        if (typeof window[SEQ_KEY] !== 'number') window[SEQ_KEY] = 0;
        function selectorFor(el) {
            if (el.id) return '#' + CSS.escape(el.id);
            const parts = [];
            let node = el;
            while (node && node.nodeType === 1 && node !== document.body) {
                if (node.id) {
                    parts.unshift('#' + CSS.escape(node.id));
                    break;
                }
                let part = node.tagName.toLowerCase();
                const parent = node.parentElement;
                if (!parent) break;
                const same = Array.from(parent.children).filter((child) => child.tagName === node.tagName);
                if (same.length > 1) part += ':nth-of-type(' + (same.indexOf(node) + 1) + ')';
                parts.unshift(part);
                node = parent;
            }
            return parts.join(' > ');
        }
        return Array.from(scope.querySelectorAll(sel)).map((el) => {
            const tag = el.tagName.toLowerCase();
            const type = tag === 'input'
                ? String(el.type || 'text').toLowerCase()
                : (el.getAttribute('type') || '').toLowerCase();
            const text = (el.innerText || el.getAttribute('aria-label') || el.getAttribute('value') || el.getAttribute('placeholder') || '')
                .trim().replace(/\s+/g, ' ').slice(0, 80);
            const rects = el.getClientRects();
            const stableSelector = withSelector ? selectorFor(el) : '';
            let identity = '';
            let locator = '';
            if (withSelector) {
                if (!el.dataset.monkeyId) el.dataset.monkeyId = 'm' + (++window[SEQ_KEY]);
                // Identity must survive navigation/reset; the per-document locator survives DOM reorder.
                identity = location.origin + location.pathname + location.search + '|' + stableSelector;
                locator = '[data-monkey-id="' + el.dataset.monkeyId + '"]';
            }
            const labelClickable = tag === 'input' && (type === 'checkbox' || type === 'radio')
                && (!!el.closest('label') || (el.nextElementSibling && el.nextElementSibling.tagName === 'LABEL'));
            return {
                identity,
                locator,
                selector: stableSelector,
                tag,
                type,
                id: el.id || '',
                name: el.getAttribute('name') || '',
                text,
                href: el.href || el.getAttribute('href') || '',
                origin,
                visible: rects.length > 0,
                disabled: !!el.disabled || el.getAttribute('aria-disabled') === 'true',
                readonly: !!el.readOnly,
                ariaHidden: el.getAttribute('aria-hidden') === 'true' || !!el.closest('[aria-hidden="true"]'),
                skipLink: el.classList.contains('admin-skip-link'),
                labelClickable,
            };
        }).filter((el) => !(el.tag === 'input' && el.type === 'hidden'));
    }, !process.argv.includes('--loads-only'));
}

async function bodyFatal(page) {
    return page.evaluate(() => {
        const text = document.body ? document.body.innerText.slice(0, 1500) : '';
        const hit = text.match(/Fatal error|Uncaught|Parse error|Warning:|Notice:/);
        return hit ? hit[0] + ' @ ' + text.slice(Math.max(0, text.indexOf(hit[0]) - 40), text.indexOf(hit[0]) + 180) : '';
    }).catch(() => '');
}

function trackNetwork(page) {
    const inflight = new Set();
    const waiters = new Set();
    const settle = () => {
        for (const update of waiters) update();
    };
    page.on('request', (request) => {
        inflight.add(request);
        settle();
    });
    page.on('requestfinished', (request) => {
        inflight.delete(request);
        settle();
    });
    page.on('requestfailed', (request) => {
        inflight.delete(request);
        settle();
    });
    return {
        async idle(timeoutMs) {
            return new Promise((resolve) => {
                let quietTimer;
                const done = (settled) => {
                    clearTimeout(quietTimer);
                    clearTimeout(deadline);
                    waiters.delete(update);
                    resolve(settled);
                };
                const update = () => {
                    clearTimeout(quietTimer);
                    if (inflight.size === 0) quietTimer = setTimeout(() => done(true), 100);
                };
                const deadline = setTimeout(() => done(false), timeoutMs);
                waiters.add(update);
                update();
            });
        },
    };
}

async function dismissDialog(page) {
    const open = page.locator('dialog[open]');
    if (!(await open.count())) return true;
    const cancel = page.locator('dialog[open] [data-dialog-action="cancel"], dialog[open] button:has-text("取消"), dialog[open] button:has-text("关闭")');
    if (await cancel.count()) await cancel.first().click({ timeout: 2000 }).catch(() => {});
    if (await open.count()) await page.keyboard.press('Escape').catch(() => {});
    return (await page.locator('dialog[open]').count()) === 0;
}

async function activate(page, el, policy, network) {
    const how = disposition(el);
    const loc = page.locator(el.locator || el.selector).first();
    const beforeBlocked = policy ? policy.blocked.length : 0;
    if (how === 'focus') {
        await loc.focus({ timeout: 3000 });
        const active = await page.evaluate((locator) => {
            const node = document.activeElement;
            return !!node && node.matches && node.matches(locator);
        }, el.locator);
        if (!active) throw new Error('focus did not move activeElement');
        return 'focused';
    }
    if (how === 'fill-number') {
        await loc.fill('1', { timeout: 3000 });
        if ((await loc.inputValue()) !== '1') throw new Error('number fill did not persist');
        return 'filled-number';
    }
    if (how === 'click' || how === 'activate' || how === 'open-cancel' || how === 'click-via-label') {
        await loc.scrollIntoViewIfNeeded({ timeout: 1500 }).catch(() => {});
        try {
            if (how === 'click-via-label') {
                await clickViaLabel(loc);
            } else if (how === 'activate' && el.tag === 'input' && ['text', 'tel', 'search', 'email', 'url'].includes(el.type)) {
                if (!(await loc.inputValue().catch(() => ''))) await loc.fill('测', { timeout: 2000 });
                return 'filled';
            } else if (how === 'activate' && el.tag === 'textarea') {
                if (!(await loc.inputValue().catch(() => ''))) await loc.fill('测试说明', { timeout: 2000 });
                return 'filled';
            } else if (how === 'activate' && el.tag === 'select') {
                const value = await loc.evaluate((node) => {
                    const opt = Array.from(node.options).find((item) => item.value && !item.disabled && item.value !== node.value);
                    return opt ? opt.value : '';
                });
                if (value) await loc.selectOption(value);
                return value ? 'selected' : 'select-unchanged';
            } else {
                // No force: an intercepted click must surface as a defect, never be masked.
                await loc.click({ timeout: 4000 });
            }
        } catch (err) {
            if (network) await network.idle(3000);
            if (policy && policy.blocked.length > beforeBlocked) return 'blocked';
            throw err;
        }
        if (network) await network.idle(3000);
        if (policy && policy.blocked.length > beforeBlocked) return 'blocked';
        if (how === 'open-cancel') await dismissDialog(page);
        return how === 'click-via-label' ? 'clicked-label' : 'clicked';
    }
    return how;
}

async function runActions(page, restoreUrl, spec, policy, network) {
    const actions = [];
    const skipped = new Map();
    const seen = new Set();
    const initial = await inventory(page);
    let budget = Math.max(40, initial.length + 30);
    while (budget-- > 0) {
        let elements;
        try {
            elements = await inventory(page);
        } catch (err) {
            actions.push({ identity: 'page', selector: '', text: '', result: 'blocked-context', error: String(err).slice(0, 300) });
            break;
        }
        let picked = null;
        for (const el of elements) {
            if (seen.has(el.identity)) continue;
            const how = disposition(el);
            const inert = how === 'skip-disabled' || how === 'skip-hidden' || how === 'skip-secret'
                || how === 'file-input' || how === 'external' || how.startsWith('stop-');
            if (inert) {
                if (!skipped.has(el.identity)) {
                    skipped.set(el.identity, { identity: el.identity, selector: el.selector, text: el.text, result: how });
                }
                continue;
            }
            picked = el;
            break;
        }
        if (!picked) {
            if (await page.locator('dialog[open]').count()) {
                const closed = await dismissDialog(page);
                actions.push({ identity: 'dialog', selector: '', text: '', result: closed ? 'dialog-dismissed' : 'dialog-stuck' });
                if (!closed) break;
                continue;
            }
            break;
        }
        seen.add(picked.identity);
        const beforeUrl = page.url();
        const beforeBlocked = policy.blocked.length;
        let result = 'error';
        let error = '';
        try {
            result = await activate(page, picked, policy, network);
        } catch (err) {
            result = policy.blocked.length > beforeBlocked ? 'blocked' : 'error';
            error = String(err).slice(0, 300);
        }
        if (policy.blocked.length > beforeBlocked) result = 'blocked';
        actions.push({
            identity: picked.identity,
            selector: picked.selector,
            tag: picked.tag,
            type: picked.type,
            text: picked.text,
            result,
            error,
        });
        if (page.url() !== beforeUrl) {
            await page.waitForLoadState('load', { timeout: 15000 }).catch(() => {});
            const restored = await page.goto(restoreUrl, { waitUntil: 'load', timeout: 20000 }).catch(() => null);
            if (!restored) {
                actions.push({ identity: 'reset', selector: '', text: '', result: 'error', error: 'failed to restore ' + restoreUrl });
                break;
            }
        } else {
            await page.waitForLoadState('domcontentloaded', { timeout: 2000 }).catch(() => {});
            if (result === 'blocked') {
                const alive = await page.evaluate(() => !!document.body && document.body.childElementCount > 0).catch(() => false);
                if (!alive) {
                    const restored = await page.goto(restoreUrl, { waitUntil: 'load', timeout: 20000 }).catch(() => null);
                    if (!restored) {
                        actions.push({ identity: 'reset', selector: '', text: '', result: 'error', error: 'failed to restore ' + restoreUrl });
                        break;
                    }
                }
            }
        }
        if (spec.wrongPassword) break;
    }
    return { actions, skipped: Array.from(skipped.values()), elements: initial.length };
}

async function submitAdminLogin(page, expectSuccess) {
    const username = process.env.ADMIN_USERNAME || 'explicit_test_admin';
    const password = expectSuccess
        ? (process.env.ADMIN_PASSWORD || 'explicit_test_password')
        : 'definitely-wrong-password';
    await page.fill('input[name="username"]', username);
    await page.fill('input[name="password"]', password);
    const navigation = page.waitForNavigation({ waitUntil: 'load', timeout: 15000 }).catch(() => null);
    await page.click('form button[type="submit"]', { timeout: 5000 });
    const response = await navigation;
    return { response, status: response ? response.status() : 0 };
}

async function authGateDefect(page, spec) {
    const admin = await page.locator('#adminMainContent').count();
    const login = await page.locator('#adminLoginForm').count();
    if (spec.wrongPassword) {
        if (!login) return 'wrong-password login did not render the login gate';
        if (admin) return 'wrong-password login reached the authenticated admin surface';
        return '';
    }
    if (spec.auth || spec.fresh) {
        // A 200 login gate must never count as an authenticated admin page.
        if (login || !admin) return 'auth gate not passed: login DOM present or admin DOM missing';
    }
    return '';
}

async function visit(browser, spec, state, policy) {
    const bucket = { pageErrors: [], consoleErrors: [], badResponses: [], failedRequests: [], expectedFailures: [] };
    const adminish = !!(spec.auth || spec.fresh || spec.wrongPassword);
    const context = await browser.newContext({
        userAgent: adminish ? DESKTOP_UA : MOBILE_UA,
        viewport: adminish ? { width: 1280, height: 900 } : { width: 390, height: 844 },
        storageState: spec.auth ? state.adminStorage : undefined,
    });
    installRequestGuard(context, policy);
    const page = await context.newPage();
    page.on('dialog', (dialog) => dialog.dismiss().catch(() => {}));
    const network = trackNetwork(page);

    const expectedPaths = new Set();
    const expectedStatus = spec.expectStatus || 0;
    if (expectedStatus) {
        expectedPaths.add(new URL(spec.url).pathname);
        if (spec.wrongPassword) expectedPaths.add('/app/admin/index.php');
    }
    const isExpectedResponse = (response, url) => {
        if (!expectedStatus || response.status() !== expectedStatus) return false;
        if (!response.request().isNavigationRequest()) return false;
        const frame = response.frame();
        if (frame && frame !== page.mainFrame()) return false;
        return expectedPaths.has(url.pathname);
    };
    const isExpectedConsole = (msg) => {
        const loc = (msg.location() && msg.location().url) || '';
        if (!loc) return false;
        let parsed;
        try {
            parsed = new URL(loc);
        } catch (_) {
            return false;
        }
        if (expectedStatus && expectedPaths.has(parsed.pathname)) return true;
        return policy.blocked.some((item) => {
            try {
                const blocked = new URL(item.url);
                return blocked.origin === parsed.origin && blocked.pathname === parsed.pathname;
            } catch (_) {
                return false;
            }
        });
    };
    attachCapture(
        page,
        bucket.consoleErrors,
        bucket.badResponses,
        new URL(spec.url).host,
        bucket.pageErrors,
        isExpectedResponse,
        bucket.failedRequests,
        isExpectedConsole,
        bucket.expectedFailures
    );

    let status = 0;
    let finalUrl = '';
    let pageUrl = '';
    let fatal = '';
    let elements = 0;
    let actionLog = [];
    let skipped = [];
    let note = '';
    let authDefect = '';
    try {
        if (spec.resume) {
            const warmup = await page.goto(new URL('/app/orders', spec.url).toString(), { waitUntil: 'load', timeout: 20000 });
            if (!warmup || warmup.status() !== 200) throw new Error('resume warmup status ' + (warmup ? warmup.status() : 'none'));
        }
        if (spec.wrongPassword) {
            await page.goto(spec.url, { waitUntil: 'load', timeout: 20000 });
            const login = await submitAdminLogin(page, false);
            if (!login.response) throw new Error('wrong-password login produced no navigation response');
            status = login.status;
        } else if (spec.fresh) {
            await page.goto(spec.url, { waitUntil: 'load', timeout: 20000 });
            const login = await submitAdminLogin(page, true);
            if (!login.response) throw new Error('admin login produced no navigation response');
            status = login.status;
            state.adminStorage = await context.storageState();
        } else if (spec.proofOrder) {
            // Same context, shared owner-bound resume endpoint: never substitute a load snapshot for P04.
            const proof = await resumeOwnedCheckout(context, spec.proofOrder, { base: new URL(spec.url).origin });
            const successUrl = new URL('/app/buy/success?checkout_id=' + encodeURIComponent(proof.checkoutId), spec.url).toString();
            const response = await page.goto(successUrl, { waitUntil: 'load', timeout: 20000 });
            status = response ? response.status() : 0;
        } else {
            const response = await page.goto(spec.url, { waitUntil: 'load', timeout: 20000 });
            status = response ? response.status() : 0;
        }
        finalUrl = page.url();
        pageUrl = finalUrl;
        fatal = await bodyFatal(page);
        elements = (await inventory(page)).length;
        authDefect = await authGateDefect(page, spec);
        if (authDefect) {
            // A login gate is reported, never mined for actions (its submit is a real write).
            actionLog = [];
            skipped = [];
        } else if (!process.argv.includes('--loads-only') && !spec.wrongPassword) {
            const result = await runActions(page, pageUrl, spec, policy, network);
            actionLog = result.actions;
            skipped = result.skipped;
        }
        if (spec.id === 'P39') {
            state.aftersalesHref = await page.locator('a[href^="/app/delivery/aftersales?t="]').first().getAttribute('href').catch(() => null);
        }
    } catch (err) {
        note = String(err).slice(0, 500);
    }
    await context.close();

    const blockedFailures = bucket.failedRequests.filter((failure) => {
        return !policy.blocked.some((item) => {
            try {
                return failure.endsWith(new URL(item.url).pathname);
            } catch (_) {
                return false;
            }
        });
    });
    const expected = spec.expectStatus || 200;
    const statusOk = status === expected || (expected === 200 && status >= 200 && status < 400);
    const defects = [];
    if (!statusOk) defects.push('status ' + status + ' expected ' + expected);
    if (fatal) defects.push(fatal);
    if (authDefect) defects.push(authDefect);
    if (bucket.pageErrors.length) defects.push('pageerror ' + bucket.pageErrors[0]);
    if (bucket.consoleErrors.length) defects.push('console ' + bucket.consoleErrors[0]);
    if (bucket.badResponses.length) defects.push('response ' + bucket.badResponses[0]);
    if (blockedFailures.length) defects.push('requestfailed ' + blockedFailures[0]);
    for (const action of actionLog) {
        if (action.result === 'error') defects.push((action.selector || action.identity) + ' ' + action.error);
    }
    if (note) defects.push(note);
    return {
        id: spec.id,
        url: spec.url,
        finalUrl,
        status,
        elements,
        actions: actionLog.length,
        executed: actionLog.filter((item) => !['blocked', 'blocked-context', 'error', 'dialog-dismissed', 'dialog-stuck'].includes(item.result)).length,
        actionLog,
        skipped,
        blocked: policy.blocked,
        stopped: skipped.filter((item) => item.result === 'file-input' || item.result === 'external' || item.result.startsWith('stop-')).length
            + actionLog.filter((item) => item.result === 'blocked' || item.result === 'blocked-context').length,
        defects,
        consoleErrors: bucket.consoleErrors.slice(0, 5),
        pageErrors: bucket.pageErrors.slice(0, 5),
        responses: bucket.badResponses.slice(0, 5),
        failedRequests: blockedFailures.slice(0, 5),
    };
}

async function main() {
    const baseUrl = assertLocalTarget('--base', arg('--base', 'http://127.0.0.1:8788'));
    const loginUrl = assertLocalTarget('--login', arg('--login', 'http://127.0.0.1:8789'));
    const fixturesPath = arg('--fixtures', '');
    if (!fixturesPath) throw new Error('pass --fixtures');
    const fx = loadFixtures(fixturesPath);
    const plan = pages(baseUrl.origin, loginUrl.origin, fx);
    const outDir = arg('--out', path.join(ROOT, 'tmp/monkey'));
    fs.mkdirSync(outDir, { recursive: true });
    const browser = await chromium.launch({ headless: true });
    const state = { adminStorage: undefined, aftersalesHref: null };
    const results = [];
    try {
        for (const spec of plan.front) {
            if (spec.discoverFrom) {
                const href = state.aftersalesHref;
                if (!href) {
                    results.push({ id: spec.id, url: spec.url, defects: ['missing discovered entry from ' + spec.discoverFrom], elements: 0, actions: 0, status: 0 });
                    console.log(spec.id + ' MISSING entry');
                    continue;
                }
                spec.url = new URL(href, baseUrl.origin).toString();
            }
            const policy = createPolicy({ allowLogin: !!(spec.fresh || spec.wrongPassword) });
            const row = await visit(browser, spec, state, policy);
            results.push(row);
            console.log(row.id + ' status=' + row.status + ' elements=' + row.elements + ' actions=' + row.actions + ' blocked=' + row.blocked.length + ' defects=' + row.defects.length);
        }
        for (const spec of plan.admin) {
            const policy = createPolicy({ allowLogin: !!(spec.fresh || spec.wrongPassword) });
            const row = await visit(browser, spec, state, policy);
            results.push(row);
            console.log(row.id + ' status=' + row.status + ' elements=' + row.elements + ' actions=' + row.actions + ' blocked=' + row.blocked.length + ' defects=' + row.defects.length);
        }
    } finally {
        await browser.close();
    }
    const report = { generatedAt: new Date().toISOString(), loadsOnly: process.argv.includes('--loads-only'), results };
    const file = path.join(outDir, 'report.json');
    fs.writeFileSync(file, JSON.stringify(report, null, 2));
    const bad = results.filter((row) => row.defects && row.defects.length);
    console.log('REPORT ' + file);
    console.log('PAGES ' + results.length + ' DEFECT_PAGES ' + bad.length);
    for (const row of bad) {
        console.log('DEFECT ' + row.id + ' ' + row.defects.join(' || '));
    }
    process.exit(bad.length ? 1 : 0);
}

if (require.main === module) {
    main().catch((err) => {
        console.error(err);
        process.exit(2);
    });
}

module.exports = {
    ROOT,
    MOBILE_UA,
    DESKTOP_UA,
    arg,
    loadFixtures,
    pages,
    isLoopbackHostname,
    assertLocalTarget,
    createPolicy,
    decideRequest,
    installRequestGuard,
    trackNetwork,
    disposition,
    inventory,
    activate,
    runActions,
    visit,
};
