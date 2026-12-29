<?php
/**
 * Caller-facing webhook transport shared by backlog and operational tooling.
 *
 * 适用场景：`BacklogMonitor` 检测到队列积压时附带推送一条消息，让人能收到告警；
 *          不替代日志落盘，只在 log 之外增加可观测性。
 *
 * 设计取舍：
 * - 未配置 `BACKLOG_ALERT_WEBHOOK_URL` 时静默 return，零业务侵入；
 * - 频控 5 分钟一次（按 URL hash），避免同一积压持续激活导致刷屏；
 * - 发送失败仅记 Logger，不抛异常——告警失败不应影响主流程；
 * - HTTP 超时 5s + 连接 3s，避免拖慢调用方；
 *
 * 支持的 webhook 类型（`BACKLOG_ALERT_WEBHOOK_TYPE`）：
 *   - `dingtalk` ：钉钉自定义机器人 `{msgtype:"text", text:{content:"..."}}`
 *   - `feishu`   ：飞书自定义机器人 `{msg_type:"text", content:{text:"..."}}`
 *   - `slack`    ：Slack incoming webhook `{text:"..."}`（Discord/Mattermost 兼容）
 *   - `generic`  ：通用 `{text:"..."}`（默认）
 *
 * 如需 at 人 / 富文本 / 多渠道分发等高级特性，请派生子类或另建 AlertBroker，
 * 本类只做"最小可用告警通道"。
 */
final class AlertWebhook
{
    private const RATE_LIMIT_WINDOW_SEC = 300; // 5 分钟
    private const DEFAULT_ALLOWED_HOSTS = [
        'dingtalk' => ['oapi.dingtalk.com'],
        'feishu' => ['open.feishu.cn', 'open.larksuite.com'],
        'slack' => ['hooks.slack.com'],
    ];

    /**
     * 发送文本告警。未配置 webhook 时静默 return。
     */
    public static function send(string $text): void
    {
        $url = (string) EnvConfig::get('BACKLOG_ALERT_WEBHOOK_URL', '');
        if ($url === '') {
            return;
        }

        $type = (string) EnvConfig::get('BACKLOG_ALERT_WEBHOOK_TYPE', 'generic');
        $validation = self::validateUrl($url, $type);
        if (!$validation['ok']) {
            Logger::channel('default')->warning('AlertWebhook URL rejected reason={reason} host={host} type={type}', [
                'reason' => $validation['reason'],
                'host' => $validation['host'] ?? '',
                'type' => $type,
            ]);
            return;
        }

        // 频控：防止同一告警短时间内重复刷屏
        if (class_exists('RateLimiter')) {
            $rlKey = 'alert_webhook_' . md5($url);
            if (!RateLimiter::check($rlKey, 1, self::RATE_LIMIT_WINDOW_SEC)) {
                Logger::channel('default')->debug('AlertWebhook rate-limited, skipping send');
                return;
            }
        }

        $payload = self::buildPayload($type, $text);
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);

        if ($body === false) {
            Logger::channel('default')->error('AlertWebhook payload JSON encode failed');
            return;
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json; charset=utf-8']);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        $resolveEntry = self::curlResolveEntry($validation);
        if ($resolveEntry !== null) {
            curl_setopt($ch, CURLOPT_RESOLVE, [$resolveEntry]);
        }

        $resp = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $logger = Logger::channel('default');
        if ($errno !== 0) {
            $logger->error('AlertWebhook cURL failed', ['errno' => $errno, 'error' => $error]);
        } elseif ($httpCode >= 400) {
            $logger->error('AlertWebhook HTTP error', [
                'http_code' => $httpCode,
                'resp_excerpt' => substr((string) $resp, 0, 500),
            ]);
        } else {
            $logger->info('AlertWebhook sent', ['type' => $type, 'http_code' => $httpCode]);
        }
    }

    /**
     * 按 webhook 类型生成 POST 请求体。
     *
     * @return array<string,mixed>
     */
    public static function buildPayload(string $type, string $text): array
    {
        switch ($type) {
            case 'dingtalk':
                return ['msgtype' => 'text', 'text' => ['content' => $text]];
            case 'feishu':
                return ['msg_type' => 'text', 'content' => ['text' => $text]];
            case 'slack':
            case 'generic':
            default:
                return ['text' => $text];
        }
    }

    /**
     * Validate webhook destination before curl can reach it.
     *
     * @param callable|null $resolver test seam returning string[] of IPs for a hostname
     * @return array{ok:bool,reason?:string,host?:string,port?:int,ips?:string[]}
     */
    public static function validateUrl(string $url, string $type = 'generic', ?callable $resolver = null): array
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return ['ok' => false, 'reason' => 'parse_failed'];
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'https') {
            return ['ok' => false, 'reason' => 'scheme_not_https'];
        }

        $host = self::normalizeHost((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return ['ok' => false, 'reason' => 'host_missing'];
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : 443;
        if ($port < 1 || $port > 65535) {
            return ['ok' => false, 'reason' => 'port_invalid', 'host' => $host];
        }

        if (!self::hostAllowed($host, $type)) {
            return ['ok' => false, 'reason' => 'host_not_allowlisted', 'host' => $host];
        }

        $ips = self::resolveHostIps($host, $resolver);
        if ($ips === []) {
            return ['ok' => false, 'reason' => 'dns_resolution_failed', 'host' => $host];
        }

        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return ['ok' => false, 'reason' => 'ip_not_public', 'host' => $host, 'ips' => $ips];
            }
        }

        return ['ok' => true, 'host' => $host, 'port' => $port, 'ips' => $ips];
    }

    private static function hostAllowed(string $host, string $type): bool
    {
        $configured = EnvConfig::get('BACKLOG_ALERT_WEBHOOK_ALLOWED_HOSTS', '');
        $allowed = array_values(array_unique(array_merge(
            self::DEFAULT_ALLOWED_HOSTS[strtolower($type)] ?? [],
            self::configuredAllowedHosts($configured)
        )));

        if (empty($allowed)) {
            return false;
        }

        foreach ($allowed as $pattern) {
            if (self::hostMatchesAllowedPattern($host, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /** @return string[] */
    private static function resolveHostIps(string $host, ?callable $resolver = null): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        if ($resolver !== null) {
            return self::sanitizeResolvedIps((array) $resolver($host));
        }

        $records = @dns_get_record($host, DNS_A + DNS_AAAA);
        if (!is_array($records) || $records === []) {
            $ip = gethostbyname($host);
            return $ip !== $host ? [$ip] : [];
        }

        $ips = [];
        foreach ($records as $record) {
            if (!empty($record['ip'])) {
                $ips[] = (string) $record['ip'];
            }
            if (!empty($record['ipv6'])) {
                $ips[] = (string) $record['ipv6'];
            }
        }

        return self::sanitizeResolvedIps($ips);
    }

    private static function isPublicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return self::isPublicIpv4($ip);
        }

        return self::isPublicIpv6($ip);
    }

    private static function isPublicIpv4(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 4) {
            return false;
        }
        $parts = unpack('Nvalue', $packed);
        $value = (int) $parts['value'];

        $blocked = [
            ['0.0.0.0', 8],
            ['10.0.0.0', 8],
            ['100.64.0.0', 10],
            ['127.0.0.0', 8],
            ['169.254.0.0', 16],
            ['172.16.0.0', 12],
            ['192.0.0.0', 24],
            ['192.0.2.0', 24],
            ['192.168.0.0', 16],
            ['198.18.0.0', 15],
            ['198.51.100.0', 24],
            ['203.0.113.0', 24],
            ['224.0.0.0', 4],
            ['240.0.0.0', 4],
            ['255.255.255.255', 32],
        ];

        foreach ($blocked as $range) {
            if (self::ipv4InCidr($value, $range[0], $range[1])) {
                return false;
            }
        }

        return true;
    }

    private static function isPublicIpv6(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return false;
        }

        $mapped = self::ipv4FromMappedIpv6($packed);
        if ($mapped !== null) {
            return self::isPublicIpv4($mapped);
        }

        $blocked = [
            ['::', 128],
            ['::1', 128],
            ['::ffff:0:0', 96],
            ['64:ff9b::', 96],
            ['100::', 64],
            ['2001::', 32],
            ['2001:db8::', 32],
            ['2002::', 16],
            ['fc00::', 7],
            ['fe80::', 10],
            ['ff00::', 8],
        ];

        foreach ($blocked as $range) {
            if (self::ipv6InCidr($packed, $range[0], $range[1])) {
                return false;
            }
        }

        return true;
    }

    /** @param mixed $configured @return string[] */
    private static function configuredAllowedHosts($configured): array
    {
        if (is_array($configured)) {
            $items = $configured;
        } else {
            $raw = trim((string) $configured);
            if ($raw === '') {
                return [];
            }
            $items = preg_split('/\s*,\s*/', $raw, -1, PREG_SPLIT_NO_EMPTY);
            if ($items === false) {
                return [];
            }
        }

        $allowed = [];
        foreach ($items as $item) {
            $pattern = self::normalizeHostPattern((string) $item);
            if ($pattern !== '') {
                $allowed[] = $pattern;
            }
        }

        return array_values(array_unique($allowed));
    }

    private static function hostMatchesAllowedPattern(string $host, string $pattern): bool
    {
        if ($host === $pattern) {
            return true;
        }
        if (strpos($pattern, '*.') !== 0) {
            return false;
        }

        $suffix = substr($pattern, 1);
        return substr($host, -strlen($suffix)) === $suffix && $host !== ltrim($suffix, '.');
    }

    private static function normalizeHostPattern(string $pattern): string
    {
        $pattern = strtolower(trim($pattern));
        if ($pattern === '') {
            return '';
        }
        if (strpos($pattern, '://') !== false) {
            $parsedHost = parse_url($pattern, PHP_URL_HOST);
            $pattern = is_string($parsedHost) ? $parsedHost : '';
        }
        if (strpos($pattern, '*.[') === 0) {
            return '';
        }
        if (strpos($pattern, '*.') === 0) {
            return '*.' . self::normalizeHost(substr($pattern, 2));
        }
        return self::normalizeHost($pattern);
    }

    private static function normalizeHost(string $host): string
    {
        $host = strtolower(trim($host));
        if (strlen($host) >= 2 && $host[0] === '[' && substr($host, -1) === ']') {
            $host = substr($host, 1, -1);
        }
        return rtrim($host, '.');
    }

    /** @param mixed[] $ips @return string[] */
    private static function sanitizeResolvedIps(array $ips): array
    {
        $clean = [];
        foreach ($ips as $ip) {
            $ip = trim((string) $ip);
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
                $clean[] = $ip;
            }
        }

        return array_values(array_unique($clean));
    }

    /** @param array<string,mixed> $validation */
    private static function curlResolveEntry(array $validation): ?string
    {
        $host = (string) ($validation['host'] ?? '');
        $ips = $validation['ips'] ?? [];
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) || empty($ips) || !is_array($ips)) {
            return null;
        }

        $port = (int) ($validation['port'] ?? 443);
        $ip = (string) $ips[0];
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return null;
        }

        return $host . ':' . $port . ':' . (strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip);
    }

    private static function ipv4InCidr(int $ip, string $network, int $prefix): bool
    {
        $packed = @inet_pton($network);
        if ($packed === false || strlen($packed) !== 4) {
            return false;
        }
        $parts = unpack('Nvalue', $packed);
        $networkInt = (int) $parts['value'];
        $mask = $prefix === 0 ? 0 : ((0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF);

        return (($ip & $mask) === ($networkInt & $mask));
    }

    private static function ipv6InCidr(string $packedIp, string $network, int $prefix): bool
    {
        $packedNetwork = @inet_pton($network);
        if ($packedNetwork === false || strlen($packedNetwork) !== 16) {
            return false;
        }

        $fullBytes = intdiv($prefix, 8);
        $remainingBits = $prefix % 8;
        if ($fullBytes > 0 && substr($packedIp, 0, $fullBytes) !== substr($packedNetwork, 0, $fullBytes)) {
            return false;
        }
        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
        return (ord($packedIp[$fullBytes]) & $mask) === (ord($packedNetwork[$fullBytes]) & $mask);
    }

    private static function ipv4FromMappedIpv6(string $packedIp): ?string
    {
        if (substr($packedIp, 0, 10) !== str_repeat("\0", 10) || substr($packedIp, 10, 2) !== "\xff\xff") {
            return null;
        }

        $parts = unpack('C4octet', substr($packedIp, 12, 4));
        return implode('.', [$parts['octet1'], $parts['octet2'], $parts['octet3'], $parts['octet4']]);
    }

    private function __construct() {}
}
