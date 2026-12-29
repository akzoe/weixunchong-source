'use strict';
/**
 * 回归：run-all.js preflight 的 DB 就绪判定。
 *
 * 根因回放：/app/ 首页不碰库（无库也返回 200），旧 preflight 只探它，会放行一个
 * "碰库即 500" 的后端，令全部 DB 支撑用例以 500 级联失败、噪声掩盖 "测试库没起" 的真根因。
 * 现 preflight 额外解析 health.checks.db；本测试钉死该纯函数的三态判定，防回潮。
 *
 * 运行：node tests/e2e/run-all.preflight.test.js
 */

const assert = require('assert');
const { parseHealthDbReady, shouldBlockForDb } = require('./run-all.js');

let failed = 0;
function check(actual, expected, label) {
    try {
        assert.strictEqual(actual, expected);
        console.log(`✓ ${label}`);
    } catch (e) {
        failed++;
        console.log(`✗ ${label} — 期望 ${JSON.stringify(expected)}，实际 ${JSON.stringify(actual)}`);
    }
}

// 纯解析三态
check(parseHealthDbReady('{"status":"degraded","checks":{"db":false}}'), false, 'checks.db=false → 不可用');
check(parseHealthDbReady('{"status":"ok","checks":{"db":true}}'), true, 'checks.db=true → 可用');
check(parseHealthDbReady('<!doctype html>\n<b>Fatal error</b> 500'), null, '非 JSON → 未知');
check(parseHealthDbReady('{"status":"ok"}'), null, '缺 checks.db → 未知');
check(parseHealthDbReady(''), null, '空 body → 未知');

// 拦截决策（状态 + body 组合）
check(shouldBlockForDb(503, '{"checks":{"db":false}}'), true, '503 + db=false → 拦截');
check(shouldBlockForDb(200, '{"checks":{"db":true}}'), false, '200 + db=true → 放行');
check(shouldBlockForDb(503, '{"checks":{"db":true}}'), false, '503 但 db=true（磁盘/队列降级）→ 放行');
check(shouldBlockForDb(503, '<br /><b>Warning</b>: mysqli...'), true, '无库时 warning 污染 body + health 503 → 拦截（根因场景）');
check(shouldBlockForDb(200, '<br />polluted-but-up'), false, 'body 不可解析但 health 200 → 放行');
check(shouldBlockForDb(0, ''), false, 'health 不可达（status 0）→ 不阻断，交由后续用例暴露');

console.log(`\n合计：11 项，失败：${failed}`);
process.exit(failed > 0 ? 1 : 0);
