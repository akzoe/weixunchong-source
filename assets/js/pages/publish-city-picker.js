/** Transactional, keyboard-recoverable wrapper around the installed city picker. */
(function () {
    'use strict';

    // WeUI city data uses 省/市同名两级（北京/天津/上海/重庆）。原生 formatValue
    // 是 displayValues.join(' ')，会写出「北京市 北京市 朝阳区」。cityPicker 初始化
    // 用 config 压过调用方 formatValue，所以折叠必须写在本适配器。
    var MUNICIPALITIES = { '北京市': 1, '天津市': 1, '上海市': 1, '重庆市': 1 };
    var COLUMN_LABELS = ['省/直辖市', '城市', '区/县'];

    function storedLabel(displayValues) {
        if (!displayValues || !displayValues.length) return '';
        var parts = [];
        var i;
        for (i = 0; i < displayValues.length; i++) {
            var part = String(displayValues[i] == null ? '' : displayValues[i]).trim();
            if (part) parts.push(part);
        }
        return parts.join(' ');
    }

    function formatLabel(displayValues) {
        if (!displayValues || !displayValues.length) return '';
        var parts = [];
        var prev = '';
        var i;
        for (i = 0; i < displayValues.length; i++) {
            var part = String(displayValues[i] == null ? '' : displayValues[i]).trim();
            if (!part || part === prev) continue;
            parts.push(part);
            prev = part;
        }
        return parts.join(' ');
    }

    // WeUI parseInitValue 按「省 市 区」三段匹配；折叠后的「北京市 朝阳区」
    // 会把「朝阳区」当成市名。初始化前补回同名市段。
    function expandForPicker(text) {
        var tokens = String(text || '').trim().split(/\s+/);
        var parts = [];
        var i;
        for (i = 0; i < tokens.length; i++) {
            if (tokens[i]) parts.push(tokens[i]);
        }
        if (parts.length === 2 && MUNICIPALITIES[parts[0]]) {
            return parts[0] + ' ' + parts[0] + ' ' + parts[1];
        }
        return parts.join(' ');
    }

    function paintLostAreaInput(input, stored) {
        stored = expandForPicker(stored);
        if (stored) input.setAttribute('data-stored-label', stored);
        else input.removeAttribute('data-stored-label');
        input.value = formatLabel(stored ? stored.split(/\s+/) : []);
    }

    function bind(input, opts) {
        if (!input) return false;
        opts = opts || {};

        function useManualFallback() {
            input.readOnly = false;
            input.removeAttribute('aria-haspopup');
            if (typeof opts.onUnavailable === 'function') opts.onUnavailable();
            return false;
        }

        if (typeof $ === 'undefined' || !$.fn || typeof $.fn.cityPicker !== 'function') {
            return useManualFallback();
        }
        input.readOnly = true;
        input.setAttribute('aria-haspopup', 'dialog');
        var originalValue = input.value;
        var originalCode = input.getAttribute('data-code');
        var originalCodes = input.getAttribute('data-codes');
        var originalStored = input.getAttribute('data-stored-label');
        var committed = false;
        var activePicker = null;
        var backgroundNodes = [];
        var focusableSelector = 'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

        function setBackgroundInert(inert) {
            if (inert) {
                backgroundNodes = Array.prototype.filter.call(document.body.children, function (node) {
                    return !node.classList.contains('weui-picker-container');
                }).map(function (node) {
                    return { node: node, wasInert: node.inert };
                });
                backgroundNodes.forEach(function (entry) { entry.node.inert = true; });
                return;
            }
            backgroundNodes.forEach(function (entry) { entry.node.inert = entry.wasInert; });
            backgroundNodes = [];
        }

        function focusableElements(picker) {
            if (!picker || !picker.container || !picker.container[0]) return [];
            return Array.prototype.filter.call(picker.container[0].querySelectorAll(focusableSelector), function (node) {
                return node.getClientRects().length > 0;
            });
        }

        // 冻结 WeUI 的 $.closePicker 仅靠 transitionend 移除 .weui-picker-container；
        // 打开动画未走完就点遮罩时，关闭目标≈当前插值位置，transitionend 不派发，
        // 容器残留成全屏隐形遮罩拦截后续点击（#465）。每条关闭路径都会同步触发
        // modal 的 close 事件 → onPickerClose → 本 onClose，在这里挂一次 >0.3s 关闭
        // 动画的兜底清扫：只移除「已无可见面板」的容器，重开的新容器不受影响。
        var sweepTimer = null;
        function sweepOrphanPickerContainers() {
            Array.prototype.forEach.call(document.querySelectorAll('.weui-picker-container'), function (container) {
                if (!container.querySelector('.weui-picker-modal-visible') && container.parentNode) {
                    container.parentNode.removeChild(container);
                }
            });
        }
        function scheduleOrphanContainerSweep() {
            if (sweepTimer) return;
            sweepTimer = window.setTimeout(function () {
                sweepTimer = null;
                sweepOrphanPickerContainers();
            }, 450);
        }

        function trapPickerFocus(event) {
            if (event.key !== 'Tab' || !activePicker || !activePicker.opened) return;
            var focusable = focusableElements(activePicker);
            if (!focusable.length) return;
            var first = focusable[0];
            var last = focusable[focusable.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }

        function rememberCityPickerValue() {
            originalValue = input.value;
            originalStored = input.getAttribute('data-stored-label');
            originalCode = input.getAttribute('data-code');
            originalCodes = input.getAttribute('data-codes');
            committed = false;
        }

        function restoreCityPickerValue() {
            input.value = originalValue;
            if (originalStored === null) input.removeAttribute('data-stored-label');
            else input.setAttribute('data-stored-label', originalStored);
            if (originalCode === null) input.removeAttribute('data-code');
            else input.setAttribute('data-code', originalCode);
            if (originalCodes === null) input.removeAttribute('data-codes');
            else input.setAttribute('data-codes', originalCodes);
            if (typeof opts.onRollback === 'function') opts.onRollback();
        }

        function revertPreviewWrite() {
            if (!committed) restoreCityPickerValue();
        }

        function installFormatValue(picker) {
            if (!picker || !picker.params) return;
            picker.params.formatValue = function (p, values, displayValues) {
                return formatLabel(displayValues);
            };
        }

        function applyStoredAndDisplay(stored) {
            paintLostAreaInput(input, stored);
        }

        function commitPickerValue(picker) {
            if (!picker || !picker.displayValue) return;
            applyStoredAndDisplay(storedLabel(picker.displayValue));
            if (picker.value && picker.value.length) {
                var values = picker.value;
                var last = values[values.length - 1] ? values.length - 1 : values.length - 2;
                input.setAttribute('data-code', String(values[last] || ''));
                input.setAttribute('data-codes', values.join(','));
            }
        }

        function pickerColumnForListbox(listbox, picker) {
            if (!picker || !picker.cols) return null;
            for (var i = 0; i < picker.cols.length; i++) {
                var column = picker.cols[i];
                if (column && !column.divider && column.container && column.container[0] === listbox) return column;
            }
            return null;
        }

        function bindListboxKeyboard(listbox, picker) {
            if (!listbox || listbox.getAttribute('data-picker-keyboard-bound') === '1') return;
            listbox.setAttribute('data-picker-keyboard-bound', '1');
            listbox.addEventListener('keydown', function (event) {
                if (['ArrowDown', 'ArrowRight', 'ArrowUp', 'ArrowLeft', 'Home', 'End'].indexOf(event.key) === -1) return;
                var column = pickerColumnForListbox(listbox, picker);
                if (!column || !column.items || !column.items.length) return;
                event.preventDefault();
                var next = typeof column.activeIndex === 'number' ? column.activeIndex : 0;
                if (event.key === 'ArrowDown' || event.key === 'ArrowRight') next += 1;
                if (event.key === 'ArrowUp' || event.key === 'ArrowLeft') next -= 1;
                if (event.key === 'Home') next = 0;
                if (event.key === 'End') next = column.items.length - 1;
                next = Math.max(0, Math.min(column.items.length - 1, next));
                column.setValue(column.items.eq(next).attr('data-picker-value'));
                syncPickerAria(picker);
                // WeUIPlus 选中后把焦点移入选项。每列只保留一个 Tab 停靠点。
                if (listbox.isConnected) listbox.focus({ preventScroll: true });
            });
        }

        function syncPickerAria(picker) {
            if (!picker || !picker.container) return;
            picker.container.attr('role', 'dialog').attr('aria-modal', 'true').attr('aria-label', opts.dialogLabel || '选择走失地区');
            var listboxes = picker.container.find('.picker-items-col:not(.picker-items-col-divider)').attr('role', 'listbox').attr('tabindex', '0');
            var labels = opts.columnLabels || COLUMN_LABELS;
            listboxes.each(function (index) {
                var label = labels[index];
                if (label) $(this).attr('aria-label', label);
                bindListboxKeyboard(this, picker);
            });
            picker.container.find('.picker-item').attr('role', 'option').attr('tabindex', '-1').attr('aria-selected', 'false');
            picker.container.find('.picker-item.picker-selected').attr('aria-selected', 'true');
        }

        if (input.value) {
            input.value = expandForPicker(input.value);
        }

        try {
            $(input).cityPicker({
                title: opts.title || '选择走失地区',
                toolbarTemplate: '<div class="toolbar"><div class="toolbar-inner"><h1 class="title">{{title}}</h1><button type="button" class="picker-button close-picker publish-city-confirm">完成</button></div></div>',
                onOpen: function (picker) {
                    activePicker = picker;
                    installFormatValue(picker);
                    setBackgroundInert(true);
                    syncPickerAria(picker);
                    var confirm = picker.container.find('.publish-city-confirm')[0];
                    if (confirm) confirm.addEventListener('click', function () {
                        committed = true;
                        commitPickerValue(picker);
                    });
                    if (confirm && typeof confirm.focus === 'function') confirm.focus();
                },
                onChange: function (picker) { syncPickerAria(picker); },
                onClose: function (picker) {
                    if (committed) {
                        commitPickerValue(picker || activePicker);
                        if (typeof opts.onCommit === 'function') opts.onCommit();
                    } else {
                        restoreCityPickerValue();
                    }
                    activePicker = null;
                    setBackgroundInert(false);
                    if (typeof input.focus === 'function') input.focus();
                    scheduleOrphanContainerSweep();
                }
            });
        } catch (err) {
            return useManualFallback();
        }

        var picker = null;
        try {
            picker = $(input).data('picker');
        } catch (err) {}
        if (!picker || typeof picker.open !== 'function') return useManualFallback();
        installFormatValue(picker);
        applyStoredAndDisplay(input.value);

        input.addEventListener('click', rememberCityPickerValue, true);
        input.addEventListener('change', revertPreviewWrite);
        input.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter' && event.key !== ' ') return;
            event.preventDefault();
            input.click();
        });

        document.addEventListener('keydown', function (event) {
            if (event.defaultPrevented) return;
            trapPickerFocus(event);
            if (event.key !== 'Escape' || !activePicker || !activePicker.opened) return;
            event.preventDefault();
            activePicker.close();
        });
        return true;
    }

    window.WXCPublishCityPicker = {
        bind: bind,
        formatLabel: formatLabel,
        storedLabel: storedLabel,
        expandForPicker: expandForPicker,
        syncField: function (field) {
            if (!field) return;
            paintLostAreaInput(field, field.getAttribute('data-stored-label') || field.value);
        }
    };
})();
