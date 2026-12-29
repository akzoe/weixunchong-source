<?php

declare(strict_types=1);

require_once __DIR__ . '/Internal/SmsService.php';
require_once __DIR__ . '/Internal/SmsNoticeQueue.php';

/**
 * The only caller interface for transactional SMS delivery.
 *
 * Business modules select an approved template by name. Provider credentials,
 * throttling and transport details stay behind this root.
 */
final class SmsDelivery
{
    public const SUBMITTED = 'delivery_submitted';
    public const CLUE = 'delivery_new_clue';
    public const CLOSED = 'delivery_closed';
    public const RESOLVED = 'aftersales_result';
    public const REFUNDED = 'delivery_refunded';
    public const VOUCHER_RECEIVED = 'voucher_refund_received';
    public const VOUCHER_REJECTED = 'voucher_refund_rejected';
    public const VOUCHER_REFUNDED = 'voucher_refunded';

    public static function noticesEnabled(): bool
    {
        return (string) EnvConfig::get('SMS_SERVICE_NOTICES_ENABLED', '') === '1'
            && EnvConfig::get('SMS_PROVIDER', '') === 'tencent'
            && (string) EnvConfig::get('SMS_TENCENT_SDK_APP_ID', '') === '1401240538';
    }

    // No external I/O on request paths. Record only transitions from the owning transaction.
    public static function noticeAfterCommit(Database $db, string $event, int $sourceId, string $occurrence = ''): void
    {
        if ($sourceId <= 0 || !self::noticesEnabled()) {
            return;
        }
        $db->afterCommit(static function () use ($db, $event, $sourceId, $occurrence): void {
            $db->insertIgnore('wx_sms_notices', [
                'event_type' => $event, 'source_id' => $sourceId, 'occurrence' => $occurrence,
            ]);
        });
    }

    /** @return array<string,int> */
    public static function processNotices(int $batch): array
    {
        if (!self::noticesEnabled()) {
            return ['disabled' => 1];
        }
        return (new SmsNoticeQueue(Database::getInstance()))->process($batch);
    }

    /** Necessary configuration for anonymous paid-material recovery; performs no I/O. */
    public static function claimConfigurationReady(): bool
    {
        if (EnvConfig::get('SMS_PROVIDER', '') !== 'tencent') {
            return false;
        }
        foreach (['SMS_TENCENT_SECRET_ID', 'SMS_TENCENT_SECRET_KEY', 'SMS_TENCENT_SDK_APP_ID',
            'SMS_TENCENT_SIGN_NAME', 'SMS_TENCENT_TEMPLATE_DELIVERY_CLAIM_OTP'] as $key) {
            if (trim((string) EnvConfig::get($key, '')) === '') {
                return false;
            }
        }
        return true;
    }

    /**
     * @param string[] $vars
     * @return array{skipped:bool,success?:bool,reason?:string,provider_code?:string}
     */
    public static function send(string $phone, string $templateName, array $vars = []): array
    {
        return SmsService::send($phone, $templateName, $vars);
    }

    /**
     * The caller has already locked a paid delivery and matched its saved phone.
     * This narrowly bypasses the legacy voucher/submitted-info customer lookup,
     * which cannot see managed delivery records.
     *
     * @return array{skipped:bool,success?:bool,reason?:string,provider_code?:string}
     */
    public static function sendForVerifiedDeliveryClaim(string $phone, string $otp): array
    {
        return SmsService::send($phone, 'delivery_claim_otp', [$otp, '10'], [
            'skip_user_check' => true,
        ]);
    }

    /**
     * The delivery root has already locked a current owner and the publication
     * that they chose to expose. Managed delivery records are not vouchers, so
     * this cannot use the legacy customer lookup.
     *
     * @return array{skipped:bool,success?:bool,reason?:string,provider_code?:string}
     */
    public static function sendForManagedDeliveryExpiryReminder(string $phone): array
    {
        return SmsService::send($phone, 'delivery_public_expiry_reminder', ['24'], [
            'skip_user_check' => true,
        ]);
    }

    private function __construct()
    {
    }
}
