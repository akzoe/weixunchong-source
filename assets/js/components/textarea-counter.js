;(function (window, document) {
    'use strict';

    /**
     * WXCTextareaCounter — 通用 textarea 字数计数器
     *
     * 使用方式 1（声明式，推荐）：
     *   <textarea maxlength="500" data-counter-target="myCount">...</textarea>
     *   <span id="myCount">0</span>/500
     *   - 自动 DOMContentLoaded 绑定
     *   - 加 data-counter-cap 启用 hard cap（data-counter-max 优先于 maxlength）
     *
     * 使用方式 2（命令式，需要副作用回调时）：
     *   var update = WXCTextareaCounter.bind(textarea, count, {
     *     hardCap: true,
     *     onInput: function (value) { FormPersistence.save(); }
     *   });
     *   - 返回 update 函数，外部可主动调用（如 restore 后强制刷新计数）
     */
    function characterLength(value) {
        var length = 0;
        for (var i = 0; i < value.length; i++, length++) {
            var code = value.charCodeAt(i);
            if (code >= 0xD800 && code <= 0xDBFF
                && i + 1 < value.length
                && value.charCodeAt(i + 1) >= 0xDC00
                && value.charCodeAt(i + 1) <= 0xDFFF) {
                i++;
            }
        }
        return length;
    }

    function truncateCharacters(value, max) {
        var length = 0;
        var i = 0;
        while (i < value.length && length < max) {
            var code = value.charCodeAt(i++);
            if (code >= 0xD800 && code <= 0xDBFF
                && i < value.length
                && value.charCodeAt(i) >= 0xDC00
                && value.charCodeAt(i) <= 0xDFFF) {
                i++;
            }
            length++;
        }
        return value.slice(0, i);
    }

    function bind(textarea, count, options) {
        if (!textarea) return null;
        options = options || {};
        var max = options.max || (parseInt(textarea.getAttribute('data-counter-max') || textarea.getAttribute('maxlength'), 10) || 0);
        var hardCap = !!options.hardCap;
        var onInput = options.onInput;

        function update() {
            var len = characterLength(textarea.value);
            if (hardCap && max && len > max) {
                textarea.value = truncateCharacters(textarea.value, max);
                len = max;
            }
            if (count) count.textContent = String(len);
            if (typeof onInput === 'function') onInput(textarea.value);
        }

        textarea.addEventListener('input', update);
        update();
        return update;
    }

    function autoInit() {
        var nodes = document.querySelectorAll('textarea[data-counter-target]');
        for (var i = 0; i < nodes.length; i++) {
            var ta = nodes[i];
            if (ta.dataset.counterBound === '1') continue;
            var countId = ta.getAttribute('data-counter-target');
            var count = countId ? document.getElementById(countId) : null;
            if (count) {
                bind(ta, count, {
                    hardCap: ta.hasAttribute('data-counter-cap')
                });
                ta.dataset.counterBound = '1';
            }
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', autoInit);
    } else {
        autoInit();
    }

    window.WXCTextareaCounter = {
        bind: bind,
        autoInit: autoInit,
        characterLength: characterLength
    };
})(window, document);
