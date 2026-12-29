(function () {
  'use strict';
  var secureActions = window.AdminSecureActions.create();
  var modal = document.getElementById('managedAfterSalesModal');
  var pending = null;

  function closeModal() {
    if (!modal) return;
    if (typeof modal.close === 'function') modal.close(); else modal.removeAttribute('open');
    pending = null;
  }

  function error(message) {
    var target = document.getElementById('managedAfterSalesError');
    if (!target) return;
    var show = !!message;
    target.textContent = message || '';
    target.hidden = !show;
    target.inert = !show;
    target.setAttribute('aria-hidden', show ? 'false' : 'true');
    if (show) target.setAttribute('role', 'alert');
    else target.removeAttribute('role');
  }

  function open(button) {
    if (!modal) return;
    pending = { action: button.dataset.managedAftersalesAction, caseId: button.dataset.caseId, deliveryId: button.dataset.deliveryId, trigger: button };
    var complete = pending.action === 'complete';
    var unavailable = pending.action === 'unavailable';
    var candidate = pending.action === 'candidate';
    document.getElementById('managedAfterSalesModalTitle').textContent = candidate ? '安排生成替代版本' : (unavailable ? '记录无法交付' : (complete ? '回复并完成' : '接单处理'));
    document.getElementById('managedAfterSalesModalDesc').textContent = candidate ? '新版本将排队生成，不会发起付款或退款。如果主人已授权立即公开，新版本生成后可直接公开。否则，公开页保留原版本，直到主人公开新版。' : (unavailable ? '这只记录无法交付决定，不会发起退款；退款仍需单独审核。' : (complete ? '回复会展示给用户，完成后不可继续编辑。' : '接单后，用户会看到“处理中”。'));
    var confirm = document.getElementById('managedAfterSalesConfirm');
    confirm.textContent = candidate ? '安排生成替代版本' : (unavailable ? '记录无法交付' : (complete ? '回复并完成' : '接单处理'));
    confirm.classList.toggle('weui-btn_warn', unavailable);
    confirm.classList.toggle('weui-btn_primary', !unavailable);
    confirm.classList.toggle('admin-btn--primary', !unavailable);
    document.getElementById('managedAfterSalesReplyField').hidden = !complete && !unavailable;
    document.getElementById('managedAfterSalesNoteField').hidden = !complete && !unavailable;
    document.getElementById('managedAfterSalesCandidateFields').hidden = !candidate;
    document.getElementById('managedAfterSalesNoteLabel').textContent = unavailable ? '无法交付依据' : '内部备注（可选）';
    document.getElementById('managedAfterSalesReply').value = '';
    document.getElementById('managedAfterSalesNote').value = '';
    document.getElementById('managedAfterSalesReplacement').value = '';
    document.getElementById('managedAfterSalesUpdateReason').value = '';
    document.getElementById('managedAfterSalesAuthSource').value = 'owner_ticket';
    document.getElementById('managedAfterSalesImmediate').checked = false;
    document.getElementById('managedAfterSalesPassword').value = '';
    error('');
    if (typeof modal.showModal === 'function') modal.showModal(); else modal.setAttribute('open', '');
    document.getElementById('managedAfterSalesPassword').focus();
  }

  document.addEventListener('click', function (event) {
    var button = event.target.closest ? event.target.closest('[data-managed-aftersales-action]') : null;
    if (button) { open(button); return; }
    if (event.target.closest && event.target.closest('[data-managed-aftersales-cancel]')) closeModal();
  });

  var confirm = document.getElementById('managedAfterSalesConfirm');
  if (confirm) confirm.addEventListener('click', function () {
    if (!pending) return;
    var password = document.getElementById('managedAfterSalesPassword').value;
    var reply = document.getElementById('managedAfterSalesReply').value;
    if (!password) { error('请输入二级密码。'); return; }
    if ((pending.action === 'complete' || pending.action === 'unavailable') && !reply.trim()) { error('请填写给用户的回复。'); return; }
    if (pending.action === 'unavailable' && !document.getElementById('managedAfterSalesNote').value.trim()) { error('请填写无法交付依据。'); return; }
    if (pending.action === 'candidate') {
      if (!document.getElementById('managedAfterSalesReplacement').value.trim()) { error('请填写替代寻宠说明。'); return; }
      if (!document.getElementById('managedAfterSalesUpdateReason').value.trim()) { error('请填写入队原因。'); return; }
    }
    var body = new FormData();
    body.append('case_id', pending.caseId);
    body.append('sec_password', password);
    if (pending.action === 'complete' || pending.action === 'unavailable') {
      body.append('user_message', reply);
      body.append(pending.action === 'unavailable' ? 'decision_note' : 'admin_note', document.getElementById('managedAfterSalesNote').value);
    }
    if (pending.action === 'candidate') {
      body.append('delivery_id', pending.deliveryId || '');
      body.append('replacement_note', document.getElementById('managedAfterSalesReplacement').value);
      body.append('update_reason', document.getElementById('managedAfterSalesUpdateReason').value);
      body.append('authorization_source', document.getElementById('managedAfterSalesAuthSource').value);
      if (document.getElementById('managedAfterSalesImmediate').checked) body.append('immediate_public', '1');
    }
    secureActions.run({
      trigger: confirm,
      url: '/app/admin/index.php?page=aftersales&action=' + pending.action,
      body: body,
      secPassword: password,
      fundsSensitive: false,
      completionPolicy: 'reload-fallback',
      loadingText: '提交中…',
      onResult: function () { closeModal(); },
      onError: function (result) { error((result.data && result.data.message) || result.message); }
    }).catch(function () {});
  });
}());
