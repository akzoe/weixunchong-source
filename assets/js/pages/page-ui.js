/**
 * page-ui.js
 * ─────────────────────────────────────────────
 * Phase 3+4：轻交互增强脚本
 *
 * 设计原则：
 *  1. 不引入哈希路由（不复制 example.js 的 pageManager）
 *  2. 仅处理：Toast/notify 反馈、details 滚动、Android 输入法修复、
 *     复制委托、静态跳转页（QR+倒计时）、提交 loading
 *  3. 零依赖，纯原生 JS
 *  4. 自动在 DOMContentLoaded 初始化，无需手动调用
 *  5. 2026-07-02 交互审查：删除全站无消费者的死块（入场动画、旧吸底栏、
 *     旧套餐卡高亮、旧 Toast 容器分支、cell 校验高亮 API）——对应钩子与
 *     效果类在视图/CSS 中均不存在；回填前须先落地钩子（守卫见
 *     InteractionValidityContractTest::testPageUiCarriesNoDeadSelectorBlocks）。
 * ─────────────────────────────────────────────
 */
(function () {
    'use strict';

    /* ─────────────────────────────────────────
       B. Toast 统一反馈
       用法：WXCPageUI.toast('消息内容', 'success'|'warn'|'info')
    ───────────────────────────────────────── */
    var _toastTimer = null;

    function showToast(message, type) {
        if (!message) return;
        type = type || 'info';

        if (typeof window.$ !== 'undefined' && typeof window.$.toast === 'function') {
            window.$.toast(message, 'text');
            return;
        }

        // $.toast 不可用时动态创建轻量 Toast
        var existing = document.getElementById('wxc-toast');
        if (existing) existing.parentNode.removeChild(existing);

        var wrap = document.createElement('div');
        wrap.id = 'wxc-toast';
        wrap.setAttribute('role', 'alert');
        wrap.setAttribute('aria-live', 'assertive');
        wrap.className = 'app-toast weui-toast weui-toast--text weui-toast--visible';
        var content = document.createElement('p');
        content.className = 'weui-toast__content';
        content.textContent = message;
        wrap.appendChild(content);
        document.body.appendChild(wrap);

        clearTimeout(_toastTimer);
        _toastTimer = setTimeout(function () {
            wrap.classList.add('is-hiding');
            setTimeout(function () {
                if (wrap.parentNode) wrap.parentNode.removeChild(wrap);
            }, 250);
        }, 1800);
    }

    var confirmId = 0;

    function confirmAction(message, onConfirm, onCancel, options) {
        options = options || {};
        var previousFocus = document.activeElement;
        var mask = document.createElement('div');
        var dialog = document.createElement('section');
        var messageNode = document.createElement('p');
        var descriptionNode = null;
        var actions = document.createElement('div');
        var cancelBtn = document.createElement('button');
        var confirmBtn = document.createElement('button');
        var pageRoot = document.querySelector('.flow-page');
        var titleId = 'appConfirmTitle' + (++confirmId);
        var descriptionId = options.description ? 'appConfirmDescription' + confirmId : '';
        var closed = false;
        var loading = false;

        function setLoading(nextLoading) {
            loading = !!nextLoading;
            cancelBtn.disabled = loading;
            confirmBtn.disabled = loading;
            cancelBtn.setAttribute('aria-disabled', loading ? 'true' : 'false');
            confirmBtn.setAttribute('aria-disabled', loading ? 'true' : 'false');
            if (loading) {
                confirmBtn._origText = confirmBtn.textContent;
                confirmBtn.textContent = '处理中…';
                confirmBtn.classList.add('weui-btn_loading');
                return;
            }
            if (confirmBtn._origText !== undefined) confirmBtn.textContent = confirmBtn._origText;
            confirmBtn.classList.remove('weui-btn_loading');
        }

        function finish(confirmed, force) {
            if (closed || (loading && !force)) return;
            closed = true;
            document.removeEventListener('keydown', onKeydown);
            if (pageRoot) pageRoot.inert = false;
            if (mask.parentNode) mask.parentNode.removeChild(mask);
            if (previousFocus && previousFocus.isConnected && typeof previousFocus.focus === 'function') previousFocus.focus();
            if (!confirmed && typeof onCancel === 'function') onCancel();
        }

        function handleConfirm() {
            if (loading) return;
            if (typeof onConfirm !== 'function') {
                finish(true, true);
                return;
            }
            var result;
            try {
                result = onConfirm({ setLoading: setLoading, close: function () { finish(true, true); } });
            } catch (err) {
                setLoading(false);
                throw err;
            }
            if (result && typeof result.then === 'function') {
                setLoading(true);
                result.then(function (shouldClose) {
                    setLoading(false);
                    if (shouldClose !== false) finish(true, true);
                }).catch(function (err) {
                    setLoading(false);
                    notify((err && err.message) || '操作失败，请稍后重试');
                });
                return;
            }
            if (result !== false) finish(true, true);
        }

        function onKeydown(e) {
            if (e.key === 'Escape') finish(false, false);
            if (e.key === 'Tab') {
                if (e.shiftKey && document.activeElement === cancelBtn) {
                    e.preventDefault();
                    confirmBtn.focus();
                } else if (!e.shiftKey && document.activeElement === confirmBtn) {
                    e.preventDefault();
                    cancelBtn.focus();
                }
            }
        }

        mask.className = 'app-confirm-mask';
        mask.classList.add('weui-mask', 'weui-mask--visible');
        dialog.className = 'app-confirm-dialog weui-dialog weui-dialog--visible';
        dialog.setAttribute('role', 'dialog');
        dialog.setAttribute('aria-modal', 'true');
        dialog.setAttribute('aria-labelledby', titleId);
        if (descriptionId) dialog.setAttribute('aria-describedby', descriptionId);
        dialog.tabIndex = -1;
        messageNode.id = titleId;
        messageNode.className = 'app-confirm-message weui-dialog__title';
        messageNode.textContent = options.title || message;
        if (options.description) {
            descriptionNode = document.createElement('p');
            descriptionNode.id = descriptionId;
            descriptionNode.className = 'app-confirm-description';
            descriptionNode.classList.add('weui-dialog__bd');
            descriptionNode.textContent = options.description;
        } else if (options.title) {
            messageNode.textContent = options.title;
            descriptionNode = document.createElement('p');
            descriptionNode.id = 'appConfirmDescription' + confirmId;
            descriptionNode.className = 'app-confirm-description';
            descriptionNode.classList.add('weui-dialog__bd');
            descriptionNode.textContent = message;
            descriptionId = descriptionNode.id;
            dialog.setAttribute('aria-describedby', descriptionId);
        }
        actions.className = 'app-confirm-actions weui-dialog__ft';
        cancelBtn.type = 'button';
        cancelBtn.className = 'app-confirm-btn app-confirm-btn--cancel weui-dialog__btn weui-dialog__btn_default';
        cancelBtn.textContent = options.cancelLabel || '取消';
        confirmBtn.type = 'button';
        confirmBtn.className = 'app-confirm-btn ' + (options.danger ? 'app-confirm-btn--danger' : 'app-confirm-btn--primary')
            + ' weui-dialog__btn weui-dialog__btn_primary';
        confirmBtn.textContent = options.confirmLabel || '确定';

        cancelBtn.addEventListener('click', function () { finish(false, false); });
        confirmBtn.addEventListener('click', handleConfirm);
        document.addEventListener('keydown', onKeydown);
        actions.appendChild(cancelBtn);
        actions.appendChild(confirmBtn);
        dialog.appendChild(messageNode);
        if (descriptionNode) dialog.appendChild(descriptionNode);
        dialog.appendChild(actions);
        mask.appendChild(dialog);
        if (pageRoot) pageRoot.inert = true;
        document.body.appendChild(mask);
        cancelBtn.focus();
    }


    /* ─────────────────────────────────────────
       E. details/summary 折叠面板：滚动到视野内
       防止展开后内容被截断
    ───────────────────────────────────────── */
    function initDetailsScroll() {
        var detailEls = document.querySelectorAll('details');
        Array.prototype.forEach.call(detailEls, function (el) {
            el.addEventListener('toggle', function () {
                if (!el.open) return;
                setTimeout(function () {
                    var rect = el.getBoundingClientRect();
                    var viewH = window.innerHeight;
                    if (rect.bottom > viewH) {
                        el.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                    }
                }, 50);
            });
        });
    }


    /* ─────────────────────────────────────────
       G. Android 输入法遮挡修复
       来源：example.js androidInputBugFix()
    ───────────────────────────────────────── */
    function initAndroidFix() {
        if (!/Android/i.test(navigator.userAgent)) return;
        window.addEventListener('resize', function () {
            var el = document.activeElement;
            if (el && (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA')) {
                setTimeout(function () {
                    if (el.scrollIntoViewIfNeeded) {
                        el.scrollIntoViewIfNeeded();
                    } else {
                        el.scrollIntoView({ block: 'nearest' });
                    }
                }, 0);
            }
        });
    }


    /* ─────────────────────────────────────────
       I. 提交按钮 loading 状态管理
       用法：WXCPageUI.setSubmitLoading(true/false)
    ───────────────────────────────────────── */
    function setSubmitLoading(loading, button) {
        var btn = button || document.getElementById('submitBtn');
        if (!btn) return;

        if (loading) {
            if (btn._wxcLoading) return;
            btn._wxcLoading = true;
            btn._origHtml = btn.innerHTML;
            btn._origDisabled = btn.disabled;
            btn.innerHTML = '<i class="weui-loading weui-loading_transparent" aria-hidden="true"></i> '
                + (btn.getAttribute('data-loading-label') || '处理中…');
            btn.disabled = true;
            btn.setAttribute('aria-disabled', 'true');
            btn.setAttribute('aria-busy', 'true');
            btn.classList.add('weui-btn_loading');
        } else {
            if (btn._origHtml !== undefined) btn.innerHTML = btn._origHtml;
            btn.disabled = !!btn._origDisabled;
            btn.setAttribute('aria-disabled', btn.disabled ? 'true' : 'false');
            btn.setAttribute('aria-busy', 'false');
            btn.classList.remove('weui-btn_loading');
            btn._wxcLoading = false;
        }
    }


    /* ─────────────────────────────────────────
       K. 复制文本到剪贴板（P2-15）
       用法：<button data-copy-target="#xxx" data-copy-toast="已复制">复制</button>
       兜底链：navigator.clipboard → execCommand('copy') textarea hack
    ───────────────────────────────────────── */
    function copyText(text, successMsg) {
        successMsg = successMsg || '已复制';
        var fallback = function () {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.className = 'u-offscreen';
            document.body.appendChild(ta);
            ta.select();
            try {
                document.execCommand('copy');
                showToast(successMsg);
            } catch (e) {
                showToast('复制失败');
            } finally {
                document.body.removeChild(ta);
            }
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function () {
                showToast(successMsg);
            }).catch(fallback);
        } else {
            fallback();
        }
    }

    function initCopyDelegation() {
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-copy-target]');
            if (!btn) return;
            e.preventDefault();
            var target = document.querySelector(btn.dataset.copyTarget);
            if (!target) return;
            var text = target.innerText || target.textContent || '';
            copyText(text, btn.dataset.copyToast);
        });
    }


    /* ─────────────────────────────────────────
       L. 静态跳转页：公众号 QR + 公益倒计时跳转
       public/redirect/*.html 直接加载 page-ui.js，不经过 PHP layout。
    ───────────────────────────────────────── */
    function initStaticRedirectPage() {
        var qrBox = document.getElementById('qrcode');
        if (qrBox) {
            var qrText = qrBox.getAttribute('data-qr') || '';
            if (qrText) {
                try {
                    // qrcode.js 实为 qrcanvas 库，全局只有 window.qrcanvas
                    var qrCanvas = window.qrcanvas.qrcanvas({ data: qrText, size: 200, correctLevel: 'M' });
                    qrBox.innerHTML = '';
                    qrBox.appendChild(qrCanvas);
                } catch (e) {
                    qrBox.textContent = qrText;
                }
            }
        }

        var countdown = document.getElementById('countdown');
        var goLink = document.getElementById('go-link');
        if (!countdown || !goLink) {
            return;
        }
        var left = parseInt(countdown.getAttribute('data-countdown-seconds') || countdown.textContent || '0', 10);
        var target = goLink.getAttribute('href') || '';
        if (!target || left <= 0) {
            return;
        }
        var timer = window.setInterval(function () {
            left -= 1;
            countdown.textContent = String(Math.max(left, 0));
            if (left <= 0) {
                window.clearInterval(timer);
                window.location.href = target;
            }
        }, 1000);
    }


    /* ─────────────────────────────────────────
       J. 初始化入口
    ───────────────────────────────────────── */
    function init() {
        initDetailsScroll();
        initAndroidFix();
        initCopyDelegation();
        initStaticRedirectPage();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }


    /* ─────────────────────────────────────────
       L. 统一 notify 包装（F3 + C5 修复）
       三级降级：WXCPageUI.toast -> $.toast -> 原生 fallback
       用法：WXCPageUI.notify(message, fallbackContainerId)

       @param {string} message - 提示消息
       @param {string} [fallbackContainerId] - 原生 fallback 容器 ID（可选）
       @param {string} [fallbackClass] - 原生 fallback 容器 class（默认 'weui-cells__tips'）
    ───────────────────────────────────────── */
    function notify(message, fallbackContainerId, fallbackClass) {
        if (!message) return;

        // 第一级：WXCPageUI.toast（page-ui.js 提供的统一 toast）
        if (window.WXCPageUI && typeof window.WXCPageUI.toast === 'function') {
            window.WXCPageUI.toast(message);
            return;
        }

        // 第二级：$.toast（Zepto/WeUI 提供的 toast）
        if (typeof window.$ !== 'undefined' && typeof window.$.toast === 'function') {
            window.$.toast(message, 'text');
            return;
        }

        // 第三级：原生 fallback（创建或复用 DOM 提示元素）
        var tipId = fallbackContainerId || 'wxcPageNotifyFallback';
        var tip = document.getElementById(tipId);
        if (!tip) {
            tip = document.createElement('div');
            tip.id = tipId;
            tip.className = fallbackClass || 'weui-cells__tips';
            tip.setAttribute('role', 'alert');
            tip.setAttribute('aria-live', 'assertive');
            document.body.appendChild(tip);
        }
        tip.textContent = message;
        tip.style.display = 'block';
    }


    /* ─────────────────────────────────────────
       公开 API（挂载到 window.WXCPageUI）
    ───────────────────────────────────────── */
    window.WXCPageUI = {
        toast: showToast,
        notify: notify,
        confirm: confirmAction,
        setSubmitLoading: setSubmitLoading,
    };

})();
