<?php
/** HTTP adapter for the Admin refund workbench and review command. */

require_once __DIR__ . '/../DashboardController.php';
require_once __DIR__ . '/../../core/modules/PaymentOperations/AdminRefundReview.php';
require_once __DIR__ . '/../../core/modules/AdminCollection/AdminCollectionWorkbench.php';

class RefundController extends DashboardController
{
    private const PAGE_SIZE = 20;

    public function index()
    {
        $workbench = new AdminCollectionWorkbench($this->db);
        $viewData = [
            'collection' => $workbench->refunds($_GET, self::PAGE_SIZE),
            'stats' => $workbench->refundStatusSummary(),
        ];
        if ($this->renderWorkspace('refund', $viewData)) {
            return;
        }
        require_once __DIR__ . '/../views/refund/index.php';
    }

    public function review()
    {
        if (!$this->validateSecurePost('sec_password')) {
            return;
        }

        $adminKey = 'admin_refund_op_' . $this->adminUsername();
        if (!RateLimiter::check($adminKey, 10, 60)) {
            $this->json(['success' => false, 'message' => '操作过于频繁，每分钟最多10次退款操作'], 429);
            return;
        }

        $requestId = (int) ($_POST['request_id'] ?? 0);
        $action = (string) ($_POST['action'] ?? '');
        $adminNote = InputFilter::sanitizeString($_POST['admin_note'] ?? '', 500);
        if ($requestId <= 0 || !in_array($action, ['approve', 'reject'], true)) {
            $this->json(['success' => false, 'message' => '请求缺少退款单或操作类型，请刷新列表后重新选择'], 400);
            return;
        }
        if ($action === 'reject' && $adminNote === '') {
            $this->json(['success' => false, 'field' => 'admin_note', 'message' => '请填写拒绝原因后再提交'], 400);
            return;
        }

        $result = (new AdminRefundReview($this->db))->review(
            $requestId,
            $action,
            $adminNote,
            $this->adminUsername(),
            (string) ($_POST['sec_password'] ?? '')
        );
        $this->json($result, ($result['success'] ?? false) ? 200 : 400);
    }
}
