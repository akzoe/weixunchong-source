'use strict';

const assert = require('node:assert/strict');
const path = require('node:path');
const { chromium } = require('playwright');

const ROOT = path.resolve(__dirname, '../..');

async function main() {
    const browser = await chromium.launch({ headless: true });
    const page = await browser.newPage();
    const consoleErrors = [];
    page.on('console', (message) => {
        if (message.type() === 'error') consoleErrors.push(message.text());
    });
    page.on('pageerror', (error) => consoleErrors.push(error.message));

    try {
        await page.route('http://refund-race.test/**', async (route) => {
            await route.fulfill({
                status: 200,
                contentType: 'text/html',
                body: `<!doctype html>
<html><head><meta name="csrf-token" content="csrf-test"></head><body>
<section data-focused-review>
    <button type="button" data-action="focused-previous">Previous</button>
    <button type="button" data-action="focused-next">Next</button>
    <output id="focusedReviewStatus"></output>
</section>
<div class="admin-table"><table><tbody>
<tr id="record41" class="decision-inspector" data-status="pending"
    data-decision='{"safe_payload":{"id":41},"recommended_action":"review"}'><td>
    <button id="openReview" type="button" data-action="review" data-mode="approve"
        data-req='{"id":41,"voucher_code":"V-41","refund_amount":41,"refund_reason":"test","status":"pending"}'>Review 41</button>
</td></tr>
<tr id="record42" class="decision-inspector" data-status="pending"
    data-decision='{"safe_payload":{"id":42},"recommended_action":"review"}'><td>
    <button id="openReview42" type="button" data-action="review" data-mode="approve"
        data-req='{"id":42,"voucher_code":"V-42","refund_amount":42,"refund_reason":"other","status":"pending"}'>Review 42</button>
</td></tr>
<tr id="record43" class="decision-inspector" data-status="pending"
    data-decision='{"safe_payload":{"id":43},"recommended_action":"review"}'><td>
    <button id="openReview43" type="button" data-action="review" data-mode="approve"
        data-req='{"id":43,"voucher_code":"V-43","refund_amount":43,"refund_reason":"last","status":"pending"}'>Review 43</button>
</td></tr>
</tbody></table></div>
<section id="adminActionReceipt" tabindex="-1" hidden></section>
<dialog id="reviewModal" aria-labelledby="modalTitle" aria-describedby="voucherInfo">
    <form method="dialog">
        <h2 id="modalTitle">Review</h2>
        <dl id="voucherInfo"></dl>
        <textarea id="adminNote"></textarea>
        <input id="secPassword" type="password" aria-describedby="reviewError">
        <p id="reviewError" role="alert" hidden></p>
        <div id="reviewActions">
            <button id="closeBtn" type="button" data-action="close-modal">Cancel</button>
            <button id="confirmBtn" type="button" data-action="confirm-review">Confirm</button>
        </div>
    </form>
</dialog>
</body></html>`,
            });
        });
        await page.goto('http://refund-race.test/');
        await page.addScriptTag({ path: path.join(ROOT, 'admin/assets/js/interactions.js') });
        await page.addScriptTag({ path: path.join(ROOT, 'admin/assets/js/secure-actions.js') });
        await page.evaluate(() => {
            window.showToast = () => {};
            window.shouldRefreshAuth = () => false;

            let releaseFirstResult;
            const firstResult = new Promise((resolve) => { releaseFirstResult = resolve; });
            const adapter = new window.AdminSecureActions.ControlledTestAdapter([
                firstResult,
                Promise.resolve({
                    response: { ok: true, status: 200 },
                    data: { success: true, next_state: 'completed', message: 'Approved' },
                }),
                Promise.resolve({
                    response: { ok: true, status: 200 },
                    data: { success: true, next_state: 'completed', message: 'Approved' },
                }),
                Promise.resolve({
                    response: { ok: true, status: 200 },
                    data: { success: true, next_state: 'completed', message: 'Approved' },
                }),
            ]);
            window.__requestSnapshots = [];
            window.__completionPolicies = [];
            const originalSend = adapter.send.bind(adapter);
            adapter.send = async (request) => {
                window.__requestSnapshots.push({
                    action: request.init.body.get('action'),
                    requestId: request.init.body.get('request_id'),
                    secPassword: request.init.body.get('sec_password'),
                    csrfToken: request.init.body.get('csrf_token'),
                });
                return originalSend(request);
            };
            window.__refundAdapter = adapter;
            window.__releaseFirstRefund = () => releaseFirstResult({
                response: { ok: false, status: 500 },
                data: { success: false, message: 'Controlled first-attempt failure' },
            });
            const secureAction = new window.AdminSecureActions.SecureAdminAction(adapter);
            const originalRun = secureAction.run.bind(secureAction);
            secureAction.run = (options) => {
                window.__completionPolicies.push(options.completionPolicy);
                return originalRun(options);
            };
            window.AdminSecureActions.create = () => secureAction;
        });
        await page.addScriptTag({ path: path.join(ROOT, 'admin/assets/js/pages/refund.js') });
        await page.evaluate(() => document.dispatchEvent(new Event('DOMContentLoaded', { bubbles: true })));

        await page.click('#openReview42');
        const openedSelection = await page.evaluate(() => ({
            mobile: window.matchMedia('(max-width: 768px)').matches,
            selected: new URL(window.location.href).searchParams.get('selected'),
            currentIds: Array.from(document.querySelectorAll('.decision-inspector[aria-current="true"]')).map((record) => record.id),
        }));
        assert.deepEqual(openedSelection, {
            mobile: false,
            selected: '42',
            currentIds: ['record42'],
        });
        await page.fill('#secPassword', 'secondary-secret');
        await page.click('#confirmBtn');
        await page.waitForFunction(() => window.__refundAdapter.requests.length === 1);

        const locked = await page.evaluate(() => ({
            close: document.getElementById('closeBtn').disabled,
            confirm: document.getElementById('confirmBtn').disabled,
            reviewNext: document.getElementById('reviewNextBtn').disabled,
        }));

        await page.keyboard.press('Escape');
        await page.evaluate(() => {
            document.getElementById('openReview').dispatchEvent(new MouseEvent('click', { bubbles: true }));
        });
        const inFlightModal = await page.evaluate(() => ({
            open: document.getElementById('reviewModal').open,
            voucher: document.getElementById('voucherInfo').textContent.includes('V-42') ? 'V-42'
                : document.getElementById('voucherInfo').textContent.includes('V-41') ? 'V-41' : 'missing',
        }));
        assert.deepEqual(inFlightModal, { open: true, voucher: 'V-42' });

        await page.evaluate(() => {
            document.getElementById('reviewNextBtn').dispatchEvent(new MouseEvent('click', { bubbles: true }));
            window.__releaseFirstRefund();
        });
        await page.waitForFunction(() => (
            window.__refundAdapter.requests.length === 1
            && !document.getElementById('confirmBtn').disabled
        ));
        const failedFocus = await page.evaluate(() => ({
            activeId: document.activeElement && document.activeElement.id,
            insideReview: document.getElementById('reviewModal').contains(document.activeElement),
        }));
        assert.deepEqual(failedFocus, { activeId: 'confirmBtn', insideReview: true });
        assert.equal(await page.locator('#reviewError').isVisible(), true);
        assert.match((await page.textContent('#reviewError')) || '', /审核未完成/);

        await page.fill('#secPassword', 'secondary-secret');
        await page.click('#reviewNextBtn');
        await page.waitForFunction(() => (
            window.__refundAdapter.requests.length === 2
            && !document.getElementById('reviewModal').open
            && document.activeElement === document.getElementById('record43')
        ));

        const pointerSuccess = await page.evaluate(() => ({
            remainingIds: Array.from(document.querySelectorAll('.decision-inspector')).map((record) => record.id),
            activeId: document.activeElement && document.activeElement.id,
            selected: new URL(window.location.href).searchParams.get('selected'),
        }));
        assert.deepEqual(pointerSuccess, {
            remainingIds: ['record41', 'record43'],
            activeId: 'record43',
            selected: '43',
        });

        await page.click('#openReview43');
        await page.fill('#secPassword', 'secondary-secret');
        await page.click('#confirmBtn');
        await page.waitForFunction(() => (
            window.__refundAdapter.requests.length === 3
            && !document.getElementById('reviewModal').open
        ));
        await page.click('#openReview');
        await page.fill('#secPassword', 'secondary-secret');
        await page.click('#confirmBtn');
        await page.waitForFunction(() => (
            window.__refundAdapter.requests.length === 4
            && !document.getElementById('reviewModal').open
        ));

        const finalState = await page.evaluate(() => ({
            requests: window.__refundAdapter.requests.length,
            requestSnapshots: window.__requestSnapshots,
            completionPolicies: window.__completionPolicies,
            remainingRecords: document.querySelectorAll('.decision-inspector').length,
            activeId: document.activeElement && document.activeElement.id,
        }));
        const observed = { locked, inFlightModal, pointerSuccess, ...finalState };

        assert.deepEqual(observed, {
            locked: { close: true, confirm: true, reviewNext: true },
            inFlightModal: { open: true, voucher: 'V-42' },
            pointerSuccess: {
                remainingIds: ['record41', 'record43'],
                activeId: 'record43',
                selected: '43',
            },
            requests: 4,
            requestSnapshots: [
                {
                    action: 'approve',
                    requestId: '42',
                    secPassword: 'secondary-secret',
                    csrfToken: 'csrf-test',
                },
                {
                    action: 'approve',
                    requestId: '42',
                    secPassword: 'secondary-secret',
                    csrfToken: 'csrf-test',
                },
                {
                    action: 'approve',
                    requestId: '43',
                    secPassword: 'secondary-secret',
                    csrfToken: 'csrf-test',
                },
                {
                    action: 'approve',
                    requestId: '41',
                    secPassword: 'secondary-secret',
                    csrfToken: 'csrf-test',
                },
            ],
            completionPolicies: ['update-row', 'advance-next', 'update-row', 'update-row'],
            remainingRecords: 0,
            activeId: 'adminActionReceipt',
        });
        assert.deepEqual(consoleErrors, []);
        console.log('PASS refund review sibling-outcome race');
    } finally {
        await browser.close();
    }
}

main().catch((error) => {
    console.error(error.stack || error.message);
    process.exit(1);
});
