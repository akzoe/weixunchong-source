<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;
require_once APP_ROOT . '/controllers/PosterController.php';

final class LegacyPublicPhotoPrivacyTest extends TestCase
{
    private const ORDER = '20261018070000abcdef01';
    private const OWNER = 'o123456789012345678901234567';

    protected function setUp(): void
    {
        parent::setUp();
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        $_GET = []; $_POST = []; $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/poster/page/' . self::ORDER;
        $_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    private function row(string $order = self::ORDER): array
    {
        return [
            'order_number' => $order, 'pay_species' => 'CAT', 'pay_petname' => '测试宠物',
            'pay_pettype' => '家猫', 'pay_petsex' => '母', 'pay_petsize' => '中型',
            'pay_furcolor' => '橘白', 'pay_losttime' => '2026-10-01', 'pay_lostarea' => '测试城区',
            'pay_lostlocation' => '测试公园', 'pay_number' => '13800138000', 'pay_content' => '佩戴红色项圈',
            'pay_photos' => json_encode(['https://img.weixunchong.com/uploads/images/' . self::OWNER . '/pet.jpg']),
            'ai_polished_text' => '',
        ];
    }

    public function testLegacyHtmlAndShareMetadataNeverExposeUploadOwnerPath(): void
    {
        $poster = new PublicPoster(function (): array { return $this->row(); });
        $response = (new PosterController(new Request(), $poster))->page(['order' => self::ORDER]);
        $body = (string) wxc_test_accessible(new ReflectionProperty(Response::class, 'content'))->getValue($response);
        self::assertStringNotContainsString(self::OWNER, $body);
        self::assertStringNotContainsString('img.weixunchong.com/uploads', $body);
        self::assertStringContainsString('photo=0', $body);
    }

    public function testTenDigitLegacyLocatorDoesNotWidenCurrentPurchaseIdentifierValidation(): void
    {
        self::assertFalse(InputFilter::validateOrderNumber('1234567890'));
        $poster = new PublicPoster(function (): array { return $this->row('1234567890'); });
        self::assertNotNull($poster->load('1234567890'));
    }

    public function testMalformedHistoricPhotoValueUsesHonestMissingPhotoState(): void
    {
        $poster = new PublicPoster(function (): array {
            $row = $this->row(); $row['pay_photos'] = '1'; return $row;
        });
        $data = $poster->load(self::ORDER);
        self::assertSame([], $data['photos']);
        self::assertSame('', $data['primaryPhoto']);
        $response = (new PosterController(new Request(), $poster))->page(['order' => self::ORDER]);
        self::assertSame(200, $this->status($response));
        self::assertStringContainsString('暂无可用照片', $this->body($response));
        self::assertStringNotContainsString('核对照片和地点', $this->body($response));
        self::assertStringNotContainsString('photo=0', $this->body($response));
    }

    private function version(PublicPoster $poster): string
    {
        $data = $poster->load(self::ORDER);
        parse_str((string) parse_url($data['photos'][0], PHP_URL_QUERY), $query);
        return $query['v'];
    }

    private function photoResponse(PublicPoster $poster, array $query): Response
    {
        $_GET = $query;
        return (new PosterController(new Request(), $poster))->page(['order' => self::ORDER]);
    }

    private function status(Response $response): int
    {
        return (int) wxc_test_accessible(new ReflectionProperty(Response::class, 'statusCode'))->getValue($response);
    }

    private function body(Response $response): string
    {
        return (string) wxc_test_accessible(new ReflectionProperty(Response::class, 'content'))->getValue($response);
    }

    public function testPhotoResponseIsBoundedBinaryWithNoOriginalPathOrCache(): void
    {
        $seen = [];
        $bytes = (string) file_get_contents(APP_ROOT . '/assets/img/logo.png');
        $poster = new PublicPoster(function (): array { return $this->row(); },
            static function (string $url) use (&$seen, $bytes): array {
                $seen[] = $url;
                return ['content' => $bytes, 'content_type' => 'image/png'];
            });
        $response = $this->photoResponse($poster, ['photo' => '0', 'v' => $this->version($poster)]);
        self::assertSame(200, $this->status($response));
        self::assertSame($bytes, $this->body($response));
        $headers = wxc_test_accessible(new ReflectionProperty(Response::class, 'headers'))->getValue($response);
        self::assertSame('image/png', $headers['Content-Type']);
        self::assertSame((string) strlen($bytes), $headers['Content-Length']);
        self::assertStringContainsString('no-store', $headers['Cache-Control']);
        self::assertSame('noindex, nofollow', $headers['X-Robots-Tag']);
        self::assertStringContainsString(self::OWNER, $seen[0], 'Only the server-side reader receives the private source locator');
    }

    public function testMalformedPhotoParametersAndWrongVersionNeverFetch(): void
    {
        $fetches = 0;
        $poster = new PublicPoster(function (): array { return $this->row(); }, static function () use (&$fetches): array {
            $fetches++;
            return ['content' => 'fake', 'content_type' => 'image/png'];
        });
        $version = $this->version($poster);
        foreach ([['photo' => [], 'v' => $version], ['photo' => '-1', 'v' => $version],
            ['photo' => '00', 'v' => $version], ['photo' => '999999999999999', 'v' => $version],
            ['photo' => '0', 'v' => []], ['photo' => '0', 'v' => str_repeat('f', 64)],
            ['photo' => '999', 'v' => $version]] as $query) {
            self::assertSame(404, $this->status($this->photoResponse($poster, $query)));
        }
        self::assertSame(0, $fetches);
    }

    public function testRevocationAndPhotoReplacementDuringFetchSuppressTheResponse(): void
    {
        foreach (['closed', 'replaced'] as $change) {
            $changed = false;
            $poster = new PublicPoster(function () use (&$changed, $change): ?array {
                if ($changed && $change === 'closed') { return null; }
                $row = $this->row();
                if ($changed) { $row['pay_photos'] = '["https://img.weixunchong.com/replacement.jpg"]'; }
                return $row;
            }, static function () use (&$changed): array {
                $changed = true;
                return ['content' => 'synthetic-raster', 'content_type' => 'image/png'];
            });
            $response = $this->photoResponse($poster, ['photo' => '0', 'v' => $this->version($poster)]);
            self::assertSame(404, $this->status($response));
            self::assertStringNotContainsString('synthetic-raster', $this->body($response));
        }
    }

    public function testSourceFailuresExposeOnlyRecoverableMessages(): void
    {
        $poster = new PublicPoster(function (): array { return $this->row(); }, static function (): array {
            throw new RuntimeException('private-source-' . self::OWNER);
        });
        $response = $this->photoResponse($poster, ['photo' => '0', 'v' => $this->version($poster)]);
        self::assertSame(503, $this->status($response));
        self::assertStringNotContainsString(self::OWNER, $this->body($response));

        $_GET = [];
        $poster = new PublicPoster(static function (): array { throw new RuntimeException('private database secret'); });
        foreach (['page', 'a4', 'phone'] as $method) {
            $response = (new PosterController(new Request(), $poster))->$method(['order' => self::ORDER]);
            self::assertSame(503, $this->status($response));
            self::assertStringContainsString('503', $this->body($response));
            self::assertStringContainsString('重新加载', $this->body($response));
            self::assertStringNotContainsString('private database secret', $this->body($response));
        }
    }

    public function testRepeatedPhotoReadsAreLimitedWithoutLeakingMoreBytes(): void
    {
        $fetches = 0;
        $poster = new PublicPoster(function (): array { return $this->row(); }, static function () use (&$fetches): array {
            $fetches++;
            return ['content' => 'synthetic-raster', 'content_type' => 'image/png'];
        });
        $version = $this->version($poster);
        for ($index = 0; $index < 60; $index++) {
            self::assertSame(200, $this->status($this->photoResponse($poster, ['photo' => '0', 'v' => $version])));
        }
        $response = $this->photoResponse($poster, ['photo' => '0', 'v' => $version]);
        self::assertSame(429, $this->status($response));
        self::assertSame(60, $fetches);
        self::assertStringNotContainsString('synthetic-raster', $this->body($response));
    }
}
