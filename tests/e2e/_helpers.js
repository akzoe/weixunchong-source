/**
 * E2E 测试共用工具（零 npm 依赖）
 *
 * P3 W5 helper 抽取（2026-05-03）：原 buy-traditional.js / buy-auto-use.js
 * 等各自实现 CookieJar + request + runTest 三件套；集中到此文件避免散布。
 *
 * 用法：
 *   const { CookieJar, request, runTest, summarize } = require('./_helpers');
 *   await runTest('step 1', async () => { ... });
 *   const failed = summarize();
 *   process.exit(failed > 0 ? 1 : 0);
 */
'use strict';

const http = require('http');
const https = require('https');
const { URL } = require('url');

/** 简易 cookie 容器（支持 Set-Cookie 解析 + Cookie header 生成） */
class CookieJar {
    constructor() {
        this.jar = new Map();
    }
    setFromHeaders(sc) {
        if (!sc) return;
        (Array.isArray(sc) ? sc : [sc]).forEach((raw) => {
            const pair = raw.split(';')[0].trim();
            const eq = pair.indexOf('=');
            if (eq > 0) this.jar.set(pair.slice(0, eq), pair.slice(eq + 1));
        });
    }
    header() {
        return this.jar.size
            ? [...this.jar.entries()].map(([k, v]) => `${k}=${v}`).join('; ')
            : '';
    }
}

/**
 * HTTP 请求（支持 GET/POST/PUT/DELETE；自动 Cookie；不自动跟 redirect）。
 *
 * @param {string} method
 * @param {string} urlStr
 * @param {object} [opts]
 * @param {string|Buffer|null} [opts.body]
 * @param {object} [opts.headers]
 * @param {CookieJar|null} [opts.cookieJar]
 * @returns {Promise<{status: number, headers: object, body: string}>}
 */
function request(method, urlStr, { body = null, headers = {}, cookieJar = null } = {}) {
    return new Promise((resolve, reject) => {
        const u = new URL(urlStr);
        const h = Object.assign(
            { 'User-Agent': 'Mozilla/5.0 MicroMessenger/8.0' },
            headers
        );
        if (cookieJar) {
            const c = cookieJar.header();
            if (c) h['Cookie'] = c;
        }
        if (body && !h['Content-Type']) {
            h['Content-Type'] = 'application/x-www-form-urlencoded';
        }
        if (body) h['Content-Length'] = Buffer.byteLength(body);
        const client = u.protocol === 'https:' ? https : http;

        const req = client.request(
            {
                method,
                hostname: u.hostname,
                port: u.port || (u.protocol === 'https:' ? 443 : 80),
                path: u.pathname + u.search,
                headers: h,
            },
            (res) => {
                const chunks = [];
                res.on('data', (c) => chunks.push(c));
                res.on('end', () => {
                    if (cookieJar && res.headers['set-cookie']) {
                        cookieJar.setFromHeaders(res.headers['set-cookie']);
                    }
                    resolve({
                        status: res.statusCode,
                        headers: res.headers,
                        body: Buffer.concat(chunks).toString('utf8'),
                    });
                });
            }
        );
        req.on('error', reject);
        if (body) req.write(body);
        req.end();
    });
}

/** 全局测试结果收集器 */
const results = [];

/**
 * 运行一个测试 step，捕获异常，收集成功 / 失败。
 */
async function runTest(name, fn) {
    try {
        const rv = await fn();
        results.push({ name, ok: true, detail: rv || '' });
        console.log(`✓ ${name}${rv ? ` · ${rv}` : ''}`);
    } catch (e) {
        results.push({ name, ok: false, detail: e.message });
        console.error(`✗ ${name} · ${e.message}`);
    }
}

/** 汇总打印 + 返回失败数 */
function summarize() {
    const failed = results.filter((r) => !r.ok).length;
    console.log(`\n${results.length - failed}/${results.length} passed, ${failed} failed`);
    return failed;
}

/** 断言辅助（抛异常让 runTest 捕获） */
function assert(cond, msg) {
    if (!cond) throw new Error(msg || 'assertion failed');
}

module.exports = {
    CookieJar,
    request,
    runTest,
    summarize,
    assert,
};
