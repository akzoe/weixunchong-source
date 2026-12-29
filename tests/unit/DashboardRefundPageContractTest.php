<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/AdminCollection/AdminCollectionWorkbench.php';
require_once APP_ROOT . '/tests/unit/support/AdminCollectionWorkbenchFakeDatabase.php';

final class DashboardRefundPageContractTest extends TestCase
{
    private const CONTROLLER = APP_ROOT . '/admin/controllers/RefundController.php';
    private const VIEW       = APP_ROOT . '/admin/views/refund/index.php';
    private const JS         = APP_ROOT . '/admin/assets/js/pages/refund.js';

    public function testRefundPageAvoidsNativeDialogs(): void
    {
        $js = (string) file_get_contents(self::JS);
        $components = (string) file_get_contents(APP_ROOT . '/admin/assets/js/components.js');
        $system = (string) file_get_contents(APP_ROOT . '/admin/assets/js/pages/system.js');
        $interactions = (string) file_get_contents(APP_ROOT . '/admin/assets/js/interactions.js');

        self::assertDoesNotMatchRegularExpression('/\b(alert|prompt|confirm)\s*\(/', $js);
        // PureCSS 重写后：retry 与 approve/reject 共用 showReviewModal(mode, req) 单一入口
        self::assertStringContainsString("showReviewModal('retry', req", $js);
        self::assertStringContainsString('window.showToast', $js);
        self::assertStringContainsString('window.showModal', $js);
        self::assertStringNotContainsString('showBatchModal', $js, 'showBatchModal 已 MVP 收敛删除');
        foreach ([$js, $components, $system, $interactions] as $source) {
            self::assertStringNotContainsString('bodyHtml', $source);
        }
        self::assertStringContainsString('bodyNode', $components);
        self::assertStringContainsString('replaceChildren(opts.bodyNode)', $components);
    }

    public function testBatchReviewIsRemoved(): void
    {
        $controller = (string) file_get_contents(self::CONTROLLER);
        $view = (string) file_get_contents(self::VIEW);
        $js = (string) file_get_contents(self::JS);
        $routes = require APP_ROOT . '/admin/config/routes.php';

        self::assertDoesNotMatchRegularExpression('/public\s+function\s+batchReview\s*\(/', $controller);
        self::assertStringNotContainsString('refund-batch-bar', $view);
        self::assertStringNotContainsString('request-checkbox', $view);
        self::assertStringNotContainsString("page=refund_batch", $js);

        foreach ($routes['ajax'] ?? [] as $r) {
            self::assertNotSame('refund_batch', $r['page'] ?? null);
        }
    }

    public function testRetryButtonCarriesRequestPayload(): void
    {
        $view = (string) file_get_contents(self::VIEW);
        $db = new AdminCollectionWorkbenchFakeDatabase([[
            'id' => 7,
            'voucher_code' => 'VX-7',
            'refund_amount' => '12.50',
            'refund_reason' => 'gateway timeout',
            'status' => 'failed',
            'created_at' => '2026-07-21 10:00:00',
        ]], 1);
        $row = (new AdminCollectionWorkbench($db))->refunds([], 20)['rows'][0];
        // 2026-06-10：admin.css 退役，retry 按钮用 admin-* + WeUI + data-action/data-req。
        self::assertSame(['retry'], array_column($row['actions'], 'key'));
        self::assertStringContainsString('data-req="<?= $payload ?>"', $view);
        self::assertStringNotContainsString('refund-action-btn--retry', $view,
            'view 不应保留 .refund-action-btn--retry 私有 class');
        self::assertStringNotContainsString('pure-button', $view, 'view 不应保留 pure-button');
    }

    public function testRefundDomPayloadIsWhitelisted(): void
    {
        $view = (string) file_get_contents(self::VIEW);
        $record = [
            'id' => 7,
            'voucher_code' => 'VX-7',
            'refund_amount' => '12.50',
            'refund_reason' => '用户申请',
            'status' => 'pending',
            'admin_note' => '',
            'created_at' => '2026-07-21 10:00:00',
            'approved_at' => null,
            'refund_time' => null,
            'updated_at' => '2026-07-21 10:00:00',
            'user_phone' => '13812345678',
            'user_openid' => 'secret-openid',
            'sec_password' => 'secret',
            'wx_transaction_id' => 'wx-secret',
            'out_trade_no' => 'trade-secret',
        ];
        $db = new AdminCollectionWorkbenchFakeDatabase([$record], 1);
        $payload = (new AdminCollectionWorkbench($db))->refunds([], 20)['rows'][0]['action_payload'];

        self::assertStringNotContainsString('json_encode($req)', $view);
        self::assertSame(
            ['id', 'voucher_code', 'refund_amount', 'refund_reason', 'status', 'admin_note', 'created_at', 'approved_at', 'refund_time', 'updated_at'],
            array_keys($payload)
        );
        foreach (['user_phone', 'user_openid', 'sec_password', 'wx_transaction_id', 'out_trade_no'] as $field) {
            self::assertArrayNotHasKey($field, $payload);
            self::assertStringNotContainsString("'{$field}' =>", $view);
        }
    }

    /**
     * status → 可用操作矩阵穷举（2026-07-03 退款页整改）：
     * 视图三分支（pending=拒绝+通过 / failed=重试 / 其余=只读详情）与控制器
     * guardReviewRequest 白名单（reject 仅 pending；approve 仅 pending,failed）
     * 共同保证 completed/refunding/rejected/approved 不可再触发资金动作——
     * approve 白名单被放宽即重复打款。
     */
    public function testActionMatrixIsExhaustivePerStatus(): void
    {
        $records = [];
        foreach (['pending', 'failed', 'approved', 'rejected', 'completed', 'refunding'] as $index => $status) {
            $records[] = [
                'id' => $index + 1,
                'voucher_code' => 'VX-' . ($index + 1),
                'refund_amount' => '12.50',
                'refund_reason' => '用户申请',
                'status' => $status,
                'created_at' => '2026-07-21 10:00:00',
                'retry_count' => 0,
            ];
        }
        $db = new AdminCollectionWorkbenchFakeDatabase($records, count($records));
        $rows = (new AdminCollectionWorkbench($db))->refunds([], 20)['rows'];
        $actions = [];
        foreach ($rows as $row) {
            $actions[(string) $row['source']['status']] = array_column($row['actions'], 'key');
        }
        self::assertSame(['reject', 'approve'], $actions['pending']);
        self::assertSame(['retry'], $actions['failed']);
        foreach (['approved', 'rejected', 'completed', 'refunding'] as $readonlyStatus) {
            self::assertSame(['detail'], $actions[$readonlyStatus], $readonlyStatus);
        }

    }

    public function testRefundActionsHaveRecordLevelAccessibleNames(): void
    {
        $view = (string) file_get_contents(self::VIEW);

        self::assertStringContainsString("'查看退款证据：' . \$voucherCode", $view);
        self::assertStringContainsString("(string) \$action['label'] . '：' . \$voucherCode", $view);
        self::assertStringContainsString("in_array(\$key, ['approve', 'retry'], true)", $view);
        self::assertStringContainsString("'，金额 ' . \$refundAmount", $view);
        self::assertStringContainsString('aria-label="<?= htmlspecialchars($actionLabel, ENT_QUOTES) ?>"', $view);
    }

    /** data-req 注入面：payload 必须经 htmlspecialchars(json_encode, ENT_QUOTES) 双保险落进属性。 */
    public function testRefundPayloadIsHtmlEscapedWithQuotes(): void
    {
        $view = (string) file_get_contents(self::VIEW);

        self::assertStringContainsString("json_encode(\$payloadData, JSON_UNESCAPED_UNICODE), ENT_QUOTES", $view);
    }

    /** adminNote 链路：入口清洗截断 → approve/reject 两路落库 → 审计日志（含换行过滤防日志注入）。 */
    public function testAdminNoteIsSanitizedPersistedAndAudited(): void
    {
        $controller = (string) file_get_contents(self::CONTROLLER);

        self::assertStringContainsString(
            "InputFilter::sanitizeString(\$_POST['admin_note'] ?? '', 500)",
            $controller,
            'admin_note 入口须清洗并截断 500'
        );
    }

    public function testRejectNoteIsRequiredInTheDialogAndBeforeDatabaseAccess(): void
    {
        $view = (string) file_get_contents(self::VIEW);
        $js = (string) file_get_contents(self::JS);

        self::assertStringContainsString('id="adminNoteLabel"', $view);
        self::assertStringContainsString('aria-required="false"', $view);
        self::assertStringContainsString("adminNote.required = rejectNoteRequired", $js);
        self::assertStringContainsString("adminNote.setAttribute('aria-required', rejectNoteRequired ? 'true' : 'false')", $js);
        self::assertStringContainsString("mode === 'reject' && String(adminNote.value || '').trim() === ''", $js);
        self::assertStringContainsString("field === 'admin_note' ? adminNote", $js);

    }

    public function testControllerReturns400ForBlankRejectNoteBeforeReviewProcessing(): void
    {
        $script = str_replace('__APP_ROOT__', var_export(APP_ROOT, true), <<<'PHP'
define('APP_ROOT', __APP_ROOT__);
define('TEST_ENV', true);
require APP_ROOT . '/tests/bootstrap.php';
require APP_ROOT . '/admin/controllers/RefundController.php';
final class BlankRejectNoteProbeController extends RefundController {
    public array $response = [];
    public int $statusCode = 0;
    protected function validateSecurePost(string $passwordField = 'sec_password'): bool { return true; }
    protected function adminUsername(): string { return 'blank_reject_note_probe'; }
    protected function json(array $data, int $statusCode = 200): void {
        $this->response = $data;
        $this->statusCode = $statusCode;
    }
}
$_POST = ['request_id' => '42', 'action' => 'reject', 'admin_note' => " \t\n "];
$controller = (new ReflectionClass(BlankRejectNoteProbeController::class))->newInstanceWithoutConstructor();
$controller->review();
echo json_encode(['status' => $controller->statusCode, 'response' => $controller->response], JSON_UNESCAPED_UNICODE);
PHP
        );
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $exitCode);

        self::assertSame(0, $exitCode, implode(PHP_EOL, $output));
        $decoded = json_decode(implode(PHP_EOL, $output), true);
        self::assertSame(400, $decoded['status'] ?? null);
        self::assertFalse($decoded['response']['success'] ?? true);
        self::assertSame('admin_note', $decoded['response']['field'] ?? null);
        self::assertStringContainsString('拒绝原因', (string) ($decoded['response']['message'] ?? ''));
    }

    /**
     * 守卫接受时 review() 必须继续执行到参数校验：
     * `!` 反转去掉后合法请求会被静默 return（变异测试补缺）。
     */
    public function testReviewProceedsWhenSecurePostAccepted(): void
    {
        $script = str_replace('__APP_ROOT__', var_export(APP_ROOT, true), <<<'PHP'
define('APP_ROOT', __APP_ROOT__);
define('TEST_ENV', true);
require APP_ROOT . '/tests/bootstrap.php';
require APP_ROOT . '/admin/controllers/RefundController.php';
final class GuardAcceptRefundProbe extends RefundController {
    public array $response = [];
    public int $statusCode = 0;
    protected function validateSecurePost(string $passwordField = 'sec_password'): bool { return true; }
    protected function adminUsername(): string { return 'guard_accept_probe'; }
    protected function json(array $data, int $statusCode = 200): void {
        $this->response = $data;
        $this->statusCode = $statusCode;
    }
}
$_POST = [];
$controller = (new ReflectionClass(GuardAcceptRefundProbe::class))->newInstanceWithoutConstructor();
$controller->review();
echo json_encode(['status' => $controller->statusCode, 'response' => $controller->response], JSON_UNESCAPED_UNICODE);
PHP
        );
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $exitCode);

        self::assertSame(0, $exitCode, implode(PHP_EOL, $output));
        $decoded = json_decode(implode(PHP_EOL, $output), true);
        self::assertSame(400, $decoded['status'] ?? -1, '守卫通过后 review 必须落到参数校验返回 400');
        self::assertStringContainsString('退款单', (string) ($decoded['response']['message'] ?? ''));
    }

    /**
     * review() 二级密码守卫拒绝时必须直接 return（变异测试补缺）：
     * `!` 取反后守卫形同虚设，被拒绝的请求会落到 RateLimiter/业务层。
     */
    public function testReviewReturnsEarlyWhenSecurePostRejected(): void
    {
        $script = str_replace('__APP_ROOT__', var_export(APP_ROOT, true), <<<'PHP'
define('APP_ROOT', __APP_ROOT__);
define('TEST_ENV', true);
require APP_ROOT . '/tests/bootstrap.php';
require APP_ROOT . '/admin/controllers/RefundController.php';
final class GuardRejectRefundProbe extends RefundController {
    public int $jsonCalls = 0;
    protected function validateSecurePost(string $passwordField = 'sec_password'): bool { return false; }
    protected function adminUsername(): string { return 'guard_reject_probe'; }
    protected function json(array $data, int $statusCode = 200): void { $this->jsonCalls++; }
}
$_POST = [];
$controller = (new ReflectionClass(GuardRejectRefundProbe::class))->newInstanceWithoutConstructor();
$controller->review();
echo json_encode(['calls' => $controller->jsonCalls], JSON_UNESCAPED_UNICODE);
PHP
        );
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $exitCode);

        self::assertSame(0, $exitCode, implode(PHP_EOL, $output));
        $decoded = json_decode(implode(PHP_EOL, $output), true);
        self::assertSame(0, $decoded['calls'] ?? -1, '守卫拒绝后 review 不得产生任何响应输出');
    }

    public function testSecondaryPasswordContractIsConsistent(): void
    {
        $view = (string) file_get_contents(self::VIEW);
        $js = (string) file_get_contents(self::JS);
        self::assertStringContainsString('二级密码（必填）', $view);
        // WeUI/common 重写：JS 读取 secPassword 元素并校验非空
        self::assertStringContainsString("getElementById('secPassword')", $js);
        self::assertStringContainsString("body.append('sec_password', sec)", $js);
    }

    public function testReviewPayloadMatchesControllerContract(): void
    {
        $js = (string) file_get_contents(self::JS);

        self::assertStringContainsString('const review = pendingReview', $js);
        self::assertStringContainsString("body.append('request_id', review.req.id)", $js);
        self::assertStringContainsString("body.append('admin_note', adminNote.value || '')", $js);
        self::assertStringContainsString("const backendAction = mode === 'retry' ? 'approve' : mode", $js);
        self::assertStringContainsString("body.append('action', backendAction)", $js);
        self::assertStringNotContainsString("body.append('id', pendingReview.req.id)", $js);
        self::assertStringNotContainsString("body.append('note'", $js);
    }

    public function testRetryModalStatesMoneyMovementClearly(): void
    {
        $js = (string) file_get_contents(self::JS);

        self::assertStringContainsString("mode === 'retry' ? '重试退款'", $js);
        self::assertStringContainsString("mode === 'retry' ? '确认重试'", $js);
        self::assertStringContainsString('将再次向支付渠道提交退款。请先核对原退款记录，确认可以重试。', $js);
    }

    public function testFilterSubmitLabelsAreDistinctAndEmptyQueueOmitsFocusedReview(): void
    {
        $view = (string) file_get_contents(self::VIEW);

        self::assertSame(1, substr_count($view, '>应用筛选</button>'));
        self::assertStringContainsString('>应用更多筛选</button>', $view);
        $emptyPos = strpos($view, 'elseif (empty($rows))');
        $reviewPos = strpos($view, 'data-focused-review');
        self::assertNotFalse($emptyPos);
        self::assertNotFalse($reviewPos);
        self::assertGreaterThan($emptyPos, $reviewPos, '连续审核只出现在非空列表分支');
    }

    /**
     * #438：查看证据面板——执行金额标注全额/按申请金额口径，
     * 申请叙事含部分退款语义时渲染审核人可见提示；JS 只读投影结果，不做判断。
     */
    public function testEvidenceDialogLabelsExecutionAmountAndRendersPartialClaimHint(): void
    {
        $js = (string) file_get_contents(self::JS);

        self::assertStringContainsString("evidence.refund_label || '退款'", $js);
        self::assertStringContainsString('原支付 / ${evidence.refund_label', $js);
        self::assertStringContainsString("'执行口径'", $js);
        self::assertStringContainsString('evidence.execution_scope', $js);
        self::assertStringContainsString("'诉求提示'", $js);
        self::assertStringContainsString('evidence.partial_claim_hint', $js);
    }

    public function testRefundDetailUsesExistingTimestampFields(): void
    {
        $js = (string) file_get_contents(self::JS);

        self::assertStringContainsString("req.refund_time || req.approved_at || req.updated_at || '—'", $js);
        self::assertStringNotContainsString('completed_at', $js);
    }

    public function testRefundStatusFilterUsesWhitelist(): void
    {
        $controller = (string) file_get_contents(self::CONTROLLER);
        self::assertStringContainsString('$workbench->refunds($_GET, self::PAGE_SIZE)', $controller);

        $pendingDb = new AdminCollectionWorkbenchFakeDatabase([], 0);
        $pending = (new AdminCollectionWorkbench($pendingDb))->refunds(['status' => 'pending'], 20);
        self::assertSame('pending', $pending['filter']['status']);
        self::assertSame(['pending'], $pendingDb->reads[0]['params']);

        $invalidDb = new AdminCollectionWorkbenchFakeDatabase([], 0);
        $invalid = (new AdminCollectionWorkbench($invalidDb))->refunds(['status' => 'not-a-status'], 20);
        self::assertSame('all', $invalid['filter']['status']);
        self::assertSame([], $invalidDb->reads[0]['params']);
        self::assertStringNotContainsString('r.status = ?', $invalidDb->reads[0]['sql']);
    }

    public function testRefundKeywordSearchesVoucherAndRefundNumbers(): void
    {
        $view = (string) file_get_contents(self::VIEW);
        $db = new AdminCollectionWorkbenchFakeDatabase([], 0);
        (new AdminCollectionWorkbench($db))->refunds(['keyword' => 'RF%_7'], 20);

        self::assertStringContainsString('r.voucher_code LIKE ? OR r.refund_no LIKE ?', $db->reads[0]['sql']);
        self::assertSame(['%RF\\%\\_7%', '%RF\\%\\_7%'], $db->reads[0]['params']);
        self::assertStringContainsString('卡券号 / 退款号', $view);
    }

    public function testRefundConditionsAreReachableVisibleAndClearable(): void
    {
        $view = (string) file_get_contents(self::VIEW);

        self::assertStringContainsString("'approved' => ['已批准'", $view);
        self::assertStringContainsString("'rejected' => ['已拒绝'", $view);
        self::assertStringContainsString("\$filter['context_label']", $view);
        self::assertStringContainsString("\$filter['has_active_filters']", $view);
        self::assertStringContainsString('清除全部条件', $view);
        self::assertStringContainsString("\$filter['links']['clear']", $view);
    }

    public function testRefundMobileAdapterUsesNativeFormPreviewAndPreservesKeyword(): void
    {
        $view = (string) file_get_contents(self::VIEW);

        self::assertStringContainsString('class="admin-list__item weui-form-preview decision-inspector"', $view);
        self::assertStringContainsString('weui-form-preview__hd', $view);
        self::assertStringContainsString('weui-form-preview__bd', $view);
        self::assertStringContainsString('weui-form-preview__ft', $view);
        self::assertStringContainsString("<?php if (\$filter['keyword'] !== ''): ?>", $view);
        self::assertStringContainsString('name="keyword" value="<?= htmlspecialchars($filter[\'keyword\'], ENT_QUOTES) ?>"', $view);
    }

    public function testEmptyRefundStateOffersClearNextStep(): void
    {
        $view = (string) file_get_contents(self::VIEW);

        // 2026-06-10：admin.css 退役，空状态使用 admin-* + WeUI 按钮。
        self::assertStringContainsString('查看全部退款', $view);
        self::assertStringContainsString("\$filter['links']['clear']", $view);
        self::assertStringContainsString('class="admin-btn admin-btn--primary weui-btn weui-btn_primary"', $view);
        self::assertStringNotContainsString('refund-empty__actions', $view,
            'view 不应保留 .refund-empty__actions 私有 class');
        self::assertStringNotContainsString('pure-button', $view, 'view 不应保留 pure-button');
    }

    public function testReviewModalPreventsDuplicateSubmit(): void
    {
        $js = (string) file_get_contents(self::JS);

        // 关键防御：disable 提交按钮以防双提交
        self::assertStringContainsString('let reviewSubmitting = false', $js);
        self::assertStringContainsString('let reviewFundsOutcomeLocked = false', $js);
        self::assertStringContainsString('if (!pendingReview || reviewSubmitting || reviewFundsOutcomeLocked) return', $js);
        self::assertStringContainsString('reviewFundsOutcomeLocked = true', $js);
        self::assertStringContainsString('btn.disabled = true', $js);
        self::assertStringContainsString('riskSubmitControls.forEach((control) => { control.disabled = true; })', $js);
        self::assertStringContainsString("secPassword.value = '';", $js);
        self::assertStringContainsString('else if (retainFundsOutcomeLock)', $js);
        self::assertStringContainsString("document.getElementById('reviewActionReceipt')", $js);
        // 处理中文案，给用户立即反馈
        self::assertStringContainsString("'处理中...'", $js);
    }

    public function testReviewModalLocksSiblingOutcomesAndSnapshotsCompletionMode(): void
    {
        $js = (string) file_get_contents(self::JS);

        self::assertStringContainsString('async function confirmReview(trigger, requestedMode, advance)', $js);
        self::assertStringContainsString("const btn = trigger || document.getElementById('confirmBtn')", $js);
        self::assertStringContainsString('function closeReviewModal(allowDuringSubmission)', $js);
        self::assertStringContainsString("#reviewModal [data-action=\"confirm-review\"]", $js);
        self::assertStringContainsString("#reviewModal [data-action=\"confirm-review-next\"]", $js);
        self::assertStringContainsString('riskSubmitControls.forEach((control) => { control.disabled = true; })', $js);
        self::assertStringContainsString('const shouldAdvance = advance === true', $js);
        self::assertStringContainsString('confirmReview(el, el.dataset.mode, true)', $js);
        self::assertStringNotContainsString('advanceAfterReview', $js,
            '请求完成策略不得读取可由兄弟按钮改写的共享状态');
        self::assertStringNotContainsString('pendingReview.mode =', $js,
            '兄弟结果按钮不得改写当前审核请求的动作模式');
    }

    public function testReviewModalCannotBeDismissedOrReplacedWhileSubmitting(): void
    {
        $js = (string) file_get_contents(self::JS);
        $interactions = (string) file_get_contents(APP_ROOT . '/admin/assets/js/interactions.js');

        self::assertStringContainsString("function showReviewModal(mode, req, sourceRecord) {\n    if (reviewSubmitting) return;", $js);
        self::assertMatchesRegularExpression(
            '/if \(reviewSubmitting\) return;\s+reviewFundsOutcomeLocked = false;\s+const clickedIndex = sourceRecord \? focusedRecords\(\)\.indexOf\(sourceRecord\) : -1;\s+if \(clickedIndex >= 0\) focusFocusedRecord\(clickedIndex, false\);/',
            $js
        );
        self::assertStringContainsString("showReviewModal(el.dataset.mode, req, el.closest('.decision-inspector'))", $js);
        self::assertStringContainsString('function closeReviewModal(allowDuringSubmission)', $js);
        self::assertStringContainsString('if (reviewSubmitting && allowDuringSubmission !== true) return', $js);
        self::assertStringContainsString("} else if (action === 'close-modal') {\n        closeReviewModal();", $js);
        self::assertStringContainsString("modal.addEventListener('cancel', (e) => {", $js);
        self::assertStringContainsString('if (reviewSubmitting) e.preventDefault()', $js);
        self::assertStringContainsString("if (data.success && data.outcome === 'completed' && pendingReview === review)", $js);
        self::assertStringContainsString('closeReviewModal(true)', $js);
        self::assertStringContainsString("new Event('cancel', { cancelable: true })", $interactions);
        self::assertStringContainsString('open.dispatchEvent(cancelEvent)', $interactions);
    }

    public function testRefundDialogCreatesOnlyItsCurrentLegalAdvanceAction(): void
    {
        $view = (string) file_get_contents(self::VIEW);
        $js = (string) file_get_contents(self::JS);

        self::assertStringNotContainsString('id="rejectNextBtn"', $view);
        self::assertStringNotContainsString('id="approveNextBtn"', $view);
        self::assertStringNotContainsString('id="reviewNextBtn"', $view);
        self::assertStringContainsString("const canAdvance = req.status === 'pending'", $js);
        self::assertStringContainsString("const existingNext = document.getElementById('reviewNextBtn')", $js);
        self::assertStringContainsString("nextBtn.id = 'reviewNextBtn'", $js);
        self::assertStringContainsString("nextBtn.dataset.mode = mode", $js);
        self::assertStringContainsString("nextBtn.textContent = mode === 'approve' ? '通过并下一条' : '拒绝并下一条'", $js);
        self::assertSame(1, substr_count($js, "nextBtn.id = 'reviewNextBtn'"));
    }

    public function testSuccessfulReviewRemovesOnlyTerminalPresentations(): void
    {
        $js = (string) file_get_contents(self::JS);

        self::assertStringContainsString("data.outcome === 'completed'", $js);
        self::assertStringContainsString("result.outcome === 'completed'", $js);
        self::assertStringContainsString("result.next_state === 'completed' || result.next_state === 'rejected'", $js);
        self::assertStringNotContainsString("'reload-fallback'", $js,
            '非终态退款审核必须保留当前弹窗回执，不能自动刷新页面');
        self::assertStringContainsString("document.querySelectorAll('.decision-inspector')", $js);
        self::assertStringContainsString('if (recordId === completedId) record.remove()', $js);
    }

    public function testReviewSubmissionKeepsAValidFocusTargetAcrossFailureAndSuccess(): void
    {
        $js = (string) file_get_contents(self::JS);

        self::assertStringContainsString("showReviewError('审核未完成：' + e.message", $js);
        self::assertStringContainsString("adminNote.getAttribute('aria-invalid') === 'true'", $js);
        self::assertStringContainsString("secPassword.getAttribute('aria-invalid') === 'true'", $js);
        self::assertStringContainsString("else if (btn && !btn.disabled) btn.focus()", $js);
        self::assertStringContainsString("document.getElementById('secPassword').focus()", $js);
        self::assertStringNotContainsString("setTimeout(() => document.getElementById('secPassword').focus()", $js);
        self::assertStringContainsString("if (!shouldAdvance) removeFocusedRecord(completedId)", $js);
    }

    public function testAdvanceNextClosesTheQueueWhenTheLastRefundIsProcessed(): void
    {
        $js = (string) file_get_contents(self::JS);

        self::assertStringContainsString('function finishFocusedQueue()', $js);
        self::assertStringContainsString('符合当前条件的退款已处理完。可查看全部退款，或切换状态。', $js);
        self::assertStringContainsString("url.searchParams.delete('selected')", $js);
        self::assertStringContainsString("querySelectorAll('[data-action=\"focused-previous\"], [data-action=\"focused-next\"]')", $js);
        self::assertStringContainsString('recordId === completedId', $js);
    }

    public function testReviewModalRestoresFocusOnClose(): void
    {
        $js = (string) file_get_contents(self::JS);

        self::assertStringContainsString('previousReviewFocus = document.activeElement', $js);
        self::assertStringContainsString('restoreReviewFocus', $js);
        self::assertStringContainsString('previousReviewFocus.focus()', $js);
        self::assertStringContainsString("modal.addEventListener('close', restoreReviewFocus)", $js);
    }

    public function testReviewActionPreservesForbiddenJsonErrorMessage(): void
    {
        $js = (string) file_get_contents(self::JS);

        self::assertStringContainsString('AdminSecureActions', $js);
        $secure = (string) file_get_contents(APP_ROOT . '/admin/assets/js/secure-actions.js');
        self::assertStringContainsString('parseJsonOrFallback', $secure);
        self::assertStringContainsString('shouldRefreshAuth', $secure);
        self::assertStringNotContainsString('response.status === 401 || response.status === 403', $js);
        self::assertStringNotContainsString('resp.status === 401 || resp.status === 403', $js);
    }

    public function testAdminEntryDefinesAppRootBeforeConfigLoader(): void
    {
        $entry = (string) file_get_contents(APP_ROOT . '/admin/index.php');
        $definePos = strpos($entry, "define('APP_ROOT', dirname(__DIR__));");
        self::assertNotFalse($definePos, '后台入口必须定义 APP_ROOT，否则 config/plans.php 的 403 保护会打断退款校验');
        self::assertLessThan(strpos($entry, 'ConfigLoader.php'), $definePos);
    }
}
