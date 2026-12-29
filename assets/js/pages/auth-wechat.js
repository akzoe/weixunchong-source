;(function (window, document) {
    'use strict';

    /**
     * /login 登录页交互 —— 协议门「软禁用」模式
     * - 按钮始终可点：未勾选点击给持久内联错误 + 协议区错误脉冲
     * - 勾选切换 weui-btn_disabled 视觉态 + aria-disabled
     * - 确认跳转 OAuth 时进入 weui-btn_loading 防双击，透传 ?return= 参数
     * - 从微信授权页返回命中 bfcache 时（pageshow persisted）重置 loading 状态机，
     *   否则按钮永久卡「正在跳转微信…」且 redirecting 锁吞掉后续点击
     */
    function init() {
        var checkbox = document.getElementById('weuiAgree');
        var btn = document.getElementById('authEnter');
        var error = document.getElementById('weuiAgreeError');
        var form = document.getElementById('wechatLoginForm');
        if (!checkbox || !btn || !error || !form) return;

        var field = checkbox.closest('.agreement-field');
        var idleLabel = btn.textContent;
        var redirecting = false;

        function syncBtn() {
            btn.classList.toggle('weui-btn_disabled', !checkbox.checked);
            btn.setAttribute('aria-disabled', checkbox.checked ? 'false' : 'true');
        }

        function clearAgreementError() {
            if (field) field.classList.remove('is-error', 'is-error-pulse');
            checkbox.setAttribute('aria-invalid', 'false');
            error.hidden = true;
            error.inert = true;
            error.setAttribute('aria-hidden', 'true');
            error.removeAttribute('role');
            error.removeAttribute('aria-live');
        }

        function showAgreementError() {
            if (field) {
                field.classList.remove('is-error-pulse');
                void field.offsetWidth; // 重排以重启脉冲动画
                field.classList.add('is-error', 'is-error-pulse');
            }
            checkbox.setAttribute('aria-invalid', 'true');
            error.hidden = false;
            error.inert = false;
            error.setAttribute('aria-hidden', 'false');
            error.setAttribute('role', 'alert');
            error.setAttribute('aria-live', 'assertive');
            checkbox.focus();
        }

        checkbox.addEventListener('invalid', function (event) {
            event.preventDefault();
            showAgreementError();
        });

        checkbox.addEventListener('change', function () {
            syncBtn();
            if (this.checked) clearAgreementError();
        });

        form.addEventListener('submit', function (event) {
            if (redirecting) {
                event.preventDefault();
                return;
            }

            if (!checkbox.checked) {
                event.preventDefault();
                showAgreementError();
                return;
            }

            redirecting = true;
            btn.classList.add('weui-btn_loading');
            btn.setAttribute('aria-disabled', 'true');
            btn.innerHTML = '<i class="weui-loading weui-loading_transparent"></i> 正在跳转微信…';
        });

        window.addEventListener('pageshow', function (e) {
            if (!e.persisted || !redirecting) return;
            redirecting = false;
            btn.classList.remove('weui-btn_loading');
            btn.textContent = idleLabel;
            syncBtn();
        });

        syncBtn();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})(window, document);
