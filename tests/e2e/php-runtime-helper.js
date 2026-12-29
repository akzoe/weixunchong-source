'use strict';
// Keep fixture CLI and HTTP requests on the same PHP 7.4 runtime/session store.
const child = require('child_process');
const path = require('path');
const fs = require('fs');
const ROOT = path.resolve(__dirname, '../..');
let validated = false;
function spawnSync(command, args, options = {}) {
    if (command !== 'php') return child.spawnSync(command, args, options);
    const container = process.env.WXC_E2E_PHP_CONTAINER;
    if (!container) {
        const php = process.env.WXC_PHP74_BIN || 'php';
        const pid = process.env.WXC_E2E_HTTP_PID || '';
        const base = new URL(process.env.TEST_BASE_URL || 'http://127.0.0.1:8765');
        const owner = /^\d+$/.test(pid) ? child.spawnSync('ps', ['-p', pid, '-o', 'command='], {encoding: 'utf8'}).stdout || '' : '';
        const version = child.spawnSync(php, ['-r', 'echo PHP_VERSION;'], {encoding: 'utf8'});
        if (base.hostname !== '127.0.0.1' || base.port === '8080' || version.stdout !== '7.4.33'
            || !(owner.includes(ROOT + '/tools/php-dev-router.php') || owner.includes(ROOT + '/tools/php74-serve.sh'))) {
            throw new Error('E2E PHP fixture requires the owned PHP 7.4 HTTP stack; use run-dev-e2e.sh');
        }
        const directory = fs.readdirSync(path.join(ROOT, 'tmp')).find(name => name.includes('_verify-runtime_' + base.port + '_' + pid + '_'));
        if (!directory) throw new Error('Owned native test storage unavailable');
        const runtime = path.join(ROOT, 'tmp', directory);
        const bootstrap = path.join(ROOT, 'tests/fixtures/http-runtime.php');
        const nativeArgs = withBootstrap(args, bootstrap);
        return child.spawnSync(php, nativeArgs, {...options, env: {...process.env, ...(options.env || {}),
            ENV: 'testing', APP_CONFIG_PATH: path.join(ROOT, '.env.php.test'), WXC_VERIFY_RUNTIME_DIR: runtime}, timeout: options.timeout || 30000});
    }
    if (!/^[a-f0-9]{12,64}$/.test(container)) throw new Error('Invalid owned E2E container identity');
    if (!validated) {
        const probe = child.spawnSync('docker', ['inspect', container], {encoding: 'utf8'});
        if (probe.status !== 0) throw new Error('E2E PHP container unavailable');
        const config = JSON.parse(probe.stdout)[0];
        const labels = config.Config.Labels || {};
        const base = new URL(process.env.TEST_BASE_URL || 'http://127.0.0.1:8765');
        const port = base.port;
        const mapping = config.NetworkSettings.Ports[port + '/tcp'] || [];
        if (base.hostname !== '127.0.0.1' || port === '8080' || labels['wxc.verify.root'] !== ROOT
            || labels['wxc.verify.port'] !== port || !mapping.some(p => p.HostIp === '127.0.0.1' && p.HostPort === port)
            || !config.Config.Env.includes('ENV=testing')
            || !config.Config.Env.includes('APP_CONFIG_PATH=/workspace/.env.php.test')) {
            throw new Error('Refusing PHP fixture outside the owned isolated test stack');
        }
        validated = true;
    }
    const mapped = args.map(arg => typeof arg === 'string' ? arg.split(ROOT).join('/workspace') : arg);
    const environment = ['--env', 'APP_CONFIG_PATH=/workspace/.env.php.test', '--env', 'ENV=testing'];
    for (const [key, value] of Object.entries(options.env || {})) {
        if (/^(E2E_|TEST_)/.test(key)) environment.push('--env', key + '=' + String(value).split(ROOT).join('/workspace'));
    }
    return child.spawnSync('docker', ['exec', ...environment, '--workdir', '/workspace', container, 'php', ...withBootstrap(mapped, '/workspace/tests/fixtures/http-runtime.php')],
        {...options, input: options.input, timeout: options.timeout || 30000});
}
function withBootstrap(args, bootstrap) {
    const result = [...args];
    const inline = result.indexOf('-r');
    if (inline >= 0) {
        const source = result[inline + 1];
        const declaration = source.match(/^\s*declare\(strict_types=1\);/);
        const prefix = declaration ? declaration[0] : '';
        result[inline + 1] = prefix + ' require ' + JSON.stringify(bootstrap) + '; ' + source.slice(prefix.length);
        return result;
    }
    return ['-d', 'auto_prepend_file=' + bootstrap, ...result];
}
module.exports = {spawnSync};
