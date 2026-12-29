<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/PetMaterialRefund/PetMaterialRefund.php';

final class ManagedRefundRecoveryTest extends TestCase
{
    private array $env;
    private array $row;
    private array $reply;
    private int $queries = 0;
    private int $dispatches = 0;

    protected function setUp(): void
    {
        $this->env = EnvConfig::all();
        EnvConfig::setForTesting(['WECHAT_APP_ID' => 'wx-test', 'MCHID' => 'm-test', 'API_KEY' => 'unit-only']);
        $this->row = [
            'id' => 71, 'delivery_id' => 81, 'version_number' => 1, 'payment_channel' => 'wechat',
            'refund_no' => 'PMR001', 'provider_transaction_id' => 'tx1', 'out_trade_no' => 'PM000001',
            'refund_amount' => '19.99', 'provider_refund_id' => 'wx1', 'provider_succeeded_at' => null,
            'status' => 'refunding', 'dispatch_started_at' => date('Y-m-d H:i:s', time() - 601), 'retry_count' => 0,
        ];
        $this->reply = [
            'return_code' => 'SUCCESS', 'result_code' => 'SUCCESS', 'appid' => 'wx-test', 'mch_id' => 'm-test',
            'out_trade_no' => 'PM000001', 'transaction_id' => 'tx1', 'total_fee' => '1999', 'refund_count' => '1',
            'out_refund_no_0' => 'PMR001', 'refund_id_0' => 'wx1', 'refund_fee_0' => '1999', 'refund_status_0' => 'SUCCESS',
        ];
    }

    protected function tearDown(): void
    {
        EnvConfig::setForTesting($this->env);
    }

    public function testTimeoutEntersReviewWithoutClaimingOrDispatching(): void
    {
        $db = new RecordingFakeDatabase(null, function (string $sql): array {
            return strpos($sql, "status = 'refunding'") !== false ? [$this->row] : [];
        });
        $stats = $this->execution($db)->retryDue(1);
        self::assertSame(['processed' => 1, 'initiated' => 0, 'reconciled' => 0, 'blocked' => 1], $stats);
        self::assertCount(1, $db->updates);
        self::assertSame('reconciliation_required', $db->updates[0]['data']['status']);
        self::assertStringContainsString('provider_succeeded_at IS NULL', $db->updates[0]['where']);
        self::assertContains('refunding', $db->updates[0]['params']);
        self::assertSame(0, $this->queries + $this->dispatches);
    }

    public function testSignedSingleRefundQueryPersistsSuccessBeforeClosing(): void
    {
        $this->row['status'] = 'reconciliation_required';
        $db = $this->database();
        $result = $this->execution($db)->verifyWechat(71);
        self::assertSame('REFUNDED', $result['state']);
        self::assertSame(1, $this->queries);
        self::assertSame(0, $this->dispatches);
        self::assertSame('wx1', $db->updates[0]['data']['provider_refund_id']);
        self::assertNotEmpty($db->updates[0]['data']['provider_succeeded_at']);
        self::assertSame('wx_pet_deliveries', $db->updates[1]['table']);
        self::assertSame('completed', end($db->updates)['data']['status']);
    }

    public function testSignedRefundQueryRequiresMatchingSettlementAmountWhenPresent(): void
    {
        $this->reply['settlement_refund_fee_0'] = '1998';
        $db = $this->database();
        self::assertSame('conflict', $this->execution($db)->verifyWechat(71)['kind']);
        self::assertSame([], $db->updates);
        $this->reply['settlement_refund_fee_0'] = '1999';
        self::assertSame('REFUNDED', $this->execution($db)->verifyWechat(71)['state']);
        self::assertSame(0, $this->dispatches);
    }

    public function testUnsignedConflictingOrPendingRepliesNeverSettle(): void
    {
        foreach (['sign', 'return_code', 'result_code', 'appid', 'mch_id', 'out_trade_no', 'transaction_id',
            'out_refund_no_0', 'refund_id_0', 'total_fee', 'refund_fee_0', 'refund_count', 'refund_status_0'] as $key) {
            $original = $this->reply;
            $this->reply[$key] = $key === 'refund_status_0' ? 'PROCESSING' : 'wrong';
            $db = $this->database();
            self::assertSame('conflict', $this->execution($db)->verifyWechat(71)['kind'], $key);
            self::assertSame([], $db->updates, $key);
            $this->reply = $original;
        }
        self::assertSame(count($this->reply) + 1, $this->queries);
        self::assertSame(0, $this->dispatches);
    }

    public function testClosureOnlyRequiresDurableEvidenceAndNeverCallsWechat(): void
    {
        $this->row['status'] = 'failed_review';
        $this->row['retry_count'] = 5;
        $db = $this->database();
        $execution = $this->execution($db);
        self::assertSame('conflict', $execution->retryClosure(71)['kind']);
        self::assertSame([], $db->updates);
        $this->row['provider_succeeded_at'] = '2026-08-14 10:00:00';
        self::assertSame('REFUNDED', $execution->retryClosure(71)['state']);
        self::assertSame('wx_pet_deliveries', $db->updates[0]['table']);
        $completed = end($db->updates);
        self::assertSame('completed', $completed['data']['status']);
        self::assertContains('failed_review', $completed['params']);
        self::assertArrayNotHasKey('provider_succeeded_at', $completed['data']);
        $writes = $db->updates;
        $this->row['status'] = 'completed';
        $execution->retryClosure(71);
        $execution->verifyWechat(71);
        self::assertSame($writes, $db->updates);
        self::assertSame(0, $this->queries + $this->dispatches);
    }

    public function testDispatchRetriesDoNotConsumeLocalClosureBudget(): void
    {
        $this->row['retry_count'] = 4;
        $db = $this->database(false);
        $this->execution($db)->settleFromNotify($this->row, 'PMR001', true, 'wx1');
        self::assertSame(0, $db->updates[0]['data']['retry_count'] ?? null);
        self::assertNotEmpty($db->updates[0]['data']['next_retry_at']);
        $this->row['status'] = 'reconciliation_required';
        $this->row['provider_succeeded_at'] = '2026-08-14 10:00:00';
        $db = $this->database(true);
        $this->execution($db)->settleFromNotify($this->row, 'PMR001', true, 'wx1');
        foreach ($db->updates as $update) {
            self::assertArrayNotHasKey('retry_count', $update['data']);
        }
        self::assertSame(0, $this->queries + $this->dispatches);
    }

    public function testQueryCannotCloseAfterConcurrentCallbackWins(): void
    {
        $db = new class($this->row) extends RecordingFakeDatabase {
            public function update($table, $data, $where, $whereParams = [])
            {
                parent::update($table, $data, $where, $whereParams);
                return 0;
            }
        };
        self::assertSame('conflict', $this->execution($db)->verifyWechat(71)['kind']);
        self::assertSame(1, $this->queries);
        self::assertCount(1, $db->updates);
        self::assertStringContainsString('provider_succeeded_at IS NULL', $db->updates[0]['where']);
        self::assertStringContainsString('status = ?', $db->updates[0]['where']);
        self::assertSame(0, $this->dispatches);
    }

    public function testClosureRollsBackIfLedgerCannotComplete(): void
    {
        $this->row['status'] = 'failed_review';
        $this->row['retry_count'] = 5;
        $this->row['provider_succeeded_at'] = '2026-08-14 10:00:00';
        $db = new class($this->row + ['current_version' => 1]) extends RecordingFakeDatabase {
            public function update($table, $data, $where, $whereParams = [])
            {
                parent::update($table, $data, $where, $whereParams);
                return $table === 'wx_pet_delivery_refunds' ? 0 : 1;
            }
        };
        self::assertSame('conflict', $this->execution($db)->retryClosure(71)['kind']);
        self::assertStringContainsString('FOR UPDATE', $db->queries[0]['sql']);
        self::assertContains('update:wx_pet_deliveries', $db->calls);
        self::assertContains('update:wx_pet_delivery_refunds', $db->calls);
        self::assertSame('rollback', end($db->calls));
        self::assertNotContains('commit', $db->calls);
        self::assertSame(0, $this->queries + $this->dispatches);
    }

    public function testFailedManualClosureKeepsEvidenceAndRemainsActionable(): void
    {
        $this->row['status'] = 'failed_review';
        $this->row['retry_count'] = 5;
        $this->row['provider_succeeded_at'] = '2026-08-14 10:00:00';
        $db = $this->database(false);
        self::assertSame('conflict', $this->execution($db)->retryClosure(71)['kind']);
        self::assertSame([], $db->updates);
        self::assertSame(0, $this->queries + $this->dispatches);
    }

    private function database(bool $deliveryExists = true): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(function (string $sql) use ($deliveryExists): ?array {
            if (strpos($sql, 'wx_pet_delivery_refunds') !== false) {
                return $this->row;
            }
            return $deliveryExists ? ['id' => 81, 'current_version' => 3, 'status' => 'ready_private'] : null;
        });
    }

    private function execution(RecordingFakeDatabase $db): ManagedRefundExecution
    {
        $gateway = new WechatRefundGateway(function (): array {
            $this->dispatches++;
            return ['success' => false];
        });
        return new ManagedRefundExecution($db, ['wechat' => $gateway], function (string $url, string $xml) use ($db): string {
            self::assertFalse($db->inTransaction());
            self::assertSame('https://api.mch.weixin.qq.com/pay/refundquery', $url);
            $request = WxpayBase::xmlToArray($xml);
            self::assertSame('PMR001', $request['out_refund_no']);
            self::assertSame(WxpayBase::getSign($request, 'unit-only'), $request['sign']);
            $this->queries++;
            return WxpayBase::arrayToXml($this->reply + ['sign' => WxpayBase::getSign($this->reply, 'unit-only')]);
        });
    }
}
