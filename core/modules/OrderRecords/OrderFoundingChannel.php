<?php
declare(strict_types=1);

/**
 * How a wx_submitted_info order was founded.
 *
 * Copy and snapshot on the order detail page follow this channel.
 */
final class OrderFoundingChannel
{
    public const VOUCHER_REDEEM = 'voucher_redeem';
    public const PROVIDER_PAY = 'provider_pay';
    public const PENDING_PAY = 'pending_pay';

    public const VOUCHER_TRADE_MSG = '卡券核销';

    /**
     * @param array<string,mixed> $row
     */
    public static function fromOrderRow(array $row, int $payTimeStamp): string
    {
        if ($payTimeStamp <= 0) {
            return self::PENDING_PAY;
        }
        if ((string) ($row['trade_msg'] ?? '') === self::VOUCHER_TRADE_MSG) {
            return self::VOUCHER_REDEEM;
        }
        return self::PROVIDER_PAY;
    }

    private function __construct()
    {
    }
}
