<?php

require_once __DIR__ . '/../../core/Database.php';
require_once __DIR__ . '/../../core/modules/PaymentOperations/AdminDirectRefund.php';
require_once __DIR__ . '/../../core/modules/VoucherLifecycle/AdminVoucherVerification.php';
require_once __DIR__ . '/../DashboardController.php';
require_once __DIR__ . '/../../core/modules/AdminCollection/AdminCollectionWorkbench.php';

/** HTTP adapter for Admin order collection, direct refund, and manual verify. */
class AdminOrderController extends DashboardController
{
    public function index()
    {
        $workbench = new AdminCollectionWorkbench($this->db);
        $viewData = [
            'collection' => $workbench->orders($_GET, 20),
            'statusStats' => $workbench->voucherStatusCounts(),
        ];
        if ($this->renderWorkspace('orders', $viewData)) {
            return;
        }
        require __DIR__ . '/../views/orders/index.php';
    }

    public function refund()
    {
        if (!$this->validateSecurePost('sec_password')) return;
        if (empty($_POST['id'])) {
            $this->json(['success' => false, 'message' => '缺少订单编号，请返回订单列表后重试']);
            return;
        }
        if (!RateLimiter::check('admin_refund_op_' . $this->adminUsername(), 10, 60)) {
            $this->json(['success' => false, 'message' => '操作过于频繁，每分钟最多10次退款操作'], 429);
            return;
        }
        $this->json((new AdminDirectRefund($this->db))->refund((int) $_POST['id'], $this->adminUsername()));
    }

    public function verify()
    {
        if (!$this->validateSecurePost('sec_password')) return;
        if (empty($_POST['id'])) {
            $this->json(['success' => false, 'message' => '缺少订单编号，请返回订单列表后重试']);
            return;
        }
        if (!RateLimiter::check('order_verify_' . $this->adminUsername(), 10, 60)) {
            $this->json(['success' => false, 'message' => '操作过于频繁，请稍后再试'], 429);
            return;
        }
        $this->json((new AdminVoucherVerification($this->db))->verify(
            (int) $_POST['id'],
            $this->adminUsername()
        ));
    }
}
