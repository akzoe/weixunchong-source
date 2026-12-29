'use strict';

module.exports = async function assertVoucherPolling(p, resultUrl, assert) {
    const now = Date.now();
    await p.clock.install({ time: now });
    await p.clock.pauseAt(now + 1000);
    await p.addInitScript(() => {
        const fetch = window.fetch;
        window.claimRequests = [];
        window.fetch = (url, options) => {
            if (!String(url).startsWith('/app/buy/claim-status?')) return fetch(url, options);
            return new Promise(resolve => window.claimRequests.push(state => resolve(Response.json({ state }))));
        };
    });
    await p.goto(resultUrl);
    const status = p.locator('#deliveryStatus');
    await p.clock.runFor(120000);
    assert(await p.evaluate(() => window.claimRequests.length === 1), '上次查询未完成时重复查询');
    assert(!(await status.innerText()).includes('自动刷新已暂停'), '未满等待时间就停止');
    await p.clock.runFor(3000);
    assert((await status.innerText()).includes('自动刷新已暂停'), '挂起请求阻止了手动恢复');
    await p.evaluate(() => window.claimRequests[0]('pending'));
    assert((await status.innerText()).includes('自动刷新已暂停'), '迟到的结果覆盖了暂停提示');

    let refreshes = 0;
    p.on('request', request => {
        if (request.isNavigationRequest() && request.url() === resultUrl) refreshes++;
    });
    await Promise.all([p.waitForEvent('load'), p.locator('#successPrimaryAction').click()]);
    assert(refreshes === 1 && p.url() === resultUrl, '手动刷新未回到原结果页');
    await p.clock.runFor(3000);
    await p.evaluate(() => window.claimRequests[0]('pending'));
    assert((await status.innerText()).includes('正在创建凭证'), '首次查询没有显示等待状态');
    await p.clock.runFor(3000);
    assert(await p.evaluate(() => window.claimRequests.length === 2), '正常路径应当查询两次');
    await Promise.all([p.waitForEvent('load'), p.evaluate(() => window.claimRequests[1]('ready'))]);
    assert(refreshes === 2 && p.url() === resultUrl, '凭证就绪后应只刷新一次');
    return '暂停后可手动刷新，就绪后自动刷新一次';
};
