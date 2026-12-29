(function () {
    'use strict';

    var form = document.getElementById('adminLoginForm');
    var error = document.getElementById('adminLoginError');
    if (error && typeof error.focus === 'function') error.focus();
    if (!form) return;

    form.addEventListener('submit', function (event) {
        if (form.getAttribute('aria-busy') === 'true') {
            event.preventDefault();
            return;
        }
        var button = form.querySelector('button[type="submit"]');
        form.setAttribute('aria-busy', 'true');
        if (!button) return;
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
        button.classList.add('weui-btn_loading');
        button.replaceChildren();
        var loading = document.createElement('i');
        loading.className = 'weui-loading';
        loading.setAttribute('aria-hidden', 'true');
        button.appendChild(loading);
        button.appendChild(document.createTextNode(' 正在进入…'));
    });
})();
