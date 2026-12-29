(function () {
  'use strict';
  var secureActions = window.AdminSecureActions.create();
  var modal = document.getElementById('managedRefundModal');
  var pending = null;
  var submitting = false;
  var description = document.getElementById('managedRefundModalDesc');
  var approvalDescription = description ? description.textContent : '';

  function closeModal() {
    if (!modal) return;
    if (typeof modal.close === 'function') modal.close(); else modal.removeAttribute('open');
    document.getElementById('managedRefundPassword').value = '';
    pending = null;
  }

  function showError(message) {
    var target = document.getElementById('managedRefundError');
    if (!target) return;
    var show = !!message;
    target.textContent = message || '';
    target.hidden = !show;
    target.inert = !show;
    target.setAttribute('aria-hidden', show ? 'false' : 'true');
    if (show) {
      target.setAttribute('role', 'alert');
      target.setAttribute('aria-live', 'assertive');
    } else {
      target.removeAttribute('role');
    }
  }

  function open(button) {
    if (!modal) return;
    if (submitting) {
      window.showToast('上一笔退款操作仍在处理中，请稍后再试。', 'warning');
      return;
    }
    var pet = (button.dataset.refundPet || '').trim();
    var amount = (button.dataset.refundAmount || '').trim();
    var orderTail = (button.dataset.orderTail || '').trim();
    // Display-only receipt context; the server recomputes the amount from the verified payment intent.
    var identityReady = !!pet && /^[a-zA-Z0-9]{6}$/.test(orderTail)
      && /^\d+(\.\d{2})?$/.test(amount) && Number(amount) > 0;
    var action = button.dataset.managedRefundCase ? 'approve' : button.dataset.managedRefundAction;
    if (action !== 'approve' && action !== 'verify' && action !== 'retry_closure') return;
    pending = { action: action, caseId: button.dataset.managedRefundCase, refundId: button.dataset.managedRefundId, identityReady: identityReady };
    document.getElementById('managedRefundModalTitle').textContent = button.textContent.trim();
    description.textContent = action === 'approve' ? approvalDescription : action === 'verify'
      ? '只查询这笔微信退款。核实退款成功后，系统会关闭素材访问。不会再次退款。'
      : '渠道已确认退款成功。只重试关闭素材访问，不会调用退款渠道。';
    document.getElementById('managedRefundConfirm').textContent = action === 'approve'
      ? '确认并提交全额退款' : action === 'verify' ? '确认查证' : '确认补关闭';
    document.getElementById('managedRefundPetName').textContent = pet || '信息缺失';
    document.getElementById('managedRefundOrderTail').textContent = orderTail || '信息缺失';
    document.getElementById('managedRefundAmount').textContent = amount ? '¥' + amount : '信息缺失';
    document.getElementById('managedRefundPassword').value = '';
    document.getElementById('managedRefundConfirm').disabled = !identityReady;
    showError('');
    if (typeof modal.showModal === 'function') modal.showModal(); else modal.setAttribute('open', '');
    if (!identityReady) showError('本笔退款核对信息不完整，请刷新退款队列后重试。');
    document.getElementById('managedRefundPassword').focus();
  }

  document.addEventListener('click', function (event) {
    var button = event.target.closest ? event.target.closest('[data-managed-refund-case], [data-managed-refund-id]') : null;
    if (button) { open(button); return; }
    if (event.target.closest && event.target.closest('[data-managed-refund-cancel]')) closeModal();
  });

  if (modal) modal.addEventListener('cancel', function () {
    pending = null;
    document.getElementById('managedRefundPassword').value = '';
  });

  var confirm = document.getElementById('managedRefundConfirm');
  if (confirm) confirm.addEventListener('click', function () {
    if (submitting || !pending || !pending.identityReady) return;
    var password = document.getElementById('managedRefundPassword').value;
    if (!password) { showError('请输入二级密码。'); return; }
    var body = new FormData();
    if (pending.action === 'approve') body.append('case_id', pending.caseId);
    else body.append('refund_id', pending.refundId);
    body.append('sec_password', password);
    submitting = true;
    secureActions.run({
      restoreFocus: false,
      trigger: confirm,
      url: '/app/admin/index.php?page=managed-refunds&action=' + pending.action,
      body: body,
      secPassword: password,
      fundsSensitive: true,
      completionPolicy: 'reload-fallback',
      loadingText: pending.action === 'approve' ? '审核中…' : '处理中…',
      onResult: function () { if (pending) closeModal(); },
      onError: function (result) {
        if (pending) showError((result.data && result.data.message) || result.message);
      }
    }).catch(function () {}).finally(function () { submitting = false; });
  });
}());
