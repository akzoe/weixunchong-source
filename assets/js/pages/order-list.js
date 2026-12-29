(function () {
    'use strict';
    // zepto.weui.js document-click on .weui-navbar__item calls preventDefault, so real
    // filter <a href="/app/orders?status=..."> never navigate. Capture-phase stop first.
    if (typeof window.$ === 'function') {
        window.$(document).off('click', '.weui-navbar__item');
    }
    document.addEventListener('click', function (e) {
        var target = e.target && e.target.closest ? e.target.closest('a.weui-navbar__item[href]') : null;
        if (!target) {
            return;
        }
        var href = target.getAttribute('href') || '';
        if (href === '' || href.charAt(0) === '#' || href.indexOf('javascript:') === 0) {
            return;
        }
        e.stopImmediatePropagation();
    }, true);
    document.addEventListener('DOMContentLoaded', function () {
        var el = document.getElementById('ordersErrorSummary');
        if (!el || el.hidden || !el.textContent.trim()) {
            return;
        }
        try {
            el.focus({ preventScroll: true });
        } catch (e) {
            try {
                el.focus();
            } catch (e2) {
                /* no-op */
            }
        }
    });
})();
