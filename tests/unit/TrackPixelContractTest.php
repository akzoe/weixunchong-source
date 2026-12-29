<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * track.php PV 像素防护契约（W7-6）。
 *
 * 公开埋点不得成为日志注入或磁盘填充面；本测试锁定源码层防线存在，
 * 不发起真实 HTTP 请求。
 */
final class TrackPixelContractTest extends TestCase
{
    private function trackSource(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/track.php');
    }

    public function testTrackPixelRequiresSanitizedPageParameter(): void
    {
        $source = $this->trackSource();

        self::assertStringContainsString("!isset(\$_GET['page'])", $source);
        self::assertStringContainsString("preg_replace('/[^a-z0-9_-]/i', '', trim(\$_GET['page']))", $source);
    }

    public function testTrackPixelAppliesPerIpRateLimit(): void
    {
        $source = $this->trackSource();

        self::assertStringContainsString('RateLimiter::check', $source);
        self::assertStringContainsString("'track_' . \$ip", $source);
        self::assertStringContainsString('http_response_code(429)', $source);
    }

    public function testTrackPixelStripsControlCharactersFromUserAgent(): void
    {
        $source = $this->trackSource();

        self::assertStringContainsString('str_replace(["\\r", "\\n"], \' \', $ua)', $source);
        self::assertStringContainsString('strlen($ua) > 512', $source);
    }

    public function testTrackPixelReturnsTransparentGif(): void
    {
        $source = $this->trackSource();

        self::assertStringContainsString("header('Content-Type: image/gif')", $source);
        self::assertStringContainsString("base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7')", $source);
    }
}
