<?php
/**
 * 搜索引擎提交模块 — 向百度/头条 submit API 发送寻宠专页 URL
 *
 * 设计目标：
 * 1. 在 .env.php 未配置 key 的情况下静默跳过（不抛异常、不降级话术）；
 * 2. 配置 key 之后由 tasks/submit_search.php 定时任务调用（非核心路径）；
 * 3. 不与订单权益状态机耦合 —— 状态机依然按付款时间驱动；
 *    本服务仅是"尝试真实提交"的尽力层，失败记 error_log 不阻断。
 *
 * 配置：
 *   BAIDU_SUBMIT_SITE=www.weixunchong.com
 *   BAIDU_SUBMIT_TOKEN=xxxxx      （百度站长后台 > 普通收录 > 资源提交 > Token）
 *   TOUTIAO_PUSH_TOKEN=xxxxx      （头条资源平台 > 自动收录 > js 提交，复制 ?token= 之后部分）
 *
 * 头条提交策略：
 *   头条没有像百度那样的 API（curl + 长期 token + JSON）—— webmaster API 受 SecSDK 反爬，
 *   只能浏览器登录态提交。但是 push.js 最终触发的 tracking pixel `https://zhanzhang.toutiao.com/s.gif`
 *   是无认证开放接口（实测：裸 curl + token + url 即接受，size=0 表示成功，size!=0 表示拒绝）。
 *   本服务对头条采用 beacon 模式直接 GET s.gif；公开页面不加载第三方脚本。
 *
 *   头条收录信号：
 *     1. 站点验证（ByteDanceVerify.html，已部署）
 *     2. 服务端 beacon（本服务 submitToToutiao，cron 主动触发）— 不依赖访客
 *
 * @see https://ziyuan.baidu.com/linksubmit/index     百度普通收录（免费）
 * @see https://zhanzhang.toutiao.com/page/inner/link/auto_include  头条自动收录
 */
class SearchSubmitService
{
    private const BAIDU_ENDPOINT = 'http://data.zz.baidu.com/urls';
    private const TOUTIAO_BEACON_ENDPOINT = 'https://zhanzhang.toutiao.com/s.gif';

    /**
     * SSRF 防御栅杆（2026-05-08）：硬编码允许的 host 白名单。
     * 当前两个 endpoint 均为类常量，curlPost/curlGetBeacon 是 private 且调用者仅两个内部
     * 接口（submitToBaidu / submitToToutiao），理论上不可达 SSRF；但在 curl 入口再加一道校验，
     * 防止未来重构引入动态 endpoint 时忘记同步加名单 (defense in depth、QXS 缰绳 #T.10.2)。
     */
    private const ALLOWED_HOSTS = [
        'data.zz.baidu.com',
        'zhanzhang.toutiao.com',
    ];

    /**
     * 判断 endpoint 是否可安全 curl：
     *  - scheme 必须是 http/https
     *  - host 必须在 ALLOWED_HOSTS 里
     *  - host 解析出的 IP 不允许是私网 / 保留 （防 DNS rebinding）
     */
    private static function isEndpointAllowed(string $endpoint): bool
    {
        $parsed = parse_url($endpoint);
        if (!$parsed || !isset($parsed['scheme'], $parsed['host'])) {
            return false;
        }
        if (!in_array($parsed['scheme'], ['http', 'https'], true)) {
            return false;
        }
        if (!in_array($parsed['host'], self::ALLOWED_HOSTS, true)) {
            return false;
        }
        $ip = gethostbyname($parsed['host']);
        if ($ip === $parsed['host']) {
            // 解析失败，安全起见拒绝
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        return true;
    }

    /**
     * 向百度提交 URL。配置缺失时返回 ['skipped' => true, ...]。
     */
    private static function submitToBaidu(string $url): array
    {
        $site = EnvConfig::get('BAIDU_SUBMIT_SITE', '');
        $token = EnvConfig::get('BAIDU_SUBMIT_TOKEN', '');

        if ($site === '' || $token === '') {
            return ['skipped' => true, 'reason' => 'baidu_not_configured'];
        }
        // 防注入：site 必须是合法域名 / URL 格式（百度对 urlencode 后的协议头敏感，
        // 实测 `https%3A%2F%2F` 会触发 "site init fail"，必须 raw 拼接）。
        if (!preg_match('#^[a-z]+://[A-Za-z0-9._/-]+$#i', $site) && !preg_match('#^[A-Za-z0-9._-]+$#', $site)) {
            return ['skipped' => true, 'reason' => 'baidu_site_invalid_format'];
        }
        // token 同样防注入：百度 token 是字母数字
        if (!preg_match('/^[A-Za-z0-9]+$/', $token)) {
            return ['skipped' => true, 'reason' => 'baidu_token_invalid_format'];
        }

        $endpoint = self::BAIDU_ENDPOINT . '?site=' . $site . '&token=' . $token;
        return self::curlPost($endpoint, $url, 'baidu', ['Content-Type: text/plain']);
    }

    /**
     * 向头条提交 URL（服务端 beacon 模式）。
     *
     * 实测协议：
     *   GET https://zhanzhang.toutiao.com/s.gif?url={urlencoded}&token={hex}
     *   - 成功：HTTP 200 + body size = 0（空 1x1 gif）
     *   - 失败：HTTP 200 + body size = 42-44（错误占位 gif）
     *     失败原因示例：token 与 url 域名不匹配 / token 不合法 / token 缺失
     *
     * 不带 cookie / referer / UA 也接受（开放接口）。
     * 配置缺失或 token 格式不合法时返回 ['skipped' => true, ...]。
     */
    private static function submitToToutiao(string $url): array
    {
        $token = (string) EnvConfig::get('TOUTIAO_PUSH_TOKEN', '');
        if ($token === '') {
            return ['skipped' => true, 'reason' => 'toutiao_not_configured'];
        }
        // 防注入：token 必须是 hex 字符（实测约 160 字符）
        if (!preg_match('/^[a-f0-9]+$/i', $token)) {
            return ['skipped' => true, 'reason' => 'toutiao_token_invalid_format'];
        }

        $endpoint = self::TOUTIAO_BEACON_ENDPOINT . '?url=' . urlencode($url) . '&token=' . $token;
        return self::curlGetBeacon($endpoint, $url, 'toutiao');
    }

    /**
    * 批量推送 24h 内未推过的付费订单（cron 主调度入口）。
     *
     * SQL 窗口：最近 24h 已付款、可公开访问 /page/{order}.html
     * （匹配 PosterController::loadOrder）且 search_submitted_at 为 NULL/0 的订单。
     * 节流：每订单间隔 200ms（避免百度免费配额秒级耗尽 / 被反爬识别为 burst）。
     * 配额耗尽（百度 5/天）也不算失败，会在下次 cron 周期自动补齐。
     *
     * @return array{total:int,baidu_ok:int,toutiao_ok:int,skipped:int}
     */
    public static function submitDueOrders(int $limit = 50): array
    {
        $repo = new OrderRepository();
        $orderNumbers = $repo->findDueForSearchSubmit($limit);

        $stats = ['total' => count($orderNumbers), 'baidu_ok' => 0, 'toutiao_ok' => 0, 'skipped' => 0];

        foreach ($orderNumbers as $orderNumber) {
            if ($orderNumber === '') {
                continue;
            }
            // R8-Poster (2026-04-27)：推送 /page/{n}.html（PosterController 公开 SEO 页），
            // 而非旧的 /wxpreview/{n}（OAuth 强鉴权页 — 爬虫拿不到内容）。
            $url = 'https://www.weixunchong.com/page/' . $orderNumber . '.html';

            $r1 = self::submitToBaidu($url);
            $r2 = self::submitToToutiao($url);
            $channelResults = [$r1, $r2];

            if (!empty($r1['skipped']) && !empty($r2['skipped'])) {
                $stats['skipped']++;
                continue;
            }
            if (!empty($r1['success'])) { $stats['baidu_ok']++; }
            if (!empty($r2['success'])) { $stats['toutiao_ok']++; }

            if (self::shouldMarkSearchSubmitted($channelResults)) {
                $repo->markSearchSubmitted($orderNumber);
            }

            usleep(200000);  // 200ms 节流，避免被反爬识别为 burst
        }

        return $stats;
    }

    /**
     * 只有「至少一个渠道实际提交」且「所有实际提交渠道都成功」时才停止后续重试。
     *
     * @param array<int,array<string,mixed>> $channelResults
     */
    private static function shouldMarkSearchSubmitted(array $channelResults): bool
    {
        $attempted = false;
        foreach ($channelResults as $result) {
            if (!empty($result['skipped'])) {
                continue;
            }
            $attempted = true;
            if (empty($result['success'])) {
                return false;
            }
        }

        return $attempted;
    }

    /**
     * 通用 POST 提交（百度走这条）。失败不抛异常，记录日志后返回错误数组。
     */
    private static function curlPost(string $endpoint, string $body, string $tag, array $headers): array
    {
        if (!self::isEndpointAllowed($endpoint)) {
            Logger::channel('security')->error("[SEARCH_SUBMIT][{$tag}] endpoint blocked by SSRF guard: {$endpoint}");
            return ['skipped' => true, 'success' => false, 'reason' => 'endpoint_not_allowed'];
        }
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $endpoint);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);

        if ($errno !== 0) {
            Logger::channel('default')->error("[SEARCH_SUBMIT][{$tag}] curl_errno={$errno} error={$error} url={$body}");
            return ['skipped' => false, 'success' => false, 'error' => $error];
        }

        if ($httpCode !== 200) {
            Logger::channel('default')->error("[SEARCH_SUBMIT][{$tag}] http={$httpCode} response={$response} url={$body}");
            return ['skipped' => false, 'success' => false, 'http_code' => $httpCode, 'response' => $response];
        }

        Logger::channel('default')->info("[SEARCH_SUBMIT][{$tag}] success url={$body} response={$response}");
        return ['skipped' => false, 'success' => true, 'response' => $response];
    }

    /**
     * 通用 GET beacon（头条 s.gif 走这条）。
     * 头条用 response body size 表示成功/失败：size=0 接受，size>0 拒绝。
     */
    private static function curlGetBeacon(string $endpoint, string $logUrl, string $tag): array
    {
        if (!self::isEndpointAllowed($endpoint)) {
            Logger::channel('security')->error("[SEARCH_SUBMIT][{$tag}] endpoint blocked by SSRF guard: {$endpoint}");
            return ['skipped' => true, 'success' => false, 'reason' => 'endpoint_not_allowed'];
        }
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (compatible; weixunchong-bot/1.0)');
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        curl_close($ch);

        if ($errno !== 0) {
            Logger::channel('default')->error("[SEARCH_SUBMIT][{$tag}] curl_errno={$errno} error={$error} url={$logUrl}");
            return ['skipped' => false, 'success' => false, 'error' => $error];
        }
        if ($httpCode !== 200) {
            Logger::channel('default')->error("[SEARCH_SUBMIT][{$tag}] http={$httpCode} url={$logUrl}");
            return ['skipped' => false, 'success' => false, 'http_code' => $httpCode];
        }

        $size = strlen((string) $response);
        // 实测：头条 s.gif 用 body size 表示成功/失败信号（size=0 接受 / size>0 拒绝）
        if ($size === 0) {
            Logger::channel('default')->info("[SEARCH_SUBMIT][{$tag}] success url={$logUrl}");
            return ['skipped' => false, 'success' => true, 'mode' => 'beacon', 'response_size' => 0];
        }
        Logger::channel('default')->warning("[SEARCH_SUBMIT][{$tag}] rejected (response_size={$size}) url={$logUrl}");
        return ['skipped' => false, 'success' => false, 'mode' => 'beacon', 'response_size' => $size, 'reason' => 'rejected_by_toutiao'];
    }
}
