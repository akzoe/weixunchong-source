/**
 * after-sales/apply 页面行为
 *
 * P3 W3-1（2026-05-03）：从 views/pages/after-sales/apply.php 内联抽出。
 * 职责：
 *   1. 根据选中的售后诉求 radio（"部分退款" vs 其他），动态显示/隐藏部分退款金额输入框。
 *   2. 提交锁定（2026-05-11）：避免双击产生重复工单 → 客服侧噪音。
 */
(function () {
    'use strict';

    var radios = document.querySelectorAll('input[name="aftersales_request_type"]');
    var amountWrap = document.getElementById('partialRefundAmount');
    var amountInput = document.getElementById('aftersalesRequestAmount');
    var aftersalesDetails = document.getElementById('aftersalesDetails');
    var detailsStatus = document.getElementById('aftersalesDetailsStatus');
    var submitBtn = document.getElementById('aftersalesSubmitButton');
    if (radios.length > 0) {
        var toggleDetails = function () {
            var checked = document.querySelector('input[name="aftersales_request_type"]:checked');
            if (aftersalesDetails) aftersalesDetails.hidden = !checked;
            if (amountWrap) amountWrap.hidden = !(checked && checked.value === '部分退款');
            // #478：disabled 控件不参与原生约束校验也不随表单提交——退出「部分退款」时
            // 解除金额框的 min/max/step 约束（否则隐藏的非法值仍阻断联系人工/全额退款），
            // 切回时恢复校验；无 JS 时控件保持可用（noscript 全展开路径）。
            if (amountInput) amountInput.disabled = !(checked && checked.value === '部分退款');
            if (detailsStatus) {
                if (!checked) {
                    detailsStatus.textContent = '请先选择处理方式，再填写说明。申请退款需要审核。选择“尽快与我联系”不会申请退款。';
                } else if (checked.value === '尽快与我联系') {
                    detailsStatus.textContent = '已选择“尽快与我联系”：客服将与您联系，不会发起退款。';
                } else {
                    detailsStatus.textContent = '已选择“' + checked.value + '”：提交后将创建退款资金申请，等待审核处理。';
                }
            }
            if (submitBtn) {
                submitBtn.textContent = checked && checked.value === '尽快与我联系'
                    ? '提交联系申请'
                    : (checked ? '提交退款申请' : '提交处理申请');
            }
        };
        for (var i = 0; i < radios.length; i++) {
            radios[i].addEventListener('change', toggleDetails);
        }
        toggleDetails();
    }

    // 提交双击锁
    var form = document.querySelector('form[action^="/app/aftersales"]');
    if (form) {
        if (!submitBtn) submitBtn = form.querySelector('button[type="submit"]');
        var isSubmitting = false;
        form.addEventListener('submit', function () {
            if (isSubmitting) return;
            isSubmitting = true;
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.setAttribute('aria-busy', 'true');
                submitBtn.setAttribute('aria-disabled', 'true');
                submitBtn.classList.add('weui-btn_loading');
                var orig = submitBtn.innerHTML;
                submitBtn.setAttribute('data-orig-text', orig);
                submitBtn.innerHTML = '<i class="weui-loading weui-loading_transparent" aria-hidden="true"></i> 提交中…';
            }
        });

        var errorSummary = document.getElementById('aftersalesErrorSummary');
        if (errorSummary) {
            errorSummary.focus();
        } else {
            var firstInvalid = form.querySelector('[aria-invalid="true"]');
            if (firstInvalid) firstInvalid.focus();
        }
    }
})();
