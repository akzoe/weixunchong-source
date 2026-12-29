<?php
declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once __DIR__ . '/../support/IntegrationFixtureCatalog.php';

final class IntegrationFixtureCatalogTest extends IntegrationTestCase
{
    private IntegrationFixtureCatalog $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = new IntegrationFixtureCatalog($this->db, 'CATALOG_SPEC');
    }

    protected function tearDown(): void
    {
        $this->fixtures->cleanup();
        $_SESSION = [];
        parent::tearDown();
    }

    public function testScenarioInterfacesCreateProductionShapedGraphAndCleanupIt(): void
    {
        $paid = $this->fixtures->paidOrder(['suffix' => 'PAID']);
        $voucher = $this->fixtures->refundableVoucher(['suffix' => 'REFUNDABLE']);
        $refund = $this->fixtures->pendingRefund([
            'suffix' => 'PENDING_REFUND',
            'refund' => ['refund_amount' => 39.00],
        ]);
        $admin = $this->fixtures->adminSession([
            'openid' => 'oCATALOG_SPEC_ADMIN',
            'admin_username' => 'catalog_admin',
        ]);

        $orderRow = $this->db->getRow(
            'SELECT pay_content, pay_species, trade_state FROM wx_submitted_info WHERE id = ?',
            [$paid['order_id']]
        );
        self::assertNotNull($orderRow);
        self::assertNotSame('', (string) $orderRow['pay_content']);
        self::assertNotSame('', (string) $orderRow['pay_species']);
        self::assertSame('SUCCESS', $orderRow['trade_state']);

        $paidVoucher = $this->db->getRow(
            'SELECT order_id, status, payment_channel FROM wx_voucher WHERE id = ?',
            [$paid['voucher_id']]
        );
        self::assertSame($paid['order_id'], (int) $paidVoucher['order_id']);
        self::assertSame('used', $paidVoucher['status']);
        self::assertSame('wechat', $paidVoucher['payment_channel']);

        $refundable = $this->db->getRow('SELECT status, price FROM wx_voucher WHERE id = ?', [$voucher['voucher_id']]);
        self::assertSame('pending', $refundable['status']);
        self::assertSame(138.0, (float) $refundable['price']);

        $request = $this->db->getRow(
            'SELECT voucher_id, status, refund_amount FROM wx_refund_requests WHERE id = ?',
            [$refund['request_id']]
        );
        self::assertSame($refund['voucher_id'], (int) $request['voucher_id']);
        self::assertSame('pending', $request['status']);
        self::assertSame(39.0, (float) $request['refund_amount']);

        self::assertSame('oCATALOG_SPEC_ADMIN', $admin['openid']);
        self::assertSame('catalog_admin', $_SESSION['admin_username']);
        self::assertSame('admin', $_SESSION['admin_role']);

        $this->fixtures->cleanup();

        self::assertNull($this->db->getRow('SELECT id FROM wx_submitted_info WHERE id = ?', [$paid['order_id']]));
        self::assertNull($this->db->getRow('SELECT id FROM wx_voucher WHERE id = ?', [$voucher['voucher_id']]));
        self::assertNull($this->db->getRow('SELECT id FROM wx_refund_requests WHERE id = ?', [$refund['request_id']]));
        self::assertNull($this->db->getRow('SELECT id FROM wx_users WHERE openid = ?', [$admin['openid']]));
    }

    public function testFaultInjectionEscapeHatchRejectsFixtureCreationAndCleanupSql(): void
    {
        foreach ([
            "INSERT INTO wx_users (openid) VALUES ('forbidden')",
            "DELETE FROM wx_users WHERE openid = 'forbidden'",
            'SET SESSION sql_mode = 0',
            'UPDATE wx_voucher SET price = 1 WHERE id = 1; UPDATE wx_voucher SET price = 2 WHERE id = 2',
        ] as $sql) {
            try {
                $this->fixtures->faultInjectionSql($sql);
                self::fail('Expected fault injection SQL rejection: ' . $sql);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('Fault injection', $error->getMessage());
            }
        }
    }

    public function testFaultInjectionEscapeHatchAllowsLockWaitTimeoutOnly(): void
    {
        $result = $this->fixtures->faultInjectionSql('SET SESSION innodb_lock_wait_timeout = ?', [2]);

        self::assertNotFalse($result);
    }

    public function testFaultInjectionEscapeHatchAllowsNarrowStateCorruption(): void
    {
        $fixture = $this->fixtures->refundableVoucher(['suffix' => 'FAULT']);

        $affected = $this->fixtures->faultInjectionSql(
            'UPDATE wx_voucher SET price = ? WHERE id = ?',
            [0, $fixture['voucher_id']]
        );

        self::assertSame(1, (int) $affected);
        $row = $this->db->getRow('SELECT price FROM wx_voucher WHERE id = ?', [$fixture['voucher_id']]);
        self::assertSame(0.0, (float) $row['price']);
    }
}
