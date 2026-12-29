<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ViewSecurityTest extends TestCase
{
    private ?string $tempDir = null;

    public function testTrustedHtmlReturnsInternalFragmentWithoutEscaping(): void
    {
        self::assertSame('<strong>ok</strong>', View::trustedHtml('<strong>ok</strong>'));
        self::assertSame('', View::trustedHtml(null));
    }

    public function testMunicipalityLostAreaStoresThreeSegmentsAndDisplaysTwo(): void
    {
        self::assertSame('北京市 北京市 朝阳区', View::lostAreaStored('北京市 朝阳区'));
        self::assertSame('北京市 北京市 朝阳区', View::lostAreaStored('北京市 北京市 朝阳区'));
        self::assertSame('广东省 清远市 清城区', View::lostAreaStored('广东省 清远市 清城区'));
        self::assertSame('北京市 朝阳区', View::lostAreaDisplay('北京市 北京市 朝阳区'));
        self::assertSame('广东省 清远市 清城区', View::lostAreaDisplay('广东省 清远市 清城区'));
        self::assertSame('', View::lostAreaDisplay(null));
    }

    protected function tearDown(): void
    {
        if ($this->tempDir !== null) {
            $this->removeDirectory($this->tempDir);
            $this->tempDir = null;
        }

        $config = ConfigLoader::load('app');
        View::init($config['view']);

        parent::tearDown();
    }

    public function testRenderPartialRejectsTraversalOutsideViewRoot(): void
    {
        $paths = $this->createViewSandbox();
        file_put_contents($paths['outside'] . '/secret.php', 'secret');
        View::init(['path' => $paths['views'], 'layout' => 'layouts/base']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/视图路径越界|视图文件不存在/');

        View::renderPartial('../outside/secret');
    }

    public function testRenderPartialRejectsSymlinkEscapingViewRoot(): void
    {
        if (!function_exists('symlink')) {
            $this->markTestSkipped('symlink is unavailable');
        }

        $paths = $this->createViewSandbox();
        file_put_contents($paths['outside'] . '/secret.php', 'secret');

        if (!symlink($paths['outside'] . '/secret.php', $paths['views'] . '/linked.php')) {
            $this->markTestSkipped('symlink creation failed');
        }

        View::init(['path' => $paths['views'], 'layout' => 'layouts/base']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/视图路径越界/');

        View::renderPartial('linked');
    }

    public function testTraversalExceptionMessageKeepsPrefixThenCandidatePath(): void
    {
        if (!function_exists('symlink')) {
            $this->markTestSkipped('symlink is unavailable');
        }

        $paths = $this->createViewSandbox();
        file_put_contents($paths['outside'] . '/secret.php', 'secret');

        if (!symlink($paths['outside'] . '/secret.php', $paths['views'] . '/linked.php')) {
            $this->markTestSkipped('symlink creation failed');
        }

        View::init(['path' => $paths['views'], 'layout' => 'layouts/base']);

        // 消息格式：'视图路径越界: ' + 候选路径。前缀缺失/路径缺失都会让
        // 运维定位不到被拦的文件。
        try {
            View::renderPartial('linked');
            self::fail('expected traversal rejection');
        } catch (RuntimeException $e) {
            self::assertStringStartsWith('视图路径越界: ', $e->getMessage());
            self::assertStringContainsString('linked.php', $e->getMessage());
        }
    }

    public function testRenderPartialDoesNotAllowDataToOverrideInternalIncludePath(): void
    {
        $paths = $this->createViewSandbox();
        file_put_contents($paths['views'] . '/safe.php', '<?php echo $message;');
        file_put_contents($paths['outside'] . '/evil.php', 'evil');
        View::init(['path' => $paths['views'], 'layout' => 'layouts/base']);

        $html = View::renderPartial('safe', [
            'file' => $paths['outside'] . '/evil.php',
            'message' => 'safe',
        ]);

        $this->assertSame('safe', $html);
    }

    /**
     * @return array{views:string,outside:string}
     */
    private function createViewSandbox(): array
    {
        $base = APP_ROOT . '/tmp';
        if (!is_dir($base)) {
            mkdir($base, 0777, true);
        }

        $this->tempDir = $base . '/' . date('Ymd_His') . '_view_security_' . bin2hex(random_bytes(4));
        $views = $this->tempDir . '/views';
        $outside = $this->tempDir . '/outside';
        mkdir($views, 0777, true);
        mkdir($outside, 0777, true);

        return [
            'views' => $views,
            'outside' => $outside,
        ];
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
