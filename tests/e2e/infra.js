/**
 * E2E: 运维基础设施
 *
 * 覆盖模块：
 *   健康检查 /app/admin/health.php
 *   CLI bin/console + 5 条 PHP cron（queue / refund / backlog / db-cleanup / search）
 *   PV 埋点 /track.php
 *
 * 运行：
 *   TEST_BASE_URL=http://127.0.0.1:8765 node tests/e2e/infra.js
 */

'use strict';

const { CookieJar, request, runTest, summarize, assert } = require('./_helpers');
const { spawnSync } = require('./php-runtime-helper');
const path = require('path');

const BASE_URL = process.env.TEST_BASE_URL || 'http://127.0.0.1:8765';
const APP_ROOT = path.resolve(__dirname, '../..');

const jar = new CookieJar();

(async () => {
    await runTest('访问健康检查端点', async () => {
        const res = await request('GET', `${BASE_URL}/app/admin/health.php`, { cookieJar: jar });
        assert(res.status === 200, `健康检查返回 ${res.status}，期望 200`);
        let health;
        try {
            health = JSON.parse(res.body);
        } catch (e) {
            throw new Error(`健康检查返回非 JSON 格式: ${res.body.substring(0, 200)}`);
        }
        assert(health.status !== undefined, '健康检查缺少 status 字段');
        assert(health.timestamp !== undefined, '健康检查缺少 timestamp 字段');
    });

    await runTest('验证健康检查包含关键指标', async () => {
        const res = await request('GET', `${BASE_URL}/app/admin/health.php`, { cookieJar: jar });
        const health = JSON.parse(res.body);
        assert(health.checks !== undefined, '健康检查缺少 checks 字段');
        const checks = health.checks;
        const hasDatabase = checks.database !== undefined || checks.db !== undefined;
        const hasFilesystem = checks.filesystem !== undefined || checks.fs !== undefined || checks.disk !== undefined;
        const hasMemory = checks.memory !== undefined || checks.mem !== undefined;
        assert(hasDatabase, '健康检查缺少数据库指标');
        assert(hasFilesystem, '健康检查缺少文件系统指标');
        assert(hasMemory, '健康检查缺少内存指标');
    });

    await runTest('安全响应头基线（/app/ 与 health.php）', async () => {
        const expected = {
            'x-content-type-options': 'nosniff',
            'x-frame-options': 'SAMEORIGIN',
            'referrer-policy': 'strict-origin-when-cross-origin',
            'permissions-policy': 'camera=(), microphone=(), geolocation=(), payment=()',
        };
        for (const url of [`${BASE_URL}/app/`, `${BASE_URL}/app/admin/health.php`]) {
            const res = await request('GET', url, { cookieJar: jar });
            for (const [name, value] of Object.entries(expected)) {
                assert(res.headers[name] === value, `${url} 缺少/错误 ${name}: ${res.headers[name]}`);
            }
        }
        // 明文 HTTP 不得发 HSTS（本地 e2e 恒为 http）
        const plain = await request('GET', `${BASE_URL}/app/`, { cookieJar: jar });
        assert(plain.headers['strict-transport-security'] === undefined, '明文 HTTP 不应返回 HSTS');
    });

    await runTest('测试 PV 埋点端点 (GET)', async () => {
        const res = await request('GET', `${BASE_URL}/app/track.php?page=test&ref=e2e`, { cookieJar: jar });
        assert(
            res.status === 200 || res.status === 204 || res.status === 201,
            `PV 埋点 GET 返回 ${res.status}，期望 200/204/201`
        );
    });

    await runTest('测试 PV 埋点端点 (POST)', async () => {
        const res = await request('POST', `${BASE_URL}/app/track.php`, {
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'page=test&ref=e2e',
            cookieJar: jar
        });
        assert(
            res.status === 200 || res.status === 204 || res.status === 201,
            `PV 埋点 POST 返回 ${res.status}，期望 200/204/201`
        );
    });

    await runTest('测试 CLI 命令可执行性', async () => {
        const binPath = path.join(APP_ROOT, 'bin/console');
        const result = spawnSync('php', [binPath, 'list'], {
            cwd: APP_ROOT,
            encoding: 'utf8',
            timeout: 10000
        });
        assert(result.status === 0, `CLI 命令执行失败，退出码 ${result.status}: ${result.stderr}`);
        assert(result.stdout.length > 0, 'CLI 命令无输出');
    });

    await runTest('验证 CLI 命令列表包含关键命令', async () => {
        const binPath = path.join(APP_ROOT, 'bin/console');
        const result = spawnSync('php', [binPath, 'list'], {
            cwd: APP_ROOT,
            encoding: 'utf8',
            timeout: 10000
        });
        const output = result.stdout;
        assert(output.includes('queue:process'), 'CLI 命令列表缺少 queue:process');
        assert(output.includes('refund:process'), 'CLI 命令列表缺少 refund:process');
        assert(output.includes('db:cleanup'), 'CLI 命令列表缺少 db:cleanup');
        assert(output.includes('search:submit'), 'CLI 命令列表缺少 search:submit');
    });

    const failed = summarize();
    process.exit(failed > 0 ? 1 : 0);
})().catch((e) => { console.error('未捕获异常：', e); process.exit(1); });
