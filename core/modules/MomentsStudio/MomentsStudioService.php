<?php
/**
 * Moments Studio Service —— 微寻宠核心交付模块
 *
 * 职责：
 *   1. 把订单数据转为"朋友圈广告 mock 渲染上下文"
 *   2. 远程图片缓存到本地（白名单防 SSRF + 类型校验）
 *   3. 服务于 wxpreview 高清展示 + 后续 Try-Before-Buy 低画质预览
 *
 * 战略地位：
 *   wxpreview 是用户付费后看到的唯一交付物，是产品的 *moment of truth*。
 *   该 service 即是这个 moment 的渲染核心。任何视觉细节问题
 *   （字体 / 边距 / 颜色 / 留白）都是产品质量问题，而非工程小事。
 *
 * 设计约束：
 *   - 不依赖 web 上下文（无 $_SESSION / $_GET 直接访问），便于测试
 *   - 远程图片白名单严格控制
 *   - quality='preview' 预留低画质 + 水印，目前仅返回 final 上下文
 */

require_once __DIR__ . '/../../Database.php';

class MomentsStudioService
{
    /** @var int 朋友圈文案最大长度（字符） */
    private const AD_MAX_LEN = 40;

    /** @var array 远程图片白名单 */
    private const ALLOWED_IMG_HOSTS = [
        'img.weixunchong.com',
        'www.weixunchong.com',
        'weixunchong.com',
        'asset-wxdog-cn.oss-cn-shanghai.aliyuncs.com',
    ];

    /**
     * Paid USING order bound to the current owner. Empty identity does not query.
     *
     * @return array<string,mixed>|null
     */
    public static function paidUsingOrderForOwner(Database $db, string $orderNumber, string $openid): ?array
    {
        $orderNumber = trim($orderNumber);
        $openid = trim($openid);
        if ($orderNumber === '' || $openid === '') {
            return null;
        }

        $row = $db->getRowStrict(
            'SELECT openid, pay_district, pay_species, pay_losttime, pay_lostlocation, pay_photos, order_number
     FROM wx_submitted_info
     WHERE order_number = ?
       AND openid = ?
       AND trade_state = \'SUCCESS\'
       AND order_state = \'USING\'
     LIMIT 1',
            [$orderNumber, $openid]
        );

        return is_array($row) ? $row : null;
    }

    /**
     * 由订单数据生成朋友圈广告 mock 的渲染上下文
     *
     * @param array  $orderData 必备字段：pay_district, pay_species, pay_losttime, pay_lostlocation, pay_photos
     * @param string $quality   'final' | 'preview'（preview 暂未启用，预留 SPEC 2.2 用）
     *
     * @return array{
     *   adContent:string,
     *   imageUrl:string,
     *   isPreview:bool,
     * }
     */
    public static function renderContext(array $orderData, string $quality = 'final'): array
    {
        $isPreview = ($quality === 'preview');

        // 文案合成
        $adContent = self::composeAdContent($orderData);

        // 图片处理（远程缓存 + fallback）
        $imageUrl = self::resolveImageUrl($orderData);

        return [
            'adContent' => $adContent,
            'imageUrl'  => $imageUrl,
            'isPreview' => $isPreview,
        ];
    }

    /**
     * 拼接朋友圈广告正文（"X 区寻 X，N 月 D 日走失于 ..."）
     */
    private static function composeAdContent(array $orderData): string
    {
        try {
            $dateObj = new DateTime((string) ($orderData['pay_losttime'] ?? 'now'));
        } catch (Throwable $e) {
            $dateObj = new DateTime('now');
        }
        $dateCN = $dateObj->format('n月j日');

        $species = (string) ($orderData['pay_species'] ?? '');
        $speciesLabel = ($species === 'DOG') ? '狗' : (($species === 'CAT') ? '猫' : '宠物');

        $district = trim((string) ($orderData['pay_district'] ?? ''));
        $location = trim((string) ($orderData['pay_lostlocation'] ?? ''));

        // 地点信息全空时 fallback 到通用文案，避免输出"寻 X，N 月 D 日走失于"残缺句
        if ($district === '' && $location === '') {
            $content = '寻宠线索征集中，欢迎帮忙留意。';
        } else {
            $content = trim($district . '寻' . $speciesLabel . '，' . $dateCN . '走失于' . $location, '，');
            if ($content === '') {
                $content = '寻宠线索征集中，欢迎帮忙留意。';
            }
        }
        if (mb_strlen($content, 'UTF-8') > self::AD_MAX_LEN) {
            $content = mb_substr($content, 0, self::AD_MAX_LEN, 'UTF-8') . '...';
        }
        return $content;
    }

    /**
     * 解析订单首张照片 → 缓存到本地 → 返回前端可访问 URL
     * fallback 到品牌默认头像
     */
    private static function resolveImageUrl(array $orderData): string
    {
        $photos = self::decodePhotos($orderData['pay_photos'] ?? '');
        $rawPhotoUrl = $photos[0] ?? '';
        if ($rawPhotoUrl === '') {
            return self::defaultImageUrl();
        }

        $cacheDir = self::cacheDir();
        $previewPhotoUrl = $rawPhotoUrl . '!PYQ_preview.jpg';

        $cachedPath = self::cacheRemoteImage($previewPhotoUrl, $cacheDir);
        if ($cachedPath === null) {
            $cachedPath = self::cacheRemoteImage($rawPhotoUrl, $cacheDir);
        }
        if ($cachedPath === null) {
            return self::defaultImageUrl();
        }

        return '/app/upload/wxpreview-cache/' . rawurlencode(basename($cachedPath));
    }

    /**
     * 默认品牌头像（无照片或缓存失败时使用）
     */
    public static function defaultImageUrl(): string
    {
        return '/app/controllers/wxpreview/img/brand-avatar.png';
    }

    /**
     * 缓存目录（仓外运行期）
     */
    private static function cacheDir(): string
    {
        return defined('APP_ROOT')
            ? APP_ROOT . '/upload/wxpreview-cache'
            : dirname(__DIR__, 2) . '/upload/wxpreview-cache';
    }

    /**
     * 解析 pay_photos 字段：JSON 数组 / 逗号分隔字符串 / 直接数组
     *
     * @return array<int,string>
     */
    private static function decodePhotos($raw): array
    {
        if (is_array($raw)) {
            return array_values(array_filter($raw, 'strlen'));
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return array_values(array_filter($decoded, fn($item) => is_string($item) && trim($item) !== ''));
        }
        return array_values(array_filter(array_map('trim', explode(',', $raw)), 'strlen'));
    }

    /**
     * 远程图片缓存到本地（白名单 + 类型校验）
     *
     * @return string|null 缓存文件绝对路径，失败返回 null
     */
    private static function cacheRemoteImage(string $sourceUrl, string $cacheDir): ?string
    {
        if ($sourceUrl === '') {
            return null;
        }
        if (!is_dir($cacheDir) && !mkdir($cacheDir, 0755, true) && !is_dir($cacheDir)) {
            return null;
        }
        if (strpos($sourceUrl, 'http://') !== 0 && strpos($sourceUrl, 'https://') !== 0) {
            return null;
        }
        $parts = parse_url($sourceUrl);
        if (!$parts || !in_array($parts['host'] ?? '', self::ALLOWED_IMG_HOSTS, true)) {
            return null;
        }

        $cacheFile = $cacheDir . '/' . md5($sourceUrl) . '.jpg';
        if (file_exists($cacheFile)) {
            return $cacheFile;
        }

        $host = (string) ($parts['host'] ?? '');
        $ip = self::resolvePublicHostIp($host);
        if ($ip === null) {
            return null;
        }

        $binary = self::fetchRemoteImage($sourceUrl, $host, (string) ($parts['scheme'] ?? 'https'), $ip);
        if ($binary === false || @getimagesizefromstring($binary) === false) {
            return null;
        }
        return @file_put_contents($cacheFile, $binary) !== false ? $cacheFile : null;
    }

    private static function resolvePublicHostIp(string $host): ?string
    {
        if ($host === '') {
            return null;
        }

        $records = @dns_get_record($host, DNS_A + DNS_AAAA);
        if (!is_array($records) || empty($records)) {
            $fallback = @gethostbyname($host);
            $records = $fallback !== $host ? [['ip' => $fallback]] : [];
        }

        $publicIp = null;
        foreach ($records as $record) {
            $ip = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
            if ($ip === '') {
                continue;
            }
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return null;
            }
            if ($publicIp === null) {
                $publicIp = $ip;
            }
        }

        return $publicIp;
    }

    /**
     * @return string|false
     */
    private static function fetchRemoteImage(string $sourceUrl, string $host, string $scheme, string $ip)
    {
        if (!function_exists('curl_init')) {
            return false;
        }

        $port = strtolower($scheme) === 'http' ? 80 : 443;
        $ch = curl_init($sourceUrl);
        if ($ch === false) {
            return false;
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => 'WeXunChongPreview/1.0',
            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . (strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip)],
        ]);
        $binary = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return $httpCode === 200 ? $binary : false;
    }
}
