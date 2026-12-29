;(function (window) {
    'use strict';

    /**
     * check-status 轮询状态机唯一实现（Q-02 收敛，2026-07-03）。
     *
     * native / jsapi 两个支付页共享：间隔预算、HTTP 失败恢复、终态消费与网络重试反馈
     * 全部内聚于此，页面只做 DOM 接线（守卫 PaymentChannelHardeningContractTest）。
     */
    function createStatusPoller(opts) {
        var failStreak = 0;
        var serverFailureStreak = 0;
        var statusBeforeWarn = null;
        var retryAfterMs = 0;
        var timer = null;
        var done = false;
        var inFlight = false;

        function rememberStatus() {
            if (statusBeforeWarn === null) {
                statusBeforeWarn = opts.currentStatus ? opts.currentStatus() : '';
            }
        }

        function restoreStatus() {
            failStreak = 0;
            serverFailureStreak = 0;
            if (statusBeforeWarn !== null) {
                opts.setStatus(statusBeforeWarn);
                statusBeforeWarn = null;
            }
        }

        function stopWithRecovery(message, reason) {
            if (done) return;
            stop();
            opts.setStatus(message);
            if (typeof opts.onRecovery === 'function') {
                opts.onRecovery({ reason: reason, message: message });
            }
        }

        function retryAfterMilliseconds(response) {
            var header = response.headers.get('Retry-After');
            var seconds = parseInt(header || '4', 10);
            if (!isFinite(seconds) || seconds < 1) seconds = 4;
            return Math.min(seconds, 60) * 1000;
        }

        function handleHttpFailure(response) {
            if (response.status === 403) {
                stopWithRecovery('无权确认支付结果，请返回收银台重新确认。', 'forbidden');
                return;
            }
            if (response.status === 429) {
                rememberStatus();
                retryAfterMs = Date.now() + retryAfterMilliseconds(response);
                opts.setStatus('请求较多，稍后将继续确认支付结果。');
                return;
            }
            if (response.status >= 500) {
                serverFailureStreak += 1;
                rememberStatus();
                if (serverFailureStreak >= 3) {
                    stopWithRecovery('服务暂时不可用，请稍后再确认支付结果。', 'server_error');
                    return;
                }
                opts.setStatus('支付结果服务暂时不可用，正在重试。');
                return;
            }
            stopWithRecovery('暂时无法确认支付结果，请返回收银台重新确认。', 'invalid_response');
        }

        function handleNetworkFailure() {
            failStreak += 1;
            if (failStreak >= 3 && !done) {
                rememberStatus();
                opts.setStatus('网络不稳，正在重试');
            }
        }

        function poll() {
            if (done || inFlight || Date.now() < retryAfterMs) return;
            inFlight = true;
            fetch(opts.checkStatusUrl, { credentials: 'same-origin' })
                .then(function (response) {
                    if (done) return;
                    if (!response.ok) {
                        handleHttpFailure(response);
                        return { handledFailure: true };
                    }
                    return response.json();
                })
                .then(function (json) {
                    if (done || !json || json.handledFailure) return;
                    restoreStatus();
                    if (json.success === false) {
                        stopWithRecovery('暂时无法确认支付结果，请返回收银台重新确认。', 'invalid_payload');
                        return;
                    }
                    if (json.payment_confirmed === true) {
                        finish(json.voucher_code || '');
                    }
                })
                .catch(function () {
                    if (!done) handleNetworkFailure();
                })
                .then(function () {
                    inFlight = false;
                });
        }

        function finish(voucherCode) {
            stop();
            opts.onPaid(voucherCode);
        }

        function start() {
            if (!done && timer === null) {
                timer = window.setInterval(poll, opts.intervalMs || 4000);
            }
        }

        function stop() {
            done = true;
            if (timer !== null) {
                window.clearInterval(timer);
                timer = null;
            }
        }

        return { start: start, stop: stop, poll: poll };
    }

    window.WXCPaymentPoller = { createStatusPoller: createStatusPoller };
})(window);
