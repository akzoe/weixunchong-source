<?php
declare(strict_types=1);
require_once __DIR__ . '/../../EnvConfig.php';
require_once __DIR__ . '/InputFilter.php';

/** Shared bounded raster reads; no redirects, credentials or private-network destinations. */
class RasterImageSource
{
    public const MAX_BYTES = 10485760;
    /** @var callable|null */
    private $fetch;
    /** @var callable|null */
    private $resolve;
    private array $addresses = [];
    /** @var callable|null */
    private $pixelDecoder;

    public function __construct(?callable $fetch = null, ?callable $resolve = null, ?callable $pixelDecoder = null)
    {
        $this->pixelDecoder = $pixelDecoder;
        $this->fetch = $fetch;
        $this->resolve = $resolve;
    }

    /** Syntax only; DNS, file containment, byte limits and actual raster checks remain mandatory in read(). */
    public static function acceptsUrlSyntax(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) { return false; }
        if (!isset($parts['host']) && strpos($url, '/app/assets/img/') === 0) {
            $path = rawurldecode((string) ($parts['path'] ?? ''));
            return strpos($path, chr(0)) === false && preg_match('#(?:^|/)\.\.(?:/|$)#', $path) !== 1;
        }
        return InputFilter::isAllowedPhotoUrl($url)
            && (!isset($parts['port']) || (int) $parts['port'] === (($parts['scheme'] ?? '') === 'https' ? 443 : 80));
    }

    /** @return array{content:string,content_type:string,width:int,height:int} */
    public function read(string $url): array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !self::acceptsUrlSyntax($url)) {
            throw new RuntimeException('pet material image source is unavailable');
        }
        if (!isset($parts['host']) && strpos($url, '/app/assets/img/') === 0) {
            $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 3);
            $base = realpath($root . '/assets/img');
            $file = realpath($root . substr(rawurldecode((string) ($parts['path'] ?? '')), 4));
            if ($base === false || $file === false || strpos($file, $base . DIRECTORY_SEPARATOR) !== 0
                || !is_file($file) || filesize($file) > self::MAX_BYTES) {
                throw new RuntimeException('pet material image source is unavailable');
            }
            $content = file_get_contents($file);
        } else {
            // Upgrade old first-party HTTP image URLs; never fetch cleartext bytes.
            $host = (string) $parts['host'];
            $target = 'https://' . $host . ($parts['path'] ?? '/')
                . (isset($parts['query']) ? '?' . $parts['query'] : '');
            $ip = $this->address($host);
            $response = $this->fetch !== null
                ? call_user_func($this->fetch, $target, $host, $ip)
                : $this->request($target, $host, $ip);
            if (($response['status'] ?? 0) !== 200) {
                throw new RuntimeException('pet material image source is unavailable');
            }
            $content = $response['content'] ?? null;
        }
        if (!is_string($content) || $content === '' || strlen($content) > self::MAX_BYTES) {
            throw new RuntimeException('pet material image source is unavailable');
        }
        $facts = @getimagesizefromstring($content);
        $mime = is_array($facts) ? ($facts['mime'] ?? '') : '';
        if (!is_array($facts) || $facts[0] < 1 || $facts[1] < 1 || $facts[0] * $facts[1] > 25000000
            || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp'], true)) {
            throw new RuntimeException('pet material image is not a supported raster');
        }
        return ['content'=>$content, 'content_type'=>$mime, 'width'=>$facts[0], 'height'=>$facts[1]];
    }

    public function canDecodePixels(): bool
    {
        return $this->pixelDecoder !== null || (function_exists('imagecreatefromstring') && function_exists('imagedestroy'));
    }

    public function pixelsDecode(string $content): bool
    {
        if ($this->pixelDecoder !== null) { return call_user_func($this->pixelDecoder, $content) === true; }
        if (!$this->canDecodePixels()) { throw new RuntimeException('pet material image decoder is unavailable'); }
        $image = @imagecreatefromstring($content);
        if ($image === false) { return false; }
        imagedestroy($image);
        return true;
    }

    private function address(string $host): string
    {
        if (isset($this->addresses[$host])) { return $this->addresses[$host]; }
        $records = $this->resolve !== null ? call_user_func($this->resolve, $host) : @dns_get_record($host, DNS_A + DNS_AAAA);
        $first = '';
        foreach (is_array($records) ? $records : [] as $record) {
            $ip = (string) ($record['ip'] ?? $record['ipv6'] ?? '');
            if ($ip === '') { continue; }
            $packed = @inet_pton($ip);
            if (is_string($packed) && strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat(chr(0), 10) . chr(255) . chr(255)) {
                throw new RuntimeException('pet material image address is unavailable');
            }
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new RuntimeException('pet material image address is unavailable');
            }
            if ($first === '') { $first = $ip; }
        }
        if ($first === '') { throw new RuntimeException('pet material image address is unavailable'); }
        return $this->addresses[$host] = $first;
    }

    /** @return array{status:int,content:string} */
    private function request(string $url, string $host, string $ip): array
    {
        if (!function_exists('curl_init')) { throw new RuntimeException('pet material image transport is unavailable'); }
        $curl = curl_init($url);
        if ($curl === false) { throw new RuntimeException('pet material image transport is unavailable'); }
        $content = '';
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER=>false, CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROXY=>'',
            CURLOPT_CONNECTTIMEOUT=>3, CURLOPT_TIMEOUT=>10, CURLOPT_NOSIGNAL=>true,
            CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_RESOLVE=>[$host . ':443:' . (strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip)],
            CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use (&$content): int {
                if (strlen($content) + strlen($chunk) > self::MAX_BYTES) { return 0; }
                $content .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        if ($ok === false) { throw new RuntimeException('pet material image transport is unavailable'); }
        return ['status'=>$status, 'content'=>$content];
    }
}
