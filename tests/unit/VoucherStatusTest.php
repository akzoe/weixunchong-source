<?php

use PHPUnit\Framework\TestCase;

final class VoucherStatusTest extends TestCase
{
    public function testConstantValuesMatchDatabaseConvention(): void
    {
        // 字面量与 wx_voucher.status ENUM 的实际存储值必须 byte-for-byte 一致
        // ENUM 5 值：pending / used / refunding / refunded / expired（20260503_schema_drift_fix.sql 扩展）
        $this->assertSame('pending',   VoucherStatus::PENDING);
        $this->assertSame('used',      VoucherStatus::USED);
        $this->assertSame('refunding', VoucherStatus::REFUNDING);
        $this->assertSame('refunded',  VoucherStatus::REFUNDED);
        $this->assertSame('expired',   VoucherStatus::EXPIRED);
    }

    public function testAllContainsExactlyFiveCanonicalStatuses(): void
    {
        $this->assertSame(
            ['pending', 'used', 'refunding', 'refunded', 'expired'],
            VoucherStatus::ALL
        );
    }

    public function testVoucherEntityStatusLiteralsAlignWithConstants(): void
    {
        // 当 VoucherEntity 渐进迁移到常量时，本断言能提前抓到不一致
        $entity = VoucherEntity::fromRow(['status' => VoucherStatus::PENDING]);
        $this->assertSame(VoucherStatus::PENDING, $entity->status);

        $entity = VoucherEntity::fromRow(['status' => VoucherStatus::USED]);
        $this->assertSame(VoucherStatus::USED, $entity->status);

        $entity = VoucherEntity::fromRow(['status' => VoucherStatus::REFUNDED]);
        $this->assertSame(VoucherStatus::REFUNDED, $entity->status);

        $entity = VoucherEntity::fromRow(['status' => VoucherStatus::EXPIRED]);
        $this->assertSame(VoucherStatus::EXPIRED, $entity->status);
    }
}
