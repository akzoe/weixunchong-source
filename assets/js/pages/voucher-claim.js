/** Prevent duplicate voucher-claim submissions and expose local progress. */
(function () {
    'use strict';

    var form = document.getElementById('voucherClaimForm');
    var button = document.getElementById('submitBtn');
    var retryButton = document.getElementById('voucherClaimRetry');
    var retryAfter = document.querySelector('[data-claim-retry-after]');
    var retryLabel = document.querySelector('[data-claim-retry-label]');

    function enableRetry() {
        if (!retryButton) return;
        retryButton.setAttribute('href', retryButton.getAttribute('data-claim-retry-url') || '');
        retryButton.removeAttribute('aria-disabled');
        retryButton.removeAttribute('tabindex');
        if (retryLabel) retryLabel.hidden = false;
    }

    function claimRetryAfter() {
        if (!retryButton || !retryAfter) return;
        var remaining = parseInt(retryAfter.getAttribute('data-claim-retry-after') || '0', 10);
        if (remaining <= 0) {
            enableRetry();
            return;
        }
        var deadline = Date.now() + (remaining * 1000);
        function refreshRetryState() {
            remaining = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
            retryAfter.textContent = remaining > 0 ? remaining + ' 秒后可重试。' : '现在可以重试。';
            if (remaining <= 0) {
                enableRetry();
                return true;
            }
            return false;
        }
        retryButton.addEventListener('click', function (event) {
            if (retryButton.getAttribute('aria-disabled') === 'true') event.preventDefault();
        });
        if (refreshRetryState()) return;
        var timer = window.setInterval(function () {
            if (refreshRetryState()) window.clearInterval(timer);
        }, 1000);
        window.addEventListener('pageshow', function () {
            if (refreshRetryState()) window.clearInterval(timer);
        });
    }

    claimRetryAfter();
    if (!form || !button) return;
    var submitting = false;

    function resetClaimState() {
        submitting = false;
        if (window.WXCPageUI) window.WXCPageUI.setSubmitLoading(false, button);
    }

    window.addEventListener('pageshow', resetClaimState);

    form.addEventListener('submit', function (event) {
        if (submitting) {
            event.preventDefault();
            return;
        }
        submitting = true;
        if (window.WXCPageUI) window.WXCPageUI.setSubmitLoading(true, button);
    });
})();
