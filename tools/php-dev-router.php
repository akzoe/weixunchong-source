<?php
/**
 * PHP built-in server router for local E2E / manual QA.
 *
 *   APP_CONFIG_PATH="$(pwd)/.env.php.test" php -S 127.0.0.1:8765 -t . tools/php-dev-router.php
 */

if (isset($_GET['__ping'])) {
    header('Content-Type: text/plain; charset=utf-8');
    echo 'php-dev-router';
    return true;
}

$uri = urldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$docRoot = dirname(__DIR__);
if (getenv('WXC_VERIFY_RUNTIME_DIR')) {
    require $docRoot . '/tests/fixtures/http-runtime.php';
}
$path = $docRoot . $uri;

if (preg_match('#(?:^|/)\.\.(?:/|$)#', $uri) || preg_match('/[\x00-\x1f\x7f\\\\]/', $uri)) {
    http_response_code(404);
    echo 'Not Found';
    return true;
}

$serveStaticFile = static function (string $filePath): bool {
    if (!is_file($filePath) || is_dir($filePath)) {
        return false;
    }

    $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    $types = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'application/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'html' => 'text/html; charset=utf-8',
        'txt' => 'text/plain; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'ico' => 'image/x-icon',
        'mp3' => 'audio/mpeg',
        'mp4' => 'video/mp4',
        'pdf' => 'application/pdf',
    ];

    header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
    readfile($filePath);
    return true;
};

if (preg_match('~^/app/(?:.*/)?(?:\.[^/]+|env\.php|config\.local\.php|id_(?:rsa|ed25519|ecdsa|dsa)|[^/]+\.(?:pem|key|crt|cer|p12|pfx))$~i', $uri)) {
    http_response_code(404);
    echo 'Not Found';
    return true;
}

if ($uri !== '/' && strpos($uri, '/app/') !== 0 && is_file($path) && !is_dir($path)) {
    http_response_code(404);
    echo 'Not Found';
    return true;
}

// nginx 兼容重定向（301/302）：单一声明表 tools/dev-redirects.php，与
// deploy/nginx-rewrite.conf 的 return 301/302 集合及 sitemap「17 · 兼容」同源钉住
// （守卫 tests/unit/DevRouterRedirectContractTest.php）。必须位于一切 real-file/应用
// 透传分支之前：controllers/weixin/*.php 是仓库真实文件，生产用 location = 遮蔽，
// dev 由本表同款遮蔽；/app/user/delete 仅 GET 重定向，POST 等方法放行进入下方 PHP 路由。
foreach ((require $docRoot . '/tools/dev-redirects.php') as $compatRedirect) {
    if (!preg_match($compatRedirect['pattern'], $uri, $compatMatches)) {
        continue;
    }
    if ($compatRedirect['method'] !== null
        && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $compatRedirect['method']
    ) {
        continue;
    }
    $location = $compatRedirect['target'];
    if ($compatRedirect['suffix_group'] !== null) {
        $location .= $compatMatches[$compatRedirect['suffix_group']] ?? '';
    }
    if ($compatRedirect['preserve_query']) {
        $compatQuery = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_QUERY);
        if ($compatQuery !== '') {
            $location .= '?' . $compatQuery;
        }
    }
    http_response_code($compatRedirect['status']);
    header('Location: ' . $location);
    return true;
}

// 上传 API 精确转发，优先于下方 /app/upload/ 静态目录分支
// （对齐 deploy/nginx-rewrite.conf 的 location = /app/upload/{h5,image}，否则本地 POST 恒 404）
if ($uri === '/app/upload/h5' || $uri === '/app/upload/image') {
    $_GET['_route'] = substr($uri, strlen('/app/'));
    $_SERVER['SCRIPT_NAME'] = '/app/index.php';
    require $docRoot . '/index.php';
    return true;
}

// /app/upload/ 与生产 nginx 对齐（wxpreview 缓存图、上传图本地可达，否则本地 QA 恒 404）
if (strpos($uri, '/app/assets/') === 0 || strpos($uri, '/app/upload/') === 0) {
    $assetPath = $docRoot . substr($uri, strlen('/app'));
    $ext = strtolower(pathinfo($assetPath, PATHINFO_EXTENSION));
    if (in_array($ext, ['php', 'phtml', 'phar', 'sql', 'db', 'sqlite', 'sqlite3'], true)) {
        http_response_code(404);
        echo 'Not Found';
        return true;
    }

    if ($serveStaticFile($assetPath)) {
        return true;
    }
    http_response_code(404);
    echo 'Not Found';
    return true;
}

if (strpos($uri, '/app/admin/assets/') === 0) {
    $assetPath = $docRoot . '/admin/assets/' . substr($uri, strlen('/app/admin/assets/'));
    if ($serveStaticFile($assetPath)) {
        return true;
    }
    http_response_code(404);
    echo 'Not Found';
    return true;
}

if ($uri === '/robots.txt') {
    header('Content-Type: text/plain; charset=utf-8');
    require $docRoot . '/docs/robots.txt.snapshot';
    return true;
}

if ($uri === '/app/sitemap.html' || $uri === '/app/sitemap.xml') {
    $sitemapPath = $docRoot . substr($uri, strlen('/app'));
    if (is_file($sitemapPath)) {
        header('Content-Type: ' . ($uri === '/app/sitemap.xml' ? 'application/xml; charset=utf-8' : 'text/html; charset=utf-8'));
        readfile($sitemapPath);
        return true;
    }
}

if ($uri === '/app/track.php') {
    $_SERVER['SCRIPT_NAME'] = '/app/track.php';
    require $docRoot . '/track.php';
    return true;
}

if (strpos($uri, '/app/public/') === 0) {
    $publicPath = $docRoot . substr($uri, strlen('/app'));
    if ($serveStaticFile($publicPath)) {
        return true;
    }
}

if ($uri === '/app/admin/health.php') {
    $_SERVER['SCRIPT_NAME'] = '/app/admin/health.php';
    require $docRoot . '/admin/health.php';
    return true;
}

if (strpos($uri, '/app/admin') === 0) {
    $_SERVER['SCRIPT_NAME'] = '/app/admin/index.php';
    require $docRoot . '/admin/index.php';
    return true;
}

if (preg_match('~^/p/([a-f0-9]{32})$~', $uri, $m)) {
    $_GET['_route'] = 'delivery/public/' . $m[1];
    $_SERVER['SCRIPT_NAME'] = '/app/index.php';
    require $docRoot . '/index.php';
    return true;
}

if (preg_match('~^/page/([0-9]{10}|[0-9]{18}|[0-9]{14}[0-9A-Fa-f]{8}(?:[0-9A-Fa-f]{8})?)\.html$~', $uri, $m)) {
    $_GET['_route'] = 'poster/page/' . $m[1];
    $_SERVER['SCRIPT_NAME'] = '/app/index.php';
    require $docRoot . '/index.php';
    return true;
}

if (preg_match('~^/haibao/(a4|phone)/([0-9]{10}|[0-9]{18}|[0-9]{14}[0-9A-Fa-f]{8}(?:[0-9A-Fa-f]{8})?)$~', $uri, $m)) {
    $_GET['_route'] = 'poster/' . $m[1] . '/' . $m[2];
    $_SERVER['SCRIPT_NAME'] = '/app/index.php';
    require $docRoot . '/index.php';
    return true;
}

if (preg_match('~^/wxpreview/([^/?#]+)$~', $uri)) {
    $_SERVER['SCRIPT_NAME'] = '/app/controllers/wxpreview/index.php';
    require $docRoot . '/controllers/wxpreview/index.php';
    return true;
}

if (strpos($uri, '/app/controllers/wxpreview/') === 0) {
    $wxpPath = $docRoot . substr($uri, strlen('/app'));
    // 静态素材（img/*.svg|png|webp）走文件直出；require 二进制会以 text/html 吐出（生产 nginx 无此问题）。
    if (strtolower(pathinfo($wxpPath, PATHINFO_EXTENSION)) !== 'php') {
        if ($serveStaticFile($wxpPath)) {
            return true;
        }
        http_response_code(404);
        echo 'Not Found';
        return true;
    }
    $_SERVER['SCRIPT_NAME'] = $uri;
    require $wxpPath;
    return true;
}

// Local preview hub: fixture-backed page index (test-only, loopback-only, and explicitly enabled).
if ($uri === '/app/__dev_preview__') {
    $remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $isLoopback = $remoteAddress === '127.0.0.1' || $remoteAddress === '::1';
    $preview = $isLoopback
        && (getenv('ENV') ?: '') === 'testing'
        && (getenv('DEBUG_AUTO_LOGIN') === '1' || getenv('WXC_DEV_PREVIEW') === '1');
    if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !$preview) {
        http_response_code(404);
        echo 'Not Found';
        return true;
    }
    require $docRoot . '/tools/dev-preview-hub.php';
    return true;
}

// Local E2E only: deterministic 500 recovery page (P38) without throwing in app code.
if ($uri === '/app/__p02_p38_server_error_probe__') {
    $testing = (getenv('ENV') ?: '') === 'testing' || getenv('DEBUG_AUTO_LOGIN');
    if (!$testing) {
        http_response_code(404);
        echo 'Not Found';
        return true;
    }
    require $docRoot . '/tests/tools/render-error-500-probe.php';
    return true;
}

if (strpos($uri, '/app/') === 0 || $uri === '/app') {
    $_SERVER['SCRIPT_NAME'] = '/app/index.php';
    require $docRoot . '/index.php';
    return true;
}

http_response_code(404);
echo 'Not Found';
return true;
