<?php
/**
 * 首页控制器
 */

require_once __DIR__ . '/../core/modules/UploadAuthorization/UploadToken.php';

class HomeController extends Controller
{
    /** @SuppressWarnings(PHPMD.UnusedFormalParameter) */
    public function index(array $params): Response
    {
        $openid = Auth::getCurrentOpenId();
        if ($openid === null && EnvDetector::isWechat()) {
            return $this->redirect('/app/login/start?return=' . rawurlencode('/app/'));
        }

        $adminDashboardUrl = $openid !== null ? $this->adminDashboardUrlForOpenid($openid) : '';

        $jsData = [
            'h5UploadToken' => UploadToken::issueH5Token(),
            'draftScope' => Auth::currentDraftScope(),
        ];
        $homePrefill = HomePrefillService::getRaw();
        if ($homePrefill !== null) {
            unset($homePrefill['captured_at']);
            $jsData['homePrefill'] = $homePrefill;
        }

        return $this->view('pages/home/index', [
            'pageTitle' => '微寻宠 - 同城寻猫寻狗AI工具｜海报·网页·传单一键生成',
            'pageDescription' => '同城寻猫寻狗 AI 工具，生成海报、寻宠网页和 PDF 传单，供您自行分享到朋友圈与社群。',
            'bodyClass' => 'home-body',
            'extraJs' => [
                'weui/js/lrz.min.js',
                'weui/js/picker.city.js',
                'js/components/textarea-counter.js',
                'js/components/photo-uploader.js',
                'js/components/photo-preview.js',
                'js/components/form-validation.js',
                'js/pages/publish-city-picker.js',
                'js/pages/home.js',
            ],
            'plans' => ConfigLoader::getPurchasePlans(),
            'adminDashboardUrl' => $adminDashboardUrl,
            'isLoggedIn' => $openid !== null,
            'jsData' => $jsData,
        ]);
    }
}
