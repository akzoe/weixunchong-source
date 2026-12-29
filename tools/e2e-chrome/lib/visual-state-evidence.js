'use strict';

const { execFileSync } = require('child_process');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '../../..');
const OUT = process.env.WXC_STATE_EVIDENCE_DIR
    || path.join(ROOT, 'tmp/e2e-screenshots/state-evidence');
const MANIFEST = path.join(OUT, 'manifest.json');
const GIT_SHA = execFileSync('git', ['rev-parse', 'HEAD'], { cwd: ROOT, encoding: 'utf8' }).trim();

const EXPECTED = [
    ['P01', 'validation-error', 'validation'],
    ['P01', 'picker-dialog', 'modal'],
    ['P01', 'benefits-dialog', 'modal'],
    ['P03', 'details-open', 'disclosure'],
    ['P03', 'submit-pending', 'loading'],
    ['P03', 'restart-uncertain', 'error-recovery'],
    ['P04', 'processing', 'loading'],
    ['P04', 'network-error', 'error-recovery'],
    ['P04', 'anonymous-success', 'success'],
    ['P05', 'claim-loading', 'loading'],
    ['P05', 'claim-error', 'error-recovery'],
    ['P06a', 'entry-error', 'empty-error'],
    ['P08', 'pending-use', 'collection-state'],
    ['P08', 'aftersales', 'collection-state'],
    ['P09', 'benefits-expanded', 'disclosure'],
    ['P14', 'validation-error', 'validation'],
    ['P14', 'refund-loading', 'loading'],
    ['P14', 'review-pending', 'terminal-result'],
    ['P15', 'validation-error', 'validation'],
    ['P15', 'partial-refund', 'conditional-form'],
    ['P15', 'submit-busy', 'loading'],
    ['P16', 'projection-error', 'error-recovery'],
    ['P16', 'delete-confirmation', 'confirmation'],
    ['P27', 'shortcut-dialog', 'modal'],
    ['P28', 'filter-error', 'validation'],
    ['P28', 'refund-dialog', 'confirmation'],
    ['P28', 'empty-results', 'empty'],
    ['P29', 'decision-inspector', 'modal'],
    ['P30', 'secure-dialog', 'confirmation'],
    ['P30', 'logs-result', 'result'],
];

const records = new Map();

function key(pageId, state) {
    return `${pageId}:${state}`;
}

function fileName(pageId, state, viewport) {
    return `${pageId}-${state}-${viewport.width}x${viewport.height}.png`;
}

function sha256(file) {
    return crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
}

function reset() {
    records.clear();
    fs.mkdirSync(OUT, { recursive: true });
    if (fs.existsSync(MANIFEST)) fs.unlinkSync(MANIFEST);
}

async function capture(page, pageId, state, kind) {
    const evidenceKey = key(pageId, state);
    if (records.has(evidenceKey)) {
        throw new Error(`补充状态证据重复：${evidenceKey}`);
    }
    const viewport = page.viewportSize();
    if (!viewport) throw new Error(`补充状态证据缺 viewport：${evidenceKey}`);

    fs.mkdirSync(OUT, { recursive: true });
    const file = path.join(OUT, fileName(pageId, state, viewport));
    await page.screenshot({ path: file, fullPage: true });
    const record = {
        pageId,
        state,
        kind,
        viewport,
        url: page.url(),
        file: path.relative(ROOT, file),
        sha256: sha256(file),
        gitSha: GIT_SHA,
        ok: true,
    };
    records.set(evidenceKey, record);
    return path.basename(file);
}

function finalize() {
    const expected = EXPECTED.map(([pageId, state, kind]) => ({ pageId, state, kind }));
    const missing = expected.filter(({ pageId, state }) => !records.has(key(pageId, state)));
    const unexpected = Array.from(records.values()).filter((record) => !expected.some(
        (item) => item.pageId === record.pageId && item.state === record.state && item.kind === record.kind
    ));
    const results = expected
        .map(({ pageId, state }) => records.get(key(pageId, state)))
        .filter(Boolean);
    const report = {
        generatedAt: new Date().toISOString(),
        gitSha: GIT_SHA,
        outDir: path.relative(ROOT, OUT),
        total: expected.length,
        succeeded: results.length,
        failed: missing.length + unexpected.length,
        missing,
        unexpected,
        results,
    };
    fs.writeFileSync(MANIFEST, JSON.stringify(report, null, 2));
    if (report.failed > 0) {
        throw new Error(`补充状态截图不完整：${report.succeeded}/${report.total}，missing=${missing.map((item) => key(item.pageId, item.state)).join(',')}`);
    }
    return report;
}

module.exports = { EXPECTED, MANIFEST, capture, finalize, reset };
