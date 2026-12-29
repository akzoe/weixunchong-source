<?php
declare(strict_types=1);
require_once __DIR__ . '/IntegrationTestCase.php';

/** Reproduce production's historic general_ci / managed unicode_ci join. */
final class LegacyPublicCollationTest extends IntegrationTestCase
{
    private mysqli $connection;
    private array $temporaryTables = [];
    private string $legacyOrder;
    private string $managedOrder;

    protected function setUp(): void
    {
        parent::setUp();
        $property = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('conn'));
        $this->connection = $property->getValue($this->db);
        foreach (['wx_submitted_info', 'wx_pet_deliveries'] as $table) {
            // Session-only shadows: no ALTER/TRUNCATE touches permanent test tables.
            $ddl = $this->db->getRowStrict('SHOW CREATE TABLE ' . $table);
            $sql = preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', (string) $ddl['Create Table'], 1);
            if (!$this->connection->query($sql)) {
                throw new RuntimeException('Cannot create isolated collation fixture: ' . $this->connection->error);
            }
            $this->temporaryTables[] = $table;
        }
        if (!$this->connection->query('ALTER TABLE wx_submitted_info MODIFY order_number VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL')
            || !$this->connection->query('ALTER TABLE wx_pet_deliveries MODIFY out_trade_no VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL')) {
            throw new RuntimeException('Cannot establish production collation fixture');
        }
        $this->legacyOrder = date('YmdHis') . bin2hex(random_bytes(4));
        $this->managedOrder = date('YmdHis') . bin2hex(random_bytes(4));
        foreach ([$this->legacyOrder, $this->managedOrder] as $order) {
            $this->db->insert('wx_submitted_info', [
                'order_number' => $order, 'trade_state' => 'SUCCESS', 'order_state' => 'USING',
                'pay_species' => 'CAT', 'pay_petname' => '测试宠物', 'pay_content' => '合成历史公开资料',
                'pay_photos' => '["/app/assets/img/logo.png"]', 'pay_time_stamp' => time(),
                'search_submitted_at' => 0,
            ]);
        }
        $this->db->insert('wx_pet_deliveries', [
            'payment_intent_id' => 1, 'out_trade_no' => $this->managedOrder,
            'contact_phone' => '13800138000', 'plan_type' => 'standard',
        ]);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->temporaryTables) as $table) {
            $this->connection->query('DROP TEMPORARY TABLE IF EXISTS ' . $table);
        }
        parent::tearDown();
    }

    public function testHistoricalPublicReadSurvivesMixedCollationsWhileManagedOrderStaysExcluded(): void
    {
        $poster = new PublicPoster();
        self::assertNotNull($poster->load($this->legacyOrder));
        self::assertNull($poster->load($this->managedOrder));
    }

    public function testSearchReadSurvivesMixedCollationsWithoutSubmittingManagedOrder(): void
    {
        $orders = (new OrderRepository($this->db))->findDueForSearchSubmit();
        self::assertSame([$this->legacyOrder], $orders);
    }

    public function testTenDigitHistoricPageAndPhotoRemainSeparateFromManagedDelivery(): void
    {
        $this->db->update('wx_submitted_info', ['order_number' => '1234567890'], 'order_number = ?', [$this->legacyOrder]);
        self::assertFalse(InputFilter::validateOrderNumber('1234567890'));
        $poster = new PublicPoster();
        $data = $poster->load('1234567890');
        self::assertIsArray($data);
        parse_str((string) parse_url($data['photos'][0], PHP_URL_QUERY), $query);
        $photo = $poster->loadPhoto('1234567890', 0, $query['v']);
        self::assertSame('photo', $photo['kind']);
        self::assertSame(file_get_contents(APP_ROOT . '/assets/img/logo.png'), $photo['content']);
        $this->db->update('wx_pet_deliveries', ['out_trade_no' => '1234567890'], 'out_trade_no = ?', [$this->managedOrder]);
        self::assertNull($poster->load('1234567890'));
        self::assertSame(['kind' => 'not_found'], $poster->loadPhoto('1234567890', 0, $query['v']));
    }
}
