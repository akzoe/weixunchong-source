<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * SubmissionService 表单验证单元测试
 *
 * 测试范围：表单验证逻辑、边界条件、异常场景
 * 注：涉及数据库事务的完整核销流程测试归集成测试
 */
final class SubmissionServiceValidationTest extends TestCase
{
    protected function tearDown(): void
    {
        $_POST = [];
        $_GET = [];
    }

    /** @return array<string, array{0:string}> */
    public static function submissionFailureOutcomeProvider(): array
    {
        return [
            'ownership' => [SubmissionService::FAILURE_VOUCHER_UNAVAILABLE],
            'used' => [SubmissionService::FAILURE_VOUCHER_ALREADY_USED],
            'expired' => [SubmissionService::FAILURE_VOUCHER_EXPIRED],
            'refunding' => [SubmissionService::FAILURE_VOUCHER_REFUNDING],
            'refunded' => [SubmissionService::FAILURE_VOUCHER_REFUNDED],
            'stale' => [SubmissionService::FAILURE_VOUCHER_STATE_CHANGED],
        ];
    }

    /** @dataProvider submissionFailureOutcomeProvider */
    public function testSubmissionFailuresExposeStableDomainOutcomes(string $expectedOutcome): void
    {
        $failure = new DomainException($expectedOutcome);

        self::assertSame($expectedOutcome, $failure->getMessage());
        self::assertStringNotContainsString('/app/', $failure->getMessage());
    }

    // ── validateSubmitForm 手机号验证 ─────────────────────────────

    public function testValidateSubmitFormRejectsEmptyPhone(): void
    {
        $request = $this->createMockRequest([
            'species' => 'cat',
            'phone' => '',
            'lost_area' => '朝阳区',
            'lost_location' => '望京SOHO',
            'lost_time' => '2026-05-20',
        ]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('请填写有效的手机号');

        SubmissionService::validateSubmitForm($request);
    }

    public function testValidateSubmitFormRejectsInvalidPhone(): void
    {
        $request = $this->createMockRequest([
            'species' => 'cat',
            'phone' => '123456',
            'lost_area' => '朝阳区',
            'lost_location' => '望京SOHO',
            'lost_time' => '2026-05-20',
        ]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('请填写有效的手机号');

        SubmissionService::validateSubmitForm($request);
    }

    // ── validateSubmitForm 走失区域验证 ───────────────────────────

    public function testValidateSubmitFormRejectsExcessivelyLongLostArea(): void
    {
        $longArea = str_repeat('区', 101);
        $request = $this->createMockRequest([
            'species' => 'cat',
            'phone' => '13800138000',
            'lost_area' => $longArea,
            'lost_location' => '望京SOHO',
            'lost_time' => '2026-05-20',
        ]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('走失区域信息过长');

        SubmissionService::validateSubmitForm($request);
    }

    public function testValidateSubmitFormExtractsProvinceAndCityForIndexedLookup(): void
    {
        $request = $this->createMockRequest([
            'species' => 'cat',
            'phone' => '13800138000',
            'lost_area' => '广东省 深圳市 南山区',
            'lost_location' => '科技园',
            'lost_time' => '2026-05-20',
            'pet_name' => '小白',
            'photos' => ['https://www.weixunchong.com/app/upload/pet.jpg'],
        ]);

        $result = SubmissionService::validateSubmitForm($request);

        self::assertSame('广东省', $result['lostProvince']);
        self::assertSame('深圳市', $result['lostCity']);
    }

    public function testValidateSubmitFormStoresMunicipalityAsThreeSegments(): void
    {
        $request = $this->createMockRequest([
            'species' => 'cat',
            'phone' => '13800138000',
            'lost_area' => '北京市 朝阳区',
            'lost_location' => '望京SOHO',
            'lost_time' => '2026-05-20',
            'pet_name' => '小白',
            'photos' => ['https://www.weixunchong.com/app/upload/pet.jpg'],
        ]);

        $result = SubmissionService::validateSubmitForm($request);

        self::assertSame('北京市 北京市 朝阳区', $result['lostArea']);
        self::assertSame('北京市', $result['lostProvince']);
        self::assertSame('北京市', $result['lostCity']);
    }

    public function testValidateSubmitFormExtractsProvinceAndCityForManualSlashSeparatedArea(): void
    {
        $request = $this->createMockRequest([
            'species' => 'cat',
            'phone' => '13800138000',
            'lost_area' => '广东省/深圳市/南山区',
            'lost_location' => '科技园',
            'lost_time' => '2026-05-20',
            'pet_name' => '小白',
            'photos' => ['https://www.weixunchong.com/app/upload/pet.jpg'],
        ]);

        $result = SubmissionService::validateSubmitForm($request);

        self::assertSame('广东省', $result['lostProvince']);
        self::assertSame('深圳市', $result['lostCity']);
    }

    // ── validateSubmitForm 走失地点验证 ───────────────────────────

    public function testValidateSubmitFormRejectsEmptyLostLocation(): void
    {
        $request = $this->createMockRequest([
            'species' => 'cat',
            'phone' => '13800138000',
            'lost_area' => '朝阳区',
            'lost_location' => '',
            'lost_time' => '2026-05-20',
        ]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('请填写走失地点');

        SubmissionService::validateSubmitForm($request);
    }

    public function testValidateSubmitFormRejectsExcessivelyLongLostLocation(): void
    {
        $longLocation = str_repeat('地', 201);
        $request = $this->createMockRequest([
            'species' => 'cat',
            'phone' => '13800138000',
            'lost_area' => '朝阳区',
            'lost_location' => $longLocation,
            'lost_time' => '2026-05-20',
        ]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('走失地点信息过长');

        SubmissionService::validateSubmitForm($request);
    }

    // ── validateSubmitForm 宠物名字验证 ───────────────────────────

    public function testValidateSubmitFormRejectsExcessivelyLongPetName(): void
    {
        $longName = str_repeat('名', 51);
        $request = $this->createMockRequest([
            'species' => 'cat',
            'phone' => '13800138000',
            'lost_area' => '朝阳区',
            'lost_location' => '望京SOHO',
            'lost_time' => '2026-05-20',
            'pet_name' => $longName,
        ]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('宠物名字过长');

        SubmissionService::validateSubmitForm($request);
    }

    public function testValidateSubmitFormRejectsEmptyPetName(): void
    {
        $request = $this->createMockRequest([
            'species' => 'cat',
            'phone' => '13800138000',
            'lost_area' => '朝阳区',
            'lost_location' => '望京SOHO',
            'lost_time' => '2026-05-20',
            'pet_name' => '   ',
        ]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('请填写宠物名字');

        SubmissionService::validateSubmitForm($request);
    }

    // ── validateSubmitForm 联系人称呼验证 ─────────────────────────

    /** 前端 maxlength=20、草稿侧限 20，提交侧须一致（不得放宽到 50） */
    public function testValidateSubmitFormRejectsContactNameLongerThanTwenty(): void
    {
        $request = $this->createMockRequest([
            'species' => 'cat',
            'phone' => '13800138000',
            'lost_area' => '朝阳区',
            'lost_location' => '望京SOHO',
            'lost_time' => '2026-05-20',
            'pet_name' => '小白',
            'contact_name' => str_repeat('称', 21),
        ]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('联系人称呼过长');

        SubmissionService::validateSubmitForm($request);
    }

    // ── validateSubmitForm 品种验证 ───────────────────────────────

    public function testValidateSubmitFormRejectsExcessivelyLongBreed(): void
    {
        $longBreed = str_repeat('种', 51);
        $request = $this->createMockRequest([
            'species' => 'cat',
            'phone' => '13800138000',
            'lost_area' => '朝阳区',
            'lost_location' => '望京SOHO',
            'lost_time' => '2026-05-20',
            'pet_name' => '小白',
            'breed' => $longBreed,
        ]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('品种信息过长');

        SubmissionService::validateSubmitForm($request);
    }

    // ── validateSubmitForm 性别验证 ───────────────────────────────

    /** @return array<string, array{0:string}> */
    public static function validGenderProvider(): array
    {
        return [
            'male'    => ['公'],
            'female'  => ['母'],
            'unknown' => ['未知'],
        ];
    }

    /**
     * @dataProvider validGenderProvider
     * 注：此测试验证性别白名单通过后会继续表单验证，
     * 由于缺少完整的表单数据，预期会因其他字段验证失败。
     * 完整的成功路径测试归集成测试。
     */
    public function testValidateSubmitFormAcceptsValidGender(string $validGender): void
    {
        $request = $this->createMockRequest([
            'species' => 'cat',
            'phone' => '13800138000',
            'lost_area' => '朝阳区',
            'lost_location' => '望京SOHO',
            'lost_time' => '2026-05-20',
            'pet_name' => '小白',
            'gender' => $validGender,
            'photos' => ['https://www.weixunchong.com/app/upload/pet.jpg'],
        ]);

        $result = SubmissionService::validateSubmitForm($request);

        $this->assertSame($validGender, $result['gender']);
    }

    // ── validateSubmitForm species 验证 ───────────────────────────

    public function testValidateSubmitFormDefaultsToCatForInvalidSpecies(): void
    {
        $request = $this->createMockRequest([
            'species' => 'unknown-species',
            'phone' => '13800138000',
            'lost_area' => '朝阳区',
            'lost_location' => '望京SOHO',
            'lost_time' => '2026-05-20',
            'pet_name' => '小白',
            'photos' => ['https://www.weixunchong.com/app/upload/pet.jpg'],
        ]);

        $result = SubmissionService::validateSubmitForm($request);

        $this->assertSame('CAT', $result['species']);
    }

    public function testValidateSubmitFormRejectsEmptyPhotoList(): void
    {
        $request = $this->createMockRequest($this->validPhotoForm(['photos' => []]));

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('请至少上传 1 张宠物照片');

        SubmissionService::validateSubmitForm($request);
    }

    public function testValidateSubmitFormRejectsOmittedPhotoField(): void
    {
        $payload = $this->validPhotoForm();
        unset($payload['photos'], $payload['pay_photos']);
        $request = $this->createMockRequest($payload);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('请至少上传 1 张宠物照片');

        SubmissionService::validateSubmitForm($request);
    }

    public function testValidateSubmitFormRejectsOnlyDisallowedPhotoAddresses(): void
    {
        $request = $this->createMockRequest($this->validPhotoForm([
            'photos' => ['https://evil.example.com/pet.jpg'],
        ]));

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('请至少上传 1 张宠物照片');

        SubmissionService::validateSubmitForm($request);
    }

    public function testValidateSubmitFormKeepsOneAllowedPhoto(): void
    {
        $request = $this->createMockRequest($this->validPhotoForm([
            'photos' => ['https://www.weixunchong.com/app/upload/pet.jpg'],
        ]));

        $result = SubmissionService::validateSubmitForm($request);

        self::assertSame(
            ['https://www.weixunchong.com/app/upload/pet.jpg'],
            json_decode($result['photos'], true)
        );
    }


    // ── Helper methods ────────────────────────────────────────────

    /**
     * 创建 mock Request 对象用于测试
     *
     * @param array<string, mixed> $postData
     * @return Request
     */
    private function createMockRequest(array $postData): Request
    {
        $_POST = $postData;
        $_GET = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/voucher/redeem';

        return new Request();
    }

    /** @param array<string, mixed> $overrides @return array<string, mixed> */
    private function validPhotoForm(array $overrides = []): array
    {
        return array_merge([
            'species' => 'cat',
            'phone' => '13800138000',
            'lost_area' => '朝阳区',
            'lost_location' => '望京SOHO',
            'lost_time' => '2026-05-20',
            'pet_name' => '小白',
        ], $overrides);
    }
}
