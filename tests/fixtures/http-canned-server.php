<?php
declare(strict_types=1);

/**
 * `php -S` 路由 fixture：伪装成「应答即罐头」的 HTTP 服务器/正向代理。
 *
 * curl 对 http:// 出站设置 http_proxy 后，会以 absolute-URI 形式把请求发到
 * 代理；本 fixture 不需要 CONNECT，php -S 收到什么就答什么，并按 modeFile
 * 当前内容决定响应，供百度收录提交等 http:// endpoint 的确定性 fake。
 *
 * 环境变量：
 *   WXC_CANNED_MODE_FILE — 每请求读一次：ok | err500 | gif0 | gif42
 *   WXC_CAPTURE_FILE     — 追加记录 method/uri/headers/body
 */

if (isset($_GET['__ping'])) {
    header('Content-Type: text/plain; charset=utf-8');
    echo 'canned-php-s';
    return true;
}

$modeFile = (string) getenv('WXC_CANNED_MODE_FILE');
$capFile  = (string) getenv('WXC_CAPTURE_FILE');

$body = (string) file_get_contents('php://input');
if ($capFile !== '') {
    file_put_contents($capFile, json_encode([
        'method'  => (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
        'uri'     => (string) ($_SERVER['REQUEST_URI'] ?? ''),
        'headers' => function_exists('getallheaders') ? getallheaders() : [],
        'body'    => $body,
    ], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

$mode = $modeFile !== '' && is_file($modeFile) ? trim((string) file_get_contents($modeFile)) : 'ok';

switch ($mode) {
    case 'err500':
        http_response_code(500);
        echo 'server boom';
        break;
    case 'gif42':
        http_response_code(200);
        header('Content-Type: image/gif');
        echo str_repeat('x', 42);
        break;
    case 'gif0':
        http_response_code(200);
        header('Content-Type: image/gif');
        break;
    case 'img':
        // 真实 1x1 透明 GIF（43 字节），可过 getimagesizefromstring
        http_response_code(200);
        header('Content-Type: image/gif');
        echo hex2bin('47494638396101000100800000000000ffffff21f90401000000002c00000000010001000002024401003b');
        break;
    case 'redir':
        http_response_code(302);
        header('Location: /elsewhere');
        echo 'redirect';
        break;
    case 'ok':
    default:
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        echo '{"remain":4,"success":1}';
        break;
}
