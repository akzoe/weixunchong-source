<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/HomePrefill/HomePrefillService.php';

final class HomePrefillSanitizationTest extends TestCase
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

    public function testStoreKeepsExactlyThePrefillContractFields(): void
    {
        $prefill = $this->store([
            'pet_name' => '橘子',
            'price' => '0.01',
            'openid' => 'attacker',
            'admin_role' => 'admin',
            'order_state' => 'FINISHED',
            'auto_public_authorized' => '1',
        ]);

        self::assertSame([
            'pet_name', 'breed', 'color', 'lost_date', 'lost_area', 'lost_location',
            'contact_name', 'contact_phone', 'description', 'species', 'gender',
            'size', 'photos', 'captured_at',
        ], array_keys($prefill));
        self::assertArrayNotHasKey('price', $prefill);
        self::assertArrayNotHasKey('openid', $prefill);
        self::assertArrayNotHasKey('admin_role', $prefill);
        self::assertArrayNotHasKey('order_state', $prefill);
        self::assertArrayNotHasKey('auto_public_authorized', $prefill);
    }

    public function testStoreFillsMissingTextFieldsWithEmptyStrings(): void
    {
        $prefill = $this->store([
            'pet_name' => '橘子',
            'breed' => null,
            'color' => null,
            'lost_date' => null,
            'lost_area' => null,
            'contact_name' => null,
            'contact_phone' => null,
            'description' => null,
        ]);

        foreach (['breed', 'color', 'lost_date', 'lost_area', 'contact_name', 'contact_phone', 'description'] as $field) {
            self::assertSame('', $prefill[$field], "missing field {$field} must normalize to an empty string");
        }
    }

    public function testStoreCapsEachTextFieldAtItsContractLimit(): void
    {
        $prefill = $this->store([
            'pet_name' => str_repeat('a', 80),
            'breed' => str_repeat('b', 80),
            'color' => str_repeat('c', 80),
            'lost_area' => str_repeat('l', 150),
            'lost_location' => str_repeat('x', 250),
            'contact_name' => str_repeat('n', 30),
            'description' => str_repeat('d', 800),
        ]);

        self::assertSame(50, mb_strlen($prefill['pet_name'], 'UTF-8'));
        self::assertSame(50, mb_strlen($prefill['breed'], 'UTF-8'));
        self::assertSame(50, mb_strlen($prefill['color'], 'UTF-8'));
        self::assertSame(100, mb_strlen($prefill['lost_area'], 'UTF-8'));
        self::assertSame(200, mb_strlen($prefill['lost_location'], 'UTF-8'));
        self::assertSame(20, mb_strlen($prefill['contact_name'], 'UTF-8'));
        self::assertSame(500, mb_strlen($prefill['description'], 'UTF-8'));
    }

    public function testStoreTruncatesMultibyteTextByCharacter(): void
    {
        $prefill = $this->store(['pet_name' => str_repeat('猫', 60)]);

        self::assertSame(str_repeat('猫', 50), $prefill['pet_name']);
        self::assertSame($prefill['pet_name'], mb_convert_encoding($prefill['pet_name'], 'UTF-8', 'UTF-8'));
    }

    public function testStoreStripsHtmlAndTrimsText(): void
    {
        $prefill = $this->store([
            'pet_name' => '橘子',
            'contact_name' => "  <b>张三</b>  ",
            'description' => '<script>alert(1)</script>正文',
        ]);

        self::assertSame('张三', $prefill['contact_name']);
        self::assertStringNotContainsString('<script>', $prefill['description']);
        self::assertStringContainsString('正文', $prefill['description']);
    }

    public function testStoreRejectsNonScalarTextAndAcceptsScalarPhone(): void
    {
        $prefill = $this->store([
            'pet_name' => ['array', 'value'],
            'lost_location' => '世纪公园',
            'contact_phone' => 13800138000,
        ]);

        self::assertSame('', $prefill['pet_name']);
        self::assertSame('13800138000', $prefill['contact_phone']);
    }

    /** @param array<string,mixed> $overrides */
    private function store(array $overrides): array
    {
        $_POST = array_merge([
            'species' => 'CAT',
            'gender' => '公',
            'size' => '小型',
            'lost_date' => '2026-04-20',
            'contact_phone' => '13800138000',
            'pet_name' => '小橘',
            'lost_location' => '朝阳公园',
            'pay_photos' => [],
        ], $overrides);

        HomePrefillService::store(new Request());
        $prefill = HomePrefillService::getRaw();
        self::assertIsArray($prefill);

        return $prefill;
    }
}
