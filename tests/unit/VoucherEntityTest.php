<?php

use PHPUnit\Framework\TestCase;

final class VoucherEntityTest extends TestCase
{
    private function sampleRow(): array
    {
        return [
            'id'                 => '42',              // 测强制 int 转换
            'voucher_code'       => 'XC12345678',
            'user_openid'        => 'oABC_123',
            'user_phone'         => '13800138000',
            'plan_type'          => 'standard',
            'price'              => '99.00',           // 测字符串 → float
            'status'             => 'pending',
            'purchase_time'      => '2026-04-24 10:00:00',
            'expire_time'        => '2026-05-24 10:00:00',
            'use_time'           => null,
            'order_id'           => null,
            'draft_id'           => '7',
            'refund_time'        => null,
            'wx_transaction_id'  => '4200001234202604240000000001',
            'wx_refund_id'       => null,
            'source'             => 'wechat_jsapi',
            'ip'                 => '1.2.3.4',
            'created_at'         => '2026-04-24 10:00:00',
            'updated_at'         => '2026-04-24 10:00:00',
            'auto_use'           => '1',
            'auto_use_species'   => 'cat',
        ];
    }

    public function testFromRowMapsAllFields(): void
    {
        $v = VoucherEntity::fromRow($this->sampleRow());

        $this->assertSame(42, $v->id);
        $this->assertSame('XC12345678', $v->voucherCode);
        $this->assertSame('oABC_123', $v->userOpenid);
        $this->assertSame('13800138000', $v->userPhone);
        $this->assertSame('standard', $v->planType);
        $this->assertSame(99.00, $v->price);
        $this->assertSame('pending', $v->status);
        $this->assertSame(7, $v->draftId);
        $this->assertSame('wechat_jsapi', $v->source);
        $this->assertSame(1, $v->autoUse);
        $this->assertSame('cat', $v->autoUseSpecies);
    }

    public function testFromRowNullableFields(): void
    {
        $v = VoucherEntity::fromRow($this->sampleRow());

        $this->assertNull($v->useTime);
        $this->assertNull($v->orderId);
        $this->assertNull($v->refundTime);
        $this->assertNull($v->wxRefundId);
    }

    public function testFromRowEmptyStringBecomesNullForNullableFields(): void
    {
        $row = $this->sampleRow();
        $row['user_openid'] = '';      // 空串 → null
        $row['draft_id'] = '';          // 空串 → null (nullableInt)
        $row['auto_use_species'] = '';  // 空串 → null

        $v = VoucherEntity::fromRow($row);

        $this->assertNull($v->userOpenid);
        $this->assertNull($v->draftId);
        $this->assertNull($v->autoUseSpecies);
    }

    public function testFromRowAppliesSafeDefaultsWhenFieldMissing(): void
    {
        $v = VoucherEntity::fromRow([]);

        $this->assertSame(0, $v->id);
        $this->assertSame('', $v->voucherCode);
        $this->assertSame('', $v->planType);
        $this->assertSame(0.0, $v->price);
        $this->assertSame('pending', $v->status);
        $this->assertSame('buy', $v->source);
        $this->assertSame(0, $v->autoUse);
        $this->assertNull($v->userOpenid);
    }

    public function testToArrayRoundTripPreservesSnakeCaseKeys(): void
    {
        $row = $this->sampleRow();
        $v = VoucherEntity::fromRow($row);
        $out = $v->toArray();

        // 所有 snake_case key 都存在
        foreach (array_keys($row) as $key) {
            $this->assertArrayHasKey($key, $out, "missing key {$key} in toArray()");
        }

        // 关键字段往返等值（注意 id 和 price 会被强制类型，不等于原字符串）
        $this->assertSame(42, $out['id']);
        $this->assertSame('XC12345678', $out['voucher_code']);
        $this->assertSame(99.00, $out['price']);
        $this->assertSame('cat', $out['auto_use_species']);
        $this->assertNull($out['use_time']);
    }

    public function testStatusRoundTrip(): void
    {
        $row = $this->sampleRow();
        foreach (['pending', 'used', 'refunded', 'expired'] as $status) {
            $row['status'] = $status;
            $this->assertSame($status, VoucherEntity::fromRow($row)->status);
            $this->assertSame($status, VoucherEntity::fromRow($row)->toArray()['status']);
        }
    }

    public function testFromRowHandlesIntegerDraftId(): void
    {
        $row = $this->sampleRow();
        $row['draft_id'] = 99;  // 直接是 int
        $v = VoucherEntity::fromRow($row);
        $this->assertSame(99, $v->draftId);
    }

    public function testFromRowCastsNonNumericNullableIntToZero(): void
    {
        // 非数值字符串必须经 (int) 归一为 0；去掉 cast 会违反 ?int 返回类型
        $row = $this->sampleRow();
        $row['draft_id'] = 'abc';
        $row['order_id'] = '12x';

        $v = VoucherEntity::fromRow($row);

        $this->assertSame(0, $v->draftId);
        $this->assertSame(12, $v->orderId);
    }

    public function testToArrayNullableRemainNull(): void
    {
        $v = VoucherEntity::fromRow([]);
        $out = $v->toArray();
        $this->assertNull($out['user_openid']);
        $this->assertNull($out['order_id']);
        $this->assertNull($out['draft_id']);
    }
}
