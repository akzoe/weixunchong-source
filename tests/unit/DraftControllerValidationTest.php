<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/DraftController.php';
require_once APP_ROOT . '/core/modules/DraftRecords/DraftRecords.php';
require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';

final class DraftControllerValidationTest extends TestCase
{
    private array $previousEnvConfig = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnvConfig = EnvConfig::all();
        EnvConfig::setForTesting(array_merge($this->previousEnvConfig, [
            'SITE_URL' => 'https://www.weixunchong.com',
        ]));
        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/api/draft/save';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
    }

    protected function tearDown(): void
    {
        EnvConfig::setForTesting($this->previousEnvConfig);
        parent::tearDown();
    }

    public function testDraftJsonAcceptsWhitelistedFieldsAndNormalizesPayload(): void
    {
        $result = $this->normalize([
            'species' => 'cat',
            'pet_name' => '小花',
            'contact_phone' => '13900139000',
            'lost_area' => '北京市朝阳区',
            'pay_photos' => ['/app/upload/pet.jpg'],
        ]);

        self::assertTrue($result['success']);
        $decoded = json_decode($result['data'], true);
        self::assertSame('小花', $decoded['pet_name']);
        self::assertSame(['/app/upload/pet.jpg'], $decoded['pay_photos']);
    }

    public function testDraftJsonRejectsUnknownFields(): void
    {
        $result = $this->normalize([
            'pet_name' => '小花',
            'unexpected' => 'x',
        ]);

        self::assertFalse($result['success']);
        self::assertStringContainsString('不支持的字段', $result['message']);
    }

    public function testDraftJsonRejectsInvalidFieldTypesLengthsAndPhotoHosts(): void
    {
        self::assertFalse($this->normalize(['pet_name' => ['nested']])['success']);
        self::assertFalse($this->normalize(['pet_name' => str_repeat('a', 51)])['success']);
        self::assertFalse($this->normalize(['contact_phone' => '123'])['success']);
        self::assertFalse($this->normalize(['pay_photos' => ['https://evil.example/pet.jpg']])['success']);
    }


    /** 草稿照片 URL 上限须与提交侧 SubmissionService::parsePhotos（≤500）一致，不得放宽到 2048 */
    public function testDraftPhotoUrlLengthAlignedWithSubmitSideLimit(): void
    {
        $longUrl = '/app/upload/' . str_repeat('a', 489); // 总长 501
        $result = $this->normalize(['pet_name' => '小花', 'pay_photos' => [$longUrl]]);

        self::assertFalse($result['success'], '超过提交侧 500 上限的照片 URL 应在草稿保存时即被拒绝');
    }

    /** 恢复用例：normalize 落盘 JSON 经 get() 同款 json_decode 后应还原原字段值（草稿保存↔恢复往返） */
    public function testDraftDataRoundTripsThroughJsonForRestore(): void
    {
        $payload = [
            'species' => 'cat',
            'pet_name' => '小花',
            'lost_location' => '望京SOHO T1 门口',
            'contact_phone' => '13900139000',
            'pay_photos' => ['/app/upload/pet.jpg', '/app/upload/pet2.jpg'],
            'agreement_confirmed' => true,
        ];

        $result = $this->normalize($payload);
        self::assertTrue($result['success']);

        $restored = json_decode($result['data'], true) ?? [];
        foreach ($payload as $field => $expected) {
            self::assertSame($expected, $restored[$field], "草稿字段 {$field} 保存↔恢复往返后应一致");
        }
    }

    /** 并发覆盖契约：save() 须以 FOR UPDATE 锁定单条 active 草稿，存在则 update、不存在才 insert */
    public function testSaveUpsertsSingleActiveDraftPerOpenidUnderLock(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/modules/DraftRecords/DraftRecords.php');

        self::assertStringContainsString(
            "WHERE user_openid = ? AND status = 'active' FOR UPDATE",
            $source,
            'save() 须用行锁查询现存 active 草稿，防止并发重复插入'
        );
        self::assertStringContainsString("\$this->db->update('wx_drafts', \$fields, 'id = ?', [\$existing['id']]);", $source);
        self::assertStringContainsString("\$draftId = (int) \$this->db->insert('wx_drafts', \$fields);", $source);
        self::assertStringContainsString('$this->db->beginTransaction();', $source);
    }

    public function testPreviewUpdatePreservesOpenidScope(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/modules/DraftRecords/DraftRecords.php');

        self::assertStringContainsString('id = ? AND user_openid = ?', $source);
        self::assertStringContainsString("status = 'active'", $source);
        self::assertStringContainsString('[$draftId, $openid]', $source);
    }

    public function testPreviewTransactionBelongsToDraftRecords(): void
    {
        $controller = (string) file_get_contents(APP_ROOT . '/controllers/DraftController.php');
        $records = (string) file_get_contents(APP_ROOT . '/core/modules/DraftRecords/DraftRecords.php');

        self::assertStringContainsString('->preview($openid, (int) $draftId)', $controller);
        self::assertStringNotContainsString('beginTransaction()', $controller);
        self::assertStringNotContainsString('FOR UPDATE', $controller);
        self::assertStringContainsString('public function preview(string $openid, int $draftId): array', $records);
        self::assertStringContainsString('lockActiveAccount($openid)', $records);
        self::assertStringContainsString('FOR UPDATE', $records);
        self::assertStringContainsString("id = ? AND user_openid = ? AND status = 'active'", $records);
    }

    public function testDraftAgreementConfirmedAcceptsBoolAndStringForms(): void
    {
        $boolForm = $this->normalize(['pet_name' => '小花', 'agreement_confirmed' => true]);
        self::assertTrue($boolForm['success']);
        self::assertTrue(json_decode($boolForm['data'], true)['agreement_confirmed']);

        $truthyString = $this->normalize(['pet_name' => '小花', 'agreement_confirmed' => 'yes']);
        self::assertTrue(json_decode($truthyString['data'], true)['agreement_confirmed']);

        $falsyString = $this->normalize(['pet_name' => '小花', 'agreement_confirmed' => '0']);
        self::assertFalse(json_decode($falsyString['data'], true)['agreement_confirmed']);
    }

    public function testDraftAgreementConfirmedRejectsNonScalar(): void
    {
        self::assertFalse($this->normalize(['pet_name' => '小花', 'agreement_confirmed' => ['x']])['success']);
    }

    public function testDraftPhotoBoundaryAndNormalizationRules(): void
    {
        // 恰好 9 张：上限为 >9 拒绝，9 张必须接受
        $nine = array_fill(0, 9, 'https://www.weixunchong.com/app/upload/a.jpg');
        self::assertTrue($this->normalize(['pet_name' => '小花', 'pay_photos' => $nine])['success']);

        // 照片 URL 首尾空白应先 trim 再校验
        self::assertTrue($this->normalize([
            'pet_name' => '小花',
            'pay_photos' => ['  https://www.weixunchong.com/app/upload/a.jpg  '],
        ])['success']);

        // 恰好 500 字符的合法 URL 必须接受（拒绝线为 >500）
        $exact500 = 'https://www.weixunchong.com/app/upload/' . str_repeat('a', 461);
        self::assertSame(500, strlen($exact500));
        self::assertTrue($this->normalize(['pet_name' => '小花', 'pay_photos' => [$exact500]])['success']);

        // 相对路径中内嵌 https:// 子串仍按相对路径走 toAbsoluteUrl 归一化
        self::assertTrue($this->normalize([
            'pet_name' => '小花',
            'pay_photos' => ['/app/upload/x.jpg?ref=https://a'],
        ])['success']);

        // 非数组 pay_photos 必须返回错误而非抛 TypeError
        self::assertFalse($this->normalize(['pet_name' => '小花', 'pay_photos' => 'not-an-array'])['success']);
    }

    /**
     * 变异测试补缺：照片 URL 元素须先 (string) cast 再 trim——strict_types 下
     * 直接 trim(int) 会抛 TypeError 穿透 normalize；契约是返回校验错误。
     */
    public function testDraftPhotoUrlIntScalarReturnsValidationErrorNotTypeError(): void
    {
        $result = $this->normalize(['pet_name' => '小花', 'pay_photos' => [123]]);

        self::assertFalse($result['success']);
        self::assertStringContainsString('照片链接不被允许', $result['message']);
    }

    /**
     * 变异测试补缺：agreement_confirmed 数值标量须先 (string) cast 再 strtolower——
     * int 1 应归一化为 true，而非在 strict_types 下对 strtolower(1) 抛 TypeError。
     */
    public function testDraftAgreementConfirmedAcceptsIntOne(): void
    {
        $result = $this->normalize(['pet_name' => '小花', 'agreement_confirmed' => 1]);

        self::assertTrue($result['success']);
        self::assertTrue(json_decode($result['data'], true)['agreement_confirmed']);
    }

    public function testDraftAgreementTruthyForms(): void
    {
        foreach (['1', 'TRUE'] as $truthy) {
            $result = $this->normalize(['pet_name' => '小花', 'agreement_confirmed' => $truthy]);
            self::assertTrue(json_decode($result['data'], true)['agreement_confirmed'], "agreement={$truthy}");
        }
    }

    public function testDraftRejectsListArrayPayload(): void
    {
        self::assertFalse($this->normalizeRaw(json_encode(['a', 'b']))['success']);
    }

    public function testDraftRejectsMalformedJson(): void
    {
        self::assertFalse($this->normalizeRaw('{not valid json')['success']);
    }

    public function testDraftRejectsEmptyNormalizedPayload(): void
    {
        $result = $this->normalize(['pet_name' => '   ']);
        self::assertFalse($result['success']);
    }

    private function normalizeRaw(string $rawJson): array
    {
        $fn = wxc_test_accessible(new ReflectionMethod(DraftRecords::class, 'normalize'));
        return $fn->invoke(new DraftRecords(new RecordingFakeDatabase()), $rawJson);
    }

    private function normalize(array $payload): array
    {
        return $this->normalizeRaw(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
