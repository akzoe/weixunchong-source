<?php

use PHPUnit\Framework\TestCase;

final class HomePrefillServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
        $_POST = [];
        $_GET = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $_POST = [];
        $_GET = [];
        parent::tearDown();
    }

    private function buildPostRequest(array $post): Request
    {
        $_POST = $post;
        return new Request();
    }

    private function validPost(array $overrides = []): array
    {
        return array_merge([
            'species'        => 'CAT',
            'gender'         => '公',
            'size'           => '小型',
            'lost_date'      => '2026-04-20',
            'contact_phone'  => '13800138000',
            'pet_name'       => '小橘',
            'lost_location'  => '朝阳公园',
            'lost_area'      => '北京市朝阳区',
            'pay_photos'     => [],
        ], $overrides);
    }

    public function testStoreWritesPrefillWhenCoreDataPresent(): void
    {
        $request = $this->buildPostRequest($this->validPost());
        HomePrefillService::store($request);

        $raw = HomePrefillService::getRaw();
        $this->assertNotNull($raw);
        $this->assertSame('CAT', $raw['species']);
        $this->assertSame('公', $raw['gender']);
        $this->assertSame('小型', $raw['size']);
        $this->assertSame('2026-04-20', $raw['lost_date']);
        $this->assertSame('13800138000', $raw['contact_phone']);
        $this->assertGreaterThan(0, (int)($raw['captured_at'] ?? 0));
    }

    public function testStoreSkipsWhenNoCoreData(): void
    {
        // pet_name / lost_location / photos 全空 → 不写入
        $request = $this->buildPostRequest([
            'species'       => 'CAT',
            'pet_name'      => '',
            'lost_location' => '',
            'pay_photos'    => [],
        ]);
        HomePrefillService::store($request);

        $this->assertNull(HomePrefillService::getRaw());
    }

    public function testStoreSanitizesInvalidEnumFields(): void
    {
        $request = $this->buildPostRequest($this->validPost([
            'species' => 'TIGER',          // 非合法 species
            'gender'  => 'alien',          // 非合法 gender（应为中文）
            'size'    => 'gigantic',       // 非合法 size（应为中文）
            'lost_date'     => '2026-13-99',     // 非法日期
            'contact_phone' => '123',            // 非法手机号
        ]));
        HomePrefillService::store($request);

        $raw = HomePrefillService::getRaw();
        $this->assertNotNull($raw);
        $this->assertSame('', $raw['species']);
        $this->assertSame('', $raw['gender']);
        $this->assertSame('', $raw['size']);
        $this->assertSame('', $raw['lost_date']);
        $this->assertSame('', $raw['contact_phone']);
    }

    public function testGetRawReturnsNullWhenExpired(): void
    {
        HomePrefillService::store($this->buildPostRequest($this->validPost()));

        // 手动倒拨时间戳，模拟 TTL 过期
        $_SESSION[HomePrefillService::SESSION_KEY]['captured_at'] = time() - 86400 - 1;

        $this->assertNull(HomePrefillService::getRaw());
        $this->assertArrayNotHasKey(HomePrefillService::SESSION_KEY, $_SESSION);
    }

    public function testRestoreThisOrderOverwritesDraftAndHidesOrderNumber(): void
    {
        HomePrefillService::store($this->buildPostRequest($this->validPost([
            'pet_name' => '小白',
            'lost_location' => '另一只宠物的旧草稿',
        ])));
        $orderNumber = date('YmdHis') . 'abcdef01';
        HomePrefillService::restoreThisOrder([
            'pet_name' => '豆豆',
            'lost_location' => '世纪公园一号门',
            'contact_name' => '张先生',
            'contact_phone' => '13900139000',
            'plan_type' => 'standard',
            'species' => 'DOG',
            'photos' => ['https://img.weixunchong.com/doudou-1.jpg'],
            'order_number' => $orderNumber,
            'openid' => 'attacker',
        ], $orderNumber);

        $raw = HomePrefillService::getRaw();
        $this->assertIsArray($raw);
        $this->assertSame('豆豆', $raw['pet_name']);
        $this->assertSame('世纪公园一号门', $raw['lost_location']);
        $this->assertSame('13900139000', $raw['contact_phone']);
        $this->assertSame('张先生', $raw['contact_name']);
        $this->assertSame('DOG', $raw['species']);
        $this->assertSame('standard', $raw['plan_type']);
        $this->assertSame(['https://img.weixunchong.com/doudou-1.jpg'], $raw['photos']);
        $this->assertArrayNotHasKey('order_number', $raw);
        $this->assertArrayNotHasKey('openid', $raw);
        $this->assertSame($orderNumber, HomePrefillService::restoreOrderNumber());
    }

    public function testGetRawReturnsNullOnFirstAccess(): void
    {
        $this->assertNull(HomePrefillService::getRaw());
    }

    public function testSpeciesIsUppercasedBeforeValidation(): void
    {
        $request = $this->buildPostRequest($this->validPost(['species' => 'cat']));
        HomePrefillService::store($request);

        $raw = HomePrefillService::getRaw();
        $this->assertSame('CAT', $raw['species']);
    }

    public function testLostDateLongerThanTenCharsIsTruncatedThenValidated(): void
    {
        // 11 位输入在 sanitize 阶段截断为 10 位后通过日期校验
        $request = $this->buildPostRequest($this->validPost(['lost_date' => '2026-04-201']));
        HomePrefillService::store($request);

        $raw = HomePrefillService::getRaw();
        $this->assertSame('2026-04-20', $raw['lost_date']);
    }

    public function testInvalidCalendarDayIsRejected(): void
    {
        $request = $this->buildPostRequest($this->validPost(['lost_date' => '2026-04-31']));
        HomePrefillService::store($request);

        $raw = HomePrefillService::getRaw();
        $this->assertSame('', $raw['lost_date']);
    }

    public function testYearZeroDateIsRejected(): void
    {
        $request = $this->buildPostRequest($this->validPost(['lost_date' => '0000-01-01']));
        HomePrefillService::store($request);

        $raw = HomePrefillService::getRaw();
        $this->assertSame('', $raw['lost_date']);
    }

    public function testTwelveDigitPhoneIsTruncatedToElevenThenValidated(): void
    {
        // 12 位输入在 sanitize 阶段截断为 11 位 → 合法手机号入库
        $request = $this->buildPostRequest($this->validPost(['contact_phone' => '138001380000']));
        HomePrefillService::store($request);

        $raw = HomePrefillService::getRaw();
        $this->assertSame('13800138000', $raw['contact_phone']);
    }

    public function testPhotosAreCappedAtFirstNine(): void
    {
        $urls = [];
        for ($i = 0; $i < 10; $i++) {
            $urls[] = 'https://img.weixunchong.com/photo-' . $i . '.jpg';
        }
        $request = $this->buildPostRequest($this->validPost(['pay_photos' => $urls]));
        HomePrefillService::store($request);

        $raw = HomePrefillService::getRaw();
        $this->assertSame(array_slice($urls, 0, 9), $raw['photos']);
    }

    public function testPhotoUrlStoredVerbatimAtLengthLimit(): void
    {
        $url500 = 'https://img.weixunchong.com/' . str_repeat('a', 500 - strlen('https://img.weixunchong.com/'));
        $this->assertSame(500, strlen($url500));
        $request = $this->buildPostRequest($this->validPost(['pay_photos' => [$url500]]));
        HomePrefillService::store($request);

        $raw = HomePrefillService::getRaw();
        $this->assertSame([$url500], $raw['photos']);
    }

    public function testPhotoUrlLongerThan500IsTruncated(): void
    {
        $url501 = 'https://img.weixunchong.com/' . str_repeat('a', 501 - strlen('https://img.weixunchong.com/'));
        $this->assertSame(501, strlen($url501));
        $request = $this->buildPostRequest($this->validPost(['pay_photos' => [$url501]]));
        HomePrefillService::store($request);

        $raw = HomePrefillService::getRaw();
        $this->assertSame([substr($url501, 0, 500)], $raw['photos']);
    }

    public function testDisallowedPhotoUrlIsDropped(): void
    {
        $request = $this->buildPostRequest($this->validPost([
            'pay_photos' => ['https://evil.example.com/x.jpg', 'https://img.weixunchong.com/ok.jpg'],
        ]));
        HomePrefillService::store($request);

        $raw = HomePrefillService::getRaw();
        $this->assertSame(['https://img.weixunchong.com/ok.jpg'], $raw['photos']);
    }

    public function testStorePrunesExpiredPrefillEvenWithoutCoreData(): void
    {
        $_SESSION[HomePrefillService::SESSION_KEY] = ['pet_name' => '旧', 'captured_at' => time() - 90000];

        HomePrefillService::store($this->buildPostRequest([
            'species' => 'CAT', 'pet_name' => '', 'lost_location' => '', 'pay_photos' => [],
        ]));

        $this->assertArrayNotHasKey(HomePrefillService::SESSION_KEY, $_SESSION);
    }

    public function testRestoreThisOrderPrunesExpiredPrefillBeforeEarlyReturn(): void
    {
        $_SESSION[HomePrefillService::SESSION_KEY] = ['pet_name' => '旧', 'captured_at' => time() - 90000];

        // 快照无核心数据 → 提前 return，但过期 prefill 仍应被清理
        HomePrefillService::restoreThisOrder(['species' => 'DOG'], '20260420120000abcdef01');

        $this->assertArrayNotHasKey(HomePrefillService::SESSION_KEY, $_SESSION);
    }

    public function testRestoreThisOrderFallsBackToPayPhotosKey(): void
    {
        HomePrefillService::restoreThisOrder([
            'pet_name'    => '豆豆',
            'pay_photos'  => ['https://img.weixunchong.com/doudou-1.jpg'],
        ], '20260420120000abcdef01');

        $raw = HomePrefillService::getRaw();
        $this->assertSame(['https://img.weixunchong.com/doudou-1.jpg'], $raw['photos']);
    }

    public function testPlanTypeIsTrimmedBeforeValidation(): void
    {
        HomePrefillService::restoreThisOrder([
            'pet_name'  => '豆豆',
            'plan_type' => ' standard ',
        ], '20260420120000abcdef01');

        $raw = HomePrefillService::getRaw();
        $this->assertSame('standard', $raw['plan_type']);
    }

    public function testRestoreOrderNumberIsTrimmedBeforeValidation(): void
    {
        $order = '20260420120000abcdef01';
        HomePrefillService::restoreThisOrder(['pet_name' => '豆豆'], '  ' . $order . '  ');

        $this->assertSame($order, HomePrefillService::restoreOrderNumber());
    }

    public function testRestoreOrderNumberPrunesExpiredPrefill(): void
    {
        $_SESSION[HomePrefillService::SESSION_KEY] = ['pet_name' => '旧', 'captured_at' => time() - 90000];
        $_SESSION[HomePrefillService::RESTORE_ORDER_SESSION_KEY] = '20260420120000abcdef01';

        $this->assertSame('', HomePrefillService::restoreOrderNumber());
        $this->assertArrayNotHasKey(HomePrefillService::RESTORE_ORDER_SESSION_KEY, $_SESSION);
    }

    public function testRestoreOrderNumberTrimsStoredValue(): void
    {
        $_SESSION[HomePrefillService::SESSION_KEY] = ['pet_name' => 'x', 'captured_at' => time()];
        $order = '20260420120000abcdef01';
        $_SESSION[HomePrefillService::RESTORE_ORDER_SESSION_KEY] = ' ' . $order . ' ';

        $this->assertSame($order, HomePrefillService::restoreOrderNumber());
    }

    public function testPrefillMissingCapturedAtIsPruned(): void
    {
        // 无 captured_at → 视为无效快照，应清理
        $_SESSION[HomePrefillService::SESSION_KEY] = ['pet_name' => 'x'];
        $_SESSION[HomePrefillService::RESTORE_ORDER_SESSION_KEY] = '20260420120000abcdef01';

        $this->assertNull(HomePrefillService::getRaw());
        $this->assertArrayNotHasKey(HomePrefillService::SESSION_KEY, $_SESSION);
        $this->assertArrayNotHasKey(HomePrefillService::RESTORE_ORDER_SESSION_KEY, $_SESSION);
    }

    public function testPrefillAtExactTtlBoundaryIsStillValid(): void
    {
        // captured_at 距 now 恰好 86400 秒 → 未超过 TTL，应保留
        $_SESSION[HomePrefillService::SESSION_KEY] = ['pet_name' => 'x', 'captured_at' => time() - 86400];

        $this->assertIsArray(HomePrefillService::getRaw());
    }
}
