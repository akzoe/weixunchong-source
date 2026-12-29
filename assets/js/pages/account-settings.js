/**
 * account/settings interaction feedback.
 * Copy, logout and account deletion keep their original controls mounted so
 * every terminal state remains understandable and retryable.
 */
(function () {
    'use strict';

    function closest(target, selector) {
        return target && typeof target.closest === 'function' ? target.closest(selector) : null;
    }

    function updatePersistentStatus(message, isError, statusId) {
        var status = document.getElementById(statusId || 'accountSettingsStatus');
        if (!status) return;
        status.hidden = false;
        status.classList.toggle('weui-cells__tips_warn', !!isError);
        status.setAttribute('role', isError ? 'alert' : 'status');
        status.setAttribute('aria-live', isError ? 'assertive' : 'polite');
        status.setAttribute('aria-atomic', 'true');
        status.textContent = '';
        window.setTimeout(function () {
            status.textContent = message;
        }, 0);
    }

    function notify(message, isError, statusId) {
        updatePersistentStatus(message, !!isError, statusId);
    }

    function updateOpenConfirmStatus(message) {
        var dialog = document.querySelector('.app-confirm-dialog');
        if (!dialog) return;
        var dialogStatus = dialog.querySelector('[data-account-confirm-status]');
        if (!message) {
            if (dialogStatus && dialogStatus.parentNode) dialogStatus.parentNode.removeChild(dialogStatus);
            return;
        }
        if (!dialogStatus) {
            dialogStatus = document.createElement('p');
            dialogStatus.className = 'weui-cells__tips weui-cells__tips_warn';
            dialogStatus.setAttribute('data-account-confirm-status', '');
            dialogStatus.setAttribute('role', 'alert');
            dialogStatus.setAttribute('aria-live', 'assertive');
            var actions = dialog.querySelector('.app-confirm-actions');
            dialog.insertBefore(dialogStatus, actions || null);
        }
        dialogStatus.textContent = message;
    }

    function confirmAction(message, onConfirm, onCancel, options) {
        if (window.WXCPageUI && typeof window.WXCPageUI.confirm === 'function') {
            window.WXCPageUI.confirm(message, onConfirm, onCancel, options);
            return;
        }
        if (window.confirm(message)) {
            if (typeof onConfirm === 'function') onConfirm();
            return;
        }
        if (typeof onCancel === 'function') onCancel();
    }

    function setControlBusy(control, busy, busyLabel) {
        if (!control) return;
        var textTarget = control._accountBusyTarget
            || (typeof control.querySelector === 'function' && control.querySelector('[data-busy-label]'))
            || control;
        if (busy) {
            control._accountBusyTarget = textTarget;
            if (textTarget._accountOriginalText === undefined) textTarget._accountOriginalText = textTarget.textContent;
            if (control._accountOriginalDisabled === undefined) control._accountOriginalDisabled = !!control.disabled;
            control.disabled = true;
            control.setAttribute('aria-disabled', 'true');
            control.setAttribute('aria-busy', 'true');
            if (busyLabel) textTarget.textContent = busyLabel;
            return;
        }
        if (textTarget._accountOriginalText !== undefined) textTarget.textContent = textTarget._accountOriginalText;
        control.disabled = !!control._accountOriginalDisabled;
        control.setAttribute('aria-disabled', control.disabled ? 'true' : 'false');
        control.setAttribute('aria-busy', 'false');
        delete textTarget._accountOriginalText;
        delete control._accountBusyTarget;
        delete control._accountOriginalDisabled;
    }

    function restoreCopyFocus(target, shouldRestore) {
        if (!shouldRestore || !target || !target.isConnected || target.disabled) return;
        var active = document.activeElement;
        if (active === document.body || active === document.documentElement) target.focus();
    }

    function fallbackCopy(text) {
        var input = document.createElement('textarea');
        try {
            input.value = text;
            input.setAttribute('readonly', 'readonly');
            input.className = 'u-offscreen';
            document.body.appendChild(input);
            input.select();
            var supported = typeof document.queryCommandSupported !== 'function'
                || document.queryCommandSupported('copy');
            return supported && typeof document.execCommand === 'function' && document.execCommand('copy');
        } catch (err) {
            return false;
        } finally {
            if (input.parentNode) input.parentNode.removeChild(input);
        }
    }

    function copyWechat(text) {
        if (!text) return Promise.resolve(false);
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
            return Promise.resolve().then(function () {
                return navigator.clipboard.writeText(text);
            }).then(function () {
                return true;
            }).catch(function () {
                return fallbackCopy(text);
            });
        }
        return Promise.resolve(fallbackCopy(text));
    }

    function isSafeAppUrl(url) {
        return typeof url === 'string' && (url === '/app' || url.indexOf('/app/') === 0);
    }

    function clearBrowserDrafts() {
        var keys = ['wxc_home_form', 'wxc_landing_form_data', 'wxc_publish_form_data'];
        for (var i = 0; i < keys.length; i++) {
            try { sessionStorage.removeItem(keys[i]); } catch (err) {}
        }
    }

    document.addEventListener('click', function (event) {
        var control = closest(event.target, '[data-action="copy-wechat"]');
        if (!control) return;
        event.preventDefault();
        if (control._accountCopyPending || control.disabled) return;

        var wechat = control.getAttribute('data-wechat') || '';
        var valueNode = control.querySelector('[data-copy-value]');
        var copyRow = closest(control, '.weui-cell');
        if (!valueNode && copyRow) valueNode = copyRow.querySelector('[data-copy-value]');
        var visibleValue = valueNode ? valueNode.textContent.trim() : '';
        var shouldRestoreFocus = document.activeElement === control;
        control._accountCopyPending = true;
        control.setAttribute('data-copy-state', 'pending');
        setControlBusy(control, true, '复制中…');

        var request;
        try {
            request = copyWechat(wechat);
        } catch (err) {
            request = Promise.resolve(false);
        }
        request.then(function (copied) {
            control.setAttribute('data-copy-state', copied ? 'copied' : 'failed');
            notify(copied
                ? '微信号已复制：' + wechat
                : '复制失败，请手动选择微信号后重试：' + (visibleValue || wechat), !copied, 'accountCopyStatus');
        }).catch(function () {
            control.setAttribute('data-copy-state', 'failed');
            notify('复制失败，请手动选择微信号后重试：' + (visibleValue || wechat), true, 'accountCopyStatus');
        }).then(function () {
            control._accountCopyPending = false;
            setControlBusy(control, false);
            restoreCopyFocus(control, shouldRestoreFocus);
        });
    });

    var logoutSubmitPending = false;
    document.addEventListener('submit', function (event) {
        var form = closest(event.target, '.account-logout-form');
        if (!form) return;
        event.preventDefault();
        if (logoutSubmitPending) return;
        var submitButton = form.querySelector('button[type="submit"], input[type="submit"]');
        logoutSubmitPending = true;
        setControlBusy(submitButton, true, '正在退出…');
        var settled = false;
        var finishLogoutRequest = function (message) {
            if (settled) return;
            settled = true;
            logoutSubmitPending = false;
            setControlBusy(submitButton, false);
            if (message) notify(message, true, 'accountLogoutStatus');
        };
        var xhr;
        try {
            xhr = new XMLHttpRequest();
            xhr.open('POST', form.action, true);
            xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
            xhr.timeout = 15000;
        } catch (err) {
            finishLogoutRequest('网络异常，请稍后重试');
            return;
        }
        xhr.onload = function () {
            var response = {};
            try { response = JSON.parse(xhr.responseText || '{}'); } catch (err) {}
            if (xhr.status >= 200 && xhr.status < 300 && response.success) {
                clearBrowserDrafts();
                window.location.href = response.redirect || '/app/';
                return;
            }
            if (xhr.status === 403) {
                finishLogoutRequest(response.message || '页面已过期，请刷新后重试');
                return;
            }
            if (xhr.status === 429) {
                finishLogoutRequest('操作过于频繁，请稍后再试');
                return;
            }
            if (xhr.status >= 500) {
                finishLogoutRequest('服务器异常，请稍后重试');
                return;
            }
            finishLogoutRequest(response.message || response.msg || '退出失败，请稍后重试');
        };
        xhr.onerror = function () { finishLogoutRequest('网络异常，请稍后重试'); };
        xhr.onabort = function () { finishLogoutRequest('操作已取消，请重新尝试'); };
        xhr.ontimeout = function () { finishLogoutRequest('请求超时，请稍后重试'); };
        try {
            xhr.send(new FormData(form));
        } catch (err) {
            finishLogoutRequest('网络异常，请稍后重试');
        }
    });

    var deleteSection = document.getElementById('delete-section');
    var deleteBody = document.getElementById('delete-section-body');
    var deleteAgree = document.getElementById('delete-account-agree');
    var deleteButton = document.getElementById('submitDeleteBtn');

    function deletionIsReady() {
        return !!deleteBody
            && deleteBody.getAttribute('data-account-deletion-state') === 'ready'
            && !!deleteAgree
            && !!deleteButton;
    }

    function syncDeleteConsent() {
        if (!deleteButton) return;
        deleteButton.disabled = !deletionIsReady() || !deleteAgree.checked;
        deleteButton.setAttribute('aria-disabled', deleteButton.disabled ? 'true' : 'false');
    }

    if (deleteSection) {
        var syncDeleteSummary = function () {
            if (!deleteSection.open && deleteAgree) deleteAgree.checked = false;
            syncDeleteConsent();
        };
        deleteSection.addEventListener('toggle', syncDeleteSummary);
        syncDeleteSummary();
    }
    if (deleteAgree) deleteAgree.addEventListener('change', syncDeleteConsent);

    if (deleteButton) {
        var deleteConfirmPending = false;

        deleteButton.addEventListener('click', function () {
            if (!deletionIsReady()) {
                syncDeleteConsent();
                notify('请先处理列出的问题，再申请注销。', true);
                return;
            }
            if (deleteConfirmPending || deleteButton.disabled) return;
            deleteConfirmPending = true;
            confirmAction('注销后，账号资料和草稿都无法恢复。确认注销这个账号吗？', function () {
                if (!deletionIsReady() || !deleteAgree.checked) {
                    deleteConfirmPending = false;
                    syncDeleteConsent();
                    notify('注销状态已变化，请重新确认', true);
                    return false;
                }
                updateOpenConfirmStatus('');
                setControlBusy(deleteButton, true, '注销处理中…');
                return new Promise(function (resolve) {
                    var settled = false;
                    var finishDeleteRequest = function (message, shouldClose) {
                        if (settled) return;
                        settled = true;
                        deleteConfirmPending = false;
                        setControlBusy(deleteButton, false);
                        if (message) {
                            notify(message, !shouldClose);
                            if (!shouldClose) updateOpenConfirmStatus(message);
                        }
                        resolve(shouldClose);
                    };
                    var tokenField = document.querySelector('#delete-section input[name="csrf_token"]');
                    var meta = document.querySelector('meta[name="csrf-token"]');
                    var formData;
                    var xhr;
                    try {
                        formData = new FormData();
                        formData.append('csrf_token', (tokenField && tokenField.value) || (meta && meta.content) || '');
                        xhr = new XMLHttpRequest();
                        xhr.open('POST', '/app/user/delete', true);
                        xhr.timeout = 15000;
                    } catch (err) {
                        finishDeleteRequest('请先刷新“我的”查看账号状态，避免重复提交。', false);
                        return;
                    }
                    var unknownResult = '暂时无法确认账号是否已注销。请先刷新“我的”查看账号状态，避免重复提交。';
                    xhr.onload = function () {
                        var response = {};
                        try { response = JSON.parse(xhr.responseText || '{}'); } catch (err) {}
                        if (xhr.status >= 200 && xhr.status < 300 && response.success) {
                            clearBrowserDrafts();
                            finishDeleteRequest(response.msg || '账号已注销', true);
                            window.setTimeout(function () { window.location.href = '/app/'; }, 800);
                            return;
                        }
                        if (xhr.status === 401) {
                            finishDeleteRequest('登录已过期，正在跳转…', true);
                            window.setTimeout(function () { window.location.href = '/app/login?return=%2Fapp%2Fuser'; }, 800);
                            return;
                        }
                        if (xhr.status === 422 && !response.fix_url) {
                            finishDeleteRequest(response.msg || '无法注销，请先处理相关订单', false);
                            return;
                        }
                        if (xhr.status === 429) {
                            finishDeleteRequest('操作过于频繁，请稍后再试', false);
                            return;
                        }
                        if (xhr.status >= 500) {
                            finishDeleteRequest(unknownResult, false);
                            return;
                        }
                        if (response.fix_url) {
                            var fixUrl = response.fix_url || '';
                            if (!isSafeAppUrl(fixUrl)) {
                                finishDeleteRequest('注销状态异常，请刷新账户页后重试', false);
                                return;
                            }
                            var fixMessage = (response.msg || '现在还不能注销') + '\n\n是否' + (response.fix_label || '前往处理') + '？';
                            var fixLabel = response.fix_label || '前往处理';
                            finishDeleteRequest('', true);
                            window.setTimeout(function () {
                                confirmAction(fixMessage, function () {
                                    window.location.href = fixUrl;
                                }, null, {
                                    title: '请先处理这些问题',
                                    confirmLabel: fixLabel,
                                });
                            }, 0);
                            return;
                        }
                        finishDeleteRequest(response.msg || unknownResult, false);
                    };
                    xhr.onerror = xhr.onabort = xhr.ontimeout = function () { finishDeleteRequest(unknownResult, false); };
                    try {
                        xhr.send(formData);
                    } catch (err) {
                        finishDeleteRequest('请先刷新“我的”查看账号状态，避免重复提交。', false);
                    }
                });
            }, function () {
                deleteConfirmPending = false;
            }, {
                title: '确认注销这个账号吗？',
                description: '注销后，账号资料和草稿都无法恢复。',
                danger: true,
                confirmLabel: '确认注销'
            });
        });
    }
})();
