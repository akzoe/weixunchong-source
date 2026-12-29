<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialRenderer.php';

/**
 * PetMaterialRendererCoverageTest —— CLI worker 物料渲染器的刻画性测试。
 *
 * seam 说明：
 *   - 渲染器二进制路径来自 EnvConfig::get('PET_MATERIAL_RENDERER_BIN')，
 *     测试注入 sys_get_temp_dir() 下的 POSIX sh 假 chromium。
 *   - 临时目录固定落在 APP_ROOT/tmp（makeTempDir），渲染后经 removeTree 清理；
 *     tearDown 只清理本测试自有的 sandbox，不清扫其它执行器的在途目录。
 *   - 不可达分支：proc_open 资源创建失败（73-75）、file_put_contents 失败
 *     （34-36，新建 0700 目录恒可写）、makeTempDir mkdir 失败（115-117，
 *     APP_ROOT/tmp 恒可写）、proc_close -1 兼容回退（104-106，PHP 7.4 竞态）。
 */
final class PetMaterialRendererCoverageTest extends TestCase
{
    private string $tmpDir = '';
    private array $previousEnvConfig = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/wxc_pmr_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($this->tmpDir);
        $this->previousEnvConfig = EnvConfig::all();
    }

    protected function tearDown(): void
    {
        EnvConfig::setForTesting($this->previousEnvConfig);
        Logger::reset();
        // Only remove this test's own sandbox. Sweeping all *_pet_material_*
        // directories can delete a live renderer's work in another test run.
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    // ── page 物料：纯 HTML 直出，不触二进制 ─────────────────────────

    public function testPageMaterialReturnsInlineHtmlWithoutRenderer(): void
    {
        // 渲染器二进制缺失也必须能出 page（page 不走 chromium）
        EnvConfig::setForTesting(['PET_MATERIAL_RENDERER_BIN' => '']);

        $result = (new PetMaterialRenderer())->render(PetMaterialDelivery::MATERIAL_PAGE, [
            'pet_name' => '豆豆<"script">',
            'lost_area' => "朝阳区 '或不博'",
            'description' => '走丢于&公园',
        ]);

        self::assertSame('html', $result['extension']);
        self::assertSame('text/html; charset=utf-8', $result['content_type']);
        self::assertSame('managed-delivery-page-html-v2', $result['renderer_version']);
        self::assertStringContainsString('<title>寻宠网页素材</title>', $result['content']);
        // htmlspecialchars(ENT_QUOTES) 必须转义双引号、单引号、尖括号与 &
        self::assertStringContainsString('豆豆&lt;&quot;script&quot;&gt;', $result['content']);
        self::assertStringContainsString('朝阳区 &#039;或不博&#039;', $result['content']);
        self::assertStringContainsString('走丢于&amp;公园', $result['content']);
        self::assertStringNotContainsString('<script>', $result['content']);
    }

    public function testPageMaterialUsesSnapshotDefaults(): void
    {
        EnvConfig::setForTesting(['PET_MATERIAL_RENDERER_BIN' => '']);
        $result = (new PetMaterialRenderer())->render(PetMaterialDelivery::MATERIAL_PAGE, []);
        self::assertStringContainsString('寻找宠物 · 寻宠', $result['content']);
        self::assertStringNotContainsString('/page/', $result['content']);
    }

    // ── 二进制不可用分支 ──────────────────────────────────────────

    public function testNonPageMaterialFailsWhenBinaryUnset(): void
    {
        EnvConfig::setForTesting(['PET_MATERIAL_RENDERER_BIN' => '']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('renderer is unavailable');
        (new PetMaterialRenderer())->render(PetMaterialDelivery::MATERIAL_PHONE, []);
    }

    public function testNonPageMaterialFailsWhenBinaryIsNotAFile(): void
    {
        // 目录不是可执行文件
        EnvConfig::setForTesting(['PET_MATERIAL_RENDERER_BIN' => $this->tmpDir]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('renderer is unavailable');
        (new PetMaterialRenderer())->render(PetMaterialDelivery::MATERIAL_A4, []);
    }

    public function testNonPageMaterialFailsWhenBinaryNotExecutable(): void
    {
        $script = $this->tmpDir . '/noexec.sh';
        file_put_contents($script, "#!/bin/sh\nexit 0\n");
        chmod($script, 0644);
        EnvConfig::setForTesting(['PET_MATERIAL_RENDERER_BIN' => $script]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('renderer is unavailable');
        (new PetMaterialRenderer())->render(PetMaterialDelivery::MATERIAL_PHONE, []);
    }

    public function testNonPageMaterialFailsWhenBinaryPathMissing(): void
    {
        EnvConfig::setForTesting([
            'PET_MATERIAL_RENDERER_BIN' => $this->tmpDir . '/definitely-missing-chromium',
        ]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('renderer is unavailable');
        (new PetMaterialRenderer())->render(PetMaterialDelivery::MATERIAL_A4, []);
    }

    // ── 假 chromium：完整渲染路径 ─────────────────────────────────

    public function testPhoneMaterialRendersPngThroughHeadlessBinary(): void
    {
        $argLog = $this->tmpDir . '/argv.log';
        $bin = $this->makeFakeChromium($argLog, 'ok');
        EnvConfig::setForTesting(['PET_MATERIAL_RENDERER_BIN' => $bin]);

        $result = (new PetMaterialRenderer())->render(PetMaterialDelivery::MATERIAL_PHONE, [
            'pet_name' => '旺财',
            'lost_area' => '海淀区',
            'description' => '金毛，戴红项圈',
        ]);

        self::assertSame('png', $result['extension']);
        self::assertSame('image/png', $result['content_type']);
        self::assertSame('managed-delivery-chromium-v2', $result['renderer_version']);
        self::assertSame('image/png', getimagesizefromstring($result['content'])['mime']);
        $html = (string) file_get_contents($argLog . '.html');
        self::assertStringContainsString('旺财', $html);
        self::assertStringNotContainsString('/page/', $html);
        self::assertStringNotContainsString('src="/app/track.php', $html);

        // 渲染调用必须带安全固化参数：headless + 禁网络 + host-resolver 屏蔽
        $argv = (string) file_get_contents($argLog);
        self::assertStringContainsString('--headless', $argv);
        self::assertStringContainsString('--disable-gpu', $argv);
        self::assertStringContainsString('--host-resolver-rules=MAP * 0.0.0.0', $argv);
        self::assertStringContainsString('--screenshot=', $argv, 'phone 物料必须走 --screenshot= 截图参数');
        self::assertStringContainsString('--dump-dom', $argv);
        self::assertStringContainsString('--window-size=480,302', $argv, '截图高度来自解码完成后的实际测量');
        self::assertStringContainsString('file://', $argv);
        self::assertStringNotContainsString('--print-to-pdf', $argv);
    }

    public function testA4MaterialRendersPdfThroughHeadlessBinary(): void
    {
        $argLog = $this->tmpDir . '/argv.log';
        $bin = $this->makeFakeChromium($argLog, 'ok');
        EnvConfig::setForTesting(['PET_MATERIAL_RENDERER_BIN' => $bin]);

        $result = (new PetMaterialRenderer())->render(PetMaterialDelivery::MATERIAL_A4, [
            'pet_name' => '咪咪',
        ]);

        self::assertSame('pdf', $result['extension']);
        self::assertSame('application/pdf', $result['content_type']);
        self::assertSame('managed-delivery-chromium-v2', $result['renderer_version']);
        self::assertStringContainsString('%PDF-', $result['content']);
        self::assertStringContainsString('咪咪', (string) file_get_contents($argLog . '.html'));

        $argv = (string) file_get_contents($argLog);
        self::assertStringContainsString('--print-to-pdf=', $argv, 'a4 物料必须走 --print-to-pdf= 参数');
        self::assertStringNotContainsString('--screenshot', $argv);
        self::assertStringContainsString('--no-pdf-header-footer', $argv);
        self::assertStringNotContainsString('二维码加载中', (string) file_get_contents($argLog . '.html'));
    }

    /** @dataProvider embeddedMaterialTypes */
    public function testEmbeddedAssetsSurviveTextLimit(string $type): void
    {
        $argLog = $this->tmpDir . '/assets.log';
        EnvConfig::setForTesting(['PET_MATERIAL_RENDERER_BIN' => $this->makeFakeChromium($argLog, 'ok')]);
        $path = '/assets/img/illustrations/clay-pets.webp';
        $image = base64_encode((string) file_get_contents(APP_ROOT . $path));
        self::assertGreaterThan(50000, strlen($image));
        $result = (new PetMaterialRenderer())->render($type, [
            'photos' => array_fill(0, 9, '/app' . $path),
            'pet_name' => '<豆豆>',
        ]);
        $html = $type === 'page' ? $result['content'] : (string) file_get_contents($argLog . '.html');
        self::assertSame(9, substr_count($html, 'src="data:image/webp;base64,' . $image . '"'));
        self::assertStringContainsString('&lt;豆豆&gt;', $html);
        if ($type !== 'phone') {
            foreach (['weui/css/weui.css', 'weui/css/weuix.css', 'css/common.css'] as $file) {
                $css = base64_encode((string) file_get_contents(APP_ROOT . '/assets/' . $file));
                self::assertSame(1, substr_count($html, 'href="data:text/css;base64,' . $css . '"'));
            }
        }
    }

    public static function embeddedMaterialTypes(): array
    {
        return [['page'], ['phone'], ['a4']];
    }

    public function testUnknownMaterialIsRejected(): void
    {
        $argLog = $this->tmpDir . '/argv.log';
        $bin = $this->makeFakeChromium($argLog, 'ok');
        EnvConfig::setForTesting(['PET_MATERIAL_RENDERER_BIN' => $bin]);

        $this->expectException(InvalidArgumentException::class);
        (new PetMaterialRenderer())->render('weird-material', ['pet_name' => 'x']);
    }

    public function testRendererFailureDoesNotLeakProcessOutput(): void
    {
        $bin = $this->makeFakeChromium($this->tmpDir . '/argv.log', 'fail');
        EnvConfig::setForTesting(['PET_MATERIAL_RENDERER_BIN' => $bin]);

        try {
            (new PetMaterialRenderer())->render(PetMaterialDelivery::MATERIAL_PHONE, []);
            self::fail('failing renderer must throw');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('pet material renderer failed', $e->getMessage());
            self::assertStringNotContainsString('fake-chromium-boom', $e->getMessage(), 'renderer stderr may contain source HTML and personal fields');
        }
    }

    public function testRendererFailsWhenBinaryProducesNoArtifact(): void
    {
        $bin = $this->makeFakeChromium($this->tmpDir . '/argv.log', 'empty');
        EnvConfig::setForTesting(['PET_MATERIAL_RENDERER_BIN' => $bin]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('produced no artifact');
        (new PetMaterialRenderer())->render(PetMaterialDelivery::MATERIAL_A4, []);
    }

    /** @dataProvider invalidArtifacts */
    public function testMalformedArtifactsAreNotAcceptedAsSuccess(string $mode,string $material): void
    {
        $bin=$this->makeFakeChromium($this->tmpDir.'/argv.log',$mode);
        EnvConfig::setForTesting(['PET_MATERIAL_RENDERER_BIN'=>$bin]);
        $this->expectException(RuntimeException::class);
        (new PetMaterialRenderer())->render($material,[]);
    }
    public function invalidArtifacts(): array
    {
        return [['cropped',PetMaterialDelivery::MATERIAL_PHONE],['multipage',PetMaterialDelivery::MATERIAL_A4],['badlayout',PetMaterialDelivery::MATERIAL_PHONE]];
    }

    public function testRendererTimesOutOnHungBinary(): void
    {
        $bin = $this->makeFakeChromium($this->tmpDir . '/argv.log', 'hang');
        EnvConfig::setForTesting(['PET_MATERIAL_RENDERER_BIN' => $bin]);

        $startedAt = microtime(true);
        $ticks = [1000.0, 1029.999, 1030.0, 1031.0];
        $ready = $this->tmpDir . '/argv.log';
        $clock = static function () use (&$ticks, $ready, $startedAt): float {
            if (count($ticks) === 3 && !is_file($ready)) {
                return microtime(true) - $startedAt < 5.0 ? 1000.0 : 1100.0;
            }
            return array_shift($ticks) ?? 1100.0;
        };
        try {
            (new PetMaterialRenderer(null, $clock))->render(PetMaterialDelivery::MATERIAL_PHONE, []);
            self::fail('hung renderer must throw');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('timed out', $e->getMessage());
        }
        self::assertSame([1031.0], $ticks, '须在 30 秒整终止，29.999 秒时仍等待');
        self::assertFileExists($ready);
        self::assertLessThan(5.0, microtime(true) - $startedAt, '必须终止挂住的进程');
    }

    // ── helpers ──────────────────────────────────────────────────

    /**
     * 生成 POSIX sh 假 chromium：proc_open 以 argv 数组直起（无 shell），
     * 脚本凭 shebang 执行；env=[] 下 PATH 未注入，只用内建命令与绝对路径。
     * mode: ok|fail|empty|hang
     */
    private function makeFakeChromium(string $argLog, string $mode): string
    {
        $script = $this->tmpDir . '/fake-chromium-' . $mode . '.sh';
        $body = <<<'SH'
#!/bin/sh
mode="__MODE__"
arglog="__ARGLOG__"
printf '%s\n' "$@" >> "$arglog"
src=""
target=""
dump=""
for a in "$@"; do
  case "$a" in
    --screenshot=*) target=${a#--screenshot=} ;;
    --print-to-pdf=*) target=${a#--print-to-pdf=} ;;
    file://*) src=${a#file://} ;;
    --dump-dom) dump=1 ;;
  esac
done
case "$mode" in
  ok|empty|cropped|multipage|badlayout)
    /bin/cp "$src" "$arglog.html"
    if [ "$dump" = 1 ]; then
      if [ "$mode" = badlayout ]; then
        printf '<output id="material-render-check" data-valid="0" data-frame="0" data-width="480">300</output>'
      else
        printf '<output id="material-render-check" data-valid="1" data-frame="0" data-width="480">300</output>'
      fi
    elif [ "$mode" != empty ]; then
      case "$target" in
        *.png) /bin/cp "$arglog.png" "$target" ;;
        *.pdf)
          printf '%%PDF-1.4\n1 0 obj <</Type /Page>> endobj\n' > "$target"
          if [ "$mode" = multipage ]; then printf '2 0 obj <</Type /Page>> endobj\n' >> "$target"; fi
          printf '%%%%EOF\n' >> "$target" ;;
      esac
    fi
    ;;
  fail)
    printf 'fake-chromium-boom\n' >&2
    exit 3
    ;;
  hang)
    exec /bin/sleep 40
    ;;
esac
exit 0
SH;
        $chunk = static function (string $type, string $data): string {
            return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        };
        $png = hex2bin('89504e470d0a1a0a') . $chunk('IHDR', pack('NNCCCCC', 480, $mode === 'cropped' ? 200 : 400, 8, 2, 0, 0, 0))
            . $chunk('IDAT', gzcompress(str_repeat(chr(0) . str_repeat(chr(255), 480 * 3), 400))) . $chunk('IEND', '');
        file_put_contents($argLog . '.png', $png);
        $body = str_replace(['__MODE__', '__ARGLOG__'], [$mode, $argLog], $body);
        file_put_contents($script, $body);
        chmod($script, 0755);
        self::assertTrue(is_executable($script));
        return $script;
    }

}
