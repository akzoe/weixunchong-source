<?php
declare(strict_types=1);

/**
 * 单连接循环的 CONNECT 代理 + TLS 终结 fixture（测试专用，勿部署）。
 *
 * 用途：被测代码里硬编码 https://<host>/ 的 curl 出站（如腾讯云 SMS、头条
 * s.gif beacon），在测试进程内无法注入 transport seam 时，经 https_proxy 环境
 * 变量把流量引到本代理；CONNECT 之后在同一 socket 上按服务端模式启用 TLS
 * （证书由调用方用 PHP openssl_* 自签，客户端经 -d openssl.cafile 信任 CA），
 * 从而可完整观察请求头/请求体并返回受控响应。
 *
 * 用法：php https-connect-proxy.php <port> <cert.pem> <key.pem> <modeFile> <captureFile>
 *   - modeFile：每次请求前读一次；两种格式 —
 *       a) 单值：ok|api_err|bad_json|no_resp|http500|gif0|gif42|baidu_ok
 *       b) 按 host 路由的多行 "host=mode"（一条 submitDueOrders 会先后打
 *          http://data.zz.baidu.com 与 https://zhanzhang.toutiao.com 两种请求）
 *   - captureFile：追加写入 "HEAD:\n...\nBODY:\n...\n===\n"
 *   - 就绪信号：写 <captureFile>.ready
 *
 * 支持两类入站：
 *   1. CONNECT 隧道（https_proxy）→ 同一 socket 升级 TLS → 读 HTTP 请求；
 *   2. 明文 forward-proxy absolute-form（http_proxy，如 http://data.zz.baidu.com/urls）
 *      → 直接读 HTTP 请求，不走 TLS。
 */

$port     = (int) ($argv[1] ?? 0);
$certFile = (string) ($argv[2] ?? '');
$keyFile  = (string) ($argv[3] ?? '');
$modeFile = (string) ($argv[4] ?? '');
$capFile  = (string) ($argv[5] ?? '');

if ($port <= 0 || !is_file($certFile) || !is_file($keyFile) || $modeFile === '' || $capFile === '') {
    fwrite(STDERR, "usage: https-connect-proxy.php <port> <cert> <key> <modeFile> <captureFile>\n");
    exit(2);
}

$ctx = stream_context_create(['ssl' => [
    'local_cert'        => $certFile,
    'local_pk'          => $keyFile,
    'verify_peer'       => false,
    'allow_self_signed' => true,
]]);
$srv = stream_socket_server(
    "tcp://127.0.0.1:{$port}",
    $errno,
    $errstr,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    $ctx
);
if (!$srv) {
    fwrite(STDERR, "bind failed: {$errstr}\n");
    exit(1);
}
file_put_contents($capFile . '.ready', "ready\n");

function wxc_mitm_response(string $mode): ?array
{
    switch ($mode) {
        case 'api_err':
            return [200, '{"Response":{"Error":{"Code":"InvalidParameterValue.IncorrectPhoneNumber","Message":"bad phone"},"RequestId":"req-err-1"}}'];
        case 'bad_json':
            return [200, '{not-json'];
        case 'no_resp':
            return [200, '{"Other":1}'];
        case 'http500':
            return [500, 'server boom'];
        case 'baidu_ok':
            return [200, '{"remain":4999,"success":1}'];
        case 'gif42':
            return [200, str_repeat('x', 42)];
        case 'gif0':
            return [200, ''];
        case 'ok':
        default:
            return [200, '{"Response":{"SendStatusSet":[{"Code":"Ok"}],"RequestId":"req-ok-1"}}'];
    }
}

/** modeFile：单值，或多行 "host=mode"；按请求 host 选择响应模式。 */
function wxc_mitm_mode_for(string $modeFile, string $host): string
{
    $raw = is_file($modeFile) ? trim((string) file_get_contents($modeFile)) : '';
    if ($raw === '') {
        return 'ok';
    }
    if (strpos($raw, '=') === false) {
        return $raw;
    }
    $host = strtolower($host);
    foreach (preg_split('/\R/', $raw) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '=') === false) {
            continue;
        }
        [$h, $m] = array_map('trim', explode('=', $line, 2));
        if (strtolower($h) === $host) {
            return $m;
        }
    }
    return 'ok';
}

/** 从请求头/CONNECT 行提取目标 host（小写）。 */
function wxc_mitm_request_host(string $head): string
{
    if (preg_match('/^CONNECT\s+([^\s:\/]+)/i', $head, $m)) {
        return strtolower($m[1]);
    }
    if (preg_match('/^[A-Z]+\s+https?:\/\/([^\s\/:]+)/i', $head, $m)) {
        return strtolower($m[1]);
    }
    if (preg_match('/^Host:\s*([^\s:]+)/im', $head, $m)) {
        return strtolower($m[1]);
    }
    return '';
}

while ($conn = @stream_socket_accept($srv, 30)) {
    // 1. 读请求头（CONNECT 握手 或 forward-proxy absolute-form 请求）
    $buf = '';
    while (strpos($buf, "\r\n\r\n") === false) {
        $chunk = fread($conn, 4096);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $buf .= $chunk;
    }
    if ($buf === '') {
        fclose($conn);
        continue;
    }

    if (strpos($buf, 'CONNECT ') === 0) {
        // https_proxy：CONNECT 后同一 socket 升级 TLS 服务端，再读真实请求
        fwrite($conn, "HTTP/1.1 200 Connection Established\r\n\r\n");
        $cryptoOk = @stream_socket_enable_crypto($conn, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
        if ($cryptoOk !== true) {
            fclose($conn);
            continue;
        }
        $req = '';
        while (strpos($req, "\r\n\r\n") === false) {
            $chunk = fread($conn, 8192);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $req .= $chunk;
        }
    } else {
        // http_proxy：absolute-form 明文请求，直接吃
        $req = $buf;
    }
    if ($req === '') {
        fclose($conn);
        continue;
    }

    // 2. 读完整 body（Content-Length）
    [$head, $body] = array_pad(explode("\r\n\r\n", $req, 2), 2, '');
    $contentLength = 0;
    if (preg_match('/Content-Length:\s*(\d+)/i', $head, $m)) {
        $contentLength = (int) $m[1];
    }
    while (strlen($body) < $contentLength) {
        $chunk = fread($conn, $contentLength - strlen($body));
        if ($chunk === false || $chunk === '') {
            break;
        }
        $body .= $chunk;
    }
    file_put_contents($capFile, "HEAD:\n{$head}\nBODY:\n{$body}\n===\n", FILE_APPEND | LOCK_EX);

    // 3. 按 modeFile（可按 host 路由）响应
    $mode = wxc_mitm_mode_for($modeFile, wxc_mitm_request_host($head));
    [$status, $payload] = wxc_mitm_response($mode) ?? [200, '{}'];
    fwrite($conn, "HTTP/1.1 {$status} X\r\nContent-Type: application/json\r\nContent-Length: " . strlen($payload) . "\r\nConnection: close\r\n\r\n" . $payload);
    fclose($conn);
}
