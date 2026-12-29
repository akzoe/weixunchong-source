<?php

declare(strict_types=1);

require_once __DIR__ . '/../DashboardController.php';
require_once __DIR__ . '/../../core/modules/PetMaterialRefund/PetMaterialRefund.php';

final class ManagedRefundController extends DashboardController
{
    public function index(): void
    {
        $status = (string) ($_GET['status'] ?? 'pending_approval');
        $page = filter_var($_GET['p'] ?? 1, FILTER_VALIDATE_INT, [
            'options' => ['default' => 1, 'min_range' => 1, 'max_range' => 100000],
        ]);
        $collection = $this->refunds()->listForAdmin($status, (int) $page);
        $viewData = [
            'status' => $status,
            'refunds' => $collection['cases'],
            'pagination' => $collection['pagination'],
        ];
        if ($this->renderWorkspace('managed-refunds', $viewData)) {
            return;
        }
        require __DIR__ . '/../views/managed-refunds/index.php';
    }

    public function approve(): void
    {
        if (!$this->guardAdminWriteAction('admin_managed_refunds_', 10)) {
            return;
        }
        $result = $this->refunds()->approveAuthorizedCase((int) ($_POST['case_id'] ?? 0), $this->adminUsername());
        $kind = (string) ($result['kind'] ?? 'failed');
        $state = (string) ($result['state'] ?? '');
        $accepted = $kind === 'accepted';
        $outcome = $kind;
        $effect = '未发起新的退款渠道调用';
        $next = '刷新当前队列后再试';
        if ($state === 'REFUNDED') {
            $outcome = 'completed';
            $effect = '退款已完成';
            $next = '刷新查看素材退款状态';
        } elseif ($state === 'REFUND_RECONCILING' || $kind === 'unavailable') {
            $outcome = 'dispatch_outcome_unknown';
            $effect = '退款结果待核对';
            $next = '请核对原退款单和渠道回执，不要重复发起退款';
        } elseif ($accepted) {
            $outcome = 'processing';
            $effect = '退款处理中，尚未确认到账';
            $next = '刷新核对退款状态，不要重复发起退款';
        }
        $this->json([
            'success' => $accepted,
            'message' => (string) ($result['message'] ?? '退款暂时无法处理，请稍后核对。'),
            'outcome' => $outcome,
            'next_state' => $state,
            'refund_no' => (string) ($result['refund_no'] ?? ''),
            'audit_ref' => (string) ($result['audit_ref'] ?? ''),
            'funds_effect' => $effect,
            'recommended_next_action' => $next,
        ], $accepted ? 200 : 409);
    }

    public function verify(): void
    {
        $this->recover('verify');
    }

    public function retryClosure(): void
    {
        $this->recover('retry_closure');
    }

    private function recover(string $action): void
    {
        if (!$this->guardAdminWriteAction('admin_managed_refunds_', 10)) {
            return;
        }
        $id = filter_var($_POST['refund_id'] ?? null, FILTER_VALIDATE_INT);
        $result = $this->refunds()->recover((int) $id, $action, $this->adminUsername());
        $completed = ($result['state'] ?? '') === 'REFUNDED';
        $this->json([
            'success' => $completed,
            'message' => $result['message'],
            'outcome' => $completed ? 'completed' : $result['kind'],
            'next_state' => (string) ($result['state'] ?? ''),
            'refund_no' => (string) ($result['refund_no'] ?? ''),
            'audit_ref' => 'managed-refund:' . (int) $id,
            'funds_effect' => '未发起新的退款',
            'recommended_next_action' => '刷新查看素材退款状态',
        ], $completed ? 200 : 409);
    }

    private function refunds(): PetMaterialRefund
    {
        return new PetMaterialRefund($this->db);
    }
}
