<?php

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/PendingVoucherStatus.php';
require_once APP_ROOT . '/core/model/PaymentIntentStatus.php';
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php';

/**
 * 守护 wx_pending_vouchers / wx_payment_intents 两个 status 列的
 * PHP 常量类（PendingVoucherStatus / PaymentIntentStatus）与
 * DB ENUM 值域同步：任一侧改动而不同步另一侧，此处即红。
 * （wx_drafts.status 无生产常量类消费者，DraftStatus 已随 check-references 删除。）
 */
final class StatusEnumContractTest extends TestCase
{
    public function testPendingVoucherStatusAllMatchesCanonical(): void
    {
        self::assertSame(['pending', 'processed', 'failed'], PendingVoucherStatus::ALL);
    }

    public function testPaymentIntentStatusAllMatchesCanonical(): void
    {
        self::assertSame(['created', 'matched', 'mismatched'], PaymentIntentStatus::ALL);
    }

    public function testPendingVoucherStatusStaysInSyncWithVerifierEnumContract(): void
    {
        $root = dirname(__DIR__, 2);
        $verifier = (string) file_get_contents($root . '/tools/verify-db-schema.php');

        self::assertStringContainsString("enum('pending','processed','failed')", $verifier);
        self::assertSame(
            ['pending', 'processed', 'failed'],
            PendingVoucherStatus::ALL,
            'PendingVoucherStatus::ALL 必须与 verify-db-schema.php 的 wx_pending_vouchers.status ENUM 同步'
        );
    }

    public function testPaymentIntentStatusStaysInSyncWithVerifierEnumContract(): void
    {
        $root = dirname(__DIR__, 2);
        $verifier = (string) file_get_contents($root . '/tools/verify-db-schema.php');

        self::assertStringContainsString("enum('created','matched','mismatched')", $verifier);
        self::assertSame(
            ['created', 'matched', 'mismatched'],
            PaymentIntentStatus::ALL,
            'PaymentIntentStatus::ALL 必须与 verify-db-schema.php 的 wx_payment_intents.status ENUM 同步'
        );
    }

    public function testPetMaterialDeliveryStatusEnumsStayInSyncWithVerifier(): void
    {
        $root = dirname(__DIR__, 2);
        $verifier = (string) file_get_contents($root . '/tools/verify-db-schema.php');

        self::assertSame(
            ['awaiting_payment', 'generating', 'ready_private', 'generation_failed', 'public', 'contact_hidden', 'recovered', 'closed', 'expired', 'refunded'],
            PetMaterialDelivery::DELIVERY_STATUSES
        );
        self::assertSame(['queued', 'running', 'succeeded', 'failed', 'cancelled'], PetMaterialDelivery::JOB_STATUSES);
        self::assertSame(['page', 'phone', 'a4'], PetMaterialDelivery::MATERIALS);
        self::assertStringContainsString("enum('awaiting_payment','generating','ready_private','generation_failed','public','contact_hidden','recovered','closed','expired','refunded')", $verifier);
        self::assertStringContainsString("enum('queued','running','succeeded','failed','cancelled')", $verifier);
        self::assertStringContainsString("enum('page','phone','a4')", $verifier);
    }

    /**
     * OrderState 渲染穷举（2026-07-03 订单详情页面组整改）：
     * wx_submitted_info 实存四态（PENDINGPAY/USING/FINISHED/CANCELED）在
     * AccountActionProjection::orderStateMessage 须逐一有用户可读文案，禁止真实状态
     * 静默落 default「处理中」（PENDINGUSE 为虚拟凭证态，由列表渲染层直供 order_msg）。
     */
    public function testOrderStateMessageCoversAllPersistedStates(): void
    {
        require_once APP_ROOT . '/core/modules/OrderRecords/OrderState.php';

        $src = (string) file_get_contents(APP_ROOT . '/core/modules/AccountActions/AccountActionProjection.php');
        $persisted = array_diff(OrderState::ALL, [OrderState::PENDINGUSE]);

        self::assertSame(['PENDINGPAY', 'USING', 'FINISHED', 'CANCELED'], array_values($persisted));
        foreach ($persisted as $state) {
            self::assertMatchesRegularExpression(
                '/OrderState::' . $state . '\s*=>/',
                $src,
                "orderStateMessage 须显式映射 {$state}，不得落 default"
            );
        }
    }
}
