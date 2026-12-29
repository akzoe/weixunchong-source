<?php

declare(strict_types=1);

require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../PetMaterialDelivery/PetMaterialDelivery.php';
require_once __DIR__ . '/Internal/PaymentIntentRepository.php';

/**
 * 托管寻宠素材订单的支付回调确认：微信与支付宝共用同一事务与锁顺序。
 */
final class ManagedPaymentConfirmation
{
    /** @param array<string,mixed> $payload */
    public static function confirm(array $payload): bool
    {
        $orderNumber = trim((string) ($payload['out_trade_no'] ?? ''));
        $transactionId = trim((string) ($payload['transaction_id'] ?? ''));
        $delivery = new PetMaterialDelivery();
        if (($delivery->loadPaymentReturnProjection($orderNumber)['kind'] ?? '') !== 'managed') {
            return false;
        }

        return Database::getInstance()->runInTransaction(
            function () use ($orderNumber, $transactionId, $delivery): bool {
                // 锁顺序与立单一致（intent → delivery），先落渠道证据。
                if (!(new PaymentIntentRepository())->recordVerifiedCallback($orderNumber, $transactionId)) {
                    throw new RuntimeException('managed payment evidence is unavailable');
                }
                $result = $delivery->confirmVerifiedPaymentIfManaged($orderNumber);
                if (($result['kind'] ?? '') !== 'managed') {
                    throw new RuntimeException('managed pet material delivery is unavailable');
                }
                return true;
            }
        );
    }
}
