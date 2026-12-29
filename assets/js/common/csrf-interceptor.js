// 全局 AJAX CSRF 拦截器：为同源写请求自动添加 X-CSRF-Token 头
// 兼容 Zepto 和 jQuery（Zepto 无 $.ajaxPrefilter，使用 $.ajaxSettings.beforeSend）
(function() {
    'use strict';

    var $ = window.Zepto || window.jQuery;
    if (!$) return;

    var SAFE_METHODS = { GET: 1, HEAD: 1, OPTIONS: 1 };

    function getCsrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : null;
    }

    function isSameOrigin(url) {
        if (typeof url !== 'string') return false;
        try {
            // Let the browser normalize relative URLs, protocol-relative URLs,
            // backslashes and default ports. Hostname alone is not an origin.
            var a = document.createElement('a');
            a.href = url;
            return (a.protocol === 'https:' || a.protocol === 'http:')
                && a.protocol === window.location.protocol
                && a.host === window.location.host;
        } catch (e) {
            return false;
        }
    }

    if ($.ajaxPrefilter) {
        // jQuery path
        $.ajaxPrefilter(function(options, originalOptions, jqXHR) {
            var token = getCsrfToken();
            if (!token) return;
            var method = (options.type || 'GET').toUpperCase();
            if (SAFE_METHODS[method]) return;
            if (isSameOrigin(options.url || '')) {
                jqXHR.setRequestHeader('X-CSRF-Token', token);
            }
        });
    } else {
        // Zepto path: wrap global beforeSend
        var origBeforeSend = ($.ajaxSettings && $.ajaxSettings.beforeSend) || null;
        $.ajaxSettings = $.ajaxSettings || {};
        $.ajaxSettings.beforeSend = function(xhr, settings) {
            var token = getCsrfToken();
            if (token) {
                var method = (settings.type || 'GET').toUpperCase();
                if (!SAFE_METHODS[method] && isSameOrigin(settings.url || '')) {
                    xhr.setRequestHeader('X-CSRF-Token', token);
                }
            }
            if (origBeforeSend) return origBeforeSend.call(this, xhr, settings);
        };
    }
})();
