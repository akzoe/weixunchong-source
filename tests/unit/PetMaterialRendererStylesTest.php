<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/subprocess.php';

final class PetMaterialRendererStylesTest extends TestCase
{
    private const STYLES = ['weui/css/weui.css', 'weui/css/weuix.css', 'css/common.css'];

    /** @dataProvider phoneStyles */
    public function testPhoneValidatesStylesWithoutPreparingCssUris(array $styles, string $expected): void
    {
        // 隔离 APP_ROOT：用探针模板观察收到的 URI，不改真实样式或模板。
        $root = sys_get_temp_dir() . '/wxc_phone_styles_' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($root, 0700));
        try {
            foreach (['assets/weui/css', 'assets/css', 'assets/js/pages', 'views/pages/poster'] as $dir) {
                mkdir($root . '/' . $dir, 0700, true);
            }
            foreach ($styles as $path => $content) {
                file_put_contents($root . '/assets/' . $path, $content);
            }
            file_put_contents($root . '/assets/js/pages/material-render-check.js', 'void 0;');
            file_put_contents($root . '/views/pages/poster/phone.php', '<?php echo count($artifactCssUris);');

            $code = '<?php define("APP_ROOT", ' . var_export($root, true) . '); require '
                . var_export(APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php', true) . ';';
            $result = wxc_test_run_php($code . <<<'PHP'
ini_set('display_errors', 'stderr');
$html = new ReflectionMethod(PetMaterialRenderer::class, 'html');
$html->setAccessible(true);
try {
    echo $html->invoke(new PetMaterialRenderer(), PetMaterialDelivery::MATERIAL_PHONE, []);
} catch (RuntimeException $e) {
    echo $e->getMessage();
}
PHP
            );
            self::assertSame(0, $result['code'], $result['stderr']);
            self::assertSame($expected, $result['stdout'], $result['stderr']);
        } finally {
            $files = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
            foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($root);
        }
    }

    public static function phoneStyles(): array
    {
        $styles = array_fill_keys(self::STYLES, 'a{}');
        $cases = ['valid' => [$styles, '0']];
        foreach (self::STYLES as $path) {
            $cases['empty ' . $path] = [[$path => ''] + $styles, 'pet material styles are unavailable'];
            $cases['missing ' . $path] = [array_diff_key($styles, [$path => true]), 'pet material styles are unavailable'];
        }
        return $cases;
    }
}
