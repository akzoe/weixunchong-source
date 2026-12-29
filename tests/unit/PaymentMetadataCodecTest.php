<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/PaymentMetadataCodec.php';

final class PaymentMetadataCodecTest extends TestCase
{
    public function testDecodeWithoutDraftId(): void
    {
        self::assertSame([
            'phone' => '13800138000',
            'auto_use' => 1,
            'species' => 'CAT',
            'draft_id' => null,
        ], PaymentMetadataCodec::decode('p=13800138000&au=1&sp=cat'));
    }

    public function testDecodeWithDraftId(): void
    {
        self::assertSame([
            'phone' => '13800138000',
            'auto_use' => 1,
            'species' => 'DOG',
            'draft_id' => 123,
        ], PaymentMetadataCodec::decode('p=13800138000&au=1&sp=dog&d=123'));
    }

    public function testDecodeKeepsAutoUseWithoutPhone(): void
    {
        self::assertSame([
            'phone' => '',
            'auto_use' => 1,
            'species' => 'CAT',
            'draft_id' => 456,
        ], PaymentMetadataCodec::decode('au=1&sp=cat&d=456'));
    }

    public function testDecodeAcceptsEachPassbackKeyAlone(): void
    {
        self::assertSame([
            'phone' => '',
            'auto_use' => 1,
            'species' => '',
            'draft_id' => null,
        ], PaymentMetadataCodec::decode('au=1'));
        self::assertSame([
            'phone' => '',
            'auto_use' => 0,
            'species' => 'CAT',
            'draft_id' => null,
        ], PaymentMetadataCodec::decode('sp=cat'));
        self::assertSame([
            'phone' => '',
            'auto_use' => 0,
            'species' => '',
            'draft_id' => 7,
        ], PaymentMetadataCodec::decode('d=7'));
        self::assertSame([
            'phone' => '',
            'auto_use' => 0,
            'species' => '',
            'draft_id' => null,
        ], PaymentMetadataCodec::decode('other=1'));
    }
}
