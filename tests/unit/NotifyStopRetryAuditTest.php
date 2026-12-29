<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/WechatNotifyHandler.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

final class NotifyStopRetryAuditTest extends TestCase
{
    /** @var mixed */
    private $previousDatabase;

    protected function setUp(): void
    {
        $this->previousDatabase = wxc_test_database_instance_property()->getValue();
    }

    protected function tearDown(): void
    {
        wxc_test_database_instance_property()->setValue(null, $this->previousDatabase);
    }

    public function testRawWechatReplayIsSanitizedBeforeDurableDeadLetterWrite(): void
    {
        $database = new RecordingFakeDatabase();
        wxc_test_database_instance_property()->setValue(null, $database);
        $rawBody = '<xml>'
            . '<transaction_id>WX_TX_AUDIT_001</transaction_id>'
            . '<out_trade_no>ORDER_AUDIT_001</out_trade_no>'
            . '<refund_fee>13800</refund_fee>'
            . '<private_note>must-not-persist</private_note>'
            . '</xml>';

        WechatNotifyHandler::recordStopRetryAudit(
            'wechat_refund',
            new RuntimeException('Connection refused during refund settlement'),
            $rawBody
        );

        self::assertCount(1, $database->insertIgnores);
        $insert = $database->insertIgnores[0];
        self::assertSame('wx_pending_vouchers', $insert['table']);
        self::assertSame('WX_TX_AUDIT_001', $insert['data']['transaction_id'] ?? null);
        self::assertSame('ORDER_AUDIT_001', $insert['data']['out_trade_no'] ?? null);
        self::assertSame('wechat_refund_stop_retry_circuit_open', $insert['data']['source'] ?? null);
        self::assertSame('failed', $insert['data']['status'] ?? null);

        $callbackData = json_decode((string) ($insert['data']['callback_data'] ?? ''), true);
        self::assertSame(hash('sha256', $rawBody), $callbackData['raw_body_sha256'] ?? null);
        self::assertSame((string) strlen($rawBody), $callbackData['raw_body_len'] ?? null);
        self::assertStringNotContainsString('must-not-persist', (string) ($insert['data']['callback_data'] ?? ''));
    }
}
