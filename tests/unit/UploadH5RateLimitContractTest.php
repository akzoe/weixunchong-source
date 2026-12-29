<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * H5 匿名上传滥用面契约（spider T-06 / QXS 饱和与多通道限流）。
 *
 * 验证指标（运维侧仍需 COS 账单告警，本测试只锁代码层防线存在）：
 * - CSRF + 分钟级 rate limit + IP 小时上限 + session 追踪窗口
 */
final class UploadH5RateLimitContractTest extends TestCase
{
    public function testH5UploadUsesLayeredRateLimits(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/controllers/UploadController.php');

        $this->assertStringContainsString('CsrfProtection::verifyOrDie', $source);
        $this->assertStringContainsString("isRateLimitExceeded('upload_h5', 25, 60)", $source);
        $this->assertStringContainsString("isRateLimitExceeded('upload_h5_hourly', 99, 3600)", $source);
        $this->assertStringContainsString('upload_timestamps', $source);
        $this->assertStringContainsString("ConfigLoader::getTimeout('rate_limit.upload_tracking', 3600)", $source);
    }


    public function testH5UploadRequiresSignedPageToken(): void
    {
        $root = dirname(__DIR__, 2);
        $controller = (string) file_get_contents($root . '/controllers/UploadController.php');
        $homeController = (string) file_get_contents($root . '/controllers/HomeController.php');
        $homeJs = (string) file_get_contents($root . '/assets/js/pages/home.js');

        $this->assertStringContainsString('UploadToken::verifyH5Token', $controller);
        $this->assertStringContainsString('UploadToken::issueH5Token', $homeController);
        // 令牌链经共享上传组件：home.js 经 extraFields 注入，组件合入 POST 体
        $uploaderJs = (string) file_get_contents($root . '/assets/js/components/photo-uploader.js');
        $interaction = (string) file_get_contents($root . '/tools/e2e-chrome/groups/front-forms.js');
        $this->assertStringContainsString('upload_token: appData.h5UploadToken', $homeJs);
        $this->assertStringContainsString('opts.extraFields', $uploaderJs);
        $this->assertStringContainsString(
            'uploadTokenMatch',
            $interaction,
            'controlled upload E2E 须观察签名 upload_token，不能在 endpoint mock 中掩盖客户端漏传'
        );
        $this->assertStringContainsString("split('.').length === 3", $interaction);
    }

    public function testCosUploadEnforcesSslVerification(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/core/modules/ImageUpload/ImageUpload.php');
        $controllerSource = (string) file_get_contents(dirname(__DIR__, 2) . '/controllers/UploadController.php');

        $this->assertStringContainsString('CURLOPT_SSL_VERIFYPEER => true', $source);
        $this->assertStringContainsString('CURLOPT_SSL_VERIFYHOST => 2', $source);
        $this->assertStringNotContainsString('CURLOPT_SSL_VERIFYPEER', $controllerSource);
        $this->assertStringNotContainsString('CURLOPT_SSL_VERIFYHOST', $controllerSource);
    }

    public function testSignedUploadTokenRejectsTampering(): void
    {
        require_once dirname(__DIR__, 2) . '/core/modules/UploadAuthorization/UploadToken.php';
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_id('uploadtokentest' . bin2hex(random_bytes(3)));
            session_start();
        }
        $_SESSION = [];

        $token = UploadToken::issueH5Token();
        $this->assertTrue(UploadToken::verifyH5Token($token));
        $this->assertFalse(UploadToken::verifyH5Token($token . 'x'));
    }

    public function testUploadTrackingTimeoutIsConfigured(): void
    {
        $timeouts = require dirname(__DIR__, 2) . '/config/timeouts.php';
        $this->assertArrayHasKey('rate_limit.upload_tracking', $timeouts);
        $this->assertSame(3600, (int) $timeouts['rate_limit.upload_tracking']);
    }
}
