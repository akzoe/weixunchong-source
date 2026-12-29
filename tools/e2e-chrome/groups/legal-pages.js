/**
 * E2E · 合规静态页组（P17–P24）。
 * 断言 app-static-page + weui-article 壳层，并输出 lane-6 截图证据。
 */
'use strict';

const fs = require('fs');
const path = require('path');

const PAGES = [
    { id: 'P17', label: 'agreement', path: '/app/public/legal/agreement.html', title: '用户服务协议' },
    { id: 'P18', label: 'privacy', path: '/app/public/legal/privacy.html', title: '隐私保护政策' },
    { id: 'P19', label: 'value-added', path: '/app/public/legal/value-added-service-agreement.html', title: '寻+服务协议' },
    { id: 'P20', label: 'collection-list', path: '/app/public/legal/collection-list.html', title: '收集个人信息明示清单' },
    { id: 'P21', label: 'guidelines', path: '/app/public/legal/personal-information-protection-guidelines.html', title: '个人信息保护指引' },
    { id: 'P22', label: 'info-table', path: '/app/public/legal/privacy/info-table.html', title: '个人信息及用途对照表' },
    { id: 'P23', label: 'ad-partner', path: '/app/public/legal/privacy/ad-partner.html', title: '广告合作伙伴信息表' },
    { id: 'P24', label: 'android-sdk', path: '/app/public/legal/privacy/android-sdk.html', title: 'Android SDK 说明' },
];

async function register(ctx) {
    const { browser, BASE, harness } = ctx;
    const { page, assert } = harness;
    const evidenceDir =
        process.env.E2E_EVIDENCE_DIR || path.join(harness.ROOT, 'tmp/e2e-screenshots/lane-6');
    fs.mkdirSync(evidenceDir, { recursive: true });

    const mobileCtx = await browser.newContext({
        userAgent:
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1',
        viewport: { width: 390, height: 844 },
    });

    for (const spec of PAGES) {
        await page(
            browser,
            spec.label,
            spec.path,
            async (p, step) => {
                await step(`${spec.id} app-static-page + weui-article 壳层`, async () => {
                    const shell = await p.evaluate(() => ({
                        body: document.body.className,
                        article: !!document.querySelector('article.weui-article'),
                        topbar: !!document.querySelector('header.flow-topbar'),
                        footer: !!document.querySelector('footer.weui-footer'),
                        toc: !!document.querySelector('.legal-toc, a.weui-cell_access'),
                        title: (document.querySelector('article.weui-article h1.flow-headline') || {}).textContent || '',
                    }));
                    assert(shell.body.includes('app-static-page'), `body 缺 app-static-page: ${shell.body}`);
                    assert(shell.body.includes('legal-page'), `body 缺 legal-page: ${shell.body}`);
                    assert(shell.article, '缺 article.weui-article');
                    assert(!shell.topbar, '协议页不得保留 flow-topbar');
                    assert(!shell.toc, '协议页不得保留 weui-cell 题锚目录');
                    assert(shell.footer, '缺 weui-footer');
                    assert(shell.title.includes(spec.title.slice(0, 4)), `标题不匹配: ${shell.title}`);
                    return shell.title.trim();
                });

                await step(`${spec.id} 截图 390x844`, async () => {
                    const shot = path.join(evidenceDir, `${spec.id}-${spec.label}-390x844.png`);
                    await p.screenshot({ path: shot, fullPage: true });
                    assert(fs.existsSync(shot), `截图未写入 ${shot}`);
                    return path.basename(shot);
                });
            },
            { ctx: mobileCtx }
        );
    }

    await mobileCtx.close();
}

module.exports = { register };
