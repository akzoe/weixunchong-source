<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/AccountSubject/AccountSubjectWriteGuard.php';
require_once APP_ROOT . '/core/modules/AccountTermination/AccountTerminationLifecycle.php';
require_once APP_ROOT . '/core/modules/VoucherLifecycle/VoucherService.php';

final class AccountTerminationLifecycleFakeDatabase extends RecordingFakeDatabase
{
    public bool $hasPendingVoucher = false;
    public bool $hasActiveOrder = false;
    public string $userName = 'active';
    public ?string $intentPhone = '13900139000';
    public string $intentOwnerOpenid = '';
    public ?int $intentDraftId = null;
    /** @var array<int,array{id:int,out_trade_no?:string,status?:string}> */
    public array $ownedIntentRows = [];
    /** @var array<int,array{id:int,out_trade_no?:string,openid?:string,status?:string,callback_data?:string}> */
    public array $pendingVoucherRows = [];
    /** @var array<int,array{id:int,out_trade_no?:string,openid?:string,status?:string,callback_data?:string}>|null */
    public ?array $lockedPendingVoucherRows = null;
    public bool $pendingVoucherRowsRequireDraftScope = false;
    /** @var array<int,string> */
    public array $resolvedIntentOrderNumbers = [];
    public bool $throwOnVoucherRead = false;
    public bool $userRowMissing = false;
    public int $accountUpdateAffected = 1;
    public string $draftStatus = 'active';
    public bool $pendingVoucherRequiresDraftScope = false;
    /** @var array<int,array{id:int}> */
    public array $draftRows = [['id' => 91, 'data' => '{"contact_phone":"13900139000"}']];
    public bool $includeRepositoryPhoneRows = true;
    /** @var array<int,array{id:int}> */
    public array $materialDeliveryRows = [];
    /** @var array<int,array{id:int,delivery_id?:int,status?:string,resolution_code?:?string,refund_status?:?string}> */
    public array $materialAfterSalesRows = [];
    public bool $hasOpenMaterialAfterSales = false;
    public bool $hasUnsettledMaterialRefund = false;
    public bool $throwOnBegin = false;

    public function beginTransaction()
    {
        if ($this->throwOnBegin) {
            throw new RuntimeException('transaction unavailable');
        }
        return parent::beginTransaction();
    }

    public function getRow($sql, $params = [])
    {
        $sql = (string) $sql;
        $this->calls[] = 'select:' . $sql;

        if (strpos($sql, 'FROM wx_users') !== false) {
            if ($this->userRowMissing) {
                return null;
            }
            return ['openid' => 'account-openid', 'username' => $this->userName];
        }
        if (strpos($sql, 'FROM wx_pet_delivery_aftersales') !== false) {
            if (strpos($sql, "a.status IN ('pending','processing')") !== false) {
                return $this->hasOpenMaterialAfterSales ? ['id' => 61] : null;
            }
            return $this->hasUnsettledMaterialRefund ? ['id' => 62] : null;
        }
        if (strpos($sql, 'FROM wx_payment_intents') !== false) {
            return $this->intentPhone === null ? null : [
                'phone' => $this->intentPhone,
                'owner_openid' => $this->intentOwnerOpenid,
                'draft_id' => $this->intentDraftId,
            ];
        }
        if (strpos($sql, 'FROM wx_drafts') !== false) {
            return ['id' => 91, 'status' => $this->draftStatus, 'user_openid' => 'account-openid'];
        }
        if (strpos($sql, 'FROM wx_voucher') !== false) {
            if ($this->throwOnVoucherRead) {
                throw new RuntimeException('voucher blocker unavailable');
            }
            if ($this->pendingVoucherRequiresDraftScope && strpos($sql, 'draft_id') === false) {
                return null;
            }
            return $this->hasPendingVoucher ? ['voucher_code' => 'XCBLOCK01'] : null;
        }
        if (strpos($sql, 'FROM wx_submitted_info') !== false) {
            return $this->hasActiveOrder ? ['order_number' => '20260721010101abcdef12'] : null;
        }

        return null;
    }

    public function getAll($sql, $params = [])
    {
        $sql = (string) $sql;
        $this->calls[] = 'select-all:' . $sql;

        if (strpos($sql, 'SELECT DISTINCT pay_number FROM wx_submitted_info') !== false) {
            return $this->includeRepositoryPhoneRows ? [['pay_number' => '13900139000']] : [];
        }
        if (strpos($sql, 'SELECT DISTINCT user_phone FROM wx_voucher') !== false) {
            return $this->includeRepositoryPhoneRows ? [['user_phone' => '13900139000']] : [];
        }
        if (strpos($sql, 'SELECT DISTINCT user_phone FROM wx_refund_requests') !== false) {
            return $this->includeRepositoryPhoneRows ? [['user_phone' => '13900139000']] : [];
        }
        if (strpos($sql, 'FROM wx_drafts') !== false) {
            return $this->draftRows;
        }
        if (strpos($sql, 'FROM wx_pet_delivery_aftersales') !== false) {
            return $this->materialAfterSalesRows;
        }
        if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
            return $this->materialDeliveryRows;
        }
        if (strpos($sql, 'FROM wx_payment_intents') !== false) {
            return $this->ownedIntentRows;
        }
        if (strpos($sql, 'FROM wx_pending_vouchers') !== false) {
            if (strpos($sql, 'WHERE id IN (') !== false) {
                return $this->lockedPendingVoucherRows ?? $this->pendingVoucherRows;
            }
            if ($this->pendingVoucherRowsRequireDraftScope && strpos($sql, 'callback_data LIKE') === false) {
                return [];
            }
            return $this->pendingVoucherRows;
        }
        if (strpos($sql, 'SELECT out_trade_no FROM wx_voucher') !== false) {
            return array_map(
                static fn(string $outTradeNo): array => ['out_trade_no' => $outTradeNo],
                $this->resolvedIntentOrderNumbers
            );
        }

        return [];
    }

    public function update($table, $data, $where, $whereParams = [])
    {
        parent::update($table, $data, $where, $whereParams);
        return (string) $table === 'wx_users' ? $this->accountUpdateAffected : 1;
    }
}

final class AccountTerminationLifecycleTest extends TestCase
{
    public function testResultPreservesTheCallerFacingPresentationContract(): void
    {
        $result = new AccountTerminationResult(
            'ready',
            ['已完成核对'],
            '可以注销',
            '/app/orders',
            '查看订单'
        );

        self::assertSame('ready', $result->state());
        self::assertTrue($result->isReady());
        self::assertFalse($result->isTerminated());
        self::assertSame('/app/orders', $result->fixUrl());
        self::assertSame('可以注销', $result->message());
        self::assertSame([
            'state' => 'ready',
            'facts' => ['已完成核对'],
            'message' => '可以注销',
            'fix_url' => '/app/orders',
            'fix_label' => '查看订单',
        ], $result->toPresentation());
    }

    public function testPreflightAndCommitRecheckReturnTheSamePendingVoucherBlocker(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->hasPendingVoucher = true;
        $lifecycle = new AccountTerminationLifecycle($db);

        $preflight = $lifecycle->preflight('account-openid');
        $commitResult = $lifecycle->terminate('account-openid');

        self::assertSame($preflight->toPresentation(), $commitResult->toPresentation());
        self::assertSame('blocked', $commitResult->state());
        self::assertSame('/app/orders?status=pending_use', $commitResult->fixUrl());
        self::assertSame(['begin', 'rollback'], array_values(array_filter(
            $db->calls,
            static fn(string $call): bool => in_array($call, ['begin', 'commit', 'rollback'], true)
        )));
        self::assertNotContains('update:wx_users', $db->calls);
    }

    public function testTerminationLocksSubjectAndCommitsAllAnonymizationInOneTransaction(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
        self::assertSame('账号已注销', $result->message());
        self::assertSame('begin', $db->calls[0]);
        self::assertStringContainsString('FROM wx_users', $db->calls[1]);
        self::assertStringContainsString('FOR UPDATE', $db->calls[1]);
        self::assertContains('update:wx_users', $db->calls);
        self::assertContains('update:wx_drafts', $db->calls);
        self::assertContains('update:wx_submitted_info', $db->calls);
        self::assertContains('update:wx_voucher', $db->calls);
        self::assertContains('update:wx_refund_requests', $db->calls);
        self::assertNotContains('update:wx_pet_deliveries', $db->calls);
        self::assertNotContains('update:wx_payment_intents', $db->calls);
        self::assertNotContains('delete:wx_pending_vouchers', $db->calls);
        self::assertContains('delete:wx_sms_verifications', $db->calls);
        self::assertSame('commit', $db->calls[count($db->calls) - 1]);
        self::assertNotContains('rollback', $db->calls);
    }

    public function testTerminationRemovesManagedPrivateDeliveryFactsSoTheyCannotBeClaimedAgain(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->materialDeliveryRows = [
            ['id' => 71, 'artifact_ref' => '  private://pet-materials/71/v1/page-abc.html  '],
            ['id' => 71, 'artifact_ref' => 'private://pet-materials/71/v1/phone-abc.png'],
            ['id' => 71, 'artifact_ref' => 'private://pet-materials/71/v1/a4-abc.pdf'],
            // id 为字符串的数字：交付行删除参数必须是 int，不能漏掉 (int) 归一化
            ['id' => '72', 'artifact_ref' => ''],
            // 无效行必须跳过：id=0 / 缺 id 键都不能产生 delivery_id=0 的越界删除
            ['id' => 0, 'artifact_ref' => 'private://x/zero.png'],
            ['artifact_ref' => 'private://x/noid.png'],
        ];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
        $deliveryDeletes = array_values(array_filter(
            $db->deletes,
            static fn(array $delete): bool => strpos($delete['table'], 'wx_pet_deliver') === 0
        ));
        $expectedTables = [
            'wx_pet_delivery_binding_candidates',
            'wx_pet_delivery_escalations',
            'wx_pet_delivery_aftersales',
            'wx_pet_delivery_clues',
            'wx_pet_delivery_version_actions',
            'wx_pet_delivery_public_expiry_reminders',
            'wx_pet_delivery_jobs',
            'wx_pet_delivery_versions',
        ];
        self::assertSame(
            array_merge($expectedTables, $expectedTables),
            array_map(static fn(array $delete): string => $delete['table'], $deliveryDeletes)
        );
        // 每条删除必须带具体 delivery_id 参数（16 条 = 8 表 × 2 个合法 id）
        foreach (array_slice($deliveryDeletes, 0, 8) as $delete) {
            self::assertSame('delivery_id = ?', $delete['where']);
            self::assertSame([71], $delete['params'], '删除必须绑定精确 delivery_id');
        }
        foreach (array_slice($deliveryDeletes, 8) as $delete) {
            self::assertSame([72], $delete['params'], '字符串 id 须归一化为 int 后绑定');
        }
        $deliveryUpdates = array_values(array_filter(
            $db->updates,
            static fn(array $update): bool => $update['table'] === 'wx_pet_deliveries'
        ));
        self::assertCount(2, $deliveryUpdates);
        self::assertSame('closed', $deliveryUpdates[0]['data']['status']);
        self::assertSame('', $deliveryUpdates[0]['data']['contact_phone']);
        self::assertNull($deliveryUpdates[0]['data']['owner_openid']);
        self::assertSame(0, $deliveryUpdates[0]['data']['public_contact_enabled']);
        self::assertSame('id = ? AND owner_openid = ?', $deliveryUpdates[0]['where']);
        self::assertSame([71, 'account-openid'], $deliveryUpdates[0]['params']);
        self::assertSame([72, 'account-openid'], $deliveryUpdates[1]['params']);
        self::assertCount(3, $db->insertIgnores);
        self::assertSame('wx_pet_delivery_artifact_purges', $db->insertIgnores[0]['table']);
        self::assertSame('private://pet-materials/71/v1/page-abc.html', $db->insertIgnores[0]['data']['artifact_ref']);
        self::assertSame(hash('sha256', 'private://pet-materials/71/v1/page-abc.html'), $db->insertIgnores[0]['data']['artifact_ref_hash']);
        self::assertSame('queued', $db->insertIgnores[0]['data']['status']);
        self::assertSame(0, $db->insertIgnores[0]['data']['attempt_count']);
        self::assertSame('private://pet-materials/71/v1/phone-abc.png', $db->insertIgnores[1]['data']['artifact_ref']);
        self::assertSame('private://pet-materials/71/v1/a4-abc.pdf', $db->insertIgnores[2]['data']['artifact_ref']);
    }

    public function testTerminationBlocksUnsettledManagedRefundObligationBeforeDeletingCase(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->materialDeliveryRows = [['id' => 71, 'artifact_ref' => '', 'out_trade_no' => 'R7_ORDER']];
        $db->ownedIntentRows = [['id' => 7, 'out_trade_no' => 'R7_ORDER', 'status' => 'matched']];
        $db->hasUnsettledMaterialRefund = true;
        $db->materialAfterSalesRows = [[
            'id' => 61,
            'delivery_id' => 71,
            'status' => 'resolved',
            'resolution_code' => 'unable_to_deliver',
            'refund_status' => null,
        ]];
        $lifecycle = new AccountTerminationLifecycle($db);

        $preflight = $lifecycle->preflight('account-openid');
        $commit = $lifecycle->terminate('account-openid');

        self::assertSame('blocked', $preflight->state());
        self::assertSame($preflight->toPresentation(), $commit->toPresentation());
        self::assertSame('/app/user/materials', $commit->fixUrl());
        self::assertStringContainsString('退款', $commit->message());
        self::assertNotContains('update:wx_users', $db->calls);
        self::assertSame([], array_values(array_filter(
            $db->deletes,
            static fn(array $delete): bool => $delete['table'] === 'wx_pet_delivery_aftersales'
        )));
        self::assertContains('rollback', $db->calls);
    }

    public function testTerminationBlocksOpenManagedAfterSalesCase(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->materialDeliveryRows = [['id' => 71, 'artifact_ref' => '', 'out_trade_no' => 'R7_ORDER']];
        $db->ownedIntentRows = [['id' => 7, 'out_trade_no' => 'R7_ORDER', 'status' => 'matched']];
        $db->hasOpenMaterialAfterSales = true;
        $db->materialAfterSalesRows = [[
            'id' => 63,
            'delivery_id' => 71,
            'status' => 'processing',
            'resolution_code' => null,
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertSame('blocked', $result->state());
        self::assertSame('/app/user/materials', $result->fixUrl());
        self::assertStringContainsString('售后', $result->message());
        self::assertNotContains('update:wx_users', $db->calls);
        self::assertSame([], array_values(array_filter(
            $db->deletes,
            static fn(array $delete): bool => $delete['table'] === 'wx_pet_delivery_aftersales'
        )));
    }

    public function testTerminationPreservesCompletedRefundCaseAndAnonymizesItsMessages(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->materialDeliveryRows = [['id' => 71, 'artifact_ref' => '', 'out_trade_no' => 'R7_ORDER']];
        $db->ownedIntentRows = [['id' => 7, 'out_trade_no' => 'R7_ORDER', 'status' => 'matched']];
        $db->materialAfterSalesRows = [[
            'id' => 61,
            'delivery_id' => 71,
            'status' => 'resolved',
            'resolution_code' => 'unable_to_deliver',
            'refund_status' => 'completed',
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
        self::assertSame([], array_values(array_filter(
            $db->deletes,
            static fn(array $delete): bool => $delete['table'] === 'wx_pet_delivery_aftersales'
        )), '已完成退款的售后案是退款证据，不能删除');
        self::assertSame([], array_values(array_filter(
            $db->deletes,
            static fn(array $delete): bool => $delete['table'] === 'wx_pet_delivery_refunds'
        )), '退款财务凭证不能被删除');
        $caseUpdates = array_values(array_filter(
            $db->updates,
            static fn(array $update): bool => $update['table'] === 'wx_pet_delivery_aftersales'
        ));
        self::assertCount(1, $caseUpdates);
        self::assertSame('delivery_id = ?', $caseUpdates[0]['where']);
        self::assertSame([71], $caseUpdates[0]['params']);
        self::assertSame('', $caseUpdates[0]['data']['request_message']);
        self::assertNull($caseUpdates[0]['data']['user_message']);
        self::assertNull($caseUpdates[0]['data']['admin_note']);
        self::assertNull($caseUpdates[0]['data']['decision_note']);
        foreach (['status', 'resolution_code', 'decision_by', 'decision_at'] as $evidenceField) {
            self::assertArrayNotHasKey($evidenceField, $caseUpdates[0]['data'], '退款证据字段必须保留');
        }
    }

    public function testTerminationFailsClosedWhenRefundObligationAppearsAfterBlockerRead(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->materialDeliveryRows = [['id' => 71, 'artifact_ref' => '', 'out_trade_no' => 'R7_ORDER']];
        $db->ownedIntentRows = [['id' => 7, 'out_trade_no' => 'R7_ORDER', 'status' => 'matched']];
        $db->hasUnsettledMaterialRefund = false;
        $db->materialAfterSalesRows = [[
            'id' => 61,
            'delivery_id' => 71,
            'status' => 'resolved',
            'resolution_code' => 'unable_to_deliver',
            'refund_status' => null,
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertSame('unavailable', $result->state());
        self::assertContains('rollback', $db->calls);
        self::assertNotContains('commit', $db->calls);
        self::assertSame([], array_values(array_filter(
            $db->deletes,
            static fn(array $delete): bool => $delete['table'] === 'wx_pet_delivery_aftersales'
        )));
    }

    public function testTerminationStillRemovesResolvedHandledAfterSalesCase(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->materialDeliveryRows = [['id' => 71, 'artifact_ref' => '', 'out_trade_no' => 'R7_ORDER']];
        $db->ownedIntentRows = [['id' => 7, 'out_trade_no' => 'R7_ORDER', 'status' => 'matched']];
        $db->materialAfterSalesRows = [[
            'id' => 62,
            'delivery_id' => 71,
            'status' => 'resolved',
            'resolution_code' => 'handled',
            'refund_status' => null,
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
        self::assertContains('delete:wx_pet_delivery_aftersales', $db->calls);
        self::assertSame([], array_values(array_filter(
            $db->updates,
            static fn(array $update): bool => $update['table'] === 'wx_pet_delivery_aftersales'
        )));
    }

    // ── 变异测试补缺（2026-09-22 ledger core_modules_AccountTermination_AccountTerminationLifecycle）──

    /**
     * preflight 失败日志是运维排障契约：必须带
     * `[AccountTerminationLifecycle::preflight] ` 前缀 + 原始异常消息。
     */
    public function testPreflightLogsBackendFailureWithPrefixedMessage(): void
    {
        $logDir = APP_ROOT . '/tmp/at_log_' . bin2hex(random_bytes(4));
        mkdir($logDir, 0775, true);
        Logger::reset();
        Logger::setLogDir($logDir);
        try {
            $db = new AccountTerminationLifecycleFakeDatabase();
            $db->throwOnVoucherRead = true;
            $result = (new AccountTerminationLifecycle($db))->preflight('account-openid');

            self::assertSame('unavailable', $result->state());
            $content = (string) @file_get_contents($logDir . '/default.log');
            self::assertStringContainsString(
                '[AccountTerminationLifecycle::preflight] voucher blocker unavailable',
                $content,
                'preflight 异常日志须带方法前缀与原始消息'
            );
        } finally {
            Logger::reset();
            @unlink($logDir . '/default.log');
            @rmdir($logDir);
        }
    }

    /**
     * pending voucher 归属判定：out_trade_no 必须命中本账号已解析单号列表。
     * `&&`→`||` 会把任何非空单号的陌生行误判为自有，所有权复核必须 fail-closed。
     */
    public function testPendingVoucherWithUnrelatedOutTradeNoFailsOwnershipRecheck(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRows = [[
            'id' => 81,
            'out_trade_no' => 'STRANGER_QUEUE_X',
            'openid' => '',
            'status' => 'processed',
            'callback_data' => '{}',
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertSame('unavailable', $result->state(), '归属复核失败必须 fail-closed');
        self::assertContains('rollback', $db->calls);
    }

    /**
     * draft_id 归属判定边界：`draftId > 0 && in_array(...)` 缺一不可。
     * `>`→`>=` 会让 draft_id=0 的行在 draftIds 含 0 时被误判为自有。
     */
    public function testPendingVoucherWithZeroDraftIdDoesNotMatchDraftScope(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->draftRows = [['id' => 0]];
        $db->pendingVoucherRows = [[
            'id' => 82,
            'out_trade_no' => '',
            'openid' => '',
            'status' => 'processed',
            'callback_data' => json_encode(['draft_id' => 0], JSON_UNESCAPED_UNICODE),
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertSame('unavailable', $result->state());
        self::assertContains('rollback', $db->calls);
    }

    /**
     * draft_id 正数但不在本账号草稿集内：`&&`→`||` 会把任意正 draft_id
     * 放行——归属复核必须仍判定不属于本账号。
     */
    public function testPendingVoucherWithForeignDraftIdFailsOwnershipRecheck(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRows = [[
            'id' => 83,
            'out_trade_no' => '',
            'openid' => '',
            'status' => 'processed',
            'callback_data' => json_encode(['draft_id' => 99], JSON_UNESCAPED_UNICODE),
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertSame('unavailable', $result->state());
        self::assertContains('rollback', $db->calls);
    }

    /**
     * out_trade_no 命中本账号已解析单号的行必须通过归属复核：
     * `!==`→`===` 会把所有非空单号误判为不属于本账号，自有凭证被整体拒绝。
     */
    public function testPendingVoucherWithOwnedOutTradeNoPassesOwnershipRecheck(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->ownedIntentRows = [['id' => 7, 'out_trade_no' => 'OWNED_QUEUE_001', 'status' => 'processed']];
        $db->pendingVoucherRows = [[
            'id' => 96,
            'out_trade_no' => 'OWNED_QUEUE_001',
            'openid' => '',
            'status' => 'processed',
            'callback_data' => '{}',
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertSame('blocked', $result->state(), '归属复核通过的行走到业务阻塞分支；复核失败是 unavailable 而非 blocked');
    }

    /**
     * callback_data 非字符串标量须经 (string) 归一后再 json_decode：
     * 去掉内层 (string) 后 json_decode(int) 在 strict_types 下 TypeError → fail-closed。
     */
    public function testPendingVoucherDraftIdHandlesScalarCallbackData(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRowsRequireDraftScope = true;
        $db->pendingVoucherRows = [[
            'id' => 97,
            'out_trade_no' => '',
            'openid' => '',
            'status' => 'pending',
            'callback_data' => 5,
        ]];

        $result = (new AccountTerminationLifecycle($db))->preflight('account-openid');

        self::assertSame('ready', $result->state(), '标量 callback_data 须按非对象处理而非崩溃');
    }

    /**
     * attach_data 内的数字字符串 draft_id 必须经 (int) 归一后返回：
     * 去掉 (int) 后 max(0, '42') 返回字符串，int 返回类型 TypeError → fail-closed。
     */
    public function testPendingVoucherNumericStringDraftIdMatchesDraftScope(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->draftRows = [['id' => 42]];
        $db->pendingVoucherRowsRequireDraftScope = true;
        $db->pendingVoucherRows = [[
            'id' => 98,
            'out_trade_no' => '',
            'openid' => '',
            'status' => 'pending',
            'callback_data' => json_encode(['attach_data' => ['draft_id' => '42']], JSON_UNESCAPED_UNICODE),
        ]];

        $result = (new AccountTerminationLifecycle($db))->preflight('account-openid');

        self::assertSame('blocked', $result->state(), '数字字符串 draft_id 须归一化后命中 draft 归属并阻塞');
    }

    /**
     * callback_data 非法 JSON 时 pendingVoucherDraftId 必须返回 0，
     * 返回 1 会让 draft-scope 候选查询把该行误选进归属集。
     */
    public function testPendingVoucherWithInvalidJsonCallbackIsNotDraftOwned(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->draftRows = [['id' => 1]];
        $db->pendingVoucherRowsRequireDraftScope = true;
        $db->pendingVoucherRows = [[
            'id' => 84,
            'out_trade_no' => '',
            'openid' => '',
            'status' => 'pending',
            'callback_data' => 'not-json{',
        ]];

        $result = (new AccountTerminationLifecycle($db))->preflight('account-openid');

        self::assertSame('ready', $result->state(), '非法 JSON 回调不得被误判为 draft 1 的归属行');
    }

    /**
     * 顶层 draft_id 提取是 draft-scope 归属的唯一来源之一：
     * 去掉该分支会让 `draft_id` 直属回调的行永远落选。
     */
    public function testPendingVoucherTopLevelDraftIdSelectsDraftScopeCandidate(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRowsRequireDraftScope = true;
        $db->pendingVoucherRows = [[
            'id' => 85,
            'out_trade_no' => '',
            'openid' => '',
            'status' => 'pending',
            'callback_data' => json_encode(['draft_id' => 91], JSON_UNESCAPED_UNICODE),
        ]];

        $result = (new AccountTerminationLifecycle($db))->preflight('account-openid');

        self::assertSame('blocked', $result->state(), '顶层 draft_id=91 须命中 draft 归属并阻塞');
    }

    /**
     * attach_data 不含 draft_id 键时结果必须是 0；
     * `max(0, ?? 0)` 漂移成 `max(1, ...)` 会让所有无 draft_id 回调误归 draft 1。
     */
    public function testPendingVoucherAttachDataWithoutDraftIdYieldsZero(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->draftRows = [['id' => 1]];
        $db->pendingVoucherRowsRequireDraftScope = true;
        $db->pendingVoucherRows = [[
            'id' => 86,
            'out_trade_no' => '',
            'openid' => '',
            'status' => 'pending',
            'callback_data' => json_encode(['attach_data' => ['foo' => 'bar']], JSON_UNESCAPED_UNICODE),
        ]];

        $result = (new AccountTerminationLifecycle($db))->preflight('account-openid');

        self::assertSame('ready', $result->state());
    }

    /**
     * attach_data 内的非数值 draft_id 必须经 (int) 归一化为 0；
     * 去掉内层 (int) 后 max(0, 'abc') 在 strict_types 下会返回字符串，
     * 触发 int 返回类型 TypeError → fail-closed 而非放行。
     */
    public function testPendingVoucherNonNumericDraftIdNormalizesToZero(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRowsRequireDraftScope = true;
        $db->pendingVoucherRows = [[
            'id' => 87,
            'out_trade_no' => '',
            'openid' => '',
            'status' => 'pending',
            'callback_data' => json_encode(['attach_data' => ['draft_id' => 'abc']], JSON_UNESCAPED_UNICODE),
        ]];

        $result = (new AccountTerminationLifecycle($db))->preflight('account-openid');

        self::assertSame('ready', $result->state());
    }

    /**
     * 回调脱敏必须覆盖 draft_id 之后的所有键——`continue`→`break`
     * 会让排在 draft_id 后的 phone 等字段漏脱敏。
     */
    public function testPendingVoucherSanitizationContinuesPastDraftId(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRows = [[
            'id' => 88,
            'out_trade_no' => '',
            'openid' => 'account-openid',
            'status' => 'processed',
            'callback_data' => json_encode([
                'draft_id' => 91,
                'phone' => '13800138000',
            ], JSON_UNESCAPED_UNICODE),
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
        $updates = array_values(array_filter(
            $db->updates,
            static fn(array $update): bool => $update['table'] === 'wx_pending_vouchers'
        ));
        self::assertCount(1, $updates);
        $callback = json_decode((string) $updates[0]['data']['callback_data'], true);
        self::assertNull($callback['draft_id']);
        self::assertSame('', $callback['phone'], 'draft_id 之后的字段也必须脱敏');
    }

    /**
     * attach / passback_params 字段必须走受信字段脱敏通道：
     * 判定翻转会让原始手机号泄漏进留存回调；`||` 放宽会把无关字符串字段改写。
     */
    public function testPendingVoucherSanitizesAttachAndPassbackChannelsOnly(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRows = [[
            'id' => 89,
            'out_trade_no' => '',
            'openid' => 'account-openid',
            'status' => 'processed',
            'callback_data' => json_encode([
                'attach' => 'p=13900139000&sp=CAT&d=91',
                'custom_note' => 'keepme',
                'passback_params' => urlencode('p=13900139000&d=91'),
            ], JSON_UNESCAPED_UNICODE),
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
        $updates = array_values(array_filter(
            $db->updates,
            static fn(array $update): bool => $update['table'] === 'wx_pending_vouchers'
        ));
        self::assertCount(1, $updates);
        $callback = json_decode((string) $updates[0]['data']['callback_data'], true);
        // attach 脱敏后只保留 au/sp 白名单参数
        self::assertSame('sp=CAT', $callback['attach'], 'attach 须剥除手机号等原始参数');
        self::assertSame('keepme', $callback['custom_note'], '无关字符串字段不得被 attach 通道改写');
        // passback_params 脱敏后 urlencode 结果不含手机号
        self::assertSame('pay', $callback['passback_params'], 'passback_params 须剥除非白名单参数');
        self::assertStringNotContainsString('13900139000', (string) $updates[0]['data']['callback_data']);
    }

    /**
     * attach 无 auto_use 时不得虚构 au=1：`!empty` 翻转会把
     * 无 auto_use 的 attach 写成 `au=1`。
     */
    public function testPendingVoucherAttachOmitsAutoUseFlagWhenAbsent(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRows = [[
            'id' => 90,
            'out_trade_no' => '',
            'openid' => 'account-openid',
            'status' => 'processed',
            'callback_data' => json_encode([
                'attach' => 'sp=CAT',
            ], JSON_UNESCAPED_UNICODE),
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
        $updates = array_values(array_filter(
            $db->updates,
            static fn(array $update): bool => $update['table'] === 'wx_pending_vouchers'
        ));
        $callback = json_decode((string) $updates[0]['data']['callback_data'], true);
        self::assertSame('sp=CAT', $callback['attach'], '无 auto_use 的 attach 不得虚构 au=1');
    }

    public function testVoucherCreationGuardLocksAndRemovesDeletedAccountIdentifiers(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->userName = '已注销';
        $db->intentPhone = '';
        $guard = new AccountSubjectWriteGuard($db);
        $db->beginTransaction();

        $subject = $guard->lockVoucherCreationSubject(
            'account-openid',
            '13900139000',
            'ACCOUNT-DELETE-RACE-ORDER'
        );

        self::assertSame([
            'openid' => '',
            'phone' => '',
            'draft_id' => 0,
            'suppress_identity' => true,
        ], $subject);
        $lockingReads = array_values(array_filter(
            $db->calls,
            static fn(string $call): bool => strpos($call, 'select:') === 0
        ));
        self::assertCount(3, $lockingReads);
        self::assertStringContainsString('FROM wx_payment_intents', $lockingReads[0]);
        self::assertStringNotContainsString('FOR UPDATE', $lockingReads[0]);
        self::assertStringContainsString('FROM wx_users', $lockingReads[1]);
        self::assertStringContainsString('FOR UPDATE', $lockingReads[1]);
        self::assertStringContainsString('FROM wx_payment_intents', $lockingReads[2]);
        self::assertStringContainsString('FOR UPDATE', $lockingReads[2]);
    }

    public function testNoDraftAlipayIntentOwnerObservesTerminatedAccount(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->userName = '已注销';
        $db->intentOwnerOpenid = 'account-openid';
        $db->intentDraftId = null;
        $guard = new AccountSubjectWriteGuard($db);
        $db->beginTransaction();

        $subject = $guard->lockVoucherCreationSubject(
            '',
            '13900139000',
            'NO_DRAFT_ALIPAY_OWNER'
        );

        self::assertSame([
            'openid' => '',
            'phone' => '',
            'draft_id' => 0,
            'suppress_identity' => true,
        ], $subject);
        $joined = implode("\n", $db->calls);
        self::assertStringContainsString('FROM wx_payment_intents', $joined);
        self::assertStringContainsString('FROM wx_users', $joined);
        self::assertLessThan(strpos($joined, 'FROM wx_users'), strpos($joined, 'FROM wx_payment_intents'));
    }

    public function testDurableIntentOwnerOverridesDifferentProviderPayer(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->intentOwnerOpenid = 'account-openid';
        $db->intentDraftId = null;
        $guard = new AccountSubjectWriteGuard($db);
        $db->beginTransaction();

        $subject = $guard->lockVoucherCreationSubject(
            'provider-payer-openid',
            '13900139000',
            'NO_DRAFT_ALIPAY_ACTIVE_OWNER'
        );

        self::assertSame([
            'openid' => 'account-openid',
            'phone' => '13900139000',
            'draft_id' => 0,
            'suppress_identity' => false,
        ], $subject);
    }

    public function testVoucherCreationAfterTerminationPersistsNoAccountIdentifiers(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->userName = '已注销';
        $db->intentPhone = '';
        $instance = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        $previous = $instance->getValue();
        $instance->setValue(null, $db);

        try {
            $result = VoucherService::createVoucher(
                'account-openid',
                138.00,
                'ACCOUNT_DELETE_RACE_TXN',
                'wechat_pay',
                'ACCOUNT_DELETE_RACE_ORDER',
                null,
                '13900139000',
                ['draft_id' => 91]
            );
        } finally {
            $instance->setValue(null, $previous);
        }

        self::assertTrue($result['success']);
        self::assertCount(1, $db->inserts);
        $voucher = $db->inserts[0]['data'];
        self::assertNull($voucher['user_openid']);
        self::assertArrayNotHasKey('user_phone', $voucher);
        self::assertArrayNotHasKey('draft_id', $voucher);
        self::assertContains('commit', $db->calls);
        self::assertNotContains('rollback', $db->calls);
    }

    public function testVoucherCreationPreservesActiveLockedPaymentSubject(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $instance = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        $previous = $instance->getValue();
        $instance->setValue(null, $db);

        try {
            $result = VoucherService::createVoucher(
                'account-openid',
                138.00,
                'ACTIVE_ACCOUNT_TXN',
                'wechat_pay',
                'ACTIVE_ACCOUNT_ORDER',
                null,
                '13900139000'
            );
        } finally {
            $instance->setValue(null, $previous);
        }

        self::assertTrue($result['success']);
        $voucher = $db->inserts[0]['data'];
        self::assertSame('account-openid', $voucher['user_openid']);
        self::assertSame('13900139000', $voucher['user_phone']);
        self::assertContains('commit', $db->calls);
    }

    public function testUnavailableBlockerReadFailsClosedAndRollsBackCommitAttempt(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->throwOnVoucherRead = true;
        $lifecycle = new AccountTerminationLifecycle($db);

        $preflight = $lifecycle->preflight('account-openid');
        $commitResult = $lifecycle->terminate('account-openid');

        self::assertSame('unavailable', $preflight->state());
        self::assertSame('unavailable', $commitResult->state());
        self::assertSame('/app/user', $commitResult->fixUrl());
        self::assertContains('rollback', $db->calls);
        self::assertNotContains('commit', $db->calls);
        self::assertNotContains('update:wx_users', $db->calls);
    }

    public function testMissingAccountRowFailsClosedWithoutClaimingTermination(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->userRowMissing = true;
        $lifecycle = new AccountTerminationLifecycle($db);

        self::assertSame('unavailable', $lifecycle->preflight('account-openid')->state());
        self::assertSame('unavailable', $lifecycle->terminate('account-openid')->state());
        self::assertContains('rollback', $db->calls);
        self::assertNotContains('commit', $db->calls);
        self::assertSame([], $db->updates);
    }

    public function testTerminationMarkerMustAffectExactlyOneAccountRow(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->accountUpdateAffected = 0;

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertSame('unavailable', $result->state());
        self::assertContains('rollback', $db->calls);
        self::assertNotContains('commit', $db->calls);
        self::assertCount(1, $db->updates);
        self::assertSame('wx_users', $db->updates[0]['table']);
    }

    public function testPreflightAndCommitRecheckReturnTheSameActiveOrderBlocker(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->hasActiveOrder = true;
        $lifecycle = new AccountTerminationLifecycle($db);

        $preflight = $lifecycle->preflight('account-openid');
        $commitResult = $lifecycle->terminate('account-openid');

        self::assertSame($preflight->toPresentation(), $commitResult->toPresentation());
        self::assertSame('blocked', $commitResult->state());
        self::assertSame('/app/orders', $commitResult->fixUrl());
        self::assertNotContains('update:wx_users', $db->calls);
    }

    public function testPreflightAndCommitRecheckBlockUnresolvedOwnedPaymentIntent(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->ownedIntentRows = [[
            'id' => 17,
            'out_trade_no' => 'UNRESOLVED_INTENT_001',
            'status' => 'created',
        ]];
        $lifecycle = new AccountTerminationLifecycle($db);

        $preflight = $lifecycle->preflight('account-openid');
        $commitResult = $lifecycle->terminate('account-openid');

        self::assertSame($preflight->toPresentation(), $commitResult->toPresentation());
        self::assertSame('blocked', $commitResult->state());
        self::assertSame('/app/user#account-menu-support', $commitResult->fixUrl());
        self::assertSame('联系支持', $commitResult->toPresentation()['fix_label']);
        self::assertSame(
            '检测到尚未确认关闭的支付请求。为避免遗漏已付款结果，请先联系支持核对后再注销。',
            $commitResult->message()
        );
        self::assertContains('rollback', $db->calls);
        self::assertNotContains('update:wx_users', $db->calls);
    }

    public function testOldCreatedIntentRemainsBlockedWithoutProviderFinalityProof(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->ownedIntentRows = [[
            'id' => 18,
            'out_trade_no' => 'STALE_CREATED_INTENT_001',
            'status' => 'created',
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertSame('blocked', $result->state());
        self::assertSame('/app/user#account-menu-support', $result->fixUrl());
        self::assertNotContains('update:wx_users', $db->calls);
    }

    public function testCommitDiscoversPendingVoucherCandidatesThenLocksExactIdsOnly(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRows = [[
            'id' => 44,
            'out_trade_no' => '',
            'openid' => 'account-openid',
            'status' => 'processed',
            'callback_data' => '{}',
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
        $pendingReads = array_values(array_filter(
            $db->calls,
            static fn(string $call): bool => strpos($call, 'select-all:') === 0
                && strpos($call, 'FROM wx_pending_vouchers') !== false
        ));
        self::assertNotEmpty($pendingReads);
        $exactLocks = array_values(array_filter(
            $pendingReads,
            static fn(string $call): bool => strpos($call, 'WHERE id IN (') !== false
                && strpos($call, 'FOR UPDATE') !== false
        ));
        self::assertCount(1, $exactLocks);
        foreach ($pendingReads as $read) {
            if ($read === $exactLocks[0]) {
                continue;
            }
            self::assertStringNotContainsString('FOR UPDATE', $read);
        }
    }

    public function testCommitFailsClosedWhenExactPendingVoucherNoLongerBelongsToAccount(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->draftRows = [];
        $db->pendingVoucherRows = [[
            'id' => 45,
            'out_trade_no' => '',
            'openid' => 'account-openid',
            'status' => 'processed',
            'callback_data' => '{}',
        ]];
        $db->lockedPendingVoucherRows = [[
            'id' => 45,
            'out_trade_no' => '',
            'openid' => 'different-account',
            'status' => 'processed',
            'callback_data' => '{}',
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertSame('unavailable', $result->state());
        self::assertContains('rollback', $db->calls);
        self::assertNotContains('update:wx_users', $db->calls);
    }

    /** @dataProvider financiallyUnresolvedIntentStatusProvider */
    public function testUnmatchedIntentStatesStillBlockTermination(string $status): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->ownedIntentRows = [[
            'id' => 19,
            'out_trade_no' => 'UNMATCHED_INTENT_001',
            'status' => $status,
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertSame('blocked', $result->state());
        self::assertSame('/app/user#account-menu-support', $result->fixUrl());
        self::assertNotContains('update:wx_users', $db->calls);
    }

    /** @return array<string,array{string}> */
    public static function financiallyUnresolvedIntentStatusProvider(): array
    {
        return [
            'amount matched but not delivered' => ['matched'],
            'amount mismatched' => ['mismatched'],
        ];
    }

    /** @dataProvider unresolvedQueueStatusProvider */
    public function testPreflightAndCommitRecheckBlockUnresolvedCompensationRow(string $status): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRows = [[
            'id' => 31,
            'out_trade_no' => 'QUEUE_001',
            'openid' => 'account-openid',
            'status' => $status,
            'callback_data' => '{}',
        ]];
        $lifecycle = new AccountTerminationLifecycle($db);

        $preflight = $lifecycle->preflight('account-openid');
        $commitResult = $lifecycle->terminate('account-openid');

        self::assertSame($preflight->toPresentation(), $commitResult->toPresentation());
        self::assertSame('blocked', $commitResult->state());
        self::assertSame('/app/user#account-menu-support', $commitResult->fixUrl());
        self::assertSame([], array_values(array_filter(
            $db->deletes,
            static fn(array $delete): bool => $delete['table'] === 'wx_pending_vouchers'
        )));
    }

    /** @return array<string,array{string}> */
    public static function unresolvedQueueStatusProvider(): array
    {
        return [
            'retry pending' => ['pending'],
            'manual review failed' => ['failed'],
        ];
    }

    public function testProcessedCompensationAuditIsRetainedAndAnonymizedByExactId(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRows = [[
            'id' => 32,
            'out_trade_no' => 'QUEUE_002',
            'openid' => 'account-openid',
            'status' => 'processed',
            'callback_data' => json_encode([
                'openid' => 'account-openid',
                'buyer_id' => 'buyer-identity',
                'attach' => 'p=13900139000&au=1&sp=CAT&d=91',
                'attach_data' => ['phone' => '13900139000', 'draft_id' => 91, 'species' => 'CAT'],
            ], JSON_UNESCAPED_UNICODE),
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
        self::assertSame([], array_values(array_filter(
            $db->deletes,
            static fn(array $delete): bool => $delete['table'] === 'wx_pending_vouchers'
        )));
        $updates = array_values(array_filter(
            $db->updates,
            static fn(array $update): bool => $update['table'] === 'wx_pending_vouchers'
        ));
        self::assertCount(1, $updates);
        self::assertSame('id = ?', $updates[0]['where']);
        self::assertSame([32], $updates[0]['params']);
        self::assertSame('', $updates[0]['data']['openid']);
        $callback = json_decode((string) $updates[0]['data']['callback_data'], true);
        self::assertSame('', $callback['openid'] ?? null);
        self::assertSame('', $callback['buyer_id'] ?? null);
        self::assertSame('', $callback['attach_data']['phone'] ?? null);
        self::assertNull($callback['attach_data']['draft_id'] ?? null);
        self::assertSame('CAT', PaymentMetadataCodec::decode((string) ($callback['attach'] ?? ''))['species']);
    }

    /** @dataProvider unresolvedQueueStatusProvider */
    public function testDraftOwnedCompensationWithoutOpenidBlocksTermination(string $status): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRowsRequireDraftScope = true;
        $db->pendingVoucherRows = [[
            'id' => 33,
            'out_trade_no' => 'DRAFT_QUEUE_001',
            'openid' => '',
            'status' => $status,
            'callback_data' => json_encode([
                'passback_params' => urlencode('p=13900139000&d=91'),
            ], JSON_UNESCAPED_UNICODE),
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertSame('blocked', $result->state());
        self::assertSame('/app/user#account-menu-support', $result->fixUrl());
        self::assertNotContains('update:wx_users', $db->calls);
    }

    public function testDraftOwnedProcessedCompensationIsRetainedAndAnonymizedByExactId(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRowsRequireDraftScope = true;
        $db->pendingVoucherRows = [[
            'id' => 34,
            'out_trade_no' => 'DRAFT_QUEUE_002',
            'openid' => '',
            'status' => 'processed',
            'callback_data' => json_encode([
                'buyer_id' => 'buyer-identity',
                'passback_params' => urlencode('p=13900139000&d=91'),
                'attach_data' => ['phone' => '13900139000', 'draft_id' => 91],
            ], JSON_UNESCAPED_UNICODE),
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
        $updates = array_values(array_filter(
            $db->updates,
            static fn(array $update): bool => $update['table'] === 'wx_pending_vouchers'
        ));
        self::assertCount(1, $updates);
        self::assertSame('id = ?', $updates[0]['where']);
        self::assertSame([34], $updates[0]['params']);
        $callback = json_decode((string) $updates[0]['data']['callback_data'], true);
        self::assertSame('', $callback['buyer_id'] ?? null);
        self::assertSame('', $callback['attach_data']['phone'] ?? null);
        self::assertNull($callback['attach_data']['draft_id'] ?? null);
    }

    public function testPreflightDisclosesOnlyRuntimeBoundedDeletionAndRetentionFacts(): void
    {
        $result = (new AccountTerminationLifecycle(new AccountTerminationLifecycleFakeDatabase()))
            ->preflight('account-openid')
            ->toPresentation();

        self::assertSame([
            '账号昵称和头像地址会被清除；草稿内容、订单中的姓名、电话、照片地址、宠物名称与详细寻宠内容、售后联系方式与描述会被清除或匿名化。',
            '已上传的图片文件当前不会随账号注销自动删除；已保存的原始图片链接可能仍可访问。',
            '订单、支付与退款的业务状态、账号关联标识，以及核对交易所需的宠物种类和省市等概括信息会保留。',
            '无法从现有记录证明属于该账号的独立支付联系方式不会按手机号批量删除。',
            '当前会话会结束，已注销的微信身份无法再次登录。',
        ], $result['facts']);
        $copy = implode(' ', $result['facts']) . ' ' . $result['message'];
        foreach (['年', '个月', '法律规定', '监管要求', '注销后可查看', '注销后仍可访问'] as $inventedClaim) {
            self::assertStringNotContainsString($inventedClaim, $copy);
        }
    }

    public function testAlipayVoucherCreationDropsDeletedDraftAndPhoneIdentifiers(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->draftStatus = 'deleted';
        $instance = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        $previous = $instance->getValue();
        $instance->setValue(null, $db);

        try {
            $result = VoucherService::createVoucher(
                '',
                138.00,
                'DELETED_DRAFT_TXN',
                'alipay',
                'DELETED_DRAFT_ORDER',
                null,
                '13900139000',
                ['draft_id' => 91]
            );
        } finally {
            $instance->setValue(null, $previous);
        }

        self::assertTrue($result['success']);
        $voucher = $db->inserts[0]['data'];
        self::assertArrayNotHasKey('user_phone', $voucher);
        self::assertArrayNotHasKey('draft_id', $voucher);
    }

    public function testTerminationLocksAccountAndDraftsBeforeCommitTimeBlockerRecheck(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->hasPendingVoucher = true;

        (new AccountTerminationLifecycle($db))->terminate('account-openid');

        $joined = implode("\n", $db->calls);
        $userLock = strpos($joined, 'SELECT openid, username FROM wx_users');
        $draftLock = strpos($joined, 'SELECT id FROM wx_drafts');
        $voucherBlocker = strpos($joined, 'SELECT voucher_code, status, expire_time FROM wx_voucher');
        self::assertIsInt($userLock);
        self::assertIsInt($draftLock);
        self::assertIsInt($voucherBlocker);
        self::assertLessThan($draftLock, $userLock);
        self::assertLessThan($voucherBlocker, $draftLock);
        self::assertStringContainsString('FOR UPDATE', substr($joined, $draftLock, $voucherBlocker - $draftLock));
    }

    public function testDraftLinkedAlipayVoucherBlocksTerminationWithoutOpenid(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->hasPendingVoucher = true;
        $db->pendingVoucherRequiresDraftScope = true;

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertSame('blocked', $result->state());
        self::assertSame('/app/orders?status=pending_use', $result->fixUrl());
        self::assertContains('rollback', $db->calls);
        self::assertNotContains('update:wx_users', $db->calls);
    }

    public function testUnverifiedDraftPhoneDoesNotAuthorizePaymentIntentAnonymization(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->includeRepositoryPhoneRows = false;

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
        $intentLocks = array_values(array_filter(
            $db->calls,
            static fn(string $call): bool => strpos($call, 'SELECT id, phone FROM wx_payment_intents') !== false
        ));
        self::assertSame([], $intentLocks);
        $intentUpdates = array_values(array_filter(
            $db->updates,
            static fn(array $update): bool => $update['table'] === 'wx_payment_intents'
        ));
        self::assertSame([], $intentUpdates);
    }

    public function testTerminationAnonymizesOnlyDurablyOwnedPaymentIntentByExactId(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->ownedIntentRows = [[
            'id' => 17,
            'out_trade_no' => 'RESOLVED_INTENT_001',
            'status' => 'matched',
        ]];
        $db->resolvedIntentOrderNumbers = ['RESOLVED_INTENT_001'];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
        $intentLocks = array_values(array_filter(
            $db->calls,
            static fn(string $call): bool => strpos($call, 'select-all:SELECT id, out_trade_no, status FROM wx_payment_intents') === 0
        ));
        self::assertCount(1, $intentLocks);
        self::assertStringContainsString('owner_openid = ?', $intentLocks[0]);
        self::assertStringContainsString('draft_id IN', $intentLocks[0]);
        self::assertStringContainsString('FOR UPDATE', $intentLocks[0]);

        $updates = array_values(array_filter(
            $db->updates,
            static fn(array $update): bool => $update['table'] === 'wx_payment_intents'
        ));
        self::assertCount(1, $updates);
        self::assertSame(['phone' => ''], $updates[0]['data']);
        self::assertSame('id = ?', $updates[0]['where']);
        self::assertSame([17], $updates[0]['params']);
    }

    public function testDraftFreeTextPhoneNeverBecomesAnAnonymizationSubject(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->includeRepositoryPhoneRows = false;
        $db->draftRows = [[
            'id' => 91,
            'data' => json_encode([
                'contact_phone' => '13900139000',
                'description' => '请联系现场目击者 13800138000',
            ], JSON_UNESCAPED_UNICODE),
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
        $intentUpdates = array_values(array_filter(
            $db->updates,
            static fn(array $update): bool => $update['table'] === 'wx_payment_intents'
        ));
        self::assertSame([], $intentUpdates);
        foreach ($db->updates as $update) {
            self::assertNotContains('13800138000', $update['params']);
        }
        foreach ($db->deletes as $delete) {
            self::assertNotContains('13800138000', $delete['params']);
        }
    }

    public function testPhoneShapedDraftDescriptionAloneDoesNotOwnAnotherSubject(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->includeRepositoryPhoneRows = false;
        $db->draftRows = [[
            'id' => 91,
            'data' => json_encode(['description' => '目击者 13800138000'], JSON_UNESCAPED_UNICODE),
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
        self::assertSame([], array_values(array_filter(
            $db->updates,
            static fn(array $update): bool => $update['table'] === 'wx_payment_intents'
        )));
    }

    public function testTransactionStartFailureReturnsRecoverableUnavailableOutcome(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->throwOnBegin = true;

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertSame('unavailable', $result->state());
        self::assertSame('暂时没有处理成功，请稍后再试。', $result->message());
        self::assertNotContains('update:wx_users', $db->calls);
    }

    public function testBlankAccountSubjectFailsClosedWithoutTransactionOrWrites(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $lifecycle = new AccountTerminationLifecycle($db);

        $preflight = $lifecycle->preflight('');
        $termination = $lifecycle->terminate('');

        self::assertSame('unavailable', $preflight->state());
        self::assertSame('unavailable', $termination->state());
        self::assertNotContains('begin', $db->calls);
        self::assertSame([], $db->updates);
        self::assertSame([], $db->deletes);
    }

    public function testEmptyOpenidInPendingVoucherCallbackDoesNotCrash(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRows = [[
            'id' => 50,
            'out_trade_no' => '',
            'openid' => '',
            'status' => 'processed',
            'callback_data' => json_encode([
                'openid' => '',
                'buyer_id' => '',
            ], JSON_UNESCAPED_UNICODE),
        ]];
        $db->pendingVoucherRowsRequireDraftScope = true;

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
    }

    public function testNullDraftIdInCallbackDataIsHandledGracefully(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRows = [[
            'id' => 51,
            'out_trade_no' => '',
            'openid' => 'account-openid',
            'status' => 'processed',
            'callback_data' => json_encode([
                'draft_id' => null,
            ], JSON_UNESCAPED_UNICODE),
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
    }

    public function testInvalidJsonInCallbackDataDoesNotCrash(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRows = [[
            'id' => 52,
            'out_trade_no' => '',
            'openid' => 'account-openid',
            'status' => 'processed',
            'callback_data' => 'invalid json {',
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertSame('unavailable', $result->state());
    }

    public function testLargeDraftIdDoesNotCauseOverflow(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRows = [[
            'id' => 53,
            'out_trade_no' => '',
            'openid' => '',
            'status' => 'processed',
            'callback_data' => json_encode([
                'draft_id' => PHP_INT_MAX,
            ], JSON_UNESCAPED_UNICODE),
        ]];
        $db->pendingVoucherRowsRequireDraftScope = true;

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
    }

    public function testNegativeDraftIdIsHandledAsZero(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRows = [[
            'id' => 54,
            'out_trade_no' => '',
            'openid' => '',
            'status' => 'processed',
            'callback_data' => json_encode([
                'draft_id' => -1,
            ], JSON_UNESCAPED_UNICODE),
        ]];
        $db->pendingVoucherRowsRequireDraftScope = true;

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
    }

    public function testEmptyOutTradeNoInPaymentIntentIsHandled(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->ownedIntentRows = [[
            'id' => 20,
            'out_trade_no' => '',
            'status' => 'created',
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertSame('blocked', $result->state());
    }

    public function testVeryLongCallbackDataIsProcessed(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $longString = str_repeat('a', 10000);
        $db->pendingVoucherRows = [[
            'id' => 55,
            'out_trade_no' => '',
            'openid' => 'account-openid',
            'status' => 'processed',
            'callback_data' => json_encode([
                'openid' => 'account-openid',
                'long_field' => $longString,
            ], JSON_UNESCAPED_UNICODE),
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
    }

    public function testEmptyArrayInFactsDoesNotCrash(): void
    {
        $result = new AccountTerminationResult(
            'ready',
            [],
            '可以注销',
            '/app/orders',
            '查看订单'
        );

        self::assertSame([], $result->toPresentation()['facts']);
    }

    public function testEmptyDraftIdsArrayIsHandled(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->draftRows = [];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
    }

    public function testWhitespaceOnlyOpenidIsTreatedAsEmpty(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $lifecycle = new AccountTerminationLifecycle($db);

        $preflight = $lifecycle->preflight('   ');
        $termination = $lifecycle->terminate('   ');

        self::assertSame('unavailable', $preflight->state());
        self::assertSame('unavailable', $termination->state());
    }

    public function testSpecialCharactersInOpenidAreHandled(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $specialOpenid = "  \t\n\r  ";

        $result = (new AccountTerminationLifecycle($db))->preflight($specialOpenid);

        self::assertSame('unavailable', $result->state());
    }

    public function testZeroDraftIdIsHandled(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRows = [[
            'id' => 56,
            'out_trade_no' => '',
            'openid' => '',
            'status' => 'processed',
            'callback_data' => json_encode([
                'draft_id' => 0,
            ], JSON_UNESCAPED_UNICODE),
        ]];
        $db->pendingVoucherRowsRequireDraftScope = true;

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertTrue($result->isTerminated());
    }

    public function testNullStatusInPendingVoucherIsHandled(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRows = [[
            'id' => 57,
            'out_trade_no' => '',
            'openid' => 'account-openid',
            'status' => null,
            'callback_data' => '{}',
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertSame('unavailable', $result->state());
    }

    public function testEmptyStatusInPendingVoucherIsHandled(): void
    {
        $db = new AccountTerminationLifecycleFakeDatabase();
        $db->pendingVoucherRows = [[
            'id' => 58,
            'out_trade_no' => '',
            'openid' => 'account-openid',
            'status' => '',
            'callback_data' => '{}',
        ]];

        $result = (new AccountTerminationLifecycle($db))->terminate('account-openid');

        self::assertSame('unavailable', $result->state());
    }
}
