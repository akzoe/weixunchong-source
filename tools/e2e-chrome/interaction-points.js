/**
 * 全前台交互元素系统点测（Playwright + Chromium）——主入口。
 *
 * 范围：逐页驱动真实交互元素（表单/单选/多选/套餐/协议/tab/手风琴/计数器/对话框/
 *      支付方式/倒计时/支付恢复/海报/凭证领取/售后揭示），每页三类断言：
 *      行为正确 · 0 JS console error · 无同源 4xx/5xx 资源。
 *
 * 结构（Q-01，2026-07-03 拆分）：本文件只留环境护栏 + seed + 按序装载 groups + 汇总退出码；
 *      共享基建在 lib/harness.js；页面断言按域分组在 groups/<domain>.js（导出 register(ctx)）。
 *      新增断言请写进对应 group，不要回填本文件。
 *
 * 安全：只读 + 无破坏交互（不真实提交注销/退款/绑定/支付跳转）。仅对 *_test 库的本地 dev
 *      server 运行；运行前 seed 确定性 fixture（tests/tools/seed-interaction-fixtures.php）。
 *
 * 前置：dev server 需以测试库 + DEBUG_AUTO_LOGIN 启动（见 tools/run-interaction-e2e.sh）。
 *
 * 用法：
 *   TEST_BASE_URL=http://127.0.0.1:8771 node tools/e2e-chrome/interaction-points.js
 *   # 或一键：bash tools/run-interaction-e2e.sh
 */
'use strict';

const { chromium } = require('playwright');
const harness = require('./lib/harness');
const visualStateEvidence = require('./lib/visual-state-evidence');

const { BASE } = harness;

// 写库护栏：本脚本会 seed fixture，禁止误打到生产。
if (/weixunchong\.com/i.test(BASE)) {
    console.error('拒绝运行：interaction-points 会写入 fixture，仅允许本地 *_test dev server，不可指向生产。');
    process.exit(2);
}

// 按页面域分组装载（顺序即执行顺序，与拆分前的页序一致）
const GROUPS = [
    require('./groups/front-forms'),       // home
    require('./groups/front-lost-area'),
    require('./groups/buy-handoff'),       // home payload → checkout
    require('./groups/orders'),      // orders / order-detail
    require('./groups/account'),     // user / account
    require('./groups/voucher'),     // voucher-use / voucher-refund / voucher-claim
    require('./groups/voucher-aftersales'), // after-sales validation
    require('./groups/poster'),      // poster-page / poster-a4 / poster-phone
    require('./groups/login'),       // login 协议门 / login-logged-in
    require('./groups/payment'),          // checkout / buy-success ×2
    require('./groups/payment-context'),  // checkout UA context 支付方式矩阵
    require('./groups/wechat-poll-expiry'),
    require('./groups/payment-recovery'), // checkout restart 待确认 + 超时续付
    require('./groups/admin'),            // admin 登录门 / 首页 / 订单 / 退款 / 系统
    require('./groups/admin-health'),     // admin 健康信号 deep link
    require('./groups/legal-pages'),      // P17–P24 合规静态页
    require('./groups/managed-delivery'),
    require('./groups/recovery-pages'),   // P31–P38 静态与动态恢复页
];

(async () => {
    console.log(`[interaction-points] BASE=${BASE}`);
    let FX;
    try {
        FX = harness.seedFixtures();
    } catch (e) {
        console.error('FATAL seed:', e.message);
        process.exit(2);
    }
    console.log(`[interaction-points] fixtures=${JSON.stringify(FX)}`);
    const collectingFullEvidence = !process.env.IX_ONLY;
    if (collectingFullEvidence) visualStateEvidence.reset();

    const browser = await chromium.launch({ headless: !process.env.HEAD });

    const ctx = {
        browser,
        BASE,
        LOGIN_BASE: process.env.LOGIN_BASE_URL || '',
        FX,
        harness,
    };
    for (const group of GROUPS) {
        await group.register(ctx);
    }

    if (collectingFullEvidence) {
        if (harness.hasFailures()) {
            throw new Error('完整交互断言存在失败，不得生成补充状态 manifest');
        }
        const stateEvidence = visualStateEvidence.finalize();
        console.log(`[interaction-points] supplemental visual states=${stateEvidence.succeeded}/${stateEvidence.total}`);
    }

    await browser.close();

    harness.summarize();
})().catch((e) => {
    console.error('FATAL', e);
    process.exit(2);
});
