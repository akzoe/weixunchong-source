<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/HomeController.php';

final class HomeControllerSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        EnvConfig::override('DEBUG_MODE', false);
        EnvConfig::override('DEBUG_AUTO_LOGIN', false);
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        // EnvDetector::detect() 有进程级静态缓存，前面测试的 UA 会泄漏进来
        wxc_test_accessible(new ReflectionProperty(EnvDetector::class, 'cached'))->setValue(null, null);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        $_SESSION = [];
        EnvConfig::resetForTesting();
        parent::tearDown();
    }

    public function testHomeIndexContractProvidesPlansLoginStateAdminRoleAndUploadToken(): void
    {
        $src = (string) file_get_contents(APP_ROOT . '/controllers/HomeController.php');

        self::assertStringContainsString("'plans' => ConfigLoader::getPurchasePlans()", $src);
        self::assertStringContainsString('$openid = Auth::getCurrentOpenId()', $src);
        self::assertStringContainsString("'adminDashboardUrl' => " . '$adminDashboardUrl', $src);
        self::assertStringContainsString("'isLoggedIn' => " . '$openid !== null', $src);
        self::assertStringContainsString('EnvDetector::isWechat()', $src);
        self::assertStringContainsString('/app/login/start?return=', $src);
        self::assertStringContainsString("'h5UploadToken' => UploadToken::issueH5Token()", $src);
        self::assertStringContainsString('HomePrefillService::getRaw()', $src);
        self::assertStringContainsString("'homePrefill'", $src);
        self::assertStringNotContainsString('tencentMapKey', $src);
    }

    /**
     * 行为级渲染契约：jsData/extraJs/pageTitle 缺失会静默破坏上传/城市选择等首页能力，
     * 纯源码断言无法兜底——必须真实渲染一次。
     */
    public function testHomeIndexRendersUploadTokenAssetsAndTitle(): void
    {
        require_once APP_ROOT . '/controllers/HomeController.php';
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        $response = (new HomeController(new Request()))->index([]);
        $html = (string) wxc_test_accessible(new ReflectionProperty(Response::class, 'content'))->getValue($response);

        // jsData.h5UploadToken（L20 ArrayItemRemoval）—— data-json 经 htmlspecialchars 输出
        self::assertStringContainsString('h5UploadToken', $html);
        self::assertStringContainsString('draftScope', $html);
        self::assertStringContainsString('id="homePlanstandard"', $html);
        self::assertStringContainsString('id="homePlanenhanced"', $html);
        self::assertStringContainsString('¥198', $html);
        self::assertStringContainsString('服务期 3 天', $html);
        self::assertStringContainsString('服务期 7 天', $html);
        $header = strstr($html, '<form id="buyForm"', true);
        self::assertIsString($header);
        self::assertStringContainsString('<h2 id="home-hero-title">制作寻宠启事</h2>', $header);
        self::assertStringNotContainsString('class="home-pets"', $header);
        self::assertStringNotContainsString('href="#homeStepPlan"', $header);
        self::assertStringContainsString('选择类型', $html);
        self::assertStringContainsString('选择工具包', $html);
        self::assertStringContainsString('权益对比', $html);
        self::assertStringContainsString('class="app-home-submit-price">¥138</span>', $html);
        self::assertStringContainsString('for="photoInput"', $html);
        self::assertStringContainsString('for="homeDescription"', $html);
        self::assertSame(['standard', 'enhanced'], array_keys(ConfigLoader::getPurchasePlans()));
        self::assertSame(198, ConfigLoader::getPlans('enhanced')['price']);
        self::assertStringContainsString('寻宠指南电子书', $html);
        foreach (['收录提交', '朋友圈广告体验', 'AI图片微调', 'AI润色', '优先处理'] as $promise) {
            self::assertStringNotContainsString($promise, $html);
        }
        // pageTitle（L30 ArrayItemRemoval）
        self::assertStringContainsString('<title>微寻宠 - 同城寻猫寻狗AI工具｜海报·网页·传单一键生成</title>', $html);
        // extraJs 首项 lrz（L34 ArrayItemRemoval）与页面主脚本
        self::assertStringContainsString('weui/js/lrz.min.js', $html);
        self::assertStringContainsString('js/pages/home.js', $html);
    }

    public function testHomeNoLongerExposesRetiredNearbyBroadcastEndpoint(): void
    {
        $src = (string) file_get_contents(APP_ROOT . '/controllers/HomeController.php');
        $routes = (string) file_get_contents(APP_ROOT . '/config/routes/home.php');

        self::assertStringNotContainsString('fetchTopInfo', $src);
        self::assertStringNotContainsString('findActiveByCity', $src);
        self::assertStringNotContainsString('/home/top-info', $routes);
    }
}
