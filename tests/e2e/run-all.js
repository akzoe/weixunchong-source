#!/usr/bin/env node
/**
 * E2E 测试运行器 - 按优先级执行所有测试并生成报告
 *
 * 用法：
 *   node tests/e2e/run-all.js
 *   TEST_BASE_URL=http://127.0.0.1:8765 node tests/e2e/run-all.js
 *
 * 运行前会探测 GET {TEST_BASE_URL}/app/（可用 E2E_SKIP_PREFLIGHT=1 跳过）。
 */

'use strict';

const { spawnSync } = require('child_process');
const fs = require('fs');
const http = require('http');
const https = require('https');
const path = require('path');
const { URL } = require('url');

const BASE_URL = process.env.TEST_BASE_URL || 'http://127.0.0.1:8765';
const E2E_DIR = __dirname;
const TMP_DIR = path.resolve(__dirname, '../../tmp');
const TIMESTAMP = new Date().toISOString().replace(/[:.]/g, '-').slice(0, 19);

// 确保 tmp 目录存在
if (!fs.existsSync(TMP_DIR)) {
    fs.mkdirSync(TMP_DIR, { recursive: true });
}

// 测试文件清单（按模块分组）
const TEST_SUITES = [
    // 前台 C 端（6 父模块）
    { module: '① 首页+购买前 intake', file: 'home-publish.js', priority: 1 },
    { module: '② 购卡支付', file: 'buy-traditional.js', priority: 1 },
    { module: '② 购卡支付', file: 'buy-auto-use.js', priority: 1 },
    { module: '② 购卡支付', file: 'buy-success-branches.js', priority: 1 },
    { module: '② 购卡支付', file: 'payment-check-status.js', priority: 1 },
    { module: '② 购卡支付', file: 'payment-notify-http.js', priority: 2 },
    { module: '③ 订单+素材交付+售后', file: 'order-delivery.js', priority: 2 },
    { module: '④ 卡券', file: 'voucher.js', priority: 2 },
    { module: '⑤ 登录+账户', file: 'auth-account.js', priority: 2 },
    { module: '⑥ 错误页', file: 'error-pages.js', priority: 3 },

    // 后台 B 端（1 父模块）
    { module: '⑦ Admin', file: 'dashboard-security.js', priority: 1 },
    { module: '⑦ Admin', file: 'refund.js', priority: 2 },

    // 背景层（2 父模块）
    { module: '⑧ 运维基础设施', file: 'infra.js', priority: 3 },
    { module: '⑨ 站点元/兼容层', file: 'site-meta.js', priority: 3 },
    { module: '⑨ 站点元/兼容层', file: 'public-nginx-links.js', priority: 3 },

    // 非微信环境
    { module: '⑥ 错误页', file: 'h5-non-wechat.js', priority: 3 },
];

// 运行单个测试文件
function runTest(testFile) {
    const testPath = path.join(E2E_DIR, testFile);

    if (!fs.existsSync(testPath)) {
        return {
            file: testFile,
            status: 'SKIP',
            reason: '文件不存在',
            duration: 0,
            output: '',
        };
    }

    const startTime = Date.now();
    const result = spawnSync('node', [testPath], {
        cwd: path.resolve(E2E_DIR, '../..'),
        encoding: 'utf8',
        timeout: 60000,
        env: { ...process.env, TEST_BASE_URL: BASE_URL },
    });
    const duration = Date.now() - startTime;

    return {
        file: testFile,
        status: result.status === 0 ? 'PASS' : result.status === 2 ? 'SKIP' : 'FAIL',
        exitCode: result.status,
        duration,
        output: result.stdout + result.stderr,
    };
}

// 解析测试输出，提取通过/失败统计
function parseTestOutput(output) {
    const lines = output.split('\n');
    let passed = 0;
    let failed = 0;
    let skipped = 0;

    for (const line of lines) {
        if (line.startsWith('✓') || line.startsWith('✔')) {
            passed++;
        } else if (line.startsWith('✗')) {
            failed++;
        } else if (line.includes('SKIP') || line.includes('跳过')) {
            skipped++;
        }
    }

    // 尝试从汇总行提取（如 "5/7 passed, 2 failed"）
    const summaryMatch = output.match(/(\d+)\/(\d+)\s+passed,\s+(\d+)\s+failed/);
    if (summaryMatch) {
        passed = parseInt(summaryMatch[1], 10);
        failed = parseInt(summaryMatch[3], 10);
    }

    return { passed, failed, skipped };
}

/**
 * 探测 HTTP 服务是否可达（Node 内置 http/https，无 npm 依赖）。
 * @returns {Promise<{ok:boolean,status:number,error?:string}>}
 */
function probeHttpUrl(probeUrl, timeoutMs) {
    return new Promise((resolve) => {
        const client = probeUrl.protocol === 'https:' ? https : http;
        const req = client.get(probeUrl, { timeout: timeoutMs }, (res) => {
            res.resume();
            const status = res.statusCode || 0;
            resolve({ ok: status >= 200 && status < 400, status });
        });
        req.on('timeout', () => {
            req.destroy();
            resolve({ ok: false, status: 0, error: 'timeout' });
        });
        req.on('error', (err) => {
            resolve({ ok: false, status: 0, error: err.code || err.message });
        });
    });
}

/**
 * GET 请求并返回文本 body（Node 内置 http/https，无 npm 依赖）。
 * @returns {Promise<{status:number,body:string}>}
 */
function fetchBody(probeUrl, timeoutMs) {
    return new Promise((resolve) => {
        const client = probeUrl.protocol === 'https:' ? https : http;
        const req = client.get(probeUrl, { timeout: timeoutMs }, (res) => {
            let data = '';
            res.on('data', (chunk) => { data += chunk; });
            res.on('end', () => resolve({ status: res.statusCode || 0, body: data }));
        });
        req.on('timeout', () => { req.destroy(); resolve({ status: 0, body: '' }); });
        req.on('error', () => resolve({ status: 0, body: '' }));
    });
}

/**
 * 解析 admin/health.php 载荷判断数据库是否就绪。
 * 返回 true=DB 可用；false=DB 明确不可用（checks.db===false）；null=无法判定（不阻断）。
 * 根因：/app/ 首页不碰库（无库也返回 200），单探它会放行"碰库即 500"的后端。
 */
function parseHealthDbReady(body) {
    let json;
    try {
        json = JSON.parse(body);
    } catch (e) {
        return null;
    }
    if (!json || typeof json !== 'object' || !json.checks || typeof json.checks !== 'object') {
        return null;
    }
    if (json.checks.db === true) return true;
    if (json.checks.db === false) return false;
    return null;
}

/**
 * 综合 health 的 HTTP 状态 + body 判断是否应拦截（后端 DB 不可用）。
 * - checks.db=true → 放行（即便因磁盘/队列等非 DB 原因 503）
 * - checks.db=false → 拦截
 * - body 无法解析（无库时 PHP warning 常把 health 输出污染成 HTML）→ 看状态：health 5xx 即拦截
 */
function shouldBlockForDb(healthStatus, body) {
    const dbReady = parseHealthDbReady(body);
    if (dbReady === true) return false;
    if (dbReady === false) return true;
    return Number(healthStatus) >= 500;
}

/**
 * E2E 前置检查：避免无本地 PHP 服务时整批用例以 404 失败（spider T-07），
 * 并在"入口可达但后端数据库不可用"时 fail-fast（否则 DB 支撑页 500 级联、噪声掩盖真根因）。
 */
async function preflightBaseUrl(baseUrl) {
    if (process.env.E2E_SKIP_PREFLIGHT === '1') {
        return { ok: true, skipped: true, url: '' };
    }

    const root = String(baseUrl).replace(/\/+$/, '');
    const probeUrl = new URL('/app/', `${root}/`);
    const result = await probeHttpUrl(probeUrl, 5000);
    if (!result.ok) {
        return { ...result, url: probeUrl.href };
    }

    // /app/ 首页不依赖数据库（无库也 200）；再探 health.php 的 db 检查坐实后端就绪。
    // checks.db=true 放行；db=false 或（无库时 warning 污染 body 且 health 5xx）拦截；health 不可达时不阻断。
    const healthUrl = new URL('/app/admin/health.php', `${root}/`);
    const health = await fetchBody(healthUrl, 5000);
    if (shouldBlockForDb(health.status, health.body)) {
        return { ok: false, url: healthUrl.href, dbUnready: true };
    }

    return { ...result, url: probeUrl.href };
}

// 生成覆盖率矩阵
function generateCoverageMatrix(results) {
    const moduleMap = new Map();

    for (const suite of TEST_SUITES) {
        if (!moduleMap.has(suite.module)) {
            moduleMap.set(suite.module, { tests: [], status: 'UNCOVERED' });
        }

        const result = results.find(r => r.file === suite.file);
        if (result) {
            moduleMap.get(suite.module).tests.push(result);
        }
    }

    // 计算每个模块的状态
    for (const [module, data] of moduleMap.entries()) {
        const hasPass = data.tests.some(t => t.status === 'PASS');
        const hasFail = data.tests.some(t => t.status === 'FAIL');
        const allSkip = data.tests.every(t => t.status === 'SKIP');

        if (hasPass && !hasFail) {
            data.status = 'COVERED';
        } else if (hasPass && hasFail) {
            data.status = 'PARTIAL';
        } else if (allSkip) {
            data.status = 'SKIPPED';
        } else if (hasFail) {
            data.status = 'FAILED';
        }
    }

    return moduleMap;
}

// 主流程
async function main() {
    console.log('═══════════════════════════════════════════════════════');
    console.log('  微寻宠 E2E 测试套件 - 全量运行');
    console.log('═══════════════════════════════════════════════════════');
    console.log(`BASE_URL:  ${BASE_URL}`);
    console.log(`测试文件:  ${TEST_SUITES.length} 个`);
    console.log(`时间戳:    ${TIMESTAMP}`);
    console.log('═══════════════════════════════════════════════════════\n');

    const preflight = await preflightBaseUrl(BASE_URL);
    if (!preflight.ok && preflight.dbUnready) {
        console.error('✗ E2E 前置检查失败：应用入口可达，但后端数据库不可用（health.checks.db=false）');
        console.error(`  探测 URL: ${preflight.url}`);
        console.error('');
        console.error('这些 E2E 依赖可用的测试库 + 运行时配置（DEBUG_AUTO_LOGIN / admin 凭证 / 种子数据），');
        console.error('请用编排脚本启动整套栈，而非裸预览服务：');
        console.error('  WXC_DEV_PORT=8080 bash tools/run-dev-e2e.sh          # 测试库已就绪时');
        console.error('  WXC_DEV_PORT=8080 WXC_DEV_START_MYSQL=1 bash tools/run-dev-e2e.sh  # 需 Docker 起测试库');
        console.error('（裸 php -S 无 .env.php 时 DB host=your_db_host，碰库页面必 500）');
        process.exit(2);
    }
    if (!preflight.ok) {
        console.error('✗ E2E 前置检查失败：无法访问应用入口');
        console.error(`  探测 URL: ${preflight.url}`);
        if (preflight.error) {
            console.error(`  错误: ${preflight.error}`);
        } else if (preflight.status) {
            console.error(`  HTTP 状态: ${preflight.status}（期望 2xx/3xx）`);
        }
        console.error('');
        console.error('请先启动本地 Web 服务，例如（仓库根目录）：');
        console.error('  php -S 127.0.0.1:8765 -t .');
        console.error('或设置 TEST_BASE_URL 指向已运行的实例；仅调试脚本逻辑时可设 E2E_SKIP_PREFLIGHT=1');
        process.exit(2);
    }
    if (!preflight.skipped) {
        console.log(`✓ 前置检查通过 (${preflight.url})\n`);
    }

    const results = [];

    // 按优先级分组运行；单个失败不遮蔽其余模块的回归结果。
    const priorityGroups = [1, 2, 3];

    for (const priority of priorityGroups) {
        const testsInGroup = TEST_SUITES.filter(s => s.priority === priority);
        console.log(`\n▶ 运行优先级 ${priority} 测试（${testsInGroup.length} 个）...\n`);

        for (const suite of testsInGroup) {
            process.stdout.write(`  ${suite.file.padEnd(30)} ... `);
            const result = runTest(suite.file);
            results.push({ ...result, module: suite.module, priority: suite.priority });

            const statusIcon = result.status === 'PASS' ? '✓' : result.status === 'SKIP' ? '⊘' : '✗';
            const statusColor = result.status === 'PASS' ? '\x1b[32m' : result.status === 'SKIP' ? '\x1b[33m' : '\x1b[31m';
            console.log(`${statusColor}${statusIcon} ${result.status}\x1b[0m (${result.duration}ms)`);

        }
    }

    // 统计
    const totalTests = results.length;
    const passedTests = results.filter(r => r.status === 'PASS').length;
    const failedTests = results.filter(r => r.status === 'FAIL').length;
    const skippedTests = results.filter(r => r.status === 'SKIP').length;

    console.log('\n═══════════════════════════════════════════════════════');
    console.log('  测试汇总');
    console.log('═══════════════════════════════════════════════════════');
    console.log(`总计:   ${totalTests} 个测试文件`);
    console.log(`通过:   ${passedTests} 个 (${((passedTests / totalTests) * 100).toFixed(1)}%)`);
    console.log(`失败:   ${failedTests} 个`);
    console.log(`跳过:   ${skippedTests} 个`);
    console.log('═══════════════════════════════════════════════════════\n');

    // 生成覆盖率矩阵
    const coverageMatrix = generateCoverageMatrix(results);

    console.log('测试文件执行分布（入口及行为验收另见逐项台账）：\n');
    for (const [module, data] of coverageMatrix.entries()) {
        const statusIcon = data.status === 'COVERED' ? '✓' : data.status === 'PARTIAL' ? '◐' : data.status === 'SKIPPED' ? '⊘' : '✗';
        const statusColor = data.status === 'COVERED' ? '\x1b[32m' : data.status === 'PARTIAL' ? '\x1b[33m' : '\x1b[31m';
        console.log(`  ${statusColor}${statusIcon}\x1b[0m ${module.padEnd(25)} [${data.status}] (${data.tests.length} 测试)`);
    }

    // 生成详细报告（文本格式）
    const reportTxt = generateTextReport(results, coverageMatrix, {
        totalTests,
        passedTests,
        failedTests,
        skippedTests,
        timestamp: TIMESTAMP,
        baseUrl: BASE_URL,
    });

    const reportTxtPath = path.join(TMP_DIR, `${TIMESTAMP}_e2e-report.txt`);
    fs.writeFileSync(reportTxtPath, reportTxt, 'utf8');
    console.log(`\n✓ 文本报告已生成: ${reportTxtPath}`);

    // 生成 JSON 报告
    const reportJson = {
        timestamp: TIMESTAMP,
        baseUrl: BASE_URL,
        summary: { totalTests, passedTests, failedTests, skippedTests },
        results,
        coverage: Array.from(coverageMatrix.entries()).map(([module, data]) => ({
            module,
            status: data.status,
            tests: data.tests.map(t => ({ file: t.file, status: t.status })),
        })),
    };

    const reportJsonPath = path.join(TMP_DIR, `${TIMESTAMP}_e2e-report.json`);
    fs.writeFileSync(reportJsonPath, JSON.stringify(reportJson, null, 2), 'utf8');
    console.log(`✓ JSON 报告已生成: ${reportJsonPath}`);

    // 失败详情
    if (failedTests > 0) {
        console.log('\n═══════════════════════════════════════════════════════');
        console.log('  失败测试详情');
        console.log('═══════════════════════════════════════════════════════\n');

        for (const result of results.filter(r => r.status === 'FAIL')) {
            console.log(`✗ ${result.file} (${result.module})`);
            console.log(`  退出码: ${result.exitCode}`);
            console.log(`  输出:\n${result.output.split('\n').map(l => '    ' + l).join('\n')}\n`);
        }
    }

    // 退出码
    process.exit(failedTests > 0 ? 1 : 0);
}

// 生成文本报告
function generateTextReport(results, coverageMatrix, summary) {
    const lines = [];

    lines.push('═══════════════════════════════════════════════════════════════════');
    lines.push('  微寻宠项目 E2E 测试报告');
    lines.push('═══════════════════════════════════════════════════════════════════');
    lines.push('');
    lines.push(`生成时间: ${summary.timestamp}`);
    lines.push(`测试环境: ${summary.baseUrl}`);
    lines.push('');
    lines.push('─────────────────────────────────────────────────────────────────');
    lines.push('  测试汇总');
    lines.push('─────────────────────────────────────────────────────────────────');
    lines.push('');
    lines.push(`总计:   ${summary.totalTests} 个测试文件`);
    lines.push(`通过:   ${summary.passedTests} 个 (${((summary.passedTests / summary.totalTests) * 100).toFixed(1)}%)`);
    lines.push(`失败:   ${summary.failedTests} 个`);
    lines.push(`跳过:   ${summary.skippedTests} 个`);
    lines.push('');
    lines.push('─────────────────────────────────────────────────────────────────');
    lines.push('  模块覆盖率矩阵');
    lines.push('─────────────────────────────────────────────────────────────────');
    lines.push('');

    for (const [module, data] of coverageMatrix.entries()) {
        const statusIcon = data.status === 'COVERED' ? '✓' : data.status === 'PARTIAL' ? '◐' : data.status === 'SKIPPED' ? '⊘' : '✗';
        lines.push(`  ${statusIcon} ${module.padEnd(30)} [${data.status.padEnd(10)}] (${data.tests.length} 测试)`);

        for (const test of data.tests) {
            const testIcon = test.status === 'PASS' ? '✓' : test.status === 'SKIP' ? '⊘' : '✗';
            lines.push(`      ${testIcon} ${test.file.padEnd(30)} ${test.status} (${test.duration}ms)`);
        }
        lines.push('');
    }

    lines.push('─────────────────────────────────────────────────────────────────');
    lines.push('  详细结果');
    lines.push('─────────────────────────────────────────────────────────────────');
    lines.push('');

    for (const result of results) {
        lines.push(`${result.file} (${result.module})`);
        lines.push(`  状态: ${result.status}`);
        lines.push(`  耗时: ${result.duration}ms`);

        if (result.status === 'FAIL') {
            lines.push(`  退出码: ${result.exitCode}`);
            lines.push('  输出:');
            lines.push(result.output.split('\n').map(l => '    ' + l).join('\n'));
        } else if (result.status === 'SKIP') {
            lines.push(`  原因: ${result.reason || '未知'}`);
        } else {
            const stats = parseTestOutput(result.output);
            lines.push(`  通过: ${stats.passed}, 失败: ${stats.failed}, 跳过: ${stats.skipped}`);
        }

        lines.push('');
    }

    lines.push('═══════════════════════════════════════════════════════════════════');
    lines.push('  报告结束');
    lines.push('═══════════════════════════════════════════════════════════════════');

    return lines.join('\n');
}

// 运行（仅直接执行时；被 require 时导出纯函数供回归测试）
if (require.main === module) {
    main().catch((err) => {
        console.error(err);
        process.exit(2);
    });
}

module.exports = { parseHealthDbReady, shouldBlockForDb };
