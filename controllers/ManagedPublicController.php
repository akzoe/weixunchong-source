<?php

require_once __DIR__ . '/../core/modules/PetMaterialDelivery/PetMaterialDelivery.php';
require_once __DIR__ . '/../core/modules/PetMaterialClues/PetMaterialClues.php';
require_once __DIR__ . '/../core/modules/RateLimit/RateLimiter.php';
require_once __DIR__ . '/../core/modules/Csrf/CsrfProtection.php';

/** Managed delivery public page. Legacy order-number posters remain isolated. */
class ManagedPublicController extends Controller
{
    public function show(array $params): Response
    {
        $publicId = (string) ($params['publicId'] ?? '');
        if (array_key_exists('photo', (array) $this->request->query())) {
            return $this->photo($publicId);
        }
        $projection = (new PetMaterialDelivery())->loadPublicProjectionById($publicId);
        $canonicalUrl = 'https://www.weixunchong.com/p/' . $publicId;
        if (($projection['kind'] ?? '') === 'not_found') {
            return $this->errorPage(404, '这个公开页面已关闭', '链接可能已到期、关闭或地址有误。')->header('Cache-Control','no-store');
        }
        if (($projection['kind'] ?? '') === 'recovered') {
            return $this->view('pages/delivery/recovered', [
                'pageTitle' => '已找回 - 微寻宠',
                'canonicalUrl' => $canonicalUrl,
                'noindex' => true,
                'projection' => $projection,
            ])->header('Cache-Control','no-store')->header('X-Robots-Tag','noindex, nofollow');
        }
        return $this->view('pages/delivery/public', [
            'pageTitle' => '寻找' . (string) ($projection['pet_name'] ?: '走失宠物') . ' - 微寻宠',
            'pageDescription' => '寻宠信息由主人主动公开，仅供协助寻找使用。',
            'canonicalUrl' => $canonicalUrl,
            'noindex' => true,
            'projection' => $projection,
            'publicId' => $publicId,
            'clueRetry' => $this->request->query('clue', '') === 'retry',
            'clueReceived' => (string) $this->request->query('clue', '') === '1',
            'clueChallenge' => $this->clueChallengePrompt($publicId),
            'extraJs' => ['js/pages/poster-photo-recovery.js'],
        ])->header('Cache-Control','no-store')->header('X-Robots-Tag','noindex, nofollow');
    }

    private function photo(string $publicId): Response
    {
        $index = $this->request->query('photo', null);
        $version = $this->request->query('v', null);
        if (!is_string($index) || preg_match('/^[0-8]$/', $index) !== 1 || !is_string($version)
            || filter_var($version, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>2147483647]]) === false) {
            return $this->errorPage(404, '照片不可用', '这个公开页面可能已关闭。')->header('Cache-Control', 'no-store');
        }
        $ip = hash('sha256', (string) $this->request->ip());
        if (!RateLimiter::check('public_photo_ip_' . $ip, 120, 60)
            || !RateLimiter::check('public_photo_page_' . hash('sha256', $ip . $publicId), 60, 60)) {
            return (new Response())->status(429)->content('照片请求较多，请稍后重试。')
                ->header('Content-Type','text/plain; charset=utf-8')->header('Retry-After','60')->header('Cache-Control','no-store');
        }
        $photo = (new PetMaterialDelivery())->loadPublicPhotoById($publicId, (int) $index, (int) $version);
        if ($photo['kind'] !== 'photo') {
            return (new Response())->status($photo['kind'] === 'unavailable' ? 503 : 404)->content('照片暂时无法加载，请稍后重试。')
                ->header('Content-Type','text/plain; charset=utf-8')->header('Cache-Control','no-store')
                ->header('X-Robots-Tag','noindex, nofollow');
        }
        return (new Response())->content($photo['content'])->header('Content-Type',$photo['content_type'])
            ->header('Content-Length',(string) strlen($photo['content']))->header('Cache-Control','no-store, max-age=0')
            ->header('X-Robots-Tag','noindex, nofollow');
    }

    public function submitClue(array $params): Response
    {
        $publicId = (string) ($params['publicId'] ?? '');
        CsrfProtection::verifyOrDie('CSRF验证失败，请刷新页面重试', false);
        $ipOk = RateLimiter::check('public_clue_ip_' . hash('sha256', (string) $this->request->ip()), 20, 3600);
        if (!$ipOk) {
            $_SESSION['public_clue_challenge_required'][$publicId] = 1;
        }
        $required = !empty($_SESSION['public_clue_challenge_required'][$publicId]);
        $challengeOk = !$required || $this->clueChallengeMatches($publicId);
        if ($challengeOk && $required) {
            unset($_SESSION['public_clue_challenge_required'][$publicId], $_SESSION['public_clue_challenge'][$publicId]);
        }
        $result = (new PetMaterialClues())->submitFromPublic(
            $publicId,
            (string) $this->request->post('clue_body', ''),
            (string) $this->request->post('clue_contact', ''),
            (string) $this->request->post('clue_seen', ''),
            PetMaterialClues::visitorHash(
                $publicId,
                (string) $this->request->ip(),
                (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
            ),
            (string) $this->request->post('company', ''),
            $challengeOk
        );
        if ($result['kind'] === 'unavailable' || !$challengeOk) {
            return $this->redirect('/p/' . $publicId . '?clue=retry#clue-retry');
        }
        return $this->redirect('/p/' . $publicId . '?clue=1#clue-received');
    }

    /** @return array{prompt:string}|null */
    private function clueChallengePrompt(string $publicId): ?array
    {
        if (empty($_SESSION['public_clue_challenge_required'][$publicId])) {
            return null;
        }
        $a = random_int(1, 9);
        $b = random_int(1, 9);
        $_SESSION['public_clue_challenge'][$publicId] = $a + $b;
        return ['prompt' => $a . ' + ' . $b . ' = ?'];
    }

    private function clueChallengeMatches(string $publicId): bool
    {
        $expected = $_SESSION['public_clue_challenge'][$publicId] ?? null;
        if (!is_int($expected)) {
            return false;
        }
        $answer = trim((string) $this->request->post('clue_sum', ''));
        return ctype_digit($answer) && (int) $answer === $expected;
    }
}
