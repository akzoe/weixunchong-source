<?php
/**
 * 系统维护控制器 — 数据库优化、Cron 配置、退款执行等
 */

require_once __DIR__ . '/../DashboardController.php';
require_once __DIR__ . '/../../core/modules/AdminCompensation/AdminCompensationRefunds.php';
require_once __DIR__ . '/../../core/modules/AdminHealth/AdminHealthInterface.php';
require_once __DIR__ . '/../../core/modules/AdminCompensation/AdminCompensation.php';

/**
 * 系统页（MVP 收敛 · 2026-05-11）
 *
 * 保留：退款统计 + 手工兼底退款（manual only）+ 日志查看 + 只读索引状态
 * 删除：optimizeDatabase（DDL 应在迁移文件中一次性建好，admin UI 不承担 DDL）
 *         executeRefund 的 type=auto 选项（cron `refund:process` 主调度可覆盖）
 */
class SystemController extends DashboardController
{
    private const OPERATIONS_TASKS = [
        'overview' => ['label' => '异常', 'title' => '异常概览', 'description' => '只列出需要关注或尚未采集的运行信号。', 'status' => '运行诊断已载入。'],
        'payments_attention' => ['title' => '支付结果待核对', 'status' => '只读。金额匹配后超过 15 分钟仍缺渠道凭据的待付款交付也会列在这里。'],
        'compensation' => ['label' => '资金补偿', 'title' => '资金补偿', 'description' => '核对范围后执行高风险补偿，每笔结果写入审计日志。', 'status' => '先刷新统计，确认资金补偿范围。'],
        'logs' => ['label' => '审计日志', 'title' => '审计日志', 'description' => '按需读取脱敏操作记录。', 'status' => '输入二级密码后查看脱敏日志。'],
        'runtime' => ['label' => '运行诊断', 'title' => '运行环境与索引', 'description' => '只读检查运行时和数据库索引。', 'status' => '运行诊断已载入。'],
    ];

    private const REVIEW_TASKS = [
        'queue_pending' => ['title' => '凭证待补发', 'status' => '运维人员按记录编号核对凭证补发任务与支付回执，不要执行退款。'],
        'queue_failed' => ['title' => '支付异常与凭证补发失败', 'status' => '请按记录编号核对支付回执和最终处理结果。支付异常记录不代表需要补发凭证。'],
        'generation_failed' => ['title' => '素材生成失败', 'status' => '技术人员按交付记录编号核对当前版本的失败任务和生成日志。'],
        'escalations_pending' => ['title' => '用户催促记录', 'status' => '运维人员按催促记录编号核对恢复任务和最近一次处理结果。'],
        'legacy_contact' => ['title' => '历史订单联系请求', 'status' => '客服按历史订单记录编号核对外部接单记录。这里只列站内未回复的请求，不触发退款。'],
        'legacy_expiry' => ['title' => '过期待核对凭证', 'status' => '系统自动列出过期未用且未申请退款或仅有拒绝记录的历史凭证。财务逐笔核对实付、核销和渠道退款记录。确认已付、未用、未退后，人工审核全额原路退款。结果不明确时先查证，禁止重复退款。'],
    ];

    public function index()
    {
        $requestedTask = InputFilter::sanitizeString($_GET['task'] ?? 'overview', 32);
        $tasks = self::OPERATIONS_TASKS + self::REVIEW_TASKS;
        $operationsTask = isset($tasks[$requestedTask]) ? $requestedTask : 'overview';
        $healthSignals = $operationsTask === 'overview'
            ? AdminHealthInterface::collect($this->db)->summary()
            : [];
        $indexStatus = $operationsTask === 'runtime' ? AdminHealthInterface::voucherIndexStatus($this->db) : [];
        $operationsWorkspace = array_merge(['key' => $operationsTask], $tasks[$operationsTask]);
        $operationsWorkspace['review'] = isset(self::REVIEW_TASKS[$operationsTask]);
        if ($operationsTask === 'overview') {
            $operationsWorkspace['status'] = $healthSignals === []
                ? '当前没有需要处理的运行异常。'
                : '当前有 ' . count($healthSignals) . ' 项运行信号需要检查。';
        } elseif ($operationsTask === 'runtime' && ($indexStatus['status'] ?? '') === 'error') {
            $operationsWorkspace['status'] = '运行诊断存在未确认项，请先检查索引状态。';
        }

        $this->renderSystemIndex([
            'operationsWorkspace' => $operationsWorkspace,
            'operationsTasks' => array_diff_key(self::OPERATIONS_TASKS, ['payments_attention' => true]),
            'reviewQueue' => $operationsWorkspace['review']
                ? AdminHealthInterface::reviewQueue($this->db, $operationsTask, (int) ($_GET['before'] ?? 0))
                : null,
            'paymentAttention' => $operationsTask === 'payments_attention'
                ? AdminHealthInterface::paymentAttention($this->db, (int) ($_GET['before'] ?? 0))
                : null,
            'indexStatus' => $indexStatus,
            'systemInfo' => $operationsTask === 'runtime' ? AdminHealthInterface::runtimeEnvironment($this->db) : [],
            'healthSignals' => $healthSignals,
        ]);
    }

    /**
     * @param array<string,mixed> $viewData
     */
    private function renderSystemIndex(array $viewData): void
    {
        if ($this->renderWorkspace('system', $viewData)) {
            return;
        }
        extract($viewData, EXTR_SKIP);
        require_once __DIR__ . '/../views/system/index.php';
    }

    public function executeRefund()
    {
        if (!$this->validateAuthorizationProof('compensation_execute')) {
            return;
        }

        if (!RateLimiter::check('execute_refund_' . $this->adminUsername(), 5, 60)) {
            $this->json(['success' => false, 'message' => '操作过于频繁，请稍后再试'], 429);
            return;
        }

        $result = (new AdminCompensationRefunds($this->db))->executeConfirmed(
            (string) ($_POST['scope_token'] ?? ''),
            $this->adminUsername()
        );
        $this->json($result['payload'], $result['status']);
    }

    public function getRefundStats()
    {
        if (!$this->validateSecurePost('sec_password')) {
            return;
        }

        $result = (new AdminCompensationRefunds($this->db))->review([]);
        $this->json($result['payload'], $result['status']);
    }

    public function viewLogs()
    {
        if (!$this->validateSecurePost('sec_password')) {
            return;
        }

        $limit = max(1, min((int)($_POST['limit'] ?? 50), 200));
        $this->json(['success' => true, 'logs' => AdminHealthInterface::recentAdminLogs(dirname(__DIR__, 2) . '/logs', $limit)]);
    }
}
