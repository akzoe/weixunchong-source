(function () {
    'use strict';

    var form = document.getElementById('paymentSelectForm');
    var btn = document.getElementById('xcPayConfirm');
    var countdown = document.getElementById('checkoutCountdown');
    var countdownLabel = document.getElementById('checkoutCountdownLabel');
    var countdownSuffix = document.getElementById('checkoutCountdownSuffix');
    var countdownAnnouncement = document.getElementById('checkoutCountdownAnnouncement');
    var orderMore = document.querySelector('.checkout-order-more');
    var dock = document.querySelector('.checkout-dock');
    var timeoutPopup = document.getElementById('checkoutTimeoutPopup');
    var restartButton = document.getElementById('checkoutRestartButton');
    var checkoutPage = document.querySelector('.checkout-page');
    var providerPage = document.querySelector('.checkout-provider-page');
    var isExpired = false;
    var timeoutPopupShown = false;
    var submitLocked = false;
    var awaitingExternalReturn = false;
    var awaitingExternalReturnOnLoad = false;
    var externalReturnKey = '';
    var handoffMemory = {};
    var pageData = {};
    var announcedCountdownMilestones = {};

    pageData = readPageData();
    externalReturnKey = pageData.checkStatusUrl ? 'wxc_checkout_return:' + pageData.checkStatusUrl : '';
    if (externalReturnKey) {
        try {
            awaitingExternalReturn = window.sessionStorage.getItem(externalReturnKey) === '1';
            awaitingExternalReturnOnLoad = awaitingExternalReturn;
        } catch (e) {}
    }

    function gatewayHandoffKey(method) {
        if (!pageData.checkoutId || !method) return '';
        return 'wxc_gateway_handoff:' + pageData.checkoutId + ':' + method;
    }

    function hasGatewayHandoff(method) {
        var key = gatewayHandoffKey(method);
        if (!key) return true;
        var historyMarks = window.history.state && window.history.state.wxcGatewayHandoffs;
        if (historyMarks && historyMarks[key] === true) return true;
        try {
            return window.sessionStorage.getItem(key) === '1';
        } catch (e) {
            return handoffMemory[key] === true;
        }
    }

    function claimGatewayHandoff(method) {
        var key = gatewayHandoffKey(method);
        if (!key || hasGatewayHandoff(method)) return false;
        handoffMemory[key] = true;
        var state = window.history.state && typeof window.history.state === 'object' ? window.history.state : {};
        var marks = state.wxcGatewayHandoffs && typeof state.wxcGatewayHandoffs === 'object' ? state.wxcGatewayHandoffs : {};
        marks[key] = true;
        state.wxcGatewayHandoffs = marks;
        try { window.history.replaceState(state, document.title); } catch (e) {}
        try { window.sessionStorage.setItem(key, '1'); } catch (e) {}
        return true;
    }

    window.WXCGatewayHandoff = {
        claim: claimGatewayHandoff,
        has: hasGatewayHandoff
    };

    function readPageData() {
        var node = document.getElementById('paymentCheckoutData');
        if (!node) return {};
        try {
            // <template> 的内容存放在 content 文档片段中，node.textContent 恒为空
            var parsed = JSON.parse(node.content.textContent || '{}');
            return parsed && typeof parsed === 'object' ? parsed : {};
        } catch (e) {
            return {};
        }
    }

    function pad2(value) {
        return value < 10 ? '0' + value : String(value);
    }

    function formatRemaining(seconds) {
        var safeSeconds = Math.max(0, seconds || 0);
        var minutes = Math.floor(safeSeconds / 60);
        var rest = safeSeconds % 60;
        return pad2(minutes) + ':' + pad2(rest);
    }

    function countdownCopy(seconds) {
        if (seconds <= 0) {
            return { phase: 'expired', label: '付款时间已过。请刷新页面查看付款结果。', suffix: '', showTime: false };
        }
        if (seconds <= 60) {
            return { phase: 'urgent', label: '支付即将超时，请在', suffix: '内支付', showTime: true };
        }
        return { phase: 'ok', label: '请在', suffix: '内支付', showTime: true };
    }

    function accessibleRemainingLabel(seconds) {
        var copy = countdownCopy(seconds);
        if (copy.phase === 'expired') return copy.label;
        var minutes = Math.floor(seconds / 60);
        var rest = seconds % 60;
        return '交易剩余时间 ' + (minutes > 0 ? minutes + ' 分 ' : '') + rest + ' 秒';
    }

    function syncCountdownState(seconds) {
        if (!countdown) return;
        var copy = countdownCopy(seconds);
        var wrap = countdown.closest('.checkout-countdown');
        if (wrap) {
            wrap.classList.toggle('is-urgent', copy.phase === 'urgent');
            wrap.classList.toggle('is-expired', copy.phase === 'expired');
            wrap.setAttribute('aria-label', accessibleRemainingLabel(seconds));
        }
        if (countdownLabel) {
            countdownLabel.textContent = copy.label;
        }
        if (countdownSuffix) {
            countdownSuffix.textContent = copy.suffix;
        }
        if (copy.showTime) {
            countdown.hidden = false;
            countdown.removeAttribute('aria-hidden');
        } else {
            countdown.hidden = true;
            countdown.setAttribute('aria-hidden', 'true');
        }
        if (countdownAnnouncement && (seconds === 60 || seconds === 10 || seconds === 0) && !announcedCountdownMilestones[seconds]) {
            announcedCountdownMilestones[seconds] = true;
            countdownAnnouncement.textContent = copy.phase === 'expired' ? copy.label : '支付剩余 ' + seconds + ' 秒';
        }
    }

    function markExpired() {
        if (isExpired) return;
        isExpired = true;
        if (btn) {
            btn.disabled = true;
            btn.classList.add('weui-btn_disabled');
            btn.textContent = '已超时';
        }
        syncCountdownState(0);
        openTimeoutPopup();
    }

    window.WXCCheckoutRecovery = { expire: markExpired };

    function openTimeoutPopup() {
        if (!timeoutPopup || timeoutPopupShown) return;
        timeoutPopupShown = true;
        timeoutPopup.hidden = false;
        timeoutPopup.inert = false;
        timeoutPopup.setAttribute('role', 'dialog');
        timeoutPopup.setAttribute('aria-modal', 'true');
        timeoutPopup.setAttribute('aria-hidden', 'false');
        timeoutPopup.classList.add('weui-popup__container--visible');
        document.body.classList.add('checkout-timeout-open');
        if (checkoutPage) checkoutPage.inert = true;
        if (providerPage) providerPage.inert = true;
        window.setTimeout(function () {
            if (restartButton && typeof restartButton.focus === 'function') {
                restartButton.focus();
            }
        }, 80);
    }

    function focusableInTimeoutPopup() {
        if (!timeoutPopup || timeoutPopup.getAttribute('aria-hidden') === 'true') return [];
        return Array.prototype.filter.call(timeoutPopup.querySelectorAll('a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])'), function (el) {
            return el.offsetParent !== null;
        });
    }

    function trapTimeoutPopupTab(event) {
        if (event.key !== 'Tab' || !timeoutPopup || timeoutPopup.getAttribute('aria-hidden') === 'true') return;
        var nodes = focusableInTimeoutPopup();
        if (!nodes.length) return;
        var first = nodes[0];
        var last = nodes[nodes.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }

    if (countdown) {
        var initialRemaining = parseInt(countdown.getAttribute('data-remaining-seconds') || '0', 10);
        var deadlineMs = parseInt(countdown.getAttribute('data-deadline-ms') || pageData.deadlineMs || '0', 10);
        var countdownStartedAt = Date.now();
        var renderCountdown = function () {
            deadlineMs = parseInt(countdown.getAttribute('data-deadline-ms') || pageData.deadlineMs || '0', 10);
            var remaining = deadlineMs > 0 ? Math.ceil((deadlineMs - Date.now()) / 1000) : initialRemaining - Math.floor((Date.now() - countdownStartedAt) / 1000);
            remaining = Math.max(0, remaining);
            countdown.textContent = formatRemaining(remaining);
            syncCountdownState(remaining);
            if (remaining <= 0) markExpired();
        };
        renderCountdown();
        if (!isExpired) window.setInterval(renderCountdown, 1000);
    }

    document.addEventListener('keydown', function (event) {
        trapTimeoutPopupTab(event);
    });

    if (!form || !btn) return;

    var radios = document.querySelectorAll('input[name="pay_method"]');

    function selectedMethodInput() {
        return document.querySelector('input[name="pay_method"]:checked') || document.querySelector('input[name="pay_method"][type="hidden"]');
    }

    function syncPayButtonLabel() {
        if (!btn || btn.disabled) return;
        var checked = selectedMethodInput();
        if (!checked) return;
        var label = checked.getAttribute('data-button-label');
        if (label) btn.textContent = label;
    }

    function notify(message, warning) {
        var tip = providerPage ? providerPage.querySelector('[role="status"]') : null;
        if (!tip) tip = document.getElementById('paymentSelectFallbackTip');
        if (!tip) return;
        tip.textContent = message;
        tip.classList.toggle('weui-cells__tips_warn', !!warning);
        tip.setAttribute('role', warning ? 'alert' : 'status');
        tip.setAttribute('aria-live', warning ? 'assertive' : 'polite');
    }

    function syncDockSpace() {
        if (!checkoutPage || !dock) return;
        checkoutPage.style.setProperty('--checkout-dock-space', Math.ceil(dock.getBoundingClientRect().height + 40) + 'px');
    }

    function scrollExpandedOrderIntoView() {
        if (!orderMore || !orderMore.open || !dock) return;
        var moreRect = orderMore.getBoundingClientRect();
        var dockRect = dock.getBoundingClientRect();
        var safeGap = 18;
        var currentGap = dockRect.top - moreRect.bottom;
        if (currentGap >= safeGap) return;
        var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        window.scrollBy({
            top: safeGap - currentGap,
            behavior: reduceMotion ? 'auto' : 'smooth'
        });
    }

    function syncSelectedState() {
        syncPayButtonLabel();
    }

    function lockSubmit() {
        submitLocked = true;
        btn.disabled = true;
        btn.setAttribute('aria-busy', 'true');
        btn.classList.add('weui-btn_disabled');
        var checked = selectedMethodInput();
        btn.textContent = checked ? (checked.getAttribute('data-loading-label') || '正在打开支付方式…') : '正在打开支付方式…';
    }

    function confirmReturnedPayment() {
        if (!awaitingExternalReturn || isExpired || !pageData.checkStatusUrl) {
            return;
        }
        awaitingExternalReturn = false;
        if (externalReturnKey) {
            try { window.sessionStorage.removeItem(externalReturnKey); } catch (e) {}
        }
        btn.disabled = true;
        btn.setAttribute('aria-busy', 'true');
        btn.classList.add('weui-btn_disabled');
        btn.textContent = '正在确认支付结果…';
        notify('正在确认支付结果，请稍候。', false);
        fetch(pageData.checkStatusUrl, { credentials: 'same-origin' })
            .then(function (response) {
                if (!response.ok) throw new Error('status_' + response.status);
                return response.json();
            })
            .then(function (result) {
                if (result && result.payment_confirmed === true) {
                    notify('已确认付款，正在打开结果页…', false);
                    window.location.href = result.redirect || pageData.successUrl;
                    return;
                }
                notify('尚未确认付款结果。请先查看微信或支付宝账单，稍后刷新本页。请勿重复付款。', true);
            })
            .catch(function () {
                notify('暂时查不到付款结果。请先查看微信或支付宝账单，稍后刷新本页。请勿重复付款。', true);
            });
    }

    function markAwaitingExternalReturn() {
        awaitingExternalReturn = true;
        if (externalReturnKey) {
            try { window.sessionStorage.setItem(externalReturnKey, '1'); } catch (e) {}
        }
    }

    function wasAwaitingExternalReturnOnLoad() {
        return awaitingExternalReturnOnLoad;
    }

    window.WXCCheckoutReturn = {
        markAwaiting: markAwaitingExternalReturn,
        confirm: confirmReturnedPayment,
        wasAwaitingOnLoad: wasAwaitingExternalReturnOnLoad
    };

    if (radios.length) {
        Array.prototype.forEach.call(radios, function (radio) {
            radio.addEventListener('change', syncSelectedState);
        });
    }

    if (orderMore) {
        orderMore.addEventListener('toggle', function () {
            window.setTimeout(scrollExpandedOrderIntoView, 40);
        });
    }
    syncDockSpace();
    window.addEventListener('resize', syncDockSpace);
    if (window.ResizeObserver && dock) {
        new window.ResizeObserver(syncDockSpace).observe(dock);
    }

    form.addEventListener('submit', function (event) {
        if (btn.disabled) {
            event.preventDefault();
            return;
        }

        if (isExpired) {
            event.preventDefault();
            notify('付款时间已过。如果您已尝试付款，请先核对账单，确认结果前请勿重复付款。', true);
            return;
        }

        var checked = selectedMethodInput();
        if (!checked) {
            event.preventDefault();
            notify('请选择支付方式。', true);
            return;
        }

        lockSubmit();
    });

    function abortUnconfirmedPayAttempt() {
        var csrf = document.querySelector('#paymentSelectForm input[name="csrf_token"]');
        if (!pageData.checkoutId || !csrf || !csrf.value) {
            return;
        }
        var body = 'csrf_token=' + encodeURIComponent(csrf.value)
            + '&checkout_id=' + encodeURIComponent(pageData.checkoutId);
        try {
            fetch('/app/payment/checkout/abort-attempt', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
                body: body,
                credentials: 'same-origin',
                keepalive: true
            });
        } catch (e) {}
    }

    var backLink = document.querySelector('.checkout-back');
    if (backLink) {
        backLink.addEventListener('click', abortUnconfirmedPayAttempt);
    }

    function restartPayment() {
        if (!pageData.checkoutId) {
            window.location.href = '/app/';
            return;
        }
        var form = document.createElement('form');
        form.method = 'POST';
        form.action = '/app/payment/checkout/restart';
        form.setAttribute('hidden', 'hidden');
        var csrf = document.querySelector('#paymentSelectForm input[name="csrf_token"]');
        if (csrf && csrf.value) {
            var csrfInput = document.createElement('input');
            csrfInput.type = 'hidden';
            csrfInput.name = 'csrf_token';
            csrfInput.value = csrf.value;
            form.appendChild(csrfInput);
        }
        var checkoutInput = document.createElement('input');
        checkoutInput.type = 'hidden';
        checkoutInput.name = 'checkout_id';
        checkoutInput.value = pageData.checkoutId;
        form.appendChild(checkoutInput);
        document.body.appendChild(form);
        form.submit();
    }

    if (restartButton) {
        restartButton.addEventListener('click', restartPayment);
    }

    window.addEventListener('pageshow', function (event) {
        if (isExpired) {
            openTimeoutPopup();
            return;
        }
        if (event.persisted || submitLocked || awaitingExternalReturn) {
            if (btn) lockSubmit();
            confirmReturnedPayment();
        }
    });
    // 切到外部 App（如微信/支付宝）再切回时不会触发 pageshow，需主动确认结果
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') {
            if (countdown && typeof renderCountdown === 'function') renderCountdown();
            if (awaitingExternalReturn) {
                if (btn) lockSubmit();
                confirmReturnedPayment();
            }
        }
    });
    syncSelectedState();
})();
