<?php
/**
 * DashboardTicket — 微信内签发、浏览器内核销的临时管理员入场票
 *
 * 用途：admin 用户在微信内访问首页/账户页时，「管理后台」链接附带不含 openid 的
 *      opaque ticket（ticket id + 时间戳 + 签名）。微信「在浏览器中打开」转跳后，
 *      dashboard 入口校验签名 + TTL + 服务端 ticket，通过则把 OPENID 注入 session，复用
 *      已有 auto-promote 逻辑识别为 admin。
 *
 * 安全模型：
 *  - HMAC-SHA256(ticket + '|' + ts, SECRET)，secret 存 .env.php 不入库
 *  - ticket 写入 core/rate_limit/dashboard_ticket，verify 成功后原子消费，防重放
 *  - TTL 5 分钟（与 OAuth state 一致）
 *  - secret 未配置时 sign() / verifyTicket() 都返回失败，功能自动禁用
 *  - 注入仅写 OPENID，不写 admin_logged_in；admin 身份仍由 wx_users.admin_role 决定
 *  - 非 admin openid 注入后 auto-promote 不通过 → 渲染 notice，不会越权
 *  - hash_equals 防时序攻击
 */
class DashboardTicket
{
    private const TTL_SECONDS = 300;
    private const NONCE_BYTES = 16;
    private const STORE_DIR = '/rate_limit/dashboard_ticket';
    private static ?string $storageDirectory = null;

    /** 签发：返回 query string（不含开头 ?），未配置 secret 返回空字符串 */
    public static function sign(string $openid): string
    {
        if ($openid === '') {
            return '';
        }
        $secret = self::getSecret();
        if ($secret === '') {
            return '';
        }
        self::pruneStore();

        $ts = time();
        $ticket = bin2hex(random_bytes(self::NONCE_BYTES));
        $sig = self::signature($ticket, (string) $ts, $secret);
        if (!self::storeTicket($ticket, $openid, (string) $ts, $sig)) {
            return '';
        }
        return http_build_query([
            'dt_k' => $ticket,
            'dt_t' => (string) $ts,
            'dt_s' => $sig,
        ]);
    }

    /** 校验新 opaque ticket：成功返回 openid，失败返回空字符串 */
    public static function verifyTicket(string $ticket, string $ts, string $sig): string
    {
        if ($ticket === '' || $ts === '' || $sig === '') {
            return '';
        }
        $secret = self::getSecret();
        if ($secret === '') {
            return '';
        }
        if (!preg_match('/^[a-f0-9]{32}$/', $ticket)) {
            return '';
        }
        $tsInt = (int) $ts;
        if ($tsInt <= 0 || (time() - $tsInt) > self::TTL_SECONDS) {
            return '';
        }
        $expected = self::signature($ticket, (string) $tsInt, $secret);
        if (!hash_equals($expected, $sig)) {
            return '';
        }

        return self::consumeTicket($ticket, (string) $tsInt, $sig);
    }

    private static function signature(string $ticket, string $ts, string $secret): string
    {
        return hash_hmac('sha256', $ticket . '|' . $ts, $secret);
    }

    private static function storeTicket(string $ticket, string $openid, string $ts, string $sig): bool
    {
        $dir = self::storeDir();
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }

        $payload = json_encode([
            'openid' => $openid,
            'ticket_hash' => hash('sha256', $ticket),
            'ts' => $ts,
            'sig_hash' => hash('sha256', $sig),
            'expires_at' => time() + self::TTL_SECONDS,
        ], JSON_UNESCAPED_SLASHES);

        return $payload !== false && file_put_contents(self::ticketPath($ticket), $payload, LOCK_EX) !== false;
    }

    private static function consumeTicket(string $ticket, string $ts, string $sig): string
    {
        $path = self::ticketPath($ticket);
        $consumePath = $path . '.used.' . getmypid() . '.' . bin2hex(random_bytes(4));
        if (!is_file($path) || !rename($path, $consumePath)) {
            return '';
        }

        $content = file_get_contents($consumePath);
        @unlink($consumePath);
        $payload = is_string($content) ? json_decode($content, true) : null;
        if (!is_array($payload)) {
            return '';
        }

        $expiresAt = (int) ($payload['expires_at'] ?? 0);
        if ($expiresAt < time()
            || !hash_equals((string) ($payload['ticket_hash'] ?? ''), hash('sha256', $ticket))
            || !hash_equals((string) ($payload['ts'] ?? ''), $ts)
            || !hash_equals((string) ($payload['sig_hash'] ?? ''), hash('sha256', $sig))) {
            return '';
        }

        return (string) ($payload['openid'] ?? '');
    }

    private static function pruneStore(): void
    {
        $dir = self::storeDir();
        if (!is_dir($dir)) {
            return;
        }
        $now = time();
        foreach (glob($dir . '/*.json') ?: [] as $path) {
            if (!is_file($path) || filemtime($path) === false) {
                continue;
            }
            if (filemtime($path) + self::TTL_SECONDS < $now) {
                @unlink($path);
            }
        }
    }

    private static function ticketPath(string $ticket): string
    {
        return self::storeDir() . '/' . $ticket . '.json';
    }

    private static function storeDir(): string
    {
        return self::$storageDirectory ?? dirname(__DIR__, 2) . self::STORE_DIR;
    }

    private static function getSecret(): string
    {
        return (string) EnvConfig::get('DASHBOARD_TICKET_SECRET', '');
    }
}
