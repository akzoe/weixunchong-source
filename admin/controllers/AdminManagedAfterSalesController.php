<?php

require_once __DIR__ . '/../DashboardController.php';
require_once __DIR__ . '/../../core/modules/PetMaterialAfterSales/PetMaterialAfterSales.php';
require_once __DIR__ . '/../../core/modules/PetMaterialDelivery/PetMaterialDelivery.php';

final class AdminManagedAfterSalesController extends DashboardController
{
    public function index(): void
    {
        $status = (string) ($_GET['status'] ?? 'pending');
        $status = in_array($status, ['all', 'pending', 'processing', 'resolved'], true) ? $status : 'pending';
        $pageOptions = ['options' => ['default' => 1, 'min_range' => 1, 'max_range' => 100000]];
        $page = filter_var($_GET['p'] ?? 1, FILTER_VALIDATE_INT, $pageOptions);
        $reportedPage = (int) filter_var($_GET['reported_p'] ?? 1, FILTER_VALIDATE_INT, $pageOptions);
        $collection = $this->afterSales()->listForAdmin($status, (int) $page);
        $reportedClues = null;
        try {
            require_once __DIR__ . '/../../core/modules/PetMaterialClues/PetMaterialClues.php';
            $reportedClues = (new PetMaterialClues($this->db))->listReportedForAdmin($reportedPage);
        } catch (Throwable $e) {
            Logger::channel('admin')->warning('[AdminManagedAfterSalesController::index] reported clues unavailable');
        }
        $viewData = [
            'status' => $status,
            'cases' => $collection['cases'],
            'pagination' => $collection['pagination'],
            'reported_clues' => $reportedClues,
            'reported_page' => $reportedClues['page'] ?? $reportedPage,
        ];
        if ($this->renderWorkspace('aftersales', [
            'reported_clues' => $reportedClues['items'] ?? [],
            'clues_available' => $reportedClues !== null,
        ] + $viewData)) {
            return;
        }
        require __DIR__ . '/../views/managed-aftersales/index.php';
    }

    public function claim(): void
    {
        if (!$this->guardAction()) {
            return;
        }
        $result = $this->afterSales()->claimForAdmin((int) ($_POST['case_id'] ?? 0), $this->adminUsername());
        $this->respond($result);
    }

    public function complete(): void
    {
        if (!$this->guardAction()) {
            return;
        }
        $result = $this->afterSales()->completeForAdmin(
            (int) ($_POST['case_id'] ?? 0),
            InputFilter::sanitizeString($_POST['user_message'] ?? '', 500),
            InputFilter::sanitizeString($_POST['admin_note'] ?? '', 500),
            $this->adminUsername()
        );
        $this->respond($result);
    }

    public function unavailable(): void
    {
        if (!$this->guardAction()) {
            return;
        }
        $result = $this->afterSales()->authorizeUnavailableForAdmin(
            (int) ($_POST['case_id'] ?? 0),
            InputFilter::sanitizeString($_POST['user_message'] ?? '', 500),
            InputFilter::sanitizeString($_POST['decision_note'] ?? '', 500),
            $this->adminUsername()
        );
        $this->respond($result, '无法交付决定已记录，退款仍需单独审核。');
    }

    public function candidate(): void
    {
        if (!$this->guardAction()) {
            return;
        }
        try {
            $created = $this->delivery()->createAdminCandidateVersion(
                (int) ($_POST['delivery_id'] ?? 0),
                ['description' => InputFilter::sanitizeString($_POST['replacement_note'] ?? '', 2000)],
                $this->adminUsername(),
                InputFilter::sanitizeString($_POST['authorization_source'] ?? '', 64),
                InputFilter::sanitizeString($_POST['update_reason'] ?? '', 200),
                (string) ($_POST['immediate_public'] ?? '') === '1'
            );
            $this->respond([
                'kind' => 'accepted',
                'state' => (string) ($created['status'] ?? ''),
                'message' => '已入队替代版本。公开页仍用当前公开版本，直至主人发布或该版本获即时公开授权。',
                'audit_ref' => 'managed-candidate:' . (int) ($created['version_number'] ?? 0),
            ], '等待生成完成后请主人公开，或确认即时公开授权');
        } catch (Throwable $error) {
            Logger::channel('admin')->warning('[AdminManagedAfterSalesController::candidate] unavailable: delivery=' . (int) ($_POST['delivery_id'] ?? 0) . ' ' . get_class($error) . ': ' . $error->getMessage());
            $this->respond([
                'kind' => 'unavailable',
                'message' => '暂时无法入队替代版本，请刷新后重试。',
            ]);
        }
    }

    private function guardAction(): bool
    {
        return $this->guardAdminWriteAction('admin_managed_aftersales_', 20);
    }

    private function delivery(): PetMaterialDelivery
    {
        return new PetMaterialDelivery($this->db);
    }

    private function afterSales(): PetMaterialAfterSales
    {
        return new PetMaterialAfterSales($this->db);
    }

    private function respond(array $result, string $recommendedNextAction = '继续处理下一条人工诉求'): void
    {
        $accepted = ($result['kind'] ?? '') === 'accepted';
        $this->json([
            'success' => $accepted,
            'message' => (string) ($result['message'] ?? '暂时无法处理，请刷新后重试。'),
            'outcome' => $accepted ? 'completed' : (string) ($result['kind'] ?? 'failed'),
            'next_state' => (string) ($result['state'] ?? ''),
            'audit_ref' => (string) ($result['audit_ref'] ?? ''),
            'funds_effect' => '未发生退款或支付渠道调用',
            'recommended_next_action' => $accepted ? $recommendedNextAction : '刷新当前队列后再试',
        ], $accepted ? 200 : (($result['kind'] ?? '') === 'unavailable' ? 404 : 409));
    }
}
