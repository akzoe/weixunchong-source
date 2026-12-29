#!/usr/bin/env node
'use strict';

const fs = require('fs');
const path = require('path');

const SKILL_DIR = path.resolve(__dirname, '..');
const RUN_FILE = path.join(SKILL_DIR, 'run', 'current.json');
require('./playwright-env.js');

function arg(flag, fallback) {
    const idx = process.argv.indexOf(flag);
    if (idx === -1 || idx === process.argv.length - 1) return fallback;
    return process.argv[idx + 1];
}

function hasFlag(flag) {
    return process.argv.includes(flag);
}

async function main() {
    if (!fs.existsSync(RUN_FILE)) {
        throw new Error(`missing ${RUN_FILE}; run scripts/launch.sh first`);
    }
    const run = JSON.parse(fs.readFileSync(RUN_FILE, 'utf8'));
    const base = run.base;
    const evidenceDir = run.evidence_dir;
    if (!base || !evidenceDir) {
        throw new Error('run file missing base or evidence_dir');
    }
    fs.mkdirSync(evidenceDir, { recursive: true });

    const pagePath = arg('--path', '/app/');
    const url = pagePath.startsWith('http') ? pagePath : new URL(pagePath, base + '/').toString();
    const allowedBases = [base, run.login_base].filter(Boolean);
    if (!allowedBases.some((allowed) => url.startsWith(allowed))) {
        throw new Error(`refusing to capture off-instance URL ${url} (allowed ${allowedBases.join(', ')})`);
    }
    const name = arg('--name', 'page');
    const clickSel = arg('--click', '');
    const clickX = arg('--click-x', '');
    const clickY = arg('--click-y', '');
    const fillSel = arg('--fill', '');
    const fillValue = arg('--fill-value', '');
    const blurAfterFill = hasFlag('--blur');
    const waitSel = arg('--wait-for', '');
    const evalSrc = arg('--eval', '');
    const forceClick = hasFlag('--force-click');
    const wechat = hasFlag('--wechat-ua');
    const width = Number(arg('--width', '390'));
    const height = Number(arg('--height', '844'));

    const playwrightPath = path.join(run.root, 'node_modules', 'playwright');
    const { chromium } = require(playwrightPath);

    const browser = await chromium.launch({ headless: true });
    const context = await browser.newContext({
        viewport: { width, height },
        userAgent: wechat
            ? 'Mozilla/5.0 (iPhone; CPU iPhone OS 16_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MicroMessenger/8.0.40 NetType/WIFI Language/zh_CN'
            : 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1',
    });
    const page = await context.newPage();
    const response = await page.goto(url, { waitUntil: 'load', timeout: 20000 });
    const status = response ? response.status() : 0;

    if (clickSel) {
        const clickOpts = { force: forceClick };
        if (clickX !== '' && clickY !== '') {
            clickOpts.position = { x: Number(clickX), y: Number(clickY) };
        }
        await page.locator(clickSel).first().click(clickOpts);
    }
    if (fillSel) {
        await page.locator(fillSel).first().fill(fillValue);
        if (blurAfterFill) {
            await page.locator(fillSel).first().blur();
        }
    }
    if (waitSel) {
        // WeUI hides native radios/checkboxes; :checked and aria-invalid still attach.
        await page.waitForSelector(waitSel, { timeout: 5000, state: 'attached' });
    }

    const dom = await page.evaluate(() => ({
        errorCount: document.querySelectorAll('.app-is-error, .is-error, [aria-invalid="true"]').length,
        photoSectionError: ((document.querySelector('[data-od-id="photos-section"] .app-section-error') || {}).textContent || '').trim(),
        buyForm: !!document.getElementById('buyForm'),
        paymentForm: !!document.getElementById('paymentSelectForm'),
        pathname: location.pathname,
        search: location.search,
    }));
    let evalResult = null;
    if (evalSrc) {
        evalResult = await page.evaluate(new Function('return (' + evalSrc + ');'));
    }

    const proof = {
        name,
        requestedUrl: url,
        finalUrl: page.url(),
        status,
        title: await page.title(),
        heading: await page.locator('h1').first().textContent().catch(() => ''),
        click: clickSel || null,
        fill: fillSel ? { selector: fillSel, value: fillValue, blur: blurAfterFill } : null,
        waitFor: waitSel || null,
        dom: dom,
        eval: evalResult,
        viewport: { width, height },
        wechatUa: wechat,
        capturedAt: new Date().toISOString(),
        runId: run.run_id,
        featureHint: arg('--feature', ''),
    };

    const stem = path.join(evidenceDir, name);
    await page.screenshot({ path: `${stem}.png`, fullPage: true });
    fs.writeFileSync(`${stem}.html`, await page.content());
    fs.writeFileSync(`${stem}.json`, JSON.stringify(proof, null, 2));
    await browser.close();

    console.log(JSON.stringify({ ok: true, screenshot: `${stem}.png`, proof: `${stem}.json`, finalUrl: proof.finalUrl, status }, null, 2));
}

main().catch((err) => {
    console.error(err.stack || err.message);
    process.exit(2);
});
