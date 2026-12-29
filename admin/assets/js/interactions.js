/**
 * Admin global interactions — WeUI + common.css (2026-06-10)
 *
 * 加载位置：layout/header.php 在 components.js 之后
 *
 * 功能：
 *   1. Gmail-style 键盘导航：
 *        g h → 首页 / g o → 订单 / g r → 退款 / g s → 系统
 *        /   → 聚焦页面第一个 search input
 *        ?   → 弹快捷键 help
 *        Esc → 关闭活动 <dialog>
 *      仅在非编辑元素（input/textarea/select/contenteditable）激活
 *   2. 指标链接已是原生链接，无需 JS
 *   3. 表单 submit 自动给 admin 按钮加 aria-busy（form 关联）
 */
(function () {
    'use strict';

    var base = (function () {
        var meta = document.querySelector('meta[name="admin-base"]');
        if (meta && meta.content) return meta.content.replace(/\/+$/, '');
        var path = window.location.pathname;
        var idx = path.indexOf('/admin/');
        return idx >= 0 ? path.substr(0, idx + 6) : '/app/admin';
    })();

    function ticketQuery() {
        var params = new URLSearchParams(window.location.search || '');
        var pairs = ['dt_k', 'dt_t', 'dt_s']
            .filter(function (k) { return params.has(k); })
            .map(function (k) { return k + '=' + encodeURIComponent(params.get(k)); });
        return pairs.length === 3 ? '&' + pairs.join('&') : '';
    }

    function go(page) {
        window.location.href = base + '/index.php?page=' + page + ticketQuery();
    }

    function isEditable(el) {
        if (!el) return false;
        var tag = (el.tagName || '').toLowerCase();
        if (tag === 'input' || tag === 'textarea' || tag === 'select') return true;
        if (el.isContentEditable) return true;
        return false;
    }

    var gMode = false;
    var gTimer = null;

    function clearG() { gMode = false; if (gTimer) { clearTimeout(gTimer); gTimer = null; } }

    document.addEventListener('keydown', function (e) {
        if (isEditable(e.target)) return;
        if (e.metaKey || e.ctrlKey || e.altKey) return;

        if (e.key === '/') {
            var search = document.querySelector('input[type="search"], input[name="keyword"]');
            if (search) { e.preventDefault(); search.focus(); search.select(); }
            return;
        }
        if (e.key === '?') {
            e.preventDefault(); showHelp(); return;
        }
        if (e.key === 'Escape') {
            var open = document.querySelector('dialog[open]');
            if (open) {
                e.preventDefault();
                var cancelEvent = new Event('cancel', { cancelable: true });
                if (open.dispatchEvent(cancelEvent) && typeof open.close === 'function') { open.close(); }
            }
            return;
        }
        if (e.key === 'g') {
            e.preventDefault(); gMode = true;
            if (gTimer) clearTimeout(gTimer);
            gTimer = setTimeout(clearG, 1500);
            return;
        }
        if (gMode) {
            var target = document.querySelector('[data-admin-shortcut="' + e.key + '"]');
            if (target) { e.preventDefault(); clearG(); target.click(); return; }
            clearG();
        }
    });

    function showHelp() {
        if (typeof window.showModal !== 'function') return;
        var body = document.createElement('dl');
        var helpSource = document.getElementById('adminShortcutHelp');
        var helpRows = [];
        if (helpSource) { try { helpRows = JSON.parse(helpSource.textContent || '[]'); } catch (e) {} }
        helpRows.forEach(function (row) {
            var dt = document.createElement('dt');
            var dd = document.createElement('dd');
            row[0].split(' ').forEach(function (key, index) {
                if (index > 0) dt.appendChild(document.createTextNode(' '));
                var kbd = document.createElement('span');
                kbd.className = 'kbd';
                kbd.textContent = key;
                dt.appendChild(kbd);
            });
            dd.textContent = row[1];
            body.appendChild(dt);
            body.appendChild(dd);
        });
        window.showModal({
            id: 'shortcutHelp',
            title: '键盘快捷键',
            bodyNode: body,
            confirmText: '关闭',
            showCancel: false,
            onConfirm: function () { window.closeModal('shortcutHelp'); }
        });
    }

    /* 表单 submit 时 submit 按钮自动 busy 视觉态（页面跳转/重载前的反馈） */
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || form.tagName !== 'FORM') return;
        if (e.defaultPrevented || (form.hasAttribute('data-confirm') && form.dataset.confirmed !== '1')) return;
        var btn = form.querySelector('button[type="submit"], input[type="submit"]');
        if (btn && btn.classList.contains('admin-btn')) {
            btn.setAttribute('aria-busy', 'true');
        }
    });
})();
