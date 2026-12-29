'use strict';

const fs = require('fs');
const os = require('os');
const path = require('path');

function dirHasChromiumBinary(dir) {
    if (!dir) {
        return false;
    }
    let names;
    try {
        names = fs.readdirSync(dir);
    } catch (e) {
        return false;
    }
    for (const name of names) {
        if (!name.startsWith('chromium')) {
            continue;
        }
        const stack = [path.join(dir, name)];
        while (stack.length) {
            const cur = stack.pop();
            let ents;
            try {
                ents = fs.readdirSync(cur, { withFileTypes: true });
            } catch (e) {
                continue;
            }
            for (const ent of ents) {
                const next = path.join(cur, ent.name);
                if (ent.isDirectory()) {
                    stack.push(next);
                    continue;
                }
                if (ent.name === 'chrome-headless-shell' || ent.name === 'chrome') {
                    return true;
                }
            }
        }
    }
    return false;
}

function resolvePlaywrightBrowsersPath() {
    const candidates = [
        process.env.PLAYWRIGHT_BROWSERS_PATH,
        path.join(os.homedir(), 'Library/Caches/ms-playwright'),
    ];
    const chosen = candidates.find(dirHasChromiumBinary);
    if (chosen) {
        process.env.PLAYWRIGHT_BROWSERS_PATH = chosen;
        return;
    }
    delete process.env.PLAYWRIGHT_BROWSERS_PATH;
}

resolvePlaywrightBrowsersPath();
