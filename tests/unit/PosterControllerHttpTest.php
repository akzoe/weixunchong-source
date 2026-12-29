<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/PosterController.php';

/**
 * PosterController::page 的公开 SEO/分享契约：og:image 必须是绝对地址、
 * canonical 指向 /page/{order}.html、页面可索引（noindex=false）、
 * 且加载 poster-photo-recovery.js。
 */
final class PosterControllerHttpTest extends TestCase
{
    private const ORDER = '202607281234567890';

    protected function setUp(): void
    {
        parent::setUp();
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/poster/page?order=' . self::ORDER;
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_HOST'] = 'localhost';
    }

    public function testPageRendersShareMetaCanonicalAndScripts(): void
    {
        $poster = new PublicPoster(static function (): array {
            return self::posterRow(['pay_photos' => '["https://img.weixunchong.com/pet-a.jpg"]']);
        });
        $controller = new PosterController(new Request(), $poster);

        $response = $controller->page(['order' => self::ORDER]);
        $html = $this->body($response);

        self::assertSame(200, $this->statusOf($response));
        // L31：pageTitle = shareTitle
        self::assertStringContainsString('急寻', $html);
        self::assertStringContainsString('<title>急寻', $html);
        // L34：og:image = 主图绝对地址（NotIdentical/Ternary 会回退成空/logo）
        self::assertStringContainsString('og:image" content="' . htmlspecialchars(Config::toAbsoluteUrl($poster->load(self::ORDER)['primaryPhoto']), ENT_QUOTES, 'UTF-8') . '"', $html);
        self::assertStringNotContainsString('img.weixunchong.com/pet-a.jpg', $html);
        // canonical 指向公开短链而非内部 /app/poster 路径
        self::assertStringContainsString('canonical" href="' . Config::getSiteUrl('/page/' . self::ORDER . '.html') . '"', $html);
        // L37：noindex=false → 不得出现 robots noindex
        self::assertStringNotContainsString('noindex,nofollow', $html);
        // L39：海报恢复脚本必须在 extraJs
        self::assertStringContainsString('js/pages/poster-photo-recovery.js', $html);
        self::assertStringContainsString('js/pages/poster-public.js', $html);
    }

    public function testPageWithoutPhotoFallsBackToLogoOgImage(): void
    {
        $controller = new PosterController(new Request(), new PublicPoster(static function (): array {
            return self::posterRow(['pay_photos' => '']);
        }));

        $response = $controller->page(['order' => self::ORDER]);
        $html = $this->body($response);

        self::assertStringContainsString('og:image" content="https://www.weixunchong.com/app/assets/img/logo.png"', $html);
        self::assertStringNotContainsString('noindex,nofollow', $html);
    }

    public function testPageReturns404ForMissingOrder(): void
    {
        $controller = new PosterController(new Request(), new PublicPoster(static function (): ?array {
            return null;
        }));

        $response = $controller->page(['order' => self::ORDER]);
        self::assertSame(404, $this->statusOf($response));
    }

    /** @param array<string,mixed> $overrides */
    private static function posterRow(array $overrides): array
    {
        return $overrides + [
            'order_number' => self::ORDER,
            'pay_species' => 'CAT',
            'pay_petname' => 'Mochi',
            'pay_pettype' => '英短',
            'pay_petsex' => '公',
            'pay_petsize' => '小',
            'pay_furcolor' => '灰',
            'pay_losttime' => '2026-07-20 10:00:00',
            'pay_lostarea' => '上海 浦东',
            'pay_lostlocation' => '南门',
            'pay_number' => '13800138000',
            'pay_content' => '灰猫走失，酬谢。',
            'pay_photos' => '',
            'ai_polished_text' => '',
        ];
    }

    use ReadsTestResponse;

    private function body(Response $response): string
    {
        return (string) wxc_test_accessible(new ReflectionProperty(Response::class, 'content'))->getValue($response);
    }
}
