<?php

declare(strict_types=1);

require_once __DIR__ . '/../../EnvConfig.php';
require_once __DIR__ . '/../Logging/Logger.php';

/** @internal Private COS object adapter for generated delivery materials. */
final class PetMaterialArtifactStore
{
    private const PREFIX = 'pet-materials/';

    /** @var array<string,mixed> */
    private array $config;

    /** @param array<string,mixed>|null $config */
    public function __construct(?array $config = null)
    {
        $this->config = $config ?? $this->loadConfig();
    }

    /** @return array{ref:string,bytes:int,accessible:bool} */
    public function write(
        string $key,
        string $content,
        string $checksum,
        string $contentType = 'application/octet-stream',
        ?int $writeExpiresAt = null
    ): array
    {
        $key = $this->normalizeKey($key);
        $contentType = trim($contentType);
        if ($content === '' || $contentType === '' || preg_match('/^[a-f0-9]{64}$/', $checksum) !== 1) {
            throw new InvalidArgumentException('pet material artifact facts are invalid');
        }
        if (!hash_equals($checksum, hash('sha256', $content))) {
            throw new RuntimeException('pet material artifact checksum mismatch');
        }

        $headers = [
            'content-type' => $contentType,
            'host' => $this->host(),
            'x-cos-acl' => 'private',
            'x-cos-meta-sha256' => $checksum,
        ];
        $response = $this->request('PUT', $key, $headers, $content, $writeExpiresAt);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            throw new RuntimeException('pet material artifact write was rejected');
        }

        $ref = 'private://' . $key;
        return [
            'ref' => $ref,
            'bytes' => strlen($content),
            'accessible' => $this->verify($ref, strlen($content), $checksum),
        ];
    }

    public function issueDownloadUrl(string $ref, int $ttl): string
    {
        if ($ttl < 60 || $ttl > 300) {
            throw new InvalidArgumentException('pet material artifact ttl is invalid');
        }
        return $this->signedUrl('GET', $this->keyFromRef($ref), time() + $ttl);
    }

    /** Deletes a private artifact as part of an owner-approved account termination. */
    public function delete(string $ref): void
    {
        $key = $this->keyFromRef($ref);
        $response = $this->request('DELETE', $key, ['host' => $this->host()], '');
        if (($response['status'] < 200 || $response['status'] >= 300) && $response['status'] !== 404) {
            throw new RuntimeException('pet material artifact deletion was rejected');
        }
    }

    public function verify(string $ref, int $expectedBytes, string $checksum): bool
    {
        if ($expectedBytes <= 0 || preg_match('/^[a-f0-9]{64}$/', $checksum) !== 1) {
            return false;
        }
        try {
            $key = $this->keyFromRef($ref);
            $hash = hash_init('sha256');
            $bytes = 0;
            $ch = curl_init($this->signedUrl('GET', $key, time() + 60));
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_TIMEOUT => $this->timeout(),
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$hash, &$bytes): int {
                    unset($handle);
                    hash_update($hash, $chunk);
                    $bytes += strlen($chunk);
                    return strlen($chunk);
                },
            ]);
            curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return $status >= 200 && $status < 300
                && $bytes === $expectedBytes
                && hash_equals($checksum, hash_final($hash));
        } catch (Throwable $e) {
            Logger::channel('default')->warning('[PetMaterialArtifactStore] private artifact verification unavailable: ' . $e->getMessage());
            return false;
        }
    }

    /** @return array{status:int} */
    private function request(string $method, string $key, array $headers, string $content, ?int $expiresAt = null): array
    {
        $now = time();
        $expiresAt = $expiresAt ?? ($now + 900);
        if ($expiresAt <= $now) {
            throw new RuntimeException('pet material artifact write lease expired');
        }
        $authorization = $this->authorization($method, $key, $headers, $now, $expiresAt);
        $curlHeaders = [];
        foreach ($headers as $name => $value) {
            $curlHeaders[] = $name . ': ' . $value;
        }
        $curlHeaders[] = 'Authorization: ' . $authorization;
        $ch = curl_init($this->objectUrl($key));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $content,
            CURLOPT_HTTPHEADER => $curlHeaders,
            CURLOPT_TIMEOUT => $this->timeout(),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $response = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($response === false) {
            throw new RuntimeException('pet material artifact transport failed: ' . $error);
        }
        return ['status' => $status];
    }

    private function signedUrl(string $method, string $key, int $expiresAt): string
    {
        $now = time();
        $headers = ['host' => $this->host()];
        $query = $this->authorization($method, $key, $headers, $now, $expiresAt);
        return $this->objectUrl($key) . '?' . $query;
    }

    /** @param array<string,string> $headers */
    private function authorization(string $method, string $key, array $headers, int $start, int $end): string
    {
        ksort($headers, SORT_STRING);
        $headerList = implode(';', array_keys($headers));
        $canonicalHeaders = [];
        foreach ($headers as $name => $value) {
            $canonicalHeaders[] = rawurlencode(strtolower($name)) . '=' . rawurlencode($value);
        }
        $signTime = $start . ';' . $end;
        $httpString = strtolower($method) . "\n/{$key}\n\n" . implode('&', $canonicalHeaders) . "\n";
        $signKey = hash_hmac('sha1', $signTime, $this->secretKey());
        $stringToSign = "sha1\n{$signTime}\n" . sha1($httpString) . "\n";
        $signature = hash_hmac('sha1', $stringToSign, $signKey);
        return 'q-sign-algorithm=sha1&q-ak=' . rawurlencode($this->secretId())
            . '&q-sign-time=' . $signTime
            . '&q-key-time=' . $signTime
            . '&q-header-list=' . $headerList
            . '&q-url-param-list=&q-signature=' . $signature;
    }

    private function objectUrl(string $key): string
    {
        return 'https://' . $this->host() . '/' . str_replace('%2F', '/', rawurlencode($key));
    }

    private function host(): string
    {
        return $this->required('PET_MATERIAL_COS_BUCKET') . '.cos.'
            . $this->required('PET_MATERIAL_COS_REGION') . '.myqcloud.com';
    }

    private function secretId(): string
    {
        return $this->required('PET_MATERIAL_COS_SECRET_ID');
    }

    private function secretKey(): string
    {
        return $this->required('PET_MATERIAL_COS_SECRET_KEY');
    }

    private function timeout(): int
    {
        return max(5, (int) ($this->config['PET_MATERIAL_COS_TIMEOUT'] ?? 15));
    }

    private function normalizeKey(string $key): string
    {
        $key = ltrim(trim($key), '/');
        if (strpos($key, self::PREFIX) !== 0 || preg_match('#^[A-Za-z0-9/_\-.]+$#', $key) !== 1) {
            throw new InvalidArgumentException('pet material artifact key is invalid');
        }
        return $key;
    }

    private function keyFromRef(string $ref): string
    {
        if (strpos($ref, 'private://') !== 0) {
            throw new InvalidArgumentException('pet material artifact ref is invalid');
        }
        return $this->normalizeKey(substr($ref, 10));
    }

    /** @return array<string,mixed> */
    private function loadConfig(): array
    {
        return [
            'PET_MATERIAL_COS_SECRET_ID' => EnvConfig::get('PET_MATERIAL_COS_SECRET_ID', ''),
            'PET_MATERIAL_COS_SECRET_KEY' => EnvConfig::get('PET_MATERIAL_COS_SECRET_KEY', ''),
            'PET_MATERIAL_COS_REGION' => EnvConfig::get('PET_MATERIAL_COS_REGION', ''),
            'PET_MATERIAL_COS_BUCKET' => EnvConfig::get('PET_MATERIAL_COS_BUCKET', ''),
            'PET_MATERIAL_COS_TIMEOUT' => EnvConfig::get('PET_MATERIAL_COS_TIMEOUT', 15),
        ];
    }

    private function required(string $key): string
    {
        $value = trim((string) ($this->config[$key] ?? ''));
        if ($value === '') {
            throw new RuntimeException('pet material private artifact storage is unavailable');
        }
        return $value;
    }
}
