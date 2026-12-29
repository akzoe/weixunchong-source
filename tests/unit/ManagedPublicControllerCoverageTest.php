<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/ManagedPublicController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once __DIR__ . '/support/subprocess.php';

/**
 * ManagedPublicController 行为覆盖：
 * - show()：publicId 格式/快照/状态 → 404 错误页、recovered 视图、public 视图
 *   （contact 显隐、clue=1 回执、challenge prompt 生成与 session 落位）
 * - submitClue()：CSRF（非 JSON die）→ IP 限流触发 challenge 标记 →
 *   可选算术挑战校验 → PetMaterialClues::submitFromPublic → /p/{id}?clue=1#clue-received 回跳
 *
 * DB 全 fake；限流键文件在用例内耗尽并在 tearDown 清理。
 */
final class ManagedPublicControllerCoverageTest extends TestCase
{
    private const PUBLIC_ID = '0123456789abcdef0123456789abcdef';
    private const IP = '127.0.0.1';

    /** @var list<string> 本用例写过的限流文件 */
    private array $rateLimitFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/delivery/public/' . self::PUBLIC_ID;
        $_SERVER['REMOTE_ADDR'] = self::IP;
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        $this->rateLimitFiles = [];
        $this->injectDb(new RecordingFakeDatabase(null));
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        foreach ($this->rateLimitFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    // ---------- show() ----------

    public function testShowRejectsMalformedPublicId(): void
    {
        $response = (new ManagedPublicController(new Request()))->show(['publicId' => 'not-hex']);

        self::assertSame(404, $this->statusOf($response));
        self::assertStringContainsString('这个公开页面已关闭', $this->bodyOf($response));
    }

    public function testShowReturns404WhenDeliveryRowMissing(): void
    {
        $this->injectDb(new RecordingFakeDatabase(null));

        $response = (new ManagedPublicController(new Request()))->show(['publicId' => self::PUBLIC_ID]);

        self::assertSame(404, $this->statusOf($response));
    }

    public function testShowReturns404WhenSnapshotUndecodable(): void
    {
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            return strpos($sql, 'wx_pet_deliveries') !== false
                ? ['status' => 'public', 'public_contact_enabled' => 1, 'snapshot_json' => '{broken']
                : null;
        }));

        $response = (new ManagedPublicController(new Request()))->show(['publicId' => self::PUBLIC_ID]);

        self::assertSame(404, $this->statusOf($response));
    }

    public function testShowRendersRecoveredView(): void
    {
        $this->injectDb($this->fakeDeliveryRow('recovered'));

        $response = (new ManagedPublicController(new Request()))->show(['publicId' => self::PUBLIC_ID]);
        $html = $this->bodyOf($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertStringContainsString('已找回', $html);
        self::assertStringContainsString('Mochi', $html);
    }

    public function testShowRendersPublicViewWithContact(): void
    {
        $this->injectDb($this->fakeDeliveryRow('public', 1));

        $response = (new ManagedPublicController(new Request()))->show(['publicId' => self::PUBLIC_ID]);
        $html = $this->bodyOf($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertStringContainsString('Mochi', $html);
        self::assertStringContainsString('13800138000', $html);
        self::assertStringContainsString('/p/' . self::PUBLIC_ID, $html);
        self::assertStringContainsString('name="csrf_token"', $html);
        self::assertStringNotContainsString('clue_sum', $html);
        self::assertSame(2, substr_count($html, 'data-photo-frame'));
        self::assertStringContainsString('/p/' . self::PUBLIC_ID . '?photo=1&amp;v=1', $html);
        self::assertStringNotContainsString('/uploads/pet/', $html);
        self::assertStringContainsString('js/pages/poster-photo-recovery.js', $html);
    }

    public function testShowHidesContactForContactHiddenStatus(): void
    {
        $this->injectDb($this->fakeDeliveryRow('contact_hidden', 0));

        $response = (new ManagedPublicController(new Request()))->show(['publicId' => self::PUBLIC_ID]);
        $html = $this->bodyOf($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertStringContainsString('主人暂未公开联系方式', $html);
        self::assertStringNotContainsString('13800138000', $html);
    }

    public function testShowMarksClueReceivedOnQueryFlag(): void
    {
        $this->injectDb($this->fakeDeliveryRow('public', 1));
        $_GET['clue'] = '1';

        $response = (new ManagedPublicController(new Request()))->show(['publicId' => self::PUBLIC_ID]);

        self::assertSame(200, $this->statusOf($response));
        $html = $this->bodyOf($response);
        self::assertStringContainsString('感谢您提供线索', $html);
        self::assertStringNotContainsString('已收到您的线索', $html);
        self::assertStringContainsString('minlength="2"', $html);
        self::assertStringContainsString('id="clue-received"', $html);
        self::assertStringContainsString('tabindex="-1"', $html);
        self::assertStringContainsString('请勿重复提交', $html);
    }

    public function testShowEmitsChallengePromptWhenRequired(): void
    {
        $this->injectDb($this->fakeDeliveryRow('public', 1));
        $_SESSION['public_clue_challenge_required'][self::PUBLIC_ID] = 1;

        $response = (new ManagedPublicController(new Request()))->show(['publicId' => self::PUBLIC_ID]);
        $html = $this->bodyOf($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertStringContainsString('clue_sum', $html);
        // 挑战期望值落 session（a+b 在 2..18 之间）
        $expected = $_SESSION['public_clue_challenge'][self::PUBLIC_ID] ?? null;
        self::assertIsInt($expected);
        self::assertGreaterThanOrEqual(2, $expected);
        self::assertLessThanOrEqual(18, $expected);
    }

    // ---------- submitClue() ----------

    public function testSubmitClueRejectsInvalidCsrfInSubprocess(): void
    {
        $result = wxc_test_controller_subprocess(
            'controllers/ManagedPublicController.php',
            '(new ManagedPublicController(new Request()))->submitClue(["publicId" => "0123456789abcdef0123456789abcdef"])'
        );

        // jsonResponse=false → 纯文本错误信息后 exit
        self::assertStringContainsString('CSRF验证失败', $result['stdout']);
        self::assertStringNotContainsString('NO-DIE', $result['stdout']);
    }

    public function testSubmitClueStoresAndRedirects(): void
    {
        $fake = new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_pet_delivery_clues') !== false && strpos($sql, 'COUNT') !== false) {
                return ['n' => 0];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => 5];
            }
            return null;
        });
        $this->injectDb($fake);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['clue_body'] = '刚才在小区门口看到它了';
        $_POST['clue_contact'] = '13900139000';
        $_POST['clue_seen'] = '2026-09-01';

        $response = (new ManagedPublicController(new Request()))->submitClue(['publicId' => self::PUBLIC_ID]);

        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/p/' . self::PUBLIC_ID . '?clue=1#clue-received', $this->headersOf($response)['Location'] ?? '');
        self::assertSame(1, count($fake->inserts));
        $insert = $fake->inserts[0];
        self::assertSame('wx_pet_delivery_clues', $insert['table']);
        self::assertSame(5, $insert['data']['delivery_id']);
        self::assertSame(self::PUBLIC_ID, $insert['data']['public_id']);
        self::assertSame('13900139000', $insert['data']['contact_phone']);
        self::assertSame('new', $insert['data']['status']);
    }

    public function testClueWriteFailureOffersRetryWithoutClaimingDelivery(): void
    {
        $db = new class(static function (string $sql): array {
            return strpos($sql, 'COUNT(*)') !== false ? ['n' => 0] : ['id' => 5];
        }) extends RecordingFakeDatabase {
            public function insert($table, $data)
            {
                return 0;
            }
        };
        $this->injectDb($db);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['csrf_token' => CsrfProtection::refreshToken(), 'clue_body' => '刚在小区门口看到它'];
        $response = (new ManagedPublicController(new Request()))->submitClue(['publicId' => self::PUBLIC_ID]);
        self::assertSame('/p/' . self::PUBLIC_ID . '?clue=retry#clue-retry', $this->headersOf($response)['Location']);
        $this->injectDb($this->fakeDeliveryRow('public', 1));
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = ['clue' => 'retry'];
        $page = (new ManagedPublicController(new Request()))->show(['publicId' => self::PUBLIC_ID]);
        self::assertStringContainsString('请稍后重试', $this->bodyOf($page));
        self::assertStringNotContainsString('已收到您的线索', $this->bodyOf($page));
    }

    public function testSubmitClueHoneypotSkipsInsertButStillRedirects(): void
    {
        $fake = new RecordingFakeDatabase(static function (): ?array {
            return ['id' => 5];
        });
        $this->injectDb($fake);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['clue_body'] = '看到它了';
        $_POST['company'] = 'spam-bot'; // 蜜罐字段非空 → 静默丢弃

        $response = (new ManagedPublicController(new Request()))->submitClue(['publicId' => self::PUBLIC_ID]);

        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/p/' . self::PUBLIC_ID . '?clue=1#clue-received', $this->headersOf($response)['Location'] ?? '');
        self::assertSame(0, count($fake->inserts));
    }

    public function testSubmitClueWithMalformedPublicIdSkipsInsert(): void
    {
        $fake = new RecordingFakeDatabase(static function (): ?array {
            return ['id' => 5];
        });
        $this->injectDb($fake);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['clue_body'] = '看到它了';

        $response = (new ManagedPublicController(new Request()))->submitClue(['publicId' => 'zzzz']);

        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/p/zzzz?clue=1#clue-received', $this->headersOf($response)['Location'] ?? '');
        self::assertSame(0, count($fake->inserts));
    }

    public function testSubmitClueMarksChallengeRequiredWhenIpLimited(): void
    {
        $this->injectDb(new RecordingFakeDatabase(null));
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['clue_body'] = '看到它了';
        $key = 'public_clue_ip_' . hash('sha256', self::IP);
        $this->rateLimitFiles[] = wxc_test_rate_limit_dir() . md5($key) . '.txt';
        for ($i = 0; $i < 20; $i++) {
            RateLimiter::check($key, 20, 3600);
        }

        $response = (new ManagedPublicController(new Request()))->submitClue(['publicId' => self::PUBLIC_ID]);

        self::assertSame(302, $this->statusOf($response));
        self::assertSame(1, $_SESSION['public_clue_challenge_required'][self::PUBLIC_ID] ?? 0);
    }

    public function testSubmitClueWithWrongChallengeAnswerSkipsInsert(): void
    {
        $fake = new RecordingFakeDatabase(static function (): ?array {
            return ['id' => 5];
        });
        $this->injectDb($fake);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['clue_body'] = '看到它了';
        $_SESSION['public_clue_challenge_required'][self::PUBLIC_ID] = 1;
        $_SESSION['public_clue_challenge'][self::PUBLIC_ID] = 10;
        $_POST['clue_sum'] = '9';

        $response = (new ManagedPublicController(new Request()))->submitClue(['publicId' => self::PUBLIC_ID]);

        self::assertSame(302, $this->statusOf($response));
        self::assertSame(0, count($fake->inserts));
        // 挑战未通过 → required 标记保留
        self::assertSame(1, $_SESSION['public_clue_challenge_required'][self::PUBLIC_ID] ?? 0);
    }

    public function testSubmitClueWithCorrectChallengeClearsAndStores(): void
    {
        $fake = new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'COUNT') !== false) {
                return ['n' => 0];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['id' => 5];
            }
            return null;
        });
        $this->injectDb($fake);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['clue_body'] = '看到它了';
        $_SESSION['public_clue_challenge_required'][self::PUBLIC_ID] = 1;
        $_SESSION['public_clue_challenge'][self::PUBLIC_ID] = 10;
        $_POST['clue_sum'] = '10';

        $response = (new ManagedPublicController(new Request()))->submitClue(['publicId' => self::PUBLIC_ID]);

        self::assertSame(302, $this->statusOf($response));
        self::assertSame(1, count($fake->inserts));
        // 挑战通过 → required/challenge 两个 session 键都清除
        self::assertArrayNotHasKey(self::PUBLIC_ID, (array) ($_SESSION['public_clue_challenge_required'] ?? []));
        self::assertArrayNotHasKey(self::PUBLIC_ID, (array) ($_SESSION['public_clue_challenge'] ?? []));
    }

    public function testSubmitClueChallengeRequiredWithoutExpectedValueSkipsInsert(): void
    {
        $fake = new RecordingFakeDatabase(static function (): ?array {
            return ['id' => 5];
        });
        $this->injectDb($fake);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $_POST['clue_body'] = '看到它了';
        $_SESSION['public_clue_challenge_required'][self::PUBLIC_ID] = 1;
        // 未设置 public_clue_challenge → clueChallengeMatches 走非 int 分支
        $_POST['clue_sum'] = '10';

        $response = (new ManagedPublicController(new Request()))->submitClue(['publicId' => self::PUBLIC_ID]);

        self::assertSame(302, $this->statusOf($response));
        self::assertSame(0, count($fake->inserts));
    }

    // ---------- helpers ----------

    /**
     * @param string $status wx_pet_deliveries.status
     * @param int $contactEnabled public_contact_enabled
     */
    private function fakeDeliveryRow(string $status, int $contactEnabled = 0): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) use ($status, $contactEnabled) {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return [
                    'status' => $status,
                    'public_contact_enabled' => $contactEnabled,
                    'public_version' => 1,
                    'snapshot_json' => json_encode([
                        'species' => 'cat',
                        'pet_name' => 'Mochi',
                        'breed' => '英短',
                        'gender' => '母',
                        'color' => '灰',
                        'size' => '小',
                        'lost_date' => '2026-08-01',
                        'lost_area' => '城南',
                        'lost_location' => '小区门口',
                        'contact_name' => '王女士',
                        'contact_phone' => '13800138000',
                        'description' => '戴着蓝色项圈',
                        'photos' => ['https://img.weixunchong.com/uploads/pet/a.jpg', 'https://img.weixunchong.com/uploads/pet/b.jpg'],
                        'feature_text' => '',
                        'place_html' => '',
                    ]),
                ];
            }
            return null;
        });
    }

    private function injectDb(RecordingFakeDatabase $fake): void
    {
        wxc_test_accessible(new ReflectionProperty(Database::class, 'instance'))->setValue(null, $fake);
        wxc_test_accessible(new ReflectionProperty(Auth::class, 'db'))->setValue(null, $fake);
    }

    use ReadsTestResponse;
}
