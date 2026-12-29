<?php
/** Moments Studio nginx 直入薄入口：解析、鉴权、查询、调度 service + view。 */
// 会话名与 Cookie 参数必须与前台入口（index.php → config/*）一致（H-06）：
// 裸 session_start() 会落到默认 PHPSESSID，读不到 WEIXUNCHONG_SESSION 里的
// OPENID，已登录用户被无限弹回 /app/login（login 又立即 302 回来，死循环）。
$wxcAppConfig = require __DIR__ . '/../../config/app.php';
$wxcSessionConfig = require __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../core/SessionBootstrap.php';
require_once __DIR__ . '/../../core/modules/HttpSecurityHeaders/SecurityHeaders.php';

SessionBootstrap::start($wxcAppConfig, $wxcSessionConfig);

SecurityHeaders::send();

if (is_file(__DIR__ . '/../../vendor/autoload.php')) {
    require_once __DIR__ . '/../../vendor/autoload.php';
}

require_once __DIR__ . '/../../core/EnvConfig.php';
require_once __DIR__ . '/../../core/modules/Authentication/Auth.php';
require_once __DIR__ . '/../../core/Database.php';
require_once __DIR__ . '/../../core/modules/Logging/Logger.php';
// show.php / error/404.php 模板依赖 View::e / View::trustedHtml（nginx 直入无前台 autoloader）。
require_once __DIR__ . '/../../core/View.php';
require_once __DIR__ . '/../../core/modules/InputSafety/InputFilter.php';
require_once __DIR__ . '/../../core/modules/MomentsStudio/MomentsStudioService.php';

/**
 * 从 URL 解析订单号（兼容 ?order_number=xxx 和 /wxpreview/xxx）
 */
function wxc_preview_resolve_order_number(): string
{
    $queryValue = isset($_GET['order_number']) ? trim((string) $_GET['order_number']) : '';
    if ($queryValue !== '' && InputFilter::validateOrderNumber($queryValue)) {
        return $queryValue;
    }
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    if (preg_match('~^/wxpreview/([^/?#]+)~', $uri, $matches)) {
        $candidate = $matches[1];
        return InputFilter::validateOrderNumber($candidate) ? $candidate : '';
    }
    return '';
}

/**
 * 渲染错误页并退出
 */
function wxc_preview_render_error(string $title, string $desc, int $status = 400): void
{
    http_response_code($status);
    $retryable = $status >= 500;
    extract([
        'title' => $title,
        'desc' => $desc,
        'errorCode' => (string) $status,
        'trackPage' => 'wxpreview-error',
        'showOrderAction' => false,
        'note' => $retryable ? '服务恢复后可重试当前预览。' : '请检查订单号或返回首页。',
        'primaryActionUrl' => $retryable ? (string) ($_SERVER['REQUEST_URI'] ?? '/wxpreview') : '/app/',
        'primaryActionLabel' => $retryable ? '重试预览' : '返回首页',
        'secondaryActionUrl' => $retryable ? '/app/' : '',
        'secondaryActionLabel' => '返回首页',
    ]);
    require __DIR__ . '/../../views/error/404.php';
    exit;
}

// 1. 解析订单号
$orderNumber = wxc_preview_resolve_order_number();
if ($orderNumber === '') {
    wxc_preview_render_error('参数错误', '未识别到有效的订单号。', 400);
}

// 2. 登录检查（未登录跳微信授权；DEBUG_AUTO_LOGIN 与前台 Auth SSOT 同源）
$currentOpenid = Auth::getCurrentOpenId();
if ($currentOpenid === null || $currentOpenid === '') {
    $returnPath = (string) ($_SERVER['REQUEST_URI'] ?? '/wxpreview');
    header('Location: /app/login?return=' . rawurlencode($returnPath));
    exit;
}
$currentOpenid = (string) $currentOpenid;

// 3. 加载当前用户订单数据；openid 必须参与查询，不能先按订单号取数再做越权判断。
try {
    $row = MomentsStudioService::paidUsingOrderForOwner(Database::getInstance(), $orderNumber, $currentOpenid);
} catch (Throwable $e) {
    Logger::channel('default')->error('[wxpreview] order lookup failed: ' . $e->getMessage());
    wxc_preview_render_error('预览暂时不可用', '订单预览暂时没有加载成功，请稍后重试。', 503);
}
if (!$row) {
    wxc_preview_render_error('未找到订单', '当前订单不存在，或已经无法访问。', 404);
}

// 4. 渲染上下文 + 输出 view
try {
    $context = MomentsStudioService::renderContext($row, 'final');
} catch (Throwable $e) {
    Logger::channel('default')->error('[wxpreview] render context failed: ' . $e->getMessage());
    wxc_preview_render_error('预览暂时不可用', '预览内容暂时没有生成成功，请稍后重试。', 503);
}
extract($context, EXTR_SKIP); // adContent / imageUrl / isPreview
require __DIR__ . '/../../views/pages/wxpreview/show.php';
