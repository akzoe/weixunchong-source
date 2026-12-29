<?php

require_once __DIR__ . '/../core/modules/UploadAuthorization/UploadToken.php';
require_once __DIR__ . '/../core/modules/ImageUpload/ImageUpload.php';

class UploadController extends Controller
{
    private ImageUpload $imageUpload;

    public function __construct(Request $request, ?ImageUpload $imageUpload = null)
    {
        $this->imageUpload = $imageUpload ?? new ImageUpload();
        parent::__construct($request);
    }

    /** 兼容旧 API 上传入口，保持原有 CSRF、限流和身份分流顺序。 */
    public function apiImage(array $params): Response
    {
        unset($params);
        CsrfProtection::verifyOrDie();
        if ($response = $this->rateLimit('api_upload', 5)) {
            return $response;
        }

        return Auth::isLoggedIn() ? $this->image() : $this->h5Image();
    }

    /** 处理图片上传（需登录） */
    public function image(): Response
    {
        CsrfProtection::verifyOrDie();

        $openid = Auth::getCurrentOpenId();
        if ($openid === null || $openid === '') {
            return $this->error('请先登录', 401);
        }
        if ($this->isRateLimitExceeded('upload_image', 5, 60)) {
            return $this->error('上传过于频繁，请稍后再试', 429);
        }

        return $this->handleUpload('wechat', $openid);
    }

    /** H5 图片上传（无需登录） */
    public function h5Image(): Response
    {
        try {
            CsrfProtection::verifyOrDie();

            $uploadToken = (string) $this->request->post('upload_token', '');
            if (!UploadToken::verifyH5Token($uploadToken)) {
                return $this->error('上传凭证无效，请刷新页面重试', 403);
            }

            if ($this->isRateLimitExceeded('upload_h5', 25, 60)) {
                return $this->error('上传过于频繁，请稍后再试', 429);
            }

            // IP 级小时上限（防止清 Session 绕过）
            if ($this->isRateLimitExceeded('upload_h5_hourly', 99, 3600)) {
                return $this->error('上传次数超限，请一小时后再试', 429);
            }

            $now = time();
            $timestamps = $_SESSION['upload_timestamps'] ?? [];
            $timestamps = array_filter($timestamps, fn($ts) => ($now - $ts) < ConfigLoader::getTimeout('rate_limit.upload_tracking', 3600));

            if (count($timestamps) >= 99) {
                return $this->error('上传次数超限，请一小时后再试', 429);
            }

            $timestamps[] = $now;
            $_SESSION['upload_timestamps'] = $timestamps;

            return $this->handleUpload('user');
        } catch (Throwable $e) {
            Logger::channel('default')->error('[UploadController::h5Image] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString());
            return $this->error('上传失败，请稍后再试', 500);
        }
    }

    private function handleUpload(string $subDir, ?string $openid = null): Response
    {
        $img = $this->request->post('imgbase64');
        if (empty($img)) {
            return $this->error('缺少图片数据', 400);
        }

        $result = $this->imageUpload->upload($img, $subDir, $openid);
        if ($result['error']) {
            return $this->error($result['error'], $result['status']);
        }

        return $this->json(['src' => $result['url']]);
    }

}
