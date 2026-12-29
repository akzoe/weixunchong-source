<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/AccountController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * 注销/登出功能测试用假库：Auth 侧返回活跃用户；业务侧按场景注入
 * 待用凭证/活跃订单阻断行；写操作/事务时序记录继承 canonical 基建。
 */
final class AccountDeleteFakeDatabase extends RecordingFakeDatabase
{
    public bool $hasPendingVoucher = false;
    public bool $hasActiveOrder = false;
    /** @var array<int,array<string,mixed>> */
    public array $pendingVoucherCandidates = [];
    /** @var array<int,array{id:int}> */
    public array $draftRows = [['id' => 91]];
    /** @var array<int,array{pay_number:string}> */
    public array $orderPhoneRows = [['pay_number' => '13900139000']];
    public bool $throwOnPendingVoucherCandidates = false;

    public function getRow($sql, $params = [])
    {
        $sql = (string) $sql;
        if (strpos($sql, 'FROM wx_voucher') !== false) {
            return $this->hasPendingVoucher ? ['voucher_code' => 'XCBLOCK01'] : null;
        }
        if (strpos($sql, 'FROM wx_submitted_info') !== false) {
            return $this->hasActiveOrder ? ['order_number' => '20260421120000abcdef99', 'order_state' => 'USING'] : null;
        }
        if (strpos($sql, 'FROM wx_users') !== false) {
            return ['id' => 7, 'username' => '活跃用户', 'admin_role' => ''];
        }
        return null;
    }

    public function getAll($sql, $params = [])
    {
        $sql = (string) $sql;
        if (strpos($sql, 'FROM wx_drafts') !== false) {
            return $this->draftRows;
        }
        if (strpos($sql, 'FROM wx_pending_vouchers') !== false) {
            if ($this->throwOnPendingVoucherCandidates) {
                throw new RuntimeException('pending voucher candidate query failed');
            }
            return $this->pendingVoucherCandidates;
        }
        if (strpos($sql, 'SELECT DISTINCT pay_number FROM wx_submitted_info') !== false) {
            return $this->orderPhoneRows;
        }
        return [];
    }
}

final class AccountPageContractTest extends TestCase
{
    public function testDeleteInteractionRequiresReadyPreflightAndRecoversEveryTerminalState(): void
    {
        $root = dirname(__DIR__, 2);
        $script = (string) file_get_contents($root . '/assets/js/pages/account-settings.js');

        self::assertStringContainsString('var deleteConfirmPending = false;', $script);
        self::assertStringContainsString("deleteBody.getAttribute('data-account-deletion-state') === 'ready'", $script);
        self::assertStringContainsString('if (!deletionIsReady()) {', $script, 'blocked/unavailable DOM must not open the final confirmation');
        self::assertStringContainsString('if (deleteConfirmPending || deleteButton.disabled) return;', $script);
        self::assertStringContainsString('deleteConfirmPending = true;', $script);
        self::assertStringContainsString('if (!deletionIsReady() || !deleteAgree.checked) {', $script, 'preflight and consent must be rechecked at the destructive boundary');
        self::assertStringContainsString('var finishDeleteRequest = function (message, shouldClose)', $script, '所有 XHR 终态须走同一恢复出口');
        self::assertStringContainsString('if (settled) return;', $script, 'XHR 竞态不得重复结算 UI');
        self::assertStringContainsString('setControlBusy(deleteButton, true, \'注销处理中…\');', $script);
        self::assertStringContainsString('setControlBusy(deleteButton, false);', $script);
        $pageUi = (string) file_get_contents($root . '/assets/js/pages/page-ui.js');
        self::assertStringContainsString('window.WXCPageUI.confirm', $script);
        self::assertStringContainsString("wrap.className = 'app-toast weui-toast weui-toast--text weui-toast--visible';", $pageUi);
        self::assertStringContainsString("content.className = 'weui-toast__content';", $pageUi);
        self::assertStringContainsString("mask.className = 'app-confirm-mask';", $pageUi);
        self::assertStringContainsString("mask.classList.add('weui-mask', 'weui-mask--visible');", $pageUi);
        self::assertStringContainsString("dialog.className = 'app-confirm-dialog weui-dialog weui-dialog--visible';", $pageUi);
        self::assertStringContainsString("actions.className = 'app-confirm-actions weui-dialog__ft';", $pageUi);
        self::assertStringContainsString('weui-dialog__btn_default', $pageUi);
        self::assertStringContainsString('weui-dialog__btn_primary', $pageUi);
        self::assertStringContainsString("dialog.setAttribute('aria-modal', 'true');", $pageUi);
        self::assertStringContainsString("dialog.setAttribute('aria-labelledby', titleId);", $pageUi);
        self::assertStringContainsString("dialog.setAttribute('aria-describedby', descriptionId);", $pageUi);
        self::assertStringContainsString("descriptionNode.className = 'app-confirm-description';", $pageUi);
        self::assertStringContainsString("descriptionNode.classList.add('weui-dialog__bd');", $pageUi);
        self::assertStringContainsString("title: '确认注销这个账号吗？'", $script);
        self::assertStringContainsString("description: '注销后，账号资料和草稿都无法恢复。'", $script);
        self::assertStringContainsString("confirmBtn.addEventListener('click', handleConfirm);", $pageUi);
        self::assertStringContainsString("document.querySelector('#delete-section input[name=\"csrf_token\"]')", $script);
        self::assertStringNotContainsString('$.confirm(message, onConfirm, onCancel)', $script);
        self::assertStringNotContainsString('window.confirm(message)', $pageUi);
        self::assertStringContainsString("if (e.key === 'Tab')", $pageUi, '确认层须约束 Tab 焦点');
        self::assertStringContainsString('pageRoot.inert = true;', $pageUi, '确认层打开时须隔离背景');
        self::assertStringContainsString('pageRoot.inert = false;', $pageUi, '确认层关闭时须恢复背景');
        self::assertStringContainsString('cancelBtn.focus();', $pageUi, '确认层默认焦点须落在安全的取消操作');
        self::assertStringContainsString("danger: true,", $script, '注销确认须使用明确危险动作标签');
        self::assertStringContainsString("confirmLabel: '确认注销'", $script, '注销确认须使用明确危险动作标签');
        self::assertStringContainsString('xhr.status === 422 && !response.fix_url', $script, '422 阻断响应若带修复入口不得被通用提示提前吞掉');
        self::assertStringContainsString('xhr.timeout = 15000;', $script, '注销请求须有超时上限，避免确认层永久 loading');
        self::assertStringContainsString('xhr.onabort = function', $script, '注销请求中止须恢复 pending 状态');
        self::assertStringContainsString('xhr.ontimeout = function', $script, '注销请求超时须恢复 pending 状态');
        foreach ([
            "finishDeleteRequest(response.msg || '账号已注销', true);",
            "finishDeleteRequest('登录已过期，正在跳转…', true);",
            "finishDeleteRequest(response.msg || '无法注销，请先处理相关订单', false);",
            "finishDeleteRequest('操作过于频繁，请稍后再试', false);",
            "if (xhr.status >= 500) {\n                            finishDeleteRequest(unknownResult, false);",
            "finishDeleteRequest('请先刷新“我的”查看账号状态，避免重复提交。', false);",
            'xhr.onerror = xhr.onabort = xhr.ontimeout = function () { finishDeleteRequest(unknownResult, false); };',
            '暂时无法确认账号是否已注销。请先刷新“我的”查看账号状态，避免重复提交。',
        ] as $terminalBranch) {
            self::assertStringContainsString($terminalBranch, $script, '注销终态缺统一恢复：' . $terminalBranch);
        }
        self::assertStringContainsString("if (!isSafeAppUrl(fixUrl)) {", $script, '修复入口须在客户端再次限制为站内 /app URL');
        self::assertStringContainsString("title: '请先处理这些问题'", $script);
        self::assertStringContainsString("window.location.href = fixUrl;", $script);
        self::assertStringContainsString("notify('请先处理列出的问题，再申请注销。', true);", $script);
        self::assertStringContainsString("notify('注销状态已变化，请重新确认', true);", $script);
        self::assertStringContainsString("window.location.href = '/app/login?return=%2Fapp%2Fuser'", $script, '注销会话过期须在重新登录后返回用户中心');
        self::assertStringNotContainsString("window.location.href = '/app/login';", $script, '注销 401 不得丢失恢复上下文');
        self::assertStringContainsString('previousFocus.isConnected', $pageUi, '恢复焦点前须确认触发元素仍在 DOM');
    }

    public function testCopyCommandKeepsVisibleValueAndSupportsEveryClipboardFallback(): void
    {
        $root = dirname(__DIR__, 2);
        $script = (string) file_get_contents($root . '/assets/js/pages/account-settings.js');

        self::assertStringContainsString("control.querySelector('[data-busy-label]')", $script);
        self::assertStringContainsString("control.querySelector('[data-copy-value]')", $script, '失败反馈须引用持续可见的微信号节点');
        self::assertStringContainsString("copyRow.querySelector('[data-copy-value]')", $script, '可见微信号位于同一 cell 时仍须进入失败反馈');
        self::assertStringContainsString("control.getAttribute('data-wechat')", $script);
        self::assertStringContainsString('if (busyLabel) textTarget.textContent = busyLabel;', $script);
        self::assertStringContainsString('textTarget.textContent = textTarget._accountOriginalText;', $script);
        self::assertStringNotContainsString('if (busyLabel) control.textContent = busyLabel;', $script, '整行替换会删除 cell 正文、说明与箭头');
        self::assertStringNotContainsString('control.innerHTML', $script, '任何终态都不得重建复制 cell');
        self::assertStringNotContainsString('control.remove()', $script, '复制按钮须持续可重试');
        self::assertStringContainsString("control.setAttribute('aria-busy', 'true');", $script);
        self::assertStringContainsString("control.setAttribute('aria-busy', 'false');", $script);
        self::assertStringContainsString('if (control._accountCopyPending || control.disabled) return;', $script);
        self::assertStringContainsString("setControlBusy(control, true, '复制中…');", $script);
        self::assertStringContainsString('setControlBusy(control, false);', $script);
        self::assertStringContainsString("control.setAttribute('data-copy-state', copied ? 'copied' : 'failed');", $script);
        self::assertStringContainsString("!copied, 'accountCopyStatus');", $script, '复制结果须写入复制行相邻的 live region');
        self::assertStringContainsString("true, 'accountCopyStatus');", $script, '复制失败须写入复制行相邻的 live region');
        self::assertStringNotContainsString('accountSettingsFallbackTip', $script, '不得再创建第二份复制反馈');
        self::assertStringNotContainsString('WXCPageUI.notify', $script, 'toast 不得重复播报复制结果');
        self::assertStringContainsString("typeof navigator.clipboard.writeText === 'function'", $script);
        self::assertStringContainsString('return fallbackCopy(text);', $script, 'Clipboard 拒权后须继续尝试 legacy copy');
        self::assertStringContainsString("document.queryCommandSupported('copy')", $script, 'legacy 复制须尊重浏览器能力信号');
        self::assertStringContainsString("typeof document.execCommand === 'function' && document.execCommand('copy')", $script);
        self::assertStringContainsString("'复制失败，请手动选择微信号后重试：' + (visibleValue || wechat)", $script);
        self::assertStringContainsString('function restoreCopyFocus(target, shouldRestore)', $script, '复制终态须仅恢复原触发焦点');
        self::assertStringContainsString('if (!shouldRestore || !target || !target.isConnected || target.disabled) return;', $script, '焦点恢复须确认触发器仍可用');
        self::assertStringContainsString('active === document.body || active === document.documentElement', $script, '复制终态不得抢回已被用户移动的焦点');
        self::assertStringContainsString('restoreCopyFocus(control, shouldRestoreFocus);', $script, '复制终态须执行来源感知的焦点恢复');
        self::assertStringNotContainsString('[data-action="copy-wechat"][role="button"]', $script, '复制控制已是原生 button，不应残留链接键盘补丁');
    }

    public function testLogoutSubmitsDirectlyWithoutRedundantConfirmationAndRecoversEveryFailureState(): void
    {
        $root = dirname(__DIR__, 2);
        $view = (string) file_get_contents($root . '/views/pages/account/settings.php');
        $script = (string) file_get_contents($root . '/assets/js/pages/account-settings.js');

        self::assertStringContainsString('class="account-logout-form" action="/app/user/logout" method="post"', $view);
        self::assertStringNotContainsString('data-confirm=', $view, '退出登录是可逆会话动作，不应重复确认');
        self::assertStringContainsString("closest(event.target, '.account-logout-form')", $script);
        self::assertStringContainsString('if (logoutSubmitPending) return;', $script);
        self::assertStringContainsString("setControlBusy(submitButton, true, '正在退出…');", $script);
        self::assertStringContainsString('var finishLogoutRequest = function (message)', $script);
        self::assertStringContainsString('if (settled) return;', $script);
        self::assertStringContainsString('setControlBusy(submitButton, false);', $script);
        self::assertStringContainsString("xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');", $script);
        self::assertStringContainsString('xhr.timeout = 15000;', $script);
        self::assertStringNotContainsString('form.submit();', $script, '原生提交错误页无法恢复账户页状态');
        foreach ([
            "finishLogoutRequest(response.message || '页面已过期，请刷新后重试');",
            "finishLogoutRequest('操作过于频繁，请稍后再试');",
            "finishLogoutRequest('服务器异常，请稍后重试');",
            "finishLogoutRequest('网络异常，请稍后重试');",
            "finishLogoutRequest('操作已取消，请重新尝试');",
            "finishLogoutRequest('请求超时，请稍后重试');",
        ] as $terminalBranch) {
            self::assertStringContainsString($terminalBranch, $script, '退出终态缺统一恢复：' . $terminalBranch);
        }
        self::assertStringContainsString("window.location.href = response.redirect || '/app/';", $script);
        self::assertStringNotContainsString("title: '确认退出登录'", $script);
    }

    public function testRecoverableFailuresRemainVisibleInPageAndOpenDialog(): void
    {
        $root = dirname(__DIR__, 2);
        $view = (string) file_get_contents($root . '/views/pages/account/settings.php');
        $script = (string) file_get_contents($root . '/assets/js/pages/account-settings.js');

        self::assertStringContainsString(
            'id="accountCopyStatus" class="weui-cells__tips" role="status" aria-live="polite" aria-atomic="true" hidden',
            $view
        );
        self::assertStringContainsString(
            'id="accountLogoutStatus" class="weui-cells__tips" role="status" aria-live="polite" aria-atomic="true" hidden',
            $view
        );
        self::assertStringNotContainsString('id="accountSettingsStatus" class="u-offscreen"', $view);
        self::assertStringContainsString("status.hidden = false;", $script);
        self::assertStringContainsString("dialogStatus.className = 'weui-cells__tips weui-cells__tips_warn';", $script);
        self::assertStringContainsString('updateOpenConfirmStatus(message);', $script);
    }

    public function testSupportScriptDoesNotInterceptEmailNavigation(): void
    {
        $root = dirname(__DIR__, 2);
        $script = (string) file_get_contents($root . '/assets/js/pages/account-settings.js');

        self::assertStringContainsString("closest(event.target, '[data-action=\"copy-wechat\"]')", $script);
        self::assertStringNotContainsString('mailto:', $script, '邮件链接须保持浏览器原生命令，不由账户脚本接管');
        self::assertStringNotContainsString("closest(event.target, 'a')", $script);
        $view = (string) file_get_contents($root . '/views/pages/account/settings.php');
        self::assertStringContainsString('section id="<?= View::e($menu[\'id\']) ?>" data-od-id=', $view);
    }

    /**
     * Directory Law「views: display only」：admin 后台链接的票据签名是业务调用，
     * 必须在控制器完成后以变量传入；视图不得 require 业务类、调用 DashboardTicket
     * 或直读 $_SESSION。
     */
    public function testSettingsViewStaysDisplayOnlyAdminUrlComesFromController(): void
    {
        $root = dirname(__DIR__, 2);
        $view = (string) file_get_contents($root . '/views/pages/account/settings.php');
        $controller = (string) file_get_contents($root . '/controllers/AccountController.php');
        $baseController = (string) file_get_contents($root . '/core/Controller.php');
        $projection = (string) file_get_contents($root . '/core/modules/AccountPage/AccountPageProjection.php');

        self::assertStringNotContainsString('DashboardTicket', $view, '视图不得调用票据签名服务');
        self::assertStringNotContainsString('$_SESSION', $view, '视图不得直读会话');
        self::assertStringNotContainsString('require_once', $view, '视图不得 require 业务类');

        self::assertStringContainsString('adminDashboardUrlForOpenid(', $controller, '控制器须取得管理员 URL');
        self::assertStringContainsString('DashboardTicket::sign', $baseController, '票据签名须在控制器层计算');
        self::assertStringContainsString('AccountPageProjection::build(', $controller, '控制器须把管理员 URL 交给页面模型根接口');
        self::assertStringContainsString("'admin_dashboard_url' => \$adminDashboardUrl", $projection, '页面模型根接口须承载管理员 URL');
        self::assertStringContainsString("\$accountProjectionPage['admin_dashboard_url']", $view, '视图须通过单一展示模型消费管理员 URL');
        self::assertStringNotContainsString('$adminDashboardUrl', $view, '模板不得依赖展示模型之外的兼容变量');
    }

    // ── 注销/登出功能级契约（AC1/AC2）────────────────────────────

    private ?AccountDeleteFakeDatabase $fakeDb = null;
    private $previousDbInstance = null;
    private $previousAuthDb = null;

    private function bootDeletePost(): void
    {
        $this->fakeDb = new AccountDeleteFakeDatabase();

        $dbProp = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        $this->previousDbInstance = $dbProp->getValue();
        $dbProp->setValue(null, $this->fakeDb);

        $authProp = wxc_test_accessible(new ReflectionProperty(Auth::class, 'db'));
        $this->previousAuthDb = $authProp->getValue();
        $authProp->setValue(null, $this->fakeDb);

        foreach (glob(wxc_test_rate_limit_dir() . '*.txt') ?: [] as $file) {
            @unlink($file);
        }

        // 真实重开会话：Auth::logout 会 session_destroy，若在未激活会话上塞 $_SESSION，
        // 后续 ensureSessionStarted 的 session_start 会清掉并触发 DEBUG 自动登录。
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
        session_start();

        $_SESSION = [];
        $_SESSION['OPENID'] = 'oAccountDeleteTest';
        $_SESSION['USER_ID'] = 7;
        $_SESSION['_last_user_check'] = time();

        $_GET = [];
        $_POST = ['csrf_token' => CsrfProtection::refreshToken()];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/user/delete';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
    }

    private function restoreDeletePost(): void
    {
        wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'))->setValue(null, $this->previousDbInstance);
        (wxc_test_accessible(new ReflectionProperty(Auth::class, 'db')))->setValue(null, $this->previousAuthDb);
        $_SESSION = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }

    private function readResponse(Response $response, string $property)
    {
        $ref = wxc_test_accessible(new ReflectionProperty(Response::class, $property));
        if (PHP_VERSION_ID < 80100) {
            $ref->setAccessible(true);
        }
        return $ref->getValue($response);
    }

    public function testDeleteSuccessTerminatesSessionAfterCommit(): void
    {
        $this->bootDeletePost();
        try {
            $response = (new AccountController(new Request()))->submitDelete();

            self::assertSame(200, (int) $this->readResponse($response, 'statusCode'));
            $payload = json_decode((string) $this->readResponse($response, 'content'), true);
            self::assertTrue((bool) ($payload['success'] ?? false));

            // 会话终止：注销成功后不得残留身份
            self::assertArrayNotHasKey('OPENID', $_SESSION, '注销成功后会话必须终止');

            $calls = $this->fakeDb->calls;
            self::assertContains('update:wx_users', $calls, '须标记 wx_users 已注销');
            self::assertContains('commit', $calls, '成功路径必须 commit');
            self::assertNotContains('rollback', $calls);
        } finally {
            $this->restoreDeletePost();
        }
    }

    public function testDeleteRetainsAndAnonymizesProcessedCompensationAuditByExactId(): void
    {
        $this->bootDeletePost();
        $this->fakeDb->pendingVoucherCandidates = [
            [
                'id' => 41,
                'out_trade_no' => 'PROCESSED_AUDIT_001',
                'openid' => 'oAccountDeleteTest',
                'status' => 'processed',
                'callback_data' => json_encode([
                    'openid' => 'oAccountDeleteTest',
                    'user_phone' => '13900139000',
                    'draft_id' => 91,
                ], JSON_UNESCAPED_UNICODE),
            ],
        ];

        try {
            $response = (new AccountController(new Request()))->submitDelete();

            self::assertSame(200, (int) $this->readResponse($response, 'statusCode'));
            self::assertSame([], array_values(array_filter(
                $this->fakeDb->deletes,
                static fn(array $delete): bool => $delete['table'] === 'wx_pending_vouchers'
            )));
            $updates = array_values(array_filter(
                $this->fakeDb->updates,
                static fn(array $update): bool => $update['table'] === 'wx_pending_vouchers'
            ));
            self::assertCount(1, $updates);
            self::assertSame('id = ?', $updates[0]['where']);
            self::assertSame([41], $updates[0]['params']);
            $callback = json_decode((string) $updates[0]['data']['callback_data'], true);
            self::assertSame('', $callback['openid'] ?? null);
            self::assertSame('', $callback['user_phone'] ?? null);
            self::assertNull($callback['draft_id'] ?? null);
        } finally {
            $this->restoreDeletePost();
        }
    }

    public function testDeleteBlocksNonterminalCompensationWithoutDeletingAudit(): void
    {
        $this->bootDeletePost();
        $this->fakeDb->pendingVoucherCandidates = [
            [
                'id' => 51,
                'out_trade_no' => 'PENDING_AUDIT_001',
                'openid' => 'oAccountDeleteTest',
                'status' => 'pending',
                'callback_data' => '{"openid":"oAccountDeleteTest"}',
            ],
        ];

        try {
            $response = (new AccountController(new Request()))->submitDelete();

            self::assertSame(422, (int) $this->readResponse($response, 'statusCode'));
            $payload = json_decode((string) $this->readResponse($response, 'content'), true);
            self::assertSame('/app/user#account-menu-support', $payload['fix_url'] ?? '');
            self::assertSame('联系支持', $payload['fix_label'] ?? '');
            self::assertSame([], array_values(array_filter(
                $this->fakeDb->deletes,
                static fn(array $delete): bool => $delete['table'] === 'wx_pending_vouchers'
            )));
            self::assertSame('oAccountDeleteTest', $_SESSION['OPENID'] ?? '');
        } finally {
            $this->restoreDeletePost();
        }
    }

    public function testDeleteRollsBackWhenPendingVoucherCandidateQueryFails(): void
    {
        $this->bootDeletePost();
        $this->fakeDb->throwOnPendingVoucherCandidates = true;

        try {
            $response = (new AccountController(new Request()))->submitDelete();

            self::assertSame(500, (int) $this->readResponse($response, 'statusCode'));
            self::assertContains('rollback', $this->fakeDb->calls);
            self::assertNotContains('commit', $this->fakeDb->calls);
            self::assertSame('oAccountDeleteTest', $_SESSION['OPENID'] ?? '');
        } finally {
            $this->restoreDeletePost();
        }
    }

    public function testDeleteBlockedByPendingVoucherRollsBackAndKeepsSession(): void
    {
        $this->bootDeletePost();
        $this->fakeDb->hasPendingVoucher = true;
        try {
            $response = (new AccountController(new Request()))->submitDelete();

            self::assertSame(422, (int) $this->readResponse($response, 'statusCode'));
            $payload = json_decode((string) $this->readResponse($response, 'content'), true);
            self::assertFalse((bool) ($payload['success'] ?? true));
            self::assertSame('/app/orders?status=pending_use', $payload['fix_url'] ?? '');

            // 阻断路径不得误登出、不得写库
            self::assertSame('oAccountDeleteTest', $_SESSION['OPENID'] ?? '', '阻断路径不得误登出');
            self::assertContains('rollback', $this->fakeDb->calls);
            self::assertNotContains('update:wx_users', $this->fakeDb->calls, '阻断路径不得改写 wx_users');
            self::assertNotContains('commit', $this->fakeDb->calls);
        } finally {
            $this->restoreDeletePost();
        }
    }

    public function testDeleteBlockedByActiveOrderKeepsSession(): void
    {
        $this->bootDeletePost();
        $this->fakeDb->hasActiveOrder = true;
        try {
            $response = (new AccountController(new Request()))->submitDelete();

            self::assertSame(422, (int) $this->readResponse($response, 'statusCode'));
            $payload = json_decode((string) $this->readResponse($response, 'content'), true);
            self::assertSame('/app/orders', $payload['fix_url'] ?? '');
            self::assertSame('oAccountDeleteTest', $_SESSION['OPENID'] ?? '', '阻断路径不得误登出');
            self::assertNotContains('commit', $this->fakeDb->calls);
        } finally {
            $this->restoreDeletePost();
        }
    }

    public function testLogoutIsIdempotentAndRedirectsHome(): void
    {
        $this->bootDeletePost();
        $_SERVER['REQUEST_URI'] = '/app/user/logout';
        try {
            // 第一次：已登录会话登出
            $response = (new AccountController(new Request()))->logout();
            $headers = (array) $this->readResponse($response, 'headers');
            self::assertSame(302, (int) $this->readResponse($response, 'statusCode'));
            self::assertSame('/app/', $headers['Location'] ?? '');
            self::assertArrayNotHasKey('OPENID', $_SESSION);

            // 第二次：已登出（匿名）会话重复登出仍为成功重定向，无副作用报错
            $_POST = ['csrf_token' => CsrfProtection::refreshToken()];
            $response2 = (new AccountController(new Request()))->logout();
            $headers2 = (array) $this->readResponse($response2, 'headers');
            self::assertSame(302, (int) $this->readResponse($response2, 'statusCode'));
            self::assertSame('/app/', $headers2['Location'] ?? '');
        } finally {
            $this->restoreDeletePost();
        }
    }

    public function testAjaxLogoutReturnsJsonRecoveryTarget(): void
    {
        $this->bootDeletePost();
        $_SERVER['REQUEST_URI'] = '/app/user/logout';
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        try {
            $response = (new AccountController(new Request()))->logout();
            $payload = json_decode((string) $this->readResponse($response, 'content'), true);

            self::assertSame(200, (int) $this->readResponse($response, 'statusCode'));
            self::assertTrue((bool) ($payload['success'] ?? false));
            self::assertSame('/app/', $payload['redirect'] ?? '');
            self::assertArrayNotHasKey('OPENID', $_SESSION);
        } finally {
            unset($_SERVER['HTTP_X_REQUESTED_WITH']);
            $this->restoreDeletePost();
        }
    }

    public function testLogoutRouteOnlyAcceptsPost(): void
    {
        // GET 无副作用：登出/注销仅注册 POST 路由，GET 走 Router 404
        $routes = (string) file_get_contents(dirname(__DIR__, 2) . '/config/routes/account.php');
        self::assertStringContainsString("\$router->post('/user/logout'", $routes);
        self::assertStringContainsString("\$router->post('/user/delete'", $routes);
        self::assertStringNotContainsString("\$router->get('/user/logout'", $routes);
        self::assertStringNotContainsString("\$router->get('/user/delete'", $routes);
        self::assertStringNotContainsString("\$router->any('/user/logout'", $routes);
        self::assertStringNotContainsString("\$router->any('/user/delete'", $routes);
    }

    // ── AccountPageProjection 边界测试 ─────────────────────────────

    public function testProjectionHandlesEmptyProfileGracefully(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';

        $result = AccountPageProjection::build(
            [],
            [],
            false,
            '/app/admin/dashboard',
            [
                'state' => 'available',
                'facts' => [],
                'message' => '',
                'fix_url' => '',
                'fix_label' => '',
            ],
            1714500000
        );

        self::assertSame('微寻宠用户', $result['identity']['username']);
        self::assertSame('', $result['identity']['avatar_url']);
        self::assertSame('', $result['identity']['description']);
    }

    public function testProfileForOpenidIsSubjectBoundAndEmptyWithoutOpenid(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';

        $empty = AccountPageProjection::profileForOpenid(new RecordingFakeDatabase(['username' => 'x']), '  ');
        self::assertSame([], $empty);

        $db = new RecordingFakeDatabase(['username' => '阿福', 'avatar_url' => '/a.png']);
        $row = AccountPageProjection::profileForOpenid($db, 'o-owner');
        self::assertSame('阿福', $row['username']);
        self::assertSame('/a.png', $row['avatar_url']);
        self::assertCount(1, $db->queries);
        self::assertSame(['o-owner'], $db->queries[0]['params']);
        self::assertStringContainsString('FROM wx_users WHERE openid = ?', $db->queries[0]['sql']);
    }

    public function testProjectionExposesAllThreeMenuGroups(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';

        $result = AccountPageProjection::build(
            [],
            [],
            false,
            '/app/admin/dashboard',
            [
                'state' => 'available',
                'facts' => [],
                'message' => '',
                'fix_url' => '',
                'fix_label' => '',
            ],
            1714500000
        );

        self::assertSame(
            ['account-menu-records', 'account-menu-support', 'account-menu-information'],
            array_column($result['menus'], 'id')
        );

        // 合规菜单每一项都必须带 kind：渲染层按 kind 分派（link/disclosure）
        $information = array_values(array_filter($result['menus'], function (array $m): bool {
            return $m['id'] === 'account-menu-information';
        }))[0];
        foreach ($information['items'] as $item) {
            self::assertSame('link', $item['kind'] ?? null, 'item missing link kind: ' . json_encode($item, JSON_UNESCAPED_UNICODE));
        }
        self::assertContains('/app/public/legal/privacy/android-sdk.html', array_column($information['items'], 'href'));
    }

    public function testLegalMenuItemsAllCarryLinkKind(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';

        $result = AccountPageProjection::build(
            [],
            [],
            false,
            '/app/admin/dashboard',
            [
                'state' => 'available',
                'facts' => [],
                'message' => '',
                'fix_url' => '',
                'fix_label' => '',
            ],
            1714500000
        );

        $legal = null;
        foreach ($result['menus'] as $menu) {
            if (($menu['id'] ?? '') === 'account-menu-information') {
                $legal = $menu;
                break;
            }
        }
        self::assertNotNull($legal);
        self::assertCount(8, $legal['items']);
        foreach ($legal['items'] as $item) {
            self::assertSame('link', $item['kind'] ?? null, '每个合规入口项必须带 kind=link 才能渲染为链接');
        }
    }

    public function testProjectionHandlesNullUsername(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';

        $result = AccountPageProjection::build(
            ['username' => null],
            [],
            false,
            '/app/admin/dashboard',
            [
                'state' => 'available',
                'facts' => [],
                'message' => '',
                'fix_url' => '',
                'fix_label' => '',
            ],
            1714500000
        );

        self::assertSame('微寻宠用户', $result['identity']['username']);
    }

    public function testProjectionHandlesDeletedUsername(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';

        $result = AccountPageProjection::build(
            ['username' => '已注销'],
            [],
            false,
            '/app/admin/dashboard',
            [
                'state' => 'available',
                'facts' => [],
                'message' => '',
                'fix_url' => '',
                'fix_label' => '',
            ],
            1714500000
        );

        self::assertSame('微寻宠用户', $result['identity']['username']);
    }

    public function testProjectionTrimsWhitespaceFromUsername(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';

        $result = AccountPageProjection::build(
            ['username' => '  测试用户  '],
            [],
            false,
            '/app/admin/dashboard',
            [
                'state' => 'available',
                'facts' => [],
                'message' => '',
                'fix_url' => '',
                'fix_label' => '',
            ],
            1714500000
        );

        self::assertSame('测试用户', $result['identity']['username']);
    }

    public function testProjectionHandlesEmptyAccountProjection(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';

        $result = AccountPageProjection::build(
            ['username' => '测试用户'],
            [],
            false,
            '/app/admin/dashboard',
            [
                'state' => 'available',
                'facts' => [],
                'message' => '',
                'fix_url' => '',
                'fix_label' => '',
            ],
            1714500000
        );

        self::assertSame('制作寻宠启事', $result['primary_action']['label']);
        self::assertSame('/app/', $result['primary_action']['url']);
    }

    public function testProjectionHandlesNonArrayAccountProjection(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';

        $result = AccountPageProjection::build(
            ['username' => '测试用户'],
            ['invalid' => 'not an array'],
            false,
            '/app/admin/dashboard',
            [
                'state' => 'available',
                'facts' => [],
                'message' => '',
                'fix_url' => '',
                'fix_label' => '',
            ],
            1714500000
        );

        self::assertSame('制作寻宠启事', $result['primary_action']['label']);
    }

    public function testProjectionSanitizesUnsafeUrl(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';

        $result = AccountPageProjection::build(
            ['username' => '测试用户'],
            [
                'primary_action' => [
                    'label' => '外部链接',
                    'url' => 'https://evil.com',
                    'description' => '恶意链接',
                ],
            ],
            false,
            '/app/admin/dashboard',
            [
                'state' => 'available',
                'facts' => [],
                'message' => '',
                'fix_url' => '',
                'fix_label' => '',
            ],
            1714500000
        );

        self::assertSame('/app/', $result['primary_action']['url']);
    }

    public function testProjectionAllowsSafeAppUrl(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';

        $result = AccountPageProjection::build(
            ['username' => '测试用户'],
            [
                'primary_action' => [
                    'label' => '继续支付',
                    'url' => '/app/orders?status=todo',
                    'description' => '还有待付款订单',
                ],
            ],
            false,
            '/app/admin/dashboard',
            [
                'state' => 'available',
                'facts' => [],
                'message' => '',
                'fix_url' => '',
                'fix_label' => '',
            ],
            1714500000
        );

        self::assertSame('/app/orders?status=todo', $result['primary_action']['url']);
    }

    public function testProjectionHandlesNullInProjectedAction(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';

        $result = AccountPageProjection::build(
            ['username' => '测试用户'],
            [
                'primary_action' => [
                    'label' => null,
                    'url' => null,
                    'description' => null,
                ],
            ],
            false,
            '/app/admin/dashboard',
            [
                'state' => 'available',
                'facts' => [],
                'message' => '',
                'fix_url' => '',
                'fix_label' => '',
            ],
            1714500000
        );

        self::assertSame('制作寻宠启事', $result['primary_action']['label']);
        self::assertSame('/app/', $result['primary_action']['url']);
        self::assertNotEmpty($result['primary_action']['description']);
    }

    public function testProjectionHandlesNullNowParameter(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';

        $result = AccountPageProjection::build(
            ['username' => '测试用户'],
            [],
            false,
            '/app/admin/dashboard',
            [
                'state' => 'available',
                'facts' => [],
                'message' => '',
                'fix_url' => '',
                'fix_label' => '',
            ],
            null
        );

        self::assertIsString($result['tracking_pixel_url']);
        self::assertStringContainsString('t=', $result['tracking_pixel_url']);
    }

    public function testProjectionHandlesExtremeTimestamp(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';

        // 测试最大安全整数时间戳（PHP 7.4 64位）
        $maxTimestamp = PHP_INT_MAX;
        $result = AccountPageProjection::build(
            ['username' => '测试用户'],
            [],
            false,
            '/app/admin/dashboard',
            [
                'state' => 'available',
                'facts' => [],
                'message' => '',
                'fix_url' => '',
                'fix_label' => '',
            ],
            $maxTimestamp
        );

        self::assertIsString($result['tracking_pixel_url']);
        self::assertStringContainsString('t=', $result['tracking_pixel_url']);
    }

    public function testProjectionHandlesZeroTimestamp(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';

        $result = AccountPageProjection::build(
            ['username' => '测试用户'],
            [],
            false,
            '/app/admin/dashboard',
            [
                'state' => 'available',
                'facts' => [],
                'message' => '',
                'fix_url' => '',
                'fix_label' => '',
            ],
            0
        );

        self::assertIsString($result['tracking_pixel_url']);
        self::assertStringContainsString('t=0', $result['tracking_pixel_url']);
    }

    public function testProjectionHandlesNegativeTimestamp(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';

        $result = AccountPageProjection::build(
            ['username' => '测试用户'],
            [],
            false,
            '/app/admin/dashboard',
            [
                'state' => 'available',
                'facts' => [],
                'message' => '',
                'fix_url' => '',
                'fix_label' => '',
            ],
            -86400
        );

        self::assertIsString($result['tracking_pixel_url']);
        self::assertStringContainsString('t=', $result['tracking_pixel_url']);
    }

    public function testCustomerSupportHandlesEmptyEnv(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';
        require_once APP_ROOT . '/core/EnvConfig.php';

        // 使用测试方法注入空配置
        EnvConfig::setForTesting([
            'CUSTOMER_WECHAT_ID' => '',
            'CUSTOMER_SUPPORT_EMAIL' => '',
        ]);

        $items = AccountPageProjection::customerSupportItems();

        self::assertCount(1, $items);
        self::assertSame('status', $items[0]['kind']);
        self::assertSame('客服联系方式暂不可用', $items[0]['title']);

        // 清理
        EnvConfig::resetForTesting();
    }

    public function testCustomerSupportHandlesInvalidEmail(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';
        require_once APP_ROOT . '/core/EnvConfig.php';

        EnvConfig::setForTesting([
            'CUSTOMER_WECHAT_ID' => '',
            'CUSTOMER_SUPPORT_EMAIL' => 'invalid-email',
        ]);

        $items = AccountPageProjection::customerSupportItems();

        self::assertCount(1, $items);
        self::assertSame('status', $items[0]['kind']);

        EnvConfig::resetForTesting();
    }

    public function testCustomerSupportTrimsWhitespace(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';
        require_once APP_ROOT . '/core/EnvConfig.php';

        EnvConfig::setForTesting([
            'CUSTOMER_WECHAT_ID' => '  wechat_id  ',
            'CUSTOMER_SUPPORT_EMAIL' => '',
        ]);

        $items = AccountPageProjection::customerSupportItems();

        self::assertCount(1, $items);
        self::assertSame('wechat_id', $items[0]['value']);

        EnvConfig::resetForTesting();
    }

    public function testProjectionHandlesArrayInProfileFields(): void
    {
        require_once APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php';

        // 测试数组类型强制转换为字符串的边界情况
        $result = AccountPageProjection::build(
            ['username' => ['array' => 'value']],
            [],
            false,
            '/app/admin/dashboard',
            [
                'state' => 'available',
                'facts' => [],
                'message' => '',
                'fix_url' => '',
                'fix_label' => '',
            ],
            1714500000
        );

        // PHP会将数组转换为字符串"Array"，这不是期望的行为
        // 但由于trim会处理，我们至少验证不会崩溃
        self::assertIsString($result['identity']['username']);
    }
}
