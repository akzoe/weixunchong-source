'use strict';

// Exercise both production adapters. Only the DOM URL parser is simulated;
// no browser request is sent and no real session token is used.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../../assets/js/common/csrf-interceptor.js'), 'utf8');
const pageUrl = 'https://www.weixunchong.com/app/user';
let passed = 0;
let failed = 0;

function exercise(adapter, url, method, token = 'test-only-csrf-token') {
    let prefilter;
    let originalCalls = 0;
    let originalThis;
    const receiver = {};
    const ajax = adapter === 'jquery'
        ? { ajaxPrefilter(fn) { prefilter = fn; } }
        : { ajaxSettings: { beforeSend() { originalCalls++; originalThis = this; return false; } } };
    const location = new URL(pageUrl);
    const document = {
        querySelector() { return token ? { getAttribute() { return token; } } : null; },
        createElement(tag) {
            assert.equal(tag, 'a');
            let parsed = new URL(pageUrl);
            return {
                set href(value) { parsed = new URL(value, pageUrl); },
                get hostname() { return parsed.hostname; },
                get protocol() { return parsed.protocol; },
                get host() { return parsed.host; }
            };
        }
    };
    const window = { location, [adapter === 'jquery' ? 'jQuery' : 'Zepto']: ajax };
    vm.runInNewContext(source, { window, document, URL }, { filename: 'csrf-interceptor.js' });
    const headers = {};
    const xhr = { setRequestHeader(name, value) { headers[name] = value; } };
    const settings = { url, type: method };
    if (adapter === 'jquery') {
        prefilter(settings, settings, xhr);
    } else {
        assert.equal(ajax.ajaxSettings.beforeSend.call(receiver, xhr, settings), false, 'original cancellation lost');
        assert.equal(originalCalls, 1, 'original beforeSend must run exactly once');
        assert.equal(originalThis, receiver, 'original receiver must be preserved');
    }
    return headers['X-CSRF-Token'];
}

function check(name, fn) {
    try { fn(); passed++; }
    catch (error) { failed++; console.error('FAIL ' + name + ': ' + error.message); }
}

const localUrls = [
    '', '/app/user/logout', '?page=orders', 'materials/public', '../user/logout',
    'https://www.weixunchong.com/app/user/logout',
    'https://WWW.WEIXUNCHONG.COM:443/app/user/logout',
    '//www.weixunchong.com/app/user/logout'
];
const externalUrls = [
    '//example.invalid/collect', '///example.invalid/collect',
    '/\\example.invalid/collect', '\\\\example.invalid/collect',
    'https://example.invalid/collect',
    'http://www.weixunchong.com/app/user/logout',
    'https://www.weixunchong.com:444/collect',
    'https://www.weixunchong.com@example.invalid/collect',
    'https://www.weixunchong.com.example.invalid/collect',
    'javascript:alert(1)', 'data:text/plain,hello', 'mailto:example@example.invalid',
    'http://[invalid', 123, { arbitrary: 'not a URL' }
];
for (const adapter of ['jquery', 'zepto']) {
    for (const url of localUrls) {
        for (const method of ['POST', 'put', 'DELETE']) {
            check(adapter + ' same origin ' + method + ' ' + url, () => {
                assert.equal(exercise(adapter, url, method), 'test-only-csrf-token');
            });
        }
    }
    for (const url of externalUrls) {
        check(adapter + ' foreign/invalid ' + String(url), () => {
            assert.equal(exercise(adapter, url, 'POST'), undefined, 'CSRF token must not leave the exact origin');
        });
    }
    for (const method of ['GET', 'head', 'OPTIONS']) {
        check(adapter + ' safe ' + method, () => assert.equal(exercise(adapter, '/app/user', method), undefined));
    }
    check(adapter + ' missing token', () => assert.equal(exercise(adapter, '/app/user/logout', 'POST', null), undefined));
}
console.log(`CSRF interceptor behavior: ${passed} passed, ${failed} failed`);
if (failed) process.exitCode = 1;
