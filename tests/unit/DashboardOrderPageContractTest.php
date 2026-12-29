<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/AdminCollection/AdminCollectionWorkbench.php';
require_once APP_ROOT . '/tests/unit/support/AdminCollectionWorkbenchFakeDatabase.php';

/**
 * Admin 订单页契约（MVP · 2026-05-11 重写）
 *
 * 守护：
 *   · OrderController::index 的默认过滤仅展示 keyword + status；时间/金额/渠道/主体由 collection workbench 渐进披露
 *   · 直接退款语义：alipay → refunded / wechat → refunding，且写 wx_refund_requests 死信行
 *   · view 不再有排序表头、旧 binding select、补发短信按钮
 *   · modal 防误触/防双提交契约保留
 *   · 空状态有「查看全部订单」回退路径
 */
final class DashboardOrderPageContractTest extends TestCase
{
    private const CONTROLLER = APP_ROOT . '/admin/controllers/OrderController.php';
    private const ROUTES     = APP_ROOT . '/admin/config/routes.php';
    private const VIEW       = APP_ROOT . '/admin/views/orders/index.php';

    public function testIndexActionReadsKeywordAndStatus(): void
    {
        $controller = (string) file_get_contents(self::CONTROLLER);
        self::assertStringContainsString('$workbench->orders($_GET, 20)', $controller);

        $db = new AdminCollectionWorkbenchFakeDatabase([], 0);
        $collection = (new AdminCollectionWorkbench($db))->orders(['keyword' => 'VX-7', 'status' => 'pending'], 20);
        self::assertSame('VX-7', $collection['filter']['keyword']);
        self::assertSame('pending', $collection['filter']['status']);
        self::assertSame(['%VX-7%', '%VX-7%', '%VX-7%', 'pending'], $db->reads[0]['params']);
    }

    public function testRemovedLegacyFiltersAreNotReintroduced(): void
    {
        $src = (string) file_get_contents(self::CONTROLLER);
        $view = (string) file_get_contents(self::VIEW);

        self::assertStringNotContainsString("\$_GET['binding']", $src);
        self::assertStringNotContainsString('SORTABLE_COLUMNS', $src);
        self::assertStringNotContainsString('name="binding"', $view);
        self::assertStringContainsString('name="channel"', $view);
        self::assertStringContainsString('AdminCollectionWorkbench', $src);
        self::assertStringNotContainsString('orders-sort-toolbar', $view);
        self::assertSame(1, substr_count($view, '>应用筛选</button>'));
        self::assertStringContainsString('>应用更多筛选</button>', $view);
    }

    public function testResendDay0SmsIsRemoved(): void
    {
        $src = (string) file_get_contents(self::CONTROLLER);
        $view = (string) file_get_contents(self::VIEW);
        $routes = require self::ROUTES;

        // 公开 method 不能还在（允许 docblock 改变记录引用名字）
        self::assertDoesNotMatchRegularExpression('/public\s+function\s+resendDay0Sms\s*\(/', $src);
        self::assertStringNotContainsString('VoucherService::triggerDay0Sms', $src);
        self::assertStringNotContainsString('data-modal="resend_day0_sms"', $view);

        foreach ($routes['ajax'] ?? [] as $r) {
            self::assertNotSame('resend_day0_sms', $r['action_query'] ?? null);
        }
    }

    public function testRouteTableRegistersRefundAndVerifyAjax(): void
    {
        $routes = require self::ROUTES;
        $ajax = $routes['ajax'] ?? [];

        $names = array_map(fn($r) => ($r['page'] ?? '') . ':' . ($r['action_query'] ?? ''), $ajax);
        self::assertContains('orders:refund', $names);
        self::assertContains('orders:verify', $names);
    }

    /**
     * refund()/verify() 二级密码守卫拒绝时必须直接 return，不得触碰
     * 后续任何业务逻辑。`!` 取反会让守卫形同虚设（变异测试补缺）。
     */
    public function testRefundAndVerifyReturnEarlyWhenSecurePostRejected(): void
    {
        $script = str_replace('__APP_ROOT__', var_export(APP_ROOT, true), <<<'PHP'
define('APP_ROOT', __APP_ROOT__);
define('TEST_ENV', true);
require APP_ROOT . '/tests/bootstrap.php';
require APP_ROOT . '/admin/controllers/OrderController.php';
final class GuardRejectOrderProbe extends AdminOrderController {
    public int $jsonCalls = 0;
    protected function validateSecurePost(string $passwordField = 'sec_password'): bool { return false; }
    protected function adminUsername(): string { return 'guard_reject_probe'; }
    protected function json(array $data, int $statusCode = 200): void { $this->jsonCalls++; }
}
$_POST = [];
$controller = (new ReflectionClass(GuardRejectOrderProbe::class))->newInstanceWithoutConstructor();
$controller->refund();
$controller->verify();
echo json_encode(['calls' => $controller->jsonCalls], JSON_UNESCAPED_UNICODE);
PHP
        );
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $exitCode);

        self::assertSame(0, $exitCode, implode(PHP_EOL, $output));
        $decoded = json_decode(implode(PHP_EOL, $output), true);
        self::assertSame(0, $decoded['calls'] ?? -1, '守卫拒绝后 refund/verify 不得产生任何响应输出');
    }

    /**
     * 守卫接受时 refund/verify 必须继续执行到参数校验：
     * `!` 反转去掉后合法请求会被静默 return（变异测试补缺）。
     */
    public function testRefundAndVerifyProceedWhenSecurePostAccepted(): void
    {
        $script = str_replace('__APP_ROOT__', var_export(APP_ROOT, true), <<<'PHP'
define('APP_ROOT', __APP_ROOT__);
define('TEST_ENV', true);
require APP_ROOT . '/tests/bootstrap.php';
require APP_ROOT . '/admin/controllers/OrderController.php';
final class GuardAcceptOrderProbe extends AdminOrderController {
    public int $jsonCalls = 0;
    public array $messages = [];
    protected function validateSecurePost(string $passwordField = 'sec_password'): bool { return true; }
    protected function adminUsername(): string { return 'guard_accept_probe'; }
    protected function json(array $data, int $statusCode = 200): void { $this->jsonCalls++; $this->messages[] = $data['message'] ?? ''; }
}
$_POST = [];
$controller = (new ReflectionClass(GuardAcceptOrderProbe::class))->newInstanceWithoutConstructor();
$controller->refund();
$controller->verify();
echo json_encode(['calls' => $controller->jsonCalls, 'messages' => $controller->messages], JSON_UNESCAPED_UNICODE);
PHP
        );
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $exitCode);

        self::assertSame(0, $exitCode, implode(PHP_EOL, $output));
        $decoded = json_decode(implode(PHP_EOL, $output), true);
        self::assertSame(2, $decoded['calls'] ?? -1, '守卫通过后 refund/verify 必须落到参数校验而非静默返回');
        self::assertStringContainsString('缺少订单编号', (string) ($decoded['messages'][0] ?? ''));
        self::assertStringContainsString('缺少订单编号', (string) ($decoded['messages'][1] ?? ''));
    }

    public function testViewRendersStatusFilter(): void
    {
        $view = (string) file_get_contents(self::VIEW);
        self::assertStringContainsString('name="status"', $view);
        self::assertStringContainsString('name="keyword"', $view);
        self::assertStringContainsString("\$collection['rows']", $view);
        self::assertStringContainsString('$actionButtons($row)', $view);
    }

    public function testPendingOrderMakesVerifyPrimaryAndRefundDangerousSecondary(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([[
            'id' => 7,
            'voucher_code' => 'VX-7',
            'price' => '12.50',
            'status' => 'pending',
            'user_phone' => '13812345678',
            'user_openid' => 'openid-7',
            'plan_type' => 'standard',
            'payment_channel' => 'wechat',
            'purchase_time' => '2026-07-21 10:00:00',
        ]], 1);
        $row = (new AdminCollectionWorkbench($db))->orders([], 20)['rows'][0];
        $view = (string) file_get_contents(self::VIEW);
        $css = (string) file_get_contents(APP_ROOT . '/assets/css/common.css');

        self::assertSame(['verify', 'refund'], array_column($row['actions'], 'key'));
        self::assertSame(['primary', 'danger-secondary'], array_column($row['actions'], 'tone'));
        self::assertStringContainsString("' admin-btn--danger-secondary weui-btn_default'", $view);
        self::assertStringNotContainsString('weui-btn_warn', $view);
        self::assertStringContainsString('.admin-btn--danger-secondary.weui-btn', $css);
    }

    public function testOrderActionModalPreventsMisTapAndDuplicateSubmit(): void
    {
        $view = (string) file_get_contents(self::VIEW);
        $js = (string) file_get_contents(APP_ROOT . '/admin/assets/js/pages/orders.js');

        self::assertStringContainsString('aria-describedby="orderConsequence orderActionError orderActionReceipt"', $view);
        self::assertStringContainsString('previousFocus', $js);
        self::assertStringContainsString("e.key === 'Escape'", $js);
        self::assertStringContainsString('let actionSubmitting = false', $js);
        self::assertStringContainsString('let fundsOutcomeLocked = false', $js);
        self::assertStringContainsString("if (actionSubmitting || (type === 'refund' && fundsOutcomeLocked)) return", $js);
        self::assertStringContainsString('if (!fundsOutcomeLocked) submitBtn.disabled = false', $js);
        self::assertStringContainsString('submitBtn.disabled = false', $js);
        self::assertStringContainsString("submitBtn.textContent = '处理中...'", $js);
        self::assertStringContainsString("confirmMap: { refund: '确认直接退款', verify: '确认手动核验' }", $js);
        self::assertStringContainsString("classList.toggle('weui-btn_warn', isRefund)", $js);
        self::assertStringContainsString("classList.toggle('weui-btn_primary', !isRefund)", $js);
    }

    public function testOrderActionPreservesForbiddenJsonErrorMessage(): void
    {
        $js = (string) file_get_contents(APP_ROOT . '/admin/assets/js/pages/orders.js');

        self::assertStringContainsString('AdminSecureActions', $js);
        $secure = (string) file_get_contents(APP_ROOT . '/admin/assets/js/secure-actions.js');
        self::assertStringContainsString('parseJsonOrFallback', $secure);
        self::assertStringContainsString('shouldRefreshAuth', $secure);
        self::assertStringNotContainsString('resp.status === 401 || resp.status === 403', $js);
    }

    /**
     * 搜索关键字 LIKE 通配符转义（G21 整改 2026-07-03，验收 2）。
     *
     * keyword 原样拼进 %…% 时，用户输入的 % / _ 会被 MySQL 当模式元字符：
     * 搜「100%」等于搜「100」前缀任意串，结果摘要计数与关键字语义对不上。
     * 必须先转义 \ % _ 再包裹通配符。
     */
    public function testKeywordSearchEscapesLikeWildcards(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([], 0);
        (new AdminCollectionWorkbench($db))->orders(['keyword' => '100%_cat'], 20);

        self::assertSame(
            ['%100\\%\\_cat%', '%100\\%\\_cat%', '%100\\%\\_cat%'],
            $db->reads[0]['params'],
            'keyword 进 LIKE 前必须转义 \\ % _ 三个模式元字符'
        );
    }

    /**
     * 分页组件边界行为（G21 整改 2026-07-03，验收 2）。
     * pagination.php 是纯模板，直接 include 渲染断言首/末页禁用、
     * 单页不渲染、越界页码钳制、总数展示。
     */
    public function testPaginationComponentClampsAndDisablesEdges(): void
    {
        // 首页：上一页禁用，下一页指向 p=2
        $html = $this->renderPagination(['currentPage' => 1, 'totalPages' => 3, 'totalRecords' => 25]);
        self::assertMatchesRegularExpression('/<button[^>]*disabled[^>]*aria-disabled="true"[^>]*>上一页<\/button>/', $html, '首页上一页须为原生禁用按钮');
        self::assertStringContainsString('href="?p=2">下一页', $html, '首页下一页须指向第 2 页');
        self::assertStringContainsString('共 25 条，第 1 / 3 页', $html);

        // 末页：下一页禁用，上一页指向 p=2
        $html = $this->renderPagination(['currentPage' => 3, 'totalPages' => 3]);
        self::assertMatchesRegularExpression('/<button[^>]*disabled[^>]*aria-disabled="true"[^>]*>下一页<\/button>/', $html, '末页下一页须为原生禁用按钮');
        self::assertStringContainsString('href="?p=2">上一页', $html, '末页上一页须指向第 2 页');

        // 单页 / 空结果：组件整体不渲染
        self::assertSame('', $this->renderPagination(['currentPage' => 1, 'totalPages' => 1]), '单页不得渲染分页');
        self::assertSame('', $this->renderPagination(['currentPage' => 1, 'totalPages' => 0]), '空结果不得渲染分页');

        // 越界页码钳制到合法区间
        $html = $this->renderPagination(['currentPage' => 99, 'totalPages' => 3]);
        self::assertStringContainsString('第 3 / 3 页', $html, '越界页码须钳制到末页');
        $html = $this->renderPagination(['currentPage' => -5, 'totalPages' => 3]);
        self::assertStringContainsString('第 1 / 3 页', $html, '负页码须钳制到首页');
    }

    /** @param array<string,mixed> $vars */
    private function renderPagination(array $vars): string
    {
        $pagination = [
            'page' => $vars['currentPage'] ?? 1,
            'total_pages' => $vars['totalPages'] ?? 1,
            'base_url' => '?p=',
        ];
        if (array_key_exists('totalRecords', $vars)) {
            $pagination['total'] = $vars['totalRecords'];
        }
        ob_start();
        include APP_ROOT . '/admin/views/components/pagination.php';
        return trim((string) ob_get_clean());
    }

    public function testTerminalOrderActionsRemoveBothPresentationAdapters(): void
    {
        $view = (string) file_get_contents(self::VIEW);
        $js = (string) file_get_contents(APP_ROOT . '/admin/assets/js/pages/orders.js');

        self::assertSame(1, substr_count($view, 'data-order-id="<?= (int) $row[\'row\'][\'id\'] ?>"'));
        self::assertStringContainsString('function removeOrderPresentations(orderId)', $js);
        self::assertStringContainsString("document.querySelectorAll('.admin-list .decision-inspector[data-order-id]')", $js);
        self::assertStringContainsString("String(record.dataset.orderId || '') === String(orderId)", $js);
        self::assertStringContainsString("? 'advance-next'", $js);
        self::assertStringNotContainsString("? 'remove-from-queue'", $js);
    }

    public function testOrderMobileAdapterUsesNativeFormPreview(): void
    {
        $view = (string) file_get_contents(self::VIEW);

        self::assertStringContainsString('class="admin-list__item weui-form-preview decision-inspector"', $view);
        self::assertStringContainsString('weui-form-preview__hd', $view);
        self::assertStringContainsString('weui-form-preview__bd', $view);
        self::assertStringContainsString('weui-form-preview__ft', $view);
    }

    public function testOrderFilterUsesCompleteWeuiCells(): void
    {
        $view = (string) file_get_contents(self::VIEW);

        self::assertStringContainsString('class="admin-field weui-cell weui-cell_select"', $view);
        self::assertStringContainsString('<div class="weui-cell__hd">', $view);
        self::assertStringContainsString('<div class="weui-cell__bd">', $view);
        self::assertStringNotContainsString("weui-cell_select<?= \$filterErrors !== [] ? ' weui-cell_warn' : '' ?>", $view);
        self::assertStringNotContainsString("weui-cell<?= \$filterErrors !== [] ? ' weui-cell_warn' : '' ?>", $view);
    }

    public function testEmptyOrderStateOffersClearNextStep(): void
    {
        $view = (string) file_get_contents(self::VIEW);

        // 2026-06-10：admin.css 退役，空状态使用 admin-* + WeUI 按钮。
        self::assertStringContainsString('查看全部订单', $view);
        self::assertStringContainsString("\$filter['links']['clear']", $view);
        self::assertStringContainsString('class="admin-btn admin-btn--primary weui-btn weui-btn_primary"', $view);
        self::assertStringNotContainsString('orders-empty__actions', $view,
            'view 不应保留 .orders-empty__actions 私有 class');
        self::assertStringNotContainsString('pure-button', $view, 'view 不应保留 pure-button 类');
    }
}
