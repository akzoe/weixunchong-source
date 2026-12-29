#!/usr/bin/env node
'use strict';

const fs = require('fs');
const path = require('path');

const SKILL_DIR = path.resolve(__dirname, '..');
const RUN_FILE = path.join(SKILL_DIR, 'run', 'current.json');
require('./playwright-env.js');
const PNG = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
    'base64'
);

async function main() {
    if (!fs.existsSync(RUN_FILE)) {
        throw new Error(`missing ${RUN_FILE}; run scripts/launch.sh first`);
    }
    const run = JSON.parse(fs.readFileSync(RUN_FILE, 'utf8'));
    if (!run.base || !run.evidence_dir) {
        throw new Error('run file missing base or evidence_dir');
    }
    fs.mkdirSync(run.evidence_dir, { recursive: true });

    const { chromium } = require(path.join(run.root, 'node_modules', 'playwright'));
    const browser = await chromium.launch({ headless: true });
    const context = await browser.newContext({
        viewport: { width: 390, height: 844 },
        userAgent:
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1',
    });
    const page = await context.newPage();
    await page.route('**/app/upload/h5', async (route) => {
        await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({
                src: 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADElEQVR42mNk+M/wHwAF/gL+pcpWAAAAAElFTkSuQmCC',
            }),
        });
    });

    await page.goto(run.base + '/app/', { waitUntil: 'load', timeout: 20000 });
    await page.evaluate(() => {
        try {
            sessionStorage.removeItem('wxc_home_form');
        } catch (e) {}
    });
    await page.click('[data-toggle-group="species"] [data-toggle-item]:has(input[value="CAT"])');
    await page.fill('#homePetName', '橘座');
    await page.selectOption('#breedSelect', '中华田园猫');
    await page.selectOption('#homeGenderSelect', '公');
    await page.selectOption('#colorSelect', '橘色');
    await page.selectOption('#sizeSelect', '中型');
    await page.fill('#homeLostLocation', '望京SOHO T1 北门花坛旁');
    await page.fill('#homeContactName', '张先生');
    await page.fill('#homeContactPhone', '13800138000');
    await page.fill('#homeDescription', '橘猫，微胖，戴蓝色项圈，见到请联系');

    await page.setInputFiles('#photoInput', {
        name: 'pet.png',
        mimeType: 'image/png',
        buffer: PNG,
    });
    await page.waitForFunction(
        () => document.getElementById('photoCount') && document.getElementById('photoCount').textContent === '1',
        null,
        { timeout: 8000 }
    );
    await page.locator('label[for="agreementConfirmed"]').click({ position: { x: 8, y: 8 } });
    await page.click('#lostAreaInput');
    await page.waitForSelector('.publish-city-confirm', { timeout: 5000 });
    await page.click('.publish-city-confirm');
    await page.waitForFunction(
        () => ((document.getElementById('lostAreaInput') || {}).value || '').trim().length > 0,
        null,
        { timeout: 5000 }
    );
    await page.click('form#buyForm button[type=submit]');
    try {
        await page.waitForURL('**/app/payment/checkout**', { timeout: 15000 });
    } catch (err) {
        const dump = await page.evaluate(() => ({
            url: location.href,
            lostArea: (document.getElementById('lostAreaInput') || {}).value,
            errors: Array.from(document.querySelectorAll('#buyForm .app-is-error, #buyForm [aria-invalid="true"]')).map((el) => el.id || el.className).slice(0, 20),
            photoCount: ((document.getElementById('photoCount') || {}).textContent || '').trim(),
            agree: !!(document.getElementById('agreementConfirmed') || {}).checked
        }));
        throw new Error('checkout land failed: ' + JSON.stringify(dump) + ' ' + err.message);
    }

    const land = await page.evaluate(() => ({
        path: location.pathname,
        search: location.search,
        h1: (document.querySelector('h1') || {}).textContent,
        amount: ((document.querySelector('.checkout-amount') || {}).textContent || '').trim(),
        confirm: ((document.getElementById('xcPayConfirm') || {}).textContent || '').trim(),
        form: !!document.getElementById('paymentSelectForm'),
        subject: ((document.querySelector('.checkout-summary__subject') || {}).textContent || '').trim(),
        htmlHasRawPhone: document.body.innerText.includes('13800138000'),
        masked: document.body.innerText.includes('138****8000'),
        countdown: ((document.getElementById('checkoutCountdown') || {}).textContent || '').trim(),
        methods: document.querySelectorAll('input[name="pay_method"]').length,
        tip: !!document.getElementById('paymentSelectFallbackTip'),
        more: !!document.querySelector('details.checkout-order-more'),
        orderCardDisplay: (function () {
            var el = document.querySelector('.checkout-order-card');
            return el ? getComputedStyle(el).display : null;
        })(),
    }));

    const t1 = await page.locator('#checkoutCountdown').textContent();
    await page.waitForFunction(
        (prev) => {
            const el = document.getElementById('checkoutCountdown');
            return el && el.textContent !== prev;
        },
        t1,
        { timeout: 5000 }
    );
    const t2 = await page.locator('#checkoutCountdown').textContent();

    const more = page.locator('details.checkout-order-more');
    let moreOpened = false;
    if (await more.count()) {
        await more.evaluate((el) => {
            el.open = true;
        });
        moreOpened = true;
    }

    const methodLabels = page.locator('label.checkout-method');
    const methodCount = await methodLabels.count();
    const methodsClicked = [];
    for (let i = 0; i < methodCount; i++) {
        await methodLabels.nth(i).click();
        methodsClicked.push(
            await page.evaluate(() => {
                const checked = document.querySelector('input[name="pay_method"]:checked');
                const selected = [...document.querySelectorAll('input[name="pay_method"]')].filter((el) => el.checked)
                    .length;
                return {
                    value: checked ? checked.value : '',
                    selectedCount: selected,
                    confirmYen: ((document.getElementById('xcPayConfirm') || {}).textContent || '').includes('¥'),
                };
            })
        );
    }

    await page.screenshot({ path: path.join(run.evidence_dir, 'checkout-confirm.png'), fullPage: true });
    const moreText = await page.evaluate(
        () => ((document.querySelector('details.checkout-order-more') || {}).innerText || '')
    );
    await page.click('.checkout-back');
    await page.waitForURL((url) => url.pathname === '/app/' && url.search === '', { timeout: 10000 });
    const afterEdit = { path: new URL(page.url()).pathname, search: new URL(page.url()).search };

    const proof = {
        name: 'home-after-submit',
        featureHint: 'home-buy-form',
        finalUrl: page.url(),
        land,
        countdown: { t1, t2 },
        moreOpened,
        methodsClicked,
        moreText,
        afterEdit,
        capturedAt: new Date().toISOString(),
        runId: run.run_id,
    };
    fs.writeFileSync(path.join(run.evidence_dir, 'home-after-submit.json'), JSON.stringify(proof, null, 2));
    await page.screenshot({ path: path.join(run.evidence_dir, 'home-after-edit.png'), fullPage: true });
    await browser.close();

    if (land.path !== '/app/payment/checkout' || !/checkout_id=[0-9a-f]{32}/.test(land.search || '')) {
        throw new Error('checkout land failed');
    }
    if (t1 === t2) {
        throw new Error('countdown did not change');
    }
    if (methodsClicked.some((row) => row.selectedCount !== 1 || !row.confirmYen)) {
        throw new Error('checkout methods were not mutually exclusive');
    }
    if (afterEdit.path !== '/app/' || afterEdit.search !== '') {
        throw new Error('checkout-back did not return home');
    }

    console.log(
        JSON.stringify(
            { ok: true, land, countdownChanged: true, methodsClicked, afterEdit, moreSnippet: moreText.slice(0, 200) },
            null,
            2
        )
    );
}

main().catch((err) => {
    console.error(err.stack || err.message);
    process.exit(2);
});
