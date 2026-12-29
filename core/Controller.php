<?php
/**
 * 控制器基类
 */

abstract class Controller
{
    protected Request $request;

    public function __construct(Request $request)
    {
        $this->request = $request;
        $this->init();
    }

    protected function init(): void
    {
        View::share('isWechat', EnvDetector::isWechat());
        View::share('env', EnvDetector::detect());
    }

    protected function adminDashboardUrlForOpenid(string $openid): string
    {
        if ($openid === '' || Auth::getAdminRoleForOpenId($openid) !== 'admin') {
            return '';
        }
        require_once __DIR__ . '/modules/AdminTicket/DashboardTicket.php';
        $ticketQuery = DashboardTicket::sign($openid);
        return '/app/admin/index.php' . ($ticketQuery !== '' ? '?' . $ticketQuery : '');
    }

    protected function view(string $view, array $data = []): Response
    {
        if (!array_key_exists('noindex', $data) && $this->shouldNoindex()) {
            $data['noindex'] = true;
        }
        $html = View::render($view, $data);
        return (new Response())->html($html);
    }

    /**
     * 渲染独立完整 HTML 的视图（不经 layouts/base 包裹）。
     * 用于错误页（views/error/403.php 等本身已是完整 <html> 文档），
     * 避免被 layout 二次包裹后产生重复 CSS / 嵌套 <html>。
     */
    protected function viewBare(string $view, array $data = []): Response
    {
        $html = View::renderPartial($view, $data);
        return (new Response())->html($html);
    }

    /**
     * 基于当前请求路径判断是否应给视图注入 noindex meta。
     * 覆盖：用户态数据页、结果页、账户中心、支付相关。
     * 对照 robots.txt 的 Disallow 清单作 HTML 层防御。
     */
    private function shouldNoindex(): bool
    {
        $uri = $this->request->uri();
        // 去掉 /app 前缀
        if (strpos($uri, '/app') === 0) {
            $uri = substr($uri, 4) ?: '/';
        }
        static $prefixes = [
            '/auth',
            '/order',
            '/orders',
            '/aftersales',
            '/user',
            '/voucher',
            '/payment',
            '/buy/success',
        ];
        foreach ($prefixes as $p) {
            if ($uri === $p || strpos($uri, $p . '/') === 0 || strpos($uri, $p . '?') === 0) {
                return true;
            }
        }
        return false;
    }

    protected function json(array $data, int $status = 200): Response
    {
        return (new Response())->json($data, $status);
    }

    protected function success(array $data = [], string $message = 'success'): Response
    {
        return Response::success($data, $message);
    }

    protected function error(string $message, int $code = 400): Response
    {
        return Response::error($message, $code);
    }

    protected function wantsJsonResponse(): bool
    {
        if ($this->request->isAjax()) {
            return true;
        }
        $accept = strtolower((string) $this->request->header('Accept', ''));
        return strpos($accept, 'application/json') !== false;
    }

    /**
     * 渲染页面级 HTML 错误页（views/error/{403,404,500}.php），用于浏览器 GET 请求的
     * 错误 / 越权 / 资源不可用场景。区别于 error()（JSON，供 ajax/API）：避免用户在
     * 地址栏直接看到原始 JSON。未知 code 回退 403 模板；title/desc/message 为空则用模板默认。
     */
    protected function errorPage(int $code = 403, string $title = '', string $desc = '', string $message = ''): Response
    {
        $template = in_array($code, [403, 404, 500], true) ? $code : 403;
        $data = [];
        if ($title !== '') {
            $data['title'] = $title;
        }
        if ($desc !== '') {
            $data['desc'] = $desc;
        }
        if ($message !== '') {
            $data['message'] = $message;
        }
        return (new Response())->html(View::renderPartial('error/' . $template, $data), $code);
    }

    protected function redirect(string $url, int $status = 302): Response
    {
        return (new Response())->redirect($url, $status);
    }

    protected function getOpenId(): ?string
    {
        $config = EnvConfig::all();
        $appConfig = ConfigLoader::load('app');
        if (empty($config['DEBUG_MODE']) && !EnvDetector::isWechat() && !$this->allowsNonWechatSession($appConfig)) {
            return null;
        }

        require_once APP_ROOT . '/core/modules/Authentication/Auth.php';
        try {
            return Auth::getCurrentOpenId();
        } catch (Exception $e) {
            Logger::channel('default')->error("[Controller] getOpenId 失败 - Exception: {$e->getMessage()} in {$e->getFile()}:{$e->getLine()}");
            return null;
        }
    }

    private function allowsNonWechatSession(array $appConfig): bool
    {
        $uri = $this->request->uri();
        if (strpos($uri, '/app') === 0) {
            $uri = substr($uri, 4) ?: '/';
        }

        $paths = $appConfig['temporary_non_wechat_session_paths'] ?? [];
        if (!is_array($paths)) {
            return false;
        }

        foreach ($paths as $path) {
            if (!is_string($path) || $path === '') {
                continue;
            }
            if ($uri === $path || strpos($uri, $path . '/') === 0 || strpos($uri, $path . '?') === 0) {
                return true;
            }
        }

        return false;
    }

    protected function requireWechatAuth(): string
    {
        require_once APP_ROOT . '/core/modules/Authentication/Auth.php';
        return Auth::requireWechatAuth();
    }

    /**
     * 要求已登录（JSON API 场景）。
     * 成功：返回 openid 字符串。
     * 失败：返回 401 JSON Response（调用方用 `$x instanceof Response` 判断并 return）。
     *
     * @return string|Response
     */
    protected function requireAuthJson()
    {
        $openid = $this->getOpenId();
        return $openid ?: $this->error('请先登录', 401);
    }

    /**
     * 素材工作区 JSON 登录失效响应。浏览器回跳固定在工作区，不能提供自定义目标。
     *
     * @return string|Response
     */
    protected function requireMaterialsAuthJson()
    {
        $openid = $this->getOpenId();
        if ($openid) {
            return $openid;
        }
        return $this->materialsLoginRequiredResponse();
    }

    private function materialsLoginRequiredResponse(): Response
    {
        return $this->json([
            'success' => false,
            'message' => '登录已失效，请重新登录后继续。',
            'login_url' => '/app/login?return=' . rawurlencode('/app/user/materials'),
        ], 401);
    }

    /**
     * 要求已登录（HTML 页面场景）。
     * 成功：返回 openid 字符串。
     * 失败：返回 Response 跳转微信 OAuth，携带 return url。
     *
     * @return string|Response
     */
    protected function requireAuthRedirect(?string $returnUrl = null)
    {
        $openid = $this->getOpenId();
        if ($openid) {
            return $openid;
        }
        if ($returnUrl !== null) {
            return $this->redirectToLoginFixed($returnUrl);
        }

        return $this->redirectToLogin('/app/orders');
    }

    protected function redirectToLoginFixed(string $returnUrl): Response
    {
        require_once APP_ROOT . '/core/modules/Authentication/Auth.php';
        $returnUrl = Auth::sanitizeRedirectUrl($returnUrl, '/app/');
        if (!preg_match('#^/app/user/materials(?:\?.*)?$#', $returnUrl)) {
            $returnUrl = '/app/user/materials';
        }
        return $this->redirect('/app/login?return=' . rawurlencode($returnUrl));
    }

    /**
     * 跳转到登录页并携带当前 URL 作为 return 参数。
     * 用于非 openid 唯一身份（例如同时接受 phone 的 voucher 场景），
     * 与 requireAuthRedirect() 共享 return URL 编码规则。
     */
    protected function redirectToLogin(?string $fallback = null): Response
    {
        $current = (string) ($_SERVER['REQUEST_URI'] ?? ($fallback ?? '/app/'));
        $returnUrl = rawurlencode($current);
        return $this->redirect('/app/login?return=' . $returnUrl);
    }

    /** 判断是否触发速率限制 */
    protected function isRateLimitExceeded(string $key, int $limit = 10, int $window = 60): bool
    {
        $userIp = $this->request->ip();
        if (!RateLimiter::check($key . '_' . $userIp, $limit, $window)) {
            return true;
        }
        // openid 维度叠加，防止 NAT 穿透（QXS F2-1）
        $openid = $this->getOpenId();
        if ($openid !== null && !RateLimiter::check($key . '_uid_' . md5($openid), $limit, $window)) {
            return true;
        }
        return false;
    }

    /** 速率限制：超限返回 429 Response，否则 null */
    protected function rateLimit(string $key, int $limit = 10, int $window = 60): ?Response
    {
        if ($this->isRateLimitExceeded($key, $limit, $window)) {
            return $this->error('请求过于频繁，请稍后再试', 429);
        }
        return null;
    }
}
