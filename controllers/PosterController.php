<?php

require_once __DIR__ . '/../core/modules/PublicPoster/PublicPoster.php';

/**
 * PosterController · 寻宠专页与海报渲染
 *
 * URL 经 deploy/nginx-rewrite.conf 重写到 /app/poster/{type}/{order}。
 * 数据源由 PublicPoster 按 order_number 加载。
 */
class PosterController extends Controller
{
    private PublicPoster $publicPoster;

    public function __construct(Request $request, ?PublicPoster $publicPoster = null)
    {
        $this->publicPoster = $publicPoster ?? new PublicPoster();
        parent::__construct($request);
    }

    /** 寻宠专页 · /page/{order}.html */
    public function page(array $params): Response
    {
        $order = (string) ($params['order'] ?? '');
        if (array_key_exists('photo', (array) $this->request->query())) { return $this->photo($order); }
        $data = $this->loadData($order, 'page');
        if ($data instanceof Response) { return $data; }

        $visitorPublicPageUrl = $this->visitorPublicPageUrl($data['orderNumber']);

        return $this->view('pages/poster/page', $data + [
            'pageTitle'       => $data['shareTitle'],
            'pageDescription' => $data['shareDesc'],
            'pageOgImage'     => $data['primaryPhoto'] !== '' ? Config::toAbsoluteUrl($data['primaryPhoto']) : '',
            'canonicalUrl'    => Config::getSiteUrl('/page/' . $data['orderNumber'] . '.html'),
            'shareUrl'        => $visitorPublicPageUrl,
            'noindex'         => false,
            'jsData'          => [],
            'extraJs'         => ['js/pages/poster-photo-recovery.js', 'js/pages/poster-public.js'],
        ])->header('Cache-Control', 'no-store');
    }

    /** A4 打印海报 · /haibao/a4/{order} */
    public function a4(array $params): Response
    {
        $data = $this->loadData((string) ($params['order'] ?? ''), 'a4');
        if ($data instanceof Response) { return $data; }

        return (new Response())->html(View::renderPartial('pages/poster/a4', $data + [
            'publicPageUrl' => $this->visitorPublicPageUrl($data['orderNumber']),
        ]))->header('Cache-Control', 'no-store');
    }

    /** 手机朋友圈海报 · /haibao/phone/{order} */
    public function phone(array $params): Response
    {
        $data = $this->loadData((string) ($params['order'] ?? ''), 'phone');
        if ($data instanceof Response) { return $data; }

        return (new Response())->html(View::renderPartial('pages/poster/phone', $data))->header('Cache-Control', 'no-store');
    }

    /** @return array|Response */
    private function loadData(string $order, string $type)
    {
        try {
            $data = $this->publicPoster->load($order);
            return $data ?? $this->notFound();
        } catch (Throwable $error) {
            Logger::channel('default')->warning('[PosterController] Historic public data unavailable');
            return $this->viewBare('error/500', [
                'title' => '暂时无法打开这份物料', 'desc' => '请稍后刷新，重新打开这份物料。', 'errorCode' => '503',
                'serverErrorRecovery' => ['retry' => true, 'url' => '/app/poster/' . $type . '/' . rawurlencode($order),
                    'label' => '重新加载', 'hint' => '当前页面暂时无法读取，请稍后重试。'],
            ])->status(503)->header('Cache-Control', 'no-store');
        }
    }

    private function photo(string $order): Response
    {
        $index = $this->request->query('photo', null);
        $version = $this->request->query('v', null);
        if (!is_string($index) || preg_match('/^(?:0|[1-9][0-9]{0,2})$/', $index) !== 1
            || !is_string($version) || preg_match('/^[a-f0-9]{64}$/', $version) !== 1) {
            return $this->photoUnavailable(404);
        }
        $ip = hash('sha256', (string) $this->request->ip());
        if (!RateLimiter::check('legacy_photo_ip_' . $ip, 120, 60)
            || !RateLimiter::check('legacy_photo_page_' . hash('sha256', $ip . $order), 60, 60)) {
            return $this->photoUnavailable(429)->header('Retry-After', '60');
        }
        $photo = $this->publicPoster->loadPhoto($order, (int) $index, $version);
        if ($photo['kind'] !== 'photo') { return $this->photoUnavailable($photo['kind'] === 'unavailable' ? 503 : 404); }
        return (new Response())->content($photo['content'])->header('Content-Type', $photo['content_type'])
            ->header('Content-Length', (string) strlen($photo['content']))->header('Cache-Control', 'no-store, max-age=0')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    private function photoUnavailable(int $status): Response
    {
        return (new Response())->status($status)->content('照片暂时无法加载，请稍后重试。')
            ->header('Content-Type', 'text/plain; charset=utf-8')->header('Cache-Control', 'no-store')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    private function visitorPublicPageUrl(string $orderNumber): string
    {
        $scheme = $this->request->isHttps() ? 'https' : 'http';

        return $scheme . '://' . $this->request->host() . '/page/' . rawurlencode($orderNumber) . '.html';
    }

    private function notFound(): Response
    {
        $html = '';
        $errorFile = APP_ROOT . '/views/error/404.php';
        if (file_exists($errorFile)) {
            $showOrderAction = false;
            $primaryActionUrl = '/app/';
            $primaryActionLabel = '返回首页';
            $note = '请检查分享链接是否完整，或返回首页重新进入。';
            ob_start();
            include $errorFile;
            $html = (string) ob_get_clean();
        }

        return (new Response())->html($html, 404);
    }
}
