/**
 * 表单校验反馈组件（Q-05 拆分自 pages/home.js，行为零变）。
 *
 * 职责：字段级/分区级错误标记与清除、aria-invalid/aria-describedby 同步、
 *       错误脉冲动画、首错滚动聚焦、校验摘要 toptip。
 * 用法：var v = window.WXCFormValidation.create(form, { fallbackTip: fn });
 */
(function () {
    'use strict';

    function create(form, opts) {
        opts = opts || {};

        function showValidationTip(message) {
            if (!message) return;
            if (window.$ && typeof window.$.toptip === 'function') {
                window.$.toptip(message, 3200, 'error');
                var tip = document.querySelector('.weui-toptips');
                if (tip) tip.setAttribute('role', 'alert');
                return;
            }
            if (typeof opts.fallbackTip === 'function') opts.fallbackTip(message);
        }

        var summaryEl = opts.summaryEl || null;
        var summaryErrors = [];

        function restartErrorPulse(target) {
            if (!target || !target.classList) return;
            target.classList.remove('app-is-error-pulse');
            // Force reflow so repeated submit clicks replay the attention animation.
            target.offsetWidth;
            target.classList.add('app-is-error-pulse');
        }

        function errorKey(error) {
            if (!error) return '';
            var focus = error.focus || null;
            if (focus && (focus.id || focus.name)) return focus.id || focus.name;
            return error.message || '';
        }

        function renderSummary() {
            if (!summaryEl) return;
            var list = summaryEl.querySelector('[data-validation-errors]');
            if (!list) return;
            list.textContent = '';
            summaryErrors.forEach(function (error) {
                var item = document.createElement('li');
                var link = document.createElement('a');
                link.href = '#' + errorKey(error);
                link.textContent = error.message;
                link.addEventListener('click', function (event) {
                    event.preventDefault();
                    moveToError(error);
                });
                item.appendChild(link);
                list.appendChild(item);
            });
            summaryEl.hidden = summaryErrors.length === 0;
        }

        function setSummaryErrors(errors) {
            summaryErrors = (errors || []).filter(Boolean);
            renderSummary();
        }

        function rememberSummaryError(error) {
            if (!error || !summaryEl || summaryEl.hidden) return;
            var key = errorKey(error);
            summaryErrors = summaryErrors.filter(function (item) { return errorKey(item) !== key; });
            summaryErrors.push(error);
            renderSummary();
        }

        function removeSummaryErrors(predicate) {
            if (!summaryErrors.length) return;
            summaryErrors = summaryErrors.filter(function (error) { return !predicate(error); });
            renderSummary();
        }

        function getNamedField(name) {
            var field = form.elements[name];
            if (!field) return null;
            if (typeof RadioNodeList !== 'undefined' && field instanceof RadioNodeList) {
                return field[0] || null;
            }
            if (!field.nodeType && typeof field.length === 'number') {
                return field[0] || null;
            }
            return field;
        }

        function rememberBaseDescription(field) {
            if (!field || field.hasAttribute('data-base-describedby')) return;
            field.setAttribute('data-base-describedby', field.getAttribute('aria-describedby') || '');
        }

        function describeFieldWithError(field, errorEl) {
            if (!field || !errorEl) return;
            rememberBaseDescription(field);
            if (!errorEl.id) {
                errorEl.id = (opts.errorIdPrefix || 'home-error-') + String(field.id || field.name || 'field').replace(/[^a-zA-Z0-9_-]/g, '-');
            }
            var base = field.getAttribute('data-base-describedby') || '';
            field.setAttribute('aria-describedby', (base ? base + ' ' : '') + errorEl.id);
        }

        function clearFieldError(field) {
            if (!field || !field.closest) return;
            var wrapper = field.closest('.app-form-field');
            if (!wrapper) return;
            wrapper.classList.remove('app-is-error', 'app-is-error-pulse', 'weui-cell_warn');
            var errorEl = wrapper.querySelector('.app-field-error');
            if (errorEl) errorEl.textContent = '';
            field.removeAttribute('aria-invalid');
            if (field.hasAttribute('data-base-describedby')) {
                var base = field.getAttribute('data-base-describedby') || '';
                if (base) {
                    field.setAttribute('aria-describedby', base);
                } else {
                    field.removeAttribute('aria-describedby');
                }
            }
            removeSummaryErrors(function (error) { return error.focus === field; });
        }

        function markFieldError(name, message) {
            var field = getNamedField(name);
            if (!field || !field.closest) return null;
            var wrapper = field.closest('.app-form-field');
            if (!wrapper) return null;
            var errorEl = wrapper.querySelector('.app-field-error');
            if (errorEl) {
                errorEl.textContent = message;
                describeFieldWithError(field, errorEl);
            }
            wrapper.classList.add('app-is-error', 'weui-cell_warn');
            restartErrorPulse(wrapper);
            field.setAttribute('aria-invalid', 'true');
            var error = { target: wrapper, focus: field, message: message };
            rememberSummaryError(error);
            return error;
        }

        function clearSectionError(section) {
            if (!section) return;
            section.classList.remove('app-is-error');
            Array.prototype.forEach.call(section.querySelectorAll('.app-selector-list, .app-uploader-panel, .app-agreement-field'), function (el) {
                el.classList.remove('app-is-error', 'app-is-error-pulse');
            });
            Array.prototype.forEach.call(section.querySelectorAll('[aria-invalid="true"]'), function (field) {
                field.removeAttribute('aria-invalid');
            });
            var errorEl = section.querySelector('.app-section-error');
            if (errorEl) errorEl.textContent = '';
            removeSummaryErrors(function (error) {
                return error.target === section || (error.focus && section.contains(error.focus));
            });
        }

        function markSectionError(section, highlightSelector, message, focusEl) {
            if (!section) return null;
            var highlight = section.querySelector(highlightSelector);
            var errorEl = section.querySelector('.app-section-error');
            if (!errorEl) {
                errorEl = document.createElement('div');
                errorEl.className = 'app-section-error';
                if (highlight && highlight.parentNode) {
                    highlight.parentNode.insertBefore(errorEl, highlight.nextSibling);
                } else {
                    section.appendChild(errorEl);
                }
            }
            errorEl.textContent = message;
            section.classList.add('app-is-error');
            if (highlight) {
                highlight.classList.add('app-is-error');
                restartErrorPulse(highlight);
            }
            if (focusEl && typeof focusEl.setAttribute === 'function') {
                focusEl.setAttribute('aria-invalid', 'true');
                describeFieldWithError(focusEl, errorEl);
            }
            var error = { target: highlight || section, focus: focusEl || null, message: message };
            rememberSummaryError(error);
            return error;
        }

        function clearAllErrors() {
            setSummaryErrors([]);
            Array.prototype.forEach.call(form.querySelectorAll('.app-form-field.app-is-error'), function (wrapper) {
                var field = wrapper.querySelector('input, select, textarea');
                if (field) clearFieldError(field);
            });
            Array.prototype.forEach.call(form.querySelectorAll('.app-form-section.app-is-error'), clearSectionError);
            Array.prototype.forEach.call(form.querySelectorAll('[aria-invalid="true"]'), function (field) {
                field.removeAttribute('aria-invalid');
            });
        }

        function moveToError(error) {
            if (!error || !error.target) return;
            try {
                error.target.scrollIntoView({ behavior: 'smooth', block: 'center' });
            } catch (err) {
                error.target.scrollIntoView();
            }
            restartErrorPulse(error.target);
            if (!error.focus || typeof error.focus.focus !== 'function') return;
            setTimeout(function () {
                try {
                    error.focus.focus({ preventScroll: true });
                } catch (err) {
                    error.focus.focus();
                }
            }, 260);
        }

        function showValidationSummary(errors) {
            if (!errors.length) return;
            setSummaryErrors(errors);
            var phrases = [];
            for (var i = 0; i < errors.length; i++) {
                if (errors[i] && errors[i].message) phrases.push(errors[i].message);
            }
            if (!phrases.length) return;
            var message = phrases.length > 1
                ? '请检查以下 ' + phrases.length + ' 项。' + phrases.join('、')
                : phrases[0];
            showValidationTip(message);
        }

        return {
            showValidationTip: showValidationTip,
            restartErrorPulse: restartErrorPulse,
            getNamedField: getNamedField,
            clearFieldError: clearFieldError,
            markFieldError: markFieldError,
            clearSectionError: clearSectionError,
            markSectionError: markSectionError,
            clearAllErrors: clearAllErrors,
            moveToError: moveToError,
            showValidationSummary: showValidationSummary
        };
    }

    window.WXCFormValidation = { create: create };
})();
