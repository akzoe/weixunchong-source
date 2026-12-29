<?php
/**
 * 预览图生成服务 — 为寻宠草稿生成带水印的预览图
 */

require_once __DIR__ . '/../InputSafety/InputFilter.php';

class PreviewService
{
    private const WATERMARK_TEXT = '预览 / 未支付';
    private const PREVIEW_DIR = '/upload/previews/';

    /**
     * @param int $draftId 草稿ID
     * @param array $data 草稿数据（pay_photos 为当前字段，photos 为历史兼容字段）
     * @return string|null 预览图URL，失败返回null
     */
    public static function generate(int $draftId, array $data): ?string
    {
        if ($draftId <= 0) {
            Logger::channel('default')->error("[PreviewService] generate 无效的 draftId: {$draftId}");
            return null;
        }

        $filename = self::allocatePreviewFilename($draftId);
        if ($filename === null) {
            return null;
        }

        $filepath = APP_ROOT . self::PREVIEW_DIR . $filename;
        if (!self::writePreviewJpeg($filepath, self::extractFirstPhoto($data), $draftId)) {
            return null;
        }

        return self::PREVIEW_DIR . $filename;
    }

    private static function allocatePreviewFilename(int $draftId): ?string
    {
        $baseDir = APP_ROOT . self::PREVIEW_DIR;
        if (!is_dir($baseDir) && !mkdir($baseDir, 0755, true)) {
            Logger::channel('default')->error("[PreviewService] 创建预览目录失败: $baseDir");
            return null;
        }

        return "{$draftId}_" . time() . '_' . bin2hex(random_bytes(4)) . '.jpg';
    }

    private static function writePreviewJpeg(string $filepath, ?string $photoUrl, int $draftId): bool
    {
        try {
            return self::encodePreviewJpeg($filepath, $photoUrl);
        } catch (Exception $e) {
            Logger::channel('default')->error("[PreviewService] generate 失败 - draftId={$draftId} - Exception: {$e->getMessage()} in {$e->getFile()}:{$e->getLine()}");
            return false;
        }
    }

    private static function encodePreviewJpeg(string $filepath, ?string $photoUrl): bool
    {
        $image = self::previewSourceImage($photoUrl);
        if ($image === null) {
            self::generatePlaceholder($filepath);
            return true;
        }

        return self::persistWatermarkedJpeg($image, $filepath);
    }

    /**
     * @return resource|object|null
     */
    private static function previewSourceImage(?string $photoUrl)
    {
        if ($photoUrl === null || $photoUrl === '' || !self::isValidImageUrl($photoUrl)) {
            return null;
        }

        return self::loadImageFromUrl($photoUrl);
    }

    /**
     * @param resource|object $image
     */
    private static function persistWatermarkedJpeg($image, string $filepath): bool
    {
        self::addWatermark($image);
        if (!@imagejpeg($image, $filepath, 85)) {
            Logger::channel('default')->error("[PreviewService] imagejpeg 写入失败: {$filepath}");
            imagedestroy($image);
            return false;
        }
        imagedestroy($image);
        return true;
    }

    /**
     * 从草稿数据中提取第一张照片URL
     */
    private static function extractFirstPhoto(array $data): ?string
    {
        $photos = array_key_exists('pay_photos', $data)
            ? $data['pay_photos']
            : ($data['photos'] ?? null);

        if (empty($photos)) {
            return null;
        }
        if (is_string($photos)) {
            return trim(explode(',', $photos)[0]) ?: null;
        }
        if (is_array($photos)) {
            $first = $photos[0] ?? null;
            return is_string($first) ? (trim($first) ?: null) : null;
        }
        return null;
    }

    private static function isValidImageUrl(string $url): bool
    {
        if (empty($url) || mb_strlen($url, 'UTF-8') > 2048) {
            return false;
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $url)) {
            return false;
        }
        return preg_match('/\.(jpg|jpeg|png|gif|webp)$/i', $url)
            || strpos($url, 'http') === 0;
    }

    /**
     * 从URL加载图片（含 SSRF 防护）
     */
    private static function loadImageFromUrl(string $url)
    {
        if (strpos($url, 'http') !== 0) {
            $localPath = self::resolveLocalImagePath($url);
            return $localPath !== null ? self::createImageFromFile($localPath) : null;
        }

        // SSRF 防护
        $parsed = parse_url($url);
        if (!$parsed || !in_array($parsed['scheme'] ?? '', ['http', 'https'])) {
            Logger::channel('default')->warning("[PreviewService] 阻止无效 scheme 的 URL: " . $url);
            return null;
        }

        if (!InputFilter::isAllowedPhotoUrl($url)) {
            Logger::channel('default')->warning("[PreviewService] 阻止不允许的主机: " . ($parsed['host'] ?? 'unknown'));
            return null;
        }

        return self::downloadAllowedRemoteImage($url, $parsed);
    }

    /**
     * @param array<string,mixed> $parsed
     * @return resource|object|null
     */
    private static function downloadAllowedRemoteImage(string $url, array $parsed)
    {
        $ip = gethostbyname($parsed['host']);
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            Logger::channel('default')->warning("[PreviewService] 阻止解析到私有/保留 IP 的 URL: " . $ip);
            return null;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, self::remoteImageOptions($parsed, $ip));
        $imageData = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($imageData === false || $httpCode !== 200) {
            return null;
        }

        $image = @imagecreatefromstring($imageData);
        return $image ?: null;
    }

    private static function remoteImageOptions(array $parsed, string $ip): array
    {
        $port = $parsed['port'] ?? (($parsed['scheme'] === 'https') ? 443 : 80);
        return [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => ConfigLoader::getTimeout('curl.preview_timeout', 10),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => 'WeXunChong/1.0',
            CURLOPT_RESOLVE => [$parsed['host'] . ':' . $port . ':' . $ip],
        ];
    }

    private static function resolveLocalImagePath(string $url): ?string
    {
        $path = self::normalizeLocalPhotoPath($url);
        if ($path === null) {
            return null;
        }

        $realPath = realpath(APP_ROOT . $path);
        if ($realPath === false || !is_file($realPath)) {
            return null;
        }

        return self::pathInsideApprovedPhotoRoots($realPath);
    }

    private static function normalizeLocalPhotoPath(string $url): ?string
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return null;
        }

        for ($i = 0; $i < 3; $i++) {
            $decoded = rawurldecode($path);
            if ($decoded === $path) {
                break;
            }
            $path = $decoded;
        }

        if ($path === '' || $path[0] !== '/' || preg_match('/[\x00-\x1f\x7f\\\\]/', $path)) {
            return null;
        }
        if (preg_match('#(?:^|/)\.\.(?:/|$)#', $path)) {
            return null;
        }
        if (strpos($path, '/app/') === 0) {
            $path = substr($path, 4);
        }
        if (!preg_match('#^/(?:upload|public)/#', $path)) {
            return null;
        }

        return $path;
    }

    private static function pathInsideApprovedPhotoRoots(string $realPath): ?string
    {
        foreach ([APP_ROOT . '/upload', APP_ROOT . '/public'] as $root) {
            $realRoot = realpath($root);
            if ($realRoot === false || !is_dir($realRoot)) {
                continue;
            }
            $prefix = rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (strpos($realPath, $prefix) === 0) {
                return $realPath;
            }
        }

        return null;
    }

    /**
     * 从本地文件创建图片
     */
    private static function createImageFromFile(string $path)
    {
        $info = @getimagesize($path);
        if (!$info) {
            return null;
        }
        $loaders = [
            IMAGETYPE_JPEG => 'imagecreatefromjpeg',
            IMAGETYPE_PNG => 'imagecreatefrompng',
            IMAGETYPE_GIF => 'imagecreatefromgif',
            IMAGETYPE_WEBP => 'imagecreatefromwebp',
        ];
        $loader = $loaders[$info[2]] ?? null;
        if ($loader === null || !function_exists($loader)) {
            return null;
        }

        return @$loader($path);
    }

    private static function addWatermark($image): void
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $barHeight = 60;
        $barY = (int)(($height - $barHeight) / 2);

        $overlay = imagecolorallocatealpha($image, 255, 255, 255, 80);
        $textColor = imagecolorallocate($image, 100, 100, 100);
        imagefilledrectangle($image, 0, $barY, $width, $barY + $barHeight, $overlay);

        $fontSize = 5;
        $textWidth = imagefontwidth($fontSize) * strlen(self::WATERMARK_TEXT);
        $textX = (int)(($width - $textWidth) / 2);
        $textY = (int)($barY + ($barHeight - imagefontheight($fontSize)) / 2);
        imagestring($image, $fontSize, $textX, $textY, self::WATERMARK_TEXT, $textColor);
    }

    private static function generatePlaceholder(string $filepath): void
    {
        $width = 400;
        $height = 300;
        $image = @imagecreatetruecolor($width, $height);
        if ($image === false) {
            Logger::channel('default')->error("[PreviewService] imagecreatetruecolor 失败");
            return;
        }

        $bgColor = imagecolorallocate($image, 240, 240, 240);
        $textColor = imagecolorallocate($image, 150, 150, 150);
        imagefill($image, 0, 0, $bgColor);

        $text = '暂无图片';
        $fontSize = 5;
        $textX = (int)(($width - imagefontwidth($fontSize) * strlen($text)) / 2);
        $textY = (int)(($height - imagefontheight($fontSize)) / 2);
        imagestring($image, $fontSize, $textX, $textY, $text, $textColor);

        if (!@imagejpeg($image, $filepath, 90)) {
            Logger::channel('default')->error("[PreviewService] imagejpeg 写入失败: {$filepath}");
        }
        imagedestroy($image);
    }
}
