<?php

declare(strict_types=1);

require_once __DIR__ . '/../../EnvConfig.php';
require_once __DIR__ . '/../../View.php';
require_once __DIR__ . '/PetMaterialSourceImage.php';

/** @internal Renders immutable material bytes under the CLI worker's control. */
final class PetMaterialRenderer
{
    public const MAX_PHOTOS = 9;
    public const MAX_SOURCE_BYTES = 15728640;
    public const MAX_SOURCE_PIXELS = 50000000;

    private PetMaterialSourceImage $images;

    private Closure $clock;

    public function __construct(?PetMaterialSourceImage $images = null, ?Closure $clock = null)
    {
        $this->images = $images ?? new PetMaterialSourceImage();
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    /** @return array{content:string,extension:string,content_type:string,renderer_version:string} */
    public function render(string $material, array $snapshot): array
    {
        $html = $this->html($material, $snapshot);
        if ($material === PetMaterialDelivery::MATERIAL_PAGE) {
            return [
                'content' => $html,
                'extension' => 'html',
                'content_type' => 'text/html; charset=utf-8',
                'renderer_version' => 'managed-delivery-page-html-v2',
            ];
        }

        $binary = trim((string) EnvConfig::get('PET_MATERIAL_RENDERER_BIN', ''));
        if ($binary === '' || !is_file($binary) || !is_executable($binary)) {
            throw new RuntimeException('pet material renderer is unavailable');
        }

        $suffix = $material === PetMaterialDelivery::MATERIAL_PHONE ? 'png' : 'pdf';
        $contentType = $suffix === 'png' ? 'image/png' : 'application/pdf';
        $dir = $this->makeTempDir();
        $source = $dir . '/material.html';
        $target = $dir . '/material.' . $suffix;
        try {
            if (file_put_contents($source, $html, LOCK_EX) === false) {
                throw new RuntimeException('pet material renderer input write failed');
            }
            chmod($source, 0600);
            $common = [$binary, '--headless', '--disable-gpu', '--no-first-run', '--disable-background-networking',
                '--host-resolver-rules=MAP * 0.0.0.0', '--hide-scrollbars', '--user-data-dir=' . $dir . '/profile',
                '--virtual-time-budget=2000', '--force-device-scale-factor=2'];
            $dom = $this->run(array_merge($common, ['--dump-dom', '--window-size=480,1334', 'file://' . $source]), $dir);
            if (preg_match('~<output\b(?=[^>]*\bid="material-render-check")(?=[^>]*\bdata-valid="1")(?=[^>]*\bdata-frame="([0-9]+)")(?=[^>]*\bdata-width="([0-9]+)")[^>]*>([0-9]+)</output>~', $dom, $measure) !== 1) {
                throw new RuntimeException('pet material renderer could not decode all photographs or fit the page width');
            }
            $frame = (int) $measure[1];
            $width = (int) $measure[2];
            $height = (int) $measure[3];
            if ($height < 1 || $height > 10000 || $width < 320 || $width > 1000 || $frame > 200) {
                throw new RuntimeException('pet material renderer page dimensions are unsupported');
            }
            $arguments = $suffix === 'png'
                ? array_merge($common, ['--screenshot=' . $target, '--window-size=480,' . ($height + $frame + 2), 'file://' . $source])
                : array_merge($common, ['--no-pdf-header-footer', '--print-to-pdf-no-header', '--print-to-pdf=' . $target, 'file://' . $source]);
            $this->run($arguments, $dir);
            $content = @file_get_contents($target);
            if (!is_string($content) || $content === '') {
                throw new RuntimeException('pet material renderer produced no artifact');
            }
            if ($suffix === 'png') {
                $size = @getimagesizefromstring($content);
                $scale = is_array($size) ? $size[0] / $width : 0;
                if (!is_array($size) || ($size['mime'] ?? '') !== 'image/png' || $scale < 1 || $size[1] < $height * $scale) {
                    throw new RuntimeException('pet material renderer produced an invalid or cropped phone image');
                }
            } elseif (strpos($content, '%PDF-') !== 0 || strpos(substr($content, -1024), '%%EOF') === false
                || preg_match_all('~/Type\s*/Page\b~', $content) !== 1) {
                throw new RuntimeException('pet material renderer did not produce a single-page A4 PDF');
            }
            return [
                'content' => $content,
                'extension' => $suffix,
                'content_type' => $contentType,
                'renderer_version' => 'managed-delivery-chromium-v2',
            ];
        } finally {
            $this->removeTree($dir);
        }
    }

    private function html(string $material, array $snapshot): string
    {
        if (!in_array($material, [PetMaterialDelivery::MATERIAL_PAGE, PetMaterialDelivery::MATERIAL_PHONE, PetMaterialDelivery::MATERIAL_A4], true)) {
            throw new InvalidArgumentException('pet material type is unsupported');
        }
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 3);
        $photos = [];
        $totalBytes = 0;
        $totalPixels = 0;
        foreach (array_slice((array) ($snapshot['photos'] ?? []), 0, self::MAX_PHOTOS) as $url) {
            $image = $this->images->read((string) $url);
            $totalBytes += strlen($image['content']);
            $totalPixels += $image['width'] * $image['height'];
            if ($totalBytes > self::MAX_SOURCE_BYTES || $totalPixels > self::MAX_SOURCE_PIXELS) {
                throw new RuntimeException('pet material image bundle is too large');
            }
            $photos[] = 'data:' . $image['content_type'] . ';base64,' . base64_encode($image['content']);
        }
        if (count((array) ($snapshot['photos'] ?? [])) > self::MAX_PHOTOS) {
            throw new RuntimeException('pet material contains too many photographs');
        }
        $css = [];
        foreach (['assets/weui/css/weui.css', 'assets/weui/css/weuix.css', 'assets/css/common.css'] as $file) {
            $bytes = file_get_contents($root . '/' . $file);
            if (!is_string($bytes) || $bytes === '') { throw new RuntimeException('pet material styles are unavailable'); }
            // 手机模板自带样式，仍校验公共 CSS，但不需要它们的 data URI。
            if ($material !== PetMaterialDelivery::MATERIAL_PHONE) {
                $css[] = 'data:text/css;base64,' . base64_encode($bytes);
            }
        }
        $species = (string) ($snapshot['species'] ?? '');
        $data = [
            'managedArtifact'=>true, 'artifactScriptUri'=>'data:text/javascript;base64,' . base64_encode((string) file_get_contents($root . '/assets/js/pages/material-render-check.js')), 'artifactCssUris'=>$css, 'photos'=>$photos, 'primaryPhoto'=>$photos[0] ?? '',
            'species'=>$species === 'CAT' ? '猫咪' : ($species === 'DOG' ? '狗狗' : '宠物'),
            'petName'=>(string) ($snapshot['pet_name'] ?? '寻宠'), 'petType'=>(string) ($snapshot['breed'] ?? ''),
            'petSex'=>(string) ($snapshot['gender'] ?? ''), 'petSize'=>(string) ($snapshot['size'] ?? ''),
            'furColor'=>(string) ($snapshot['color'] ?? ''), 'lostTime'=>(string) ($snapshot['lost_date'] ?? ''),
            'lostArea'=>View::lostAreaDisplay((string) ($snapshot['lost_area'] ?? '')),
            'lostLocation'=>(string) ($snapshot['lost_location'] ?? ''), 'district'=>'',
            'contactName'=>(string) ($snapshot['contact_name'] ?? ''), 'contactPhone'=>(string) ($snapshot['contact_phone'] ?? ''),
            'description'=>(string) ($snapshot['description'] ?? ''), 'orderNumber'=>'', 'publicPageUrl'=>'', 'lostDays'=>0,
        ];
        View::init(['path'=>$root . '/views', 'layout'=>'layouts/base']);
        $view = $material === PetMaterialDelivery::MATERIAL_PHONE ? 'pages/poster/phone'
            : ($material === PetMaterialDelivery::MATERIAL_A4 ? 'pages/poster/a4' : 'artifacts/pet-material');
        return View::renderPartial($view, $data);
    }

    /** @param list<string> $arguments */
    private function run(array $arguments, string $dir): string
    {
        $pipes = [];
        $process = proc_open($arguments, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, ['HOME'=>$dir, 'TMPDIR'=>$dir, 'PATH'=>'/usr/bin:/bin', 'LANG'=>'C.UTF-8']);
        if (!is_resource($process)) {
            throw new RuntimeException('pet material renderer cannot start');
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = ($this->clock)() + 30;
        do {
            $stdout = substr($stdout . (string) stream_get_contents($pipes[1]), -16384);
            $stderr = substr($stderr . (string) stream_get_contents($pipes[2]), -4096);
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if (($this->clock)() >= $deadline) {
                proc_terminate($process, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                throw new RuntimeException('pet material renderer timed out');
            }
            usleep(100000);
        } while (true);
        $stdout = substr($stdout . (string) stream_get_contents($pipes[1]), -16384);
        $stderr = substr($stderr . (string) stream_get_contents($pipes[2]), -4096);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        // PHP 7.4 may return -1 from proc_close() after proc_get_status()
        // already observed the child's real exit code.
        if ($exitCode === -1 && isset($status['exitcode']) && is_int($status['exitcode']) && $status['exitcode'] >= 0) {
            $exitCode = $status['exitcode'];
        }
        if ($exitCode !== 0) {
            throw new RuntimeException('pet material renderer failed with exit code ' . $exitCode);
        }
        return $stdout;
    }

    private function makeTempDir(): string
    {
        $dir = (defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 3)) . '/tmp/' . date('Ymd_His') . '_pet_material_' . bin2hex(random_bytes(8));
        if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('pet material renderer temp directory unavailable');
        }
        return $dir;
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) { return; }
        foreach (new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS) as $file) {
            if ($file->isLink() || $file->isFile()) { @unlink($file->getPathname()); }
            elseif ($file->isDir()) { $this->removeTree($file->getPathname()); }
        }
        @rmdir($dir);
    }
}
