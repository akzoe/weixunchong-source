<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/UploadController.php';
require_once APP_ROOT . '/core/modules/ImageUpload/ImageUpload.php';

/**
 * ImageUpload::upload 行为单测（发布页上传链路 · 类型校验）
 *
 * 只覆盖 COS 之前的校验分支：格式/大小/MIME 嗅探/openid 格式，均不触网。
 * 正向全链路（真实 COS 上传）归 E2E。
 */
final class UploadImageValidationTest extends TestCase
{
    /** 标准 1x1 透明 PNG（合法图片，用于验证校验层可通过） */
    private const ONE_PIXEL_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    public function testAuthenticatedEntryUsesOneValidatedOpenidSnapshot(): void
    {
        $method = wxc_test_accessible(new ReflectionMethod(UploadController::class, 'image'));
        $lines = file((string) $method->getFileName());
        self::assertIsArray($lines);
        $source = implode('', array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1
        ));

        self::assertStringNotContainsString('Auth::isLoggedIn()', $source);
        self::assertSame(1, substr_count($source, 'Auth::getCurrentOpenId()'));
        self::assertMatchesRegularExpression(
            '/\$openid\s*=\s*Auth::getCurrentOpenId\(\);\s*if \(\$openid === null \|\| \$openid === \'\'\)/',
            $source
        );
        self::assertStringContainsString("handleUpload('wechat', \$openid)", $source);
    }

    public function testRejectsNonDataUriInput(): void
    {
        $result = $this->process('hello-not-a-data-uri');

        self::assertSame('Invalid image format', $result['error']);
        self::assertSame(400, $result['status']);
    }

    public function testRejectsEmptyOrInvalidBase64Payload(): void
    {
        $result = $this->process('data:image/png;base64,%%%%invalid%%%%');

        self::assertSame('图片数据为空或无效', $result['error']);
        self::assertSame(400, $result['status']);
    }

    public function testRejectsPayloadOverTenMegabytes(): void
    {
        $oversized = 'data:image/png;base64,' . base64_encode(str_repeat('x', 10 * 1024 * 1024 + 1));

        $result = $this->process($oversized);

        self::assertSame('图片大小超过限制（最大10MB）', $result['error']);
        self::assertSame(400, $result['status']);
    }

    public function testRejectsNonWhitelistedMimeSniff(): void
    {
        $textPayload = 'data:image/png;base64,' . base64_encode('plain text pretending to be png');

        $result = $this->process($textPayload);

        self::assertStringContainsString('图片格式不支持', (string) $result['error']);
        self::assertSame(400, $result['status']);
    }

    /** JPEG 嗅探通过但不是可解码图：须在 COS 之前被 getimagesize 挡住。 */
    public function testRejectsJpegMimeThatIsNotADecodableImage(): void
    {
        $payload = 'data:image/jpeg;base64,' . base64_encode("\xff\xd8\xff\xe0" . str_repeat("\x00", 32));

        $result = $this->process($payload);

        self::assertSame('图片数据无效', $result['error']);
        self::assertSame(400, $result['status']);
    }

    /** 声明 heic 但 payload 非 HEIF：兜底嗅探须拒绝伪装 */
    public function testRejectsFakeHeicDeclarationWithoutHeifBrand(): void
    {
        $fakeHeic = 'data:image/heic;base64,' . base64_encode('random-bytes-without-ftyp-brand');

        $result = $this->process($fakeHeic);

        self::assertStringContainsString('图片格式不支持', (string) $result['error']);
        self::assertSame(400, $result['status']);
    }

    /** 合法 PNG 能通过 MIME/图片有效性校验层，在 COS 之前因 openid 格式非法被拦（不触网） */
    public function testValidPngPassesTypeChecksThenRejectsMalformedOpenid(): void
    {
        $result = $this->process('data:image/png;base64,' . self::ONE_PIXEL_PNG, 'wechat', 'bad openid with spaces!');

        self::assertSame('Server error', $result['error']);
        self::assertSame(500, $result['status']);
    }

    /** @return array<string, array{0:string,1:bool}> */
    public static function heifBrandProvider(): array
    {
        return [
            'heic brand'    => ["\x00\x00\x00\x18ftypheic\x00\x00\x00\x00", true],
            'mif1 brand'    => ["\x00\x00\x00\x18ftypmif1\x00\x00\x00\x00", true],
            'mp4 brand'     => ["\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00", false],
            'exactly 12-byte heif' => ["\x00\x00\x00\x18ftypheic", true],
            'too short'     => ["\x00\x00\x00", false],
            'no ftyp magic' => [str_repeat("\x00", 16), false],
        ];
    }

    /** @dataProvider heifBrandProvider */
    public function testHeifPayloadSniffMatchesOnlyAllowedBrands(string $payload, bool $expected): void
    {
        $result = $this->process(
            'data:image/heic;base64,' . base64_encode($payload),
            'wechat',
            'bad openid with spaces!'
        );

        self::assertSame($expected ? '此图片格式暂不支持，请先转换为 JPG 或 PNG 后上传。' : '图片格式不支持，仅支持 JPG/PNG/GIF/BMP/WebP', $result['error']);
    }

    /**
     * 变异测试补缺：拒绝非白名单 MIME 时的审计日志必须记录
     * 「[ImageUpload] 服务端检测到不允许的 MIME: <嗅探值>」完整前缀+取值顺序——
     * 拼接顺序/操作数丢失/调用移除都会让审计面静默失真。
     */
    public function testLogsDetectedMimeWhenRejectingDisallowedType(): void
    {
        $logDir = $this->redirectLogs();
        try {
            $textPayload = 'data:image/png;base64,' . base64_encode('plain text pretending to be png');
            $result = $this->process($textPayload);
            self::assertSame(400, $result['status']);

            $log = (string) @file_get_contents($logDir . '/default.log');
            self::assertStringContainsString(
                '[ImageUpload] 服务端检测到不允许的 MIME: text/plain',
                $log,
                '审计日志须含完整前缀与嗅探到的 MIME（顺序为 prefix.mime）'
            );
        } finally {
            $this->restoreLogs();
        }
    }

    /**
     * 变异测试补缺：非法 openid 的审计日志必须记录
     * 「[ImageUpload] Invalid openid format: <脱敏值>」——脱敏值必须跟在前缀之后。
     */
    public function testLogsSanitizedOpenidOnInvalidFormat(): void
    {
        $logDir = $this->redirectLogs();
        try {
            $openid = 'bad openid with spaces!';
            $result = $this->process('data:image/png;base64,' . self::ONE_PIXEL_PNG, 'wechat', $openid);
            self::assertSame('Server error', $result['error']);

            $expected = 'openid#' . substr(hash('sha256', $openid), 0, 12);
            $log = (string) @file_get_contents($logDir . '/default.log');
            self::assertStringContainsString(
                '[ImageUpload] Invalid openid format: ' . $expected,
                $log,
                '审计日志须含前缀+脱敏 openid（顺序为 prefix.sanitized）'
            );
        } finally {
            $this->restoreLogs();
        }
    }

    private function redirectLogs(): string
    {
        $dir = sys_get_temp_dir() . '/wxc_imgupload_log_' . bin2hex(random_bytes(4));
        \Logger::setLogDir($dir);
        return $dir;
    }

    private function restoreLogs(): void
    {
        \Logger::reset();
    }

    /** @return array{error: ?string, status: int, url: ?string} */
    private function process(string $base64Input, string $subDir = 'user', ?string $openid = null): array
    {
        $upload = new ImageUpload(static function (): array {
            return ['error' => null, 'status' => 200, 'url' => 'https://upload.test/image'];
        });
        return $upload->upload($base64Input, $subDir, $openid);
    }
}
