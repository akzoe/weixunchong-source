<?php

declare(strict_types=1);

require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../../EnvConfig.php';
require_once __DIR__ . '/../AccountSubject/AccountSubjectWriteGuard.php';
require_once __DIR__ . '/../../ConfigLoader.php';
require_once __DIR__ . '/../LogPrivacy/LogSanitizer.php';
require_once __DIR__ . '/../Logging/Logger.php';

/** Owns validated, account-bound image storage. */
final class ImageUpload
{
    /** @var callable(string,string,string):array{error:?string,status:int,url:?string}|null */
    private $transport;

    /** @param callable(string,string,string):array{error:?string,status:int,url:?string}|null $transport */
    public function __construct(?callable $transport = null)
    {
        $this->transport = $transport;
    }

    /** @return array{error:?string,status:int,url:?string} */
    public function upload(string $base64Input, string $subDir, ?string $openid = null): array
    {
        $image = $this->decodeAndValidateImage($base64Input);
        if (isset($image['error'])) {
            return ['error' => $image['error'], 'status' => $image['status'], 'url' => null];
        }

        $key = $this->buildUploadObjectKey($subDir, $image['type'], $openid);
        if (isset($key['error'])) {
            return ['error' => $key['error'], 'status' => $key['status'], 'url' => null];
        }

        return $this->uploadAccountBoundImage($key['objectKey'], $image['data'], $image['type'], $openid);
    }

    /** @return array{data:string,type:string}|array{error:string,status:int} */
    private function decodeAndValidateImage(string $base64Input): array
    {
        if (strpos($base64Input, 'data%3A') === 0) {
            $base64Input = urldecode($base64Input);
        }
        if (!preg_match('/^data:image\/([a-zA-Z0-9]+);base64,/', $base64Input, $matches)) {
            return ['error' => 'Invalid image format', 'status' => 400];
        }

        $imgData = base64_decode(str_replace($matches[0], '', $base64Input), true);
        if ($imgData === false || strlen($imgData) === 0) {
            return ['error' => '图片数据为空或无效', 'status' => 400];
        }
        if (strlen($imgData) > 10 * 1024 * 1024) {
            return ['error' => '图片大小超过限制（最大10MB）', 'status' => 400];
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo !== false ? (string) finfo_buffer($finfo, $imgData) : '';
        if ($finfo !== false) {
            finfo_close($finfo);
        }

        $allowedMimes = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/bmp' => 'bmp',
            'image/x-ms-bmp' => 'bmp',
            'image/webp' => 'webp',
        ];
        $type = $allowedMimes[$detectedMime] ?? null;
        if ($type === null && (in_array($detectedMime, ['image/heic','image/heif'], true) || self::isHeifPayload($imgData))) {
            return ['error'=>'此图片格式暂不支持，请先转换为 JPG 或 PNG 后上传。', 'status'=>400];
        }
        if ($type === null) {
            Logger::channel('default')->warning('[ImageUpload] 服务端检测到不允许的 MIME: ' . $detectedMime);
            return ['error' => '图片格式不支持，仅支持 JPG/PNG/GIF/BMP/WebP', 'status' => 400];
        }
        $dimensions = @getimagesizefromstring($imgData);
        if ($dimensions === false || $dimensions[0] < 1 || $dimensions[1] < 1) {
            return ['error' => '图片数据无效', 'status' => 400];
        }

        if ($dimensions[0] * $dimensions[1] > 25000000) {
            return ['error'=>'图片尺寸过大，请缩小尺寸后重新上传。','status'=>400];
        }
        // Production GD validates pixels as well as headers. The payment admission
        // gate requires decoding capability even when a test stack lacks GD.
        if (function_exists('imagecreatefromstring') && function_exists('imagedestroy')) {
            $decoded = @imagecreatefromstring($imgData);
            if ($decoded === false) { return ['error'=>'图片无法解码，请转换为 JPG 或 PNG 后重新上传。','status'=>400]; }
            imagedestroy($decoded);
        }

        return ['data' => $imgData, 'type' => $type];
    }

    /** @return array{objectKey:string}|array{error:string,status:int} */
    private function buildUploadObjectKey(string $subDir, string $type, ?string $openid): array
    {
        $dynamicParts = date('Y') . '/' . date('m-d');
        if ($openid !== null) {
            if (!preg_match('/^[a-zA-Z0-9_-]{1,128}$/', $openid)) {
                Logger::channel('default')->warning('[ImageUpload] Invalid openid format: ' . LogSanitizer::openid($openid));
                return ['error' => 'Server error', 'status' => 500];
            }
            $dynamicParts .= '/' . $openid;
        }

        try {
            $filename = bin2hex(random_bytes(16)) . '.' . $type;
        } catch (Exception $e) {
            Logger::channel('default')->error('[ImageUpload] Filename generation failed: ' . $e->getMessage());
            return ['error' => 'Server error', 'status' => 500];
        }

        return ['objectKey' => 'uploads/' . trim($subDir, '/') . '/' . $dynamicParts . '/' . $filename];
    }

    /** @return array{error:?string,status:int,url:?string} */
    private function uploadAccountBoundImage(string $objectKey, string $imgData, string $type, ?string $openid): array
    {
        $db = null;
        $accountLocked = false;
        try {
            if ($openid !== null) {
                $db = Database::getInstance();
                $db->beginTransaction();
                $accountLocked = true;
                (new AccountSubjectWriteGuard($db))->lockActiveAccount($openid);
            }

            $uploadResult = $this->transport($objectKey, $imgData, $type);
            if ($uploadResult['error']) {
                if ($accountLocked && $db instanceof Database && $db->inTransaction()) {
                    $db->rollback();
                }
                return ['error' => $uploadResult['error'], 'status' => $uploadResult['status'], 'url' => null];
            }
            if ($accountLocked && $db instanceof Database) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($accountLocked && $db instanceof Database && $db->inTransaction()) {
                $db->rollback();
            }
            Logger::channel('default')->error('[ImageUpload] account-bound upload failed: ' . $e->getMessage());
            return ['error' => '图片上传失败，请稍后重试', 'status' => 500, 'url' => null];
        }

        return ['error' => null, 'status' => 200, 'url' => $uploadResult['url']];
    }

    /** @return array{error:?string,status:int,url:?string} */
    private function transport(string $objectKey, string $imgData, string $type): array
    {
        if ($this->transport !== null) {
            return ($this->transport)($objectKey, $imgData, $type);
        }
        return $this->uploadToCos($objectKey, $imgData, $type);
    }

    /** @return array{error:?string,status:int,url:?string} */
    private function uploadToCos(string $objectKey, string $imgData, string $type): array
    {
        $fail = static fn($msg, $status) => ['error' => $msg, 'status' => $status, 'url' => null];
        $cos = self::loadCosConfig();
        $secretId = $cos['COS_SECRET_ID'] ?? '';
        $secretKey = $cos['COS_SECRET_KEY'] ?? '';
        $region = $cos['COS_REGION'] ?? '';
        $bucket = $cos['COS_BUCKET'] ?? '';
        $baseUrl = rtrim((string) ($cos['COS_BASE_URL'] ?? ''), '/');
        $acl = (string) ($cos['COS_OBJECT_ACL'] ?? 'public-read');
        $timeout = (int) ($cos['COS_TIMEOUT'] ?? 15);
        if ($secretId === '' || $secretKey === '' || $region === '' || $bucket === '' || $baseUrl === '') {
            Logger::channel('default')->error('[ImageUpload] COS config missing for upload');
            return $fail('图片服务配置缺失，请联系管理员', 500);
        }

        $objectKey = ltrim($objectKey, '/');
        $host = $bucket . '.cos.' . $region . '.myqcloud.com';
        $url = 'https://' . $host . '/' . str_replace('%2F', '/', rawurlencode($objectKey));
        $now = time();
        $start = max(0, $now - ConfigLoader::getTimeout('cos.signature_backdate', 60));
        $end = $now + ConfigLoader::getTimeout('cos.signature_duration', 900);
        $signTime = $start . ';' . $end;
        $headers = [
            'content-type' => self::mapMimeType($type),
            'host' => $host,
            'x-cos-acl' => $acl,
        ];
        $headerList = implode(';', array_keys($headers));
        $canonicalHeaders = '';
        foreach ($headers as $key => $value) {
            $canonicalHeaders .= rawurlencode(strtolower($key)) . '=' . rawurlencode((string) $value) . '&';
        }
        $canonicalHeaders = rtrim($canonicalHeaders, '&');
        $httpString = "put\n/{$objectKey}\n\n{$canonicalHeaders}\n";
        $signKey = hash_hmac('sha1', $signTime, $secretKey);
        $stringToSign = "sha1\n{$signTime}\n" . sha1($httpString) . "\n";
        $signature = hash_hmac('sha1', $stringToSign, $signKey);
        $authorization = sprintf(
            'q-sign-algorithm=sha1&q-ak=%s&q-sign-time=%s&q-key-time=%s&q-header-list=%s&q-url-param-list=&q-signature=%s',
            $secretId,
            $signTime,
            $signTime,
            $headerList,
            $signature
        );
        $curlHeaders = [
            'Host: ' . $host,
            'Content-Type: ' . $headers['content-type'],
            'Content-Length: ' . strlen($imgData),
            'x-cos-acl: ' . $acl,
            'Authorization: ' . $authorization,
        ];

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_POSTFIELDS => $imgData,
            CURLOPT_HTTPHEADER => $curlHeaders,
            CURLOPT_TIMEOUT => max(5, $timeout),
            CURLOPT_CONNECTTIMEOUT => ConfigLoader::getTimeout('curl.upload_connect', 5),
            CURLOPT_HEADER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $response = curl_exec($ch);
        $curlErr = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        if ($response === false) {
            Logger::channel('default')->error('[ImageUpload] COS upload curl failed: ' . $curlErr);
            return $fail('图片上传失败，请稍后重试', 502);
        }
        $responseBody = substr($response, $headerSize);
        if ($httpCode < 200 || $httpCode >= 300) {
            Logger::channel('default')->error('[ImageUpload] COS upload failed: HTTP ' . $httpCode . ' body=' . substr($responseBody, 0, 500));
            return $fail('图片上传失败，请稍后重试', 502);
        }

        return ['error' => null, 'status' => 200, 'url' => $baseUrl . '/' . $objectKey];
    }

    private static function mapMimeType(string $type): string
    {
        $map = [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
            'gif' => 'image/gif', 'bmp' => 'image/bmp', 'webp' => 'image/webp',
            'heic' => 'image/heic', 'heif' => 'image/heif',
        ];
        return $map[strtolower($type)] ?? 'application/octet-stream';
    }

    /** @return array<string,mixed> */
    private static function loadCosConfig(): array
    {
        $config = [];
        $keys = ['COS_SECRET_ID', 'COS_SECRET_KEY', 'COS_REGION', 'COS_BUCKET', 'COS_BASE_URL', 'COS_OBJECT_ACL', 'COS_TIMEOUT'];
        foreach ($keys as $key) {
            $value = EnvConfig::get($key, null);
            if ($value !== null && $value !== '') {
                $config[$key] = $value;
            }
        }
        if (count($config) >= 5) {
            return $config;
        }
        $fallbackPath = APP_ROOT . '/.env.php';
        if (is_file($fallbackPath)) {
            $fallback = require $fallbackPath;
            if (is_array($fallback)) {
                foreach ($keys as $key) {
                    if ((!isset($config[$key]) || $config[$key] === '') && isset($fallback[$key]) && $fallback[$key] !== '') {
                        $config[$key] = $fallback[$key];
                    }
                }
            }
        }
        return $config;
    }

    private static function isHeifPayload(string $imgData): bool
    {
        if (strlen($imgData) < 12) {
            return false;
        }
        return in_array(substr($imgData, 4, 8), [
            'ftypheic', 'ftypheix', 'ftyphevc', 'ftyphevx',
            'ftypheim', 'ftypheis', 'ftypheif', 'ftypmif1', 'ftypmsf1',
        ], true);
    }
}
