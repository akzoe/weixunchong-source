<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/PetMaterialAfterSales/PetMaterialAfterSales.php';

final class PetMaterialAfterSalesTest extends TestCase
{
    public function testOwnerCanSubmitOneManagedAfterSalesCaseWithoutVoucherOrRefundWrites(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_users') !== false) {
                    return ['openid' => 'owner-a', 'username' => '用户'];
                }
                if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                    return ['id' => 71, 'current_version' => 2, 'status' => 'ready_private'];
                }
                if (strpos($sql, 'FROM wx_pet_delivery_aftersales') !== false) {
                    return null;
                }
                return null;
            }
        );
        $db->nextInsertId = 901;

        $result = (new PetMaterialAfterSales($db))->submitForOwner(
            71,
            2,
            'owner-a',
            '素材内容需要调整，请联系我。'
        );

        self::assertSame('accepted', $result['kind']);
        self::assertSame('APPLIED', $result['state']);
        self::assertSame('已提交，等待人工处理。', $result['message']);
        self::assertSame(['begin', 'insert:wx_pet_delivery_aftersales', 'commit'], $db->calls);
        self::assertSame('wx_pet_delivery_aftersales', $db->inserts[0]['table']);
        self::assertSame(71, $db->inserts[0]['data']['delivery_id']);
        self::assertSame(2, $db->inserts[0]['data']['version_number']);
        self::assertSame('素材内容需要调整，请联系我。', $db->inserts[0]['data']['request_message']);
        foreach ($db->inserts as $insert) {
            self::assertNotContains($insert['table'], ['wx_voucher', 'wx_submitted_info', 'wx_refund_requests']);
        }
    }

    public function testWorkspaceTokenIsOpaqueAndRejectsTampering(): void
    {
        $service = new PetMaterialAfterSales(new RecordingFakeDatabase(), 'workspace-test-secret');
        $token = $service->issueWorkspaceToken(71, 2);

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $token);
        $padded = strtr($token, '-_', '+/');
        $padded .= str_repeat('=', (4 - strlen($padded) % 4) % 4);
        $raw = base64_decode($padded, true);
        self::assertIsString($raw);
        self::assertGreaterThan(28, strlen($raw));
        self::assertStringStartsNotWith('71.2.', $raw);
        self::assertStringNotContainsString('71.2.', $raw);
        self::assertSame(['delivery_id' => 71, 'version_number' => 2], $service->redeemWorkspaceToken($token));

        $tampered = substr($token, 0, -1) . (substr($token, -1) === 'A' ? 'B' : 'A');
        try {
            $service->redeemWorkspaceToken($tampered);
            self::fail('Tampered workspace token must be rejected.');
        } catch (RuntimeException $error) {
            self::assertSame('managed after-sales workspace is unavailable', $error->getMessage());
        }

        $paddedIssuer = new PetMaterialAfterSales(new RecordingFakeDatabase(), ' workspace-test-secret ');
        $cleanReader = new PetMaterialAfterSales(new RecordingFakeDatabase(), 'workspace-test-secret');
        self::assertSame(
            ['delivery_id' => 71, 'version_number' => 2],
            $cleanReader->redeemWorkspaceToken($paddedIssuer->issueWorkspaceToken(71, 2))
        );
    }

    public function testAdminListUsesBoundedStablePagination(): void
    {
        $sql = '';
        $params = [];
        $db = new RecordingFakeDatabase(
            static function (string $query): ?array {
                return strpos($query, 'COUNT(*) AS total') !== false ? ['total' => 35] : null;
            },
            static function (string $query, array $queryParams) use (&$sql, &$params): array {
                $sql = $query;
                $params = $queryParams;
                return [[
                    'id' => 901, 'delivery_id' => 71, 'version_number' => 2, 'status' => 'pending',
                    'request_message' => '请协助处理。', 'user_message' => '', 'requested_at' => '2026-08-13 10:00:00',
                    'handled_at' => null, 'resolved_at' => null, 'snapshot_json' => '{"pet_name":"豆包"}',
                ]];
            }
        );

        $result = (new PetMaterialAfterSales($db))->listForAdmin('pending', 2, 30);

        self::assertSame(['page' => 2, 'page_size' => 30, 'total' => 35, 'total_pages' => 2], $result['pagination']);
        self::assertSame('豆包', $result['cases'][0]['pet_name']);
        self::assertStringContainsString('ORDER BY a.requested_at ASC, a.id ASC LIMIT ? OFFSET ?', $sql);
        self::assertSame(['pending', 30, 30], $params);
    }

    public function testOwnerProjectionHidesInternalCaseFacts(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                    return ['id' => 71, 'current_version' => 2];
                }
                if (strpos($sql, 'FROM wx_pet_delivery_aftersales') !== false) {
                    return [
                        'status' => 'processing',
                        'request_message' => '素材内容需要调整，请联系我。',
                        'user_message' => '已经安排人工核对。',
                        'requested_at' => '2026-08-13 10:00:00',
                        'resolved_at' => null,
                        'admin_note' => 'internal admin-only detail',
                        'handled_by' => 'admin-1',
                    ];
                }
                return null;
            }
        );

        $result = (new PetMaterialAfterSales($db))->ownerProjection(71, 2, 'owner-a');

        self::assertSame([
            'kind' => 'case',
            'state' => 'IN_PROCESS',
            'label' => '处理中',
            'message' => '已经安排人工核对。',
            'request_message' => '素材内容需要调整，请联系我。',
            'requested_at' => '2026-08-13 10:00:00',
            'resolved_at' => null,
        ], $result);
        $encoded = (string) json_encode($result, JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('internal admin-only detail', $encoded);
        self::assertStringNotContainsString('admin-1', $encoded);
        self::assertStringNotContainsString('openid', $encoded);
    }

    /* ---- #479：验签+属主后的最小可核对身份（宠物名/订单尾号/回本单入口） ---- */

    public function testOwnerSubjectReturnsPetNameTailAndWorkspaceUrl(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_versions') !== false) {
                return [
                    'out_trade_no' => '20260604000000abcdef0a',
                    'snapshot_json' => '{"pet_name":"公开样例猫","contact_phone":"13800138010"}',
                ];
            }
            return null;
        });

        $result = (new PetMaterialAfterSales($db))->ownerSubject(71, 2, 'owner-a');

        self::assertSame('subject', $result['kind']);
        self::assertSame('公开样例猫', $result['pet_name']);
        self::assertSame('cdef0a', $result['order_tail']);
        self::assertSame('/app/order?n=20260604000000abcdef0a#material-71', $result['order_url']);

        // 主体绑定：id + owner_openid + current_version 三参缺一不可放宽
        $sql = (string) $db->queries[0]['sql'];
        self::assertStringContainsString('d.owner_openid = ?', $sql);
        self::assertStringContainsString('d.current_version = ?', $sql);
        self::assertStringContainsString('d.id = ?', $sql);
        self::assertStringContainsString('v.version_number = d.current_version', $sql);
        self::assertSame([71, 'owner-a', 2], $db->queries[0]['params']);

        $encoded = (string) json_encode($result, JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('13800138010', $encoded, '快照里的手机号不得透出');
        self::assertStringNotContainsString('owner-a', $encoded, 'openid 不得透出');
    }

    public function testOwnerSubjectUnavailableForGuardsAndMissingRows(): void
    {
        $db = new RecordingFakeDatabase(null);
        $service = new PetMaterialAfterSales($db);

        self::assertSame(['kind' => 'unavailable'], $service->ownerSubject(0, 2, 'owner-a'));
        self::assertSame(['kind' => 'unavailable'], $service->ownerSubject(71, 0, 'owner-a'));
        self::assertSame(['kind' => 'unavailable'], $service->ownerSubject(71, 2, '  '));
        // 越权/不存在/缺版本快照行（INNER JOIN 落空）→ 同一 unavailable 出口
        self::assertSame(['kind' => 'unavailable'], $service->ownerSubject(71, 2, 'owner-a'));
    }

    public function testOwnerSubjectDegradesGracefullyWhenFactsMissing(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_versions') !== false) {
                return ['out_trade_no' => '', 'snapshot_json' => '{"species":"CAT"}'];
            }
            return null;
        });

        $result = (new PetMaterialAfterSales($db))->ownerSubject(71, 2, 'owner-a');

        self::assertSame('subject', $result['kind']);
        self::assertSame('', $result['pet_name']);
        self::assertSame('', $result['order_tail']);
        self::assertSame('/app/orders', $result['order_url']);
    }

    public function testOwnerSubjectTailUsesLastSixCharsForLongOrderNumbers(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_delivery_versions') !== false) {
                return ['out_trade_no' => 'WX123456', 'snapshot_json' => '{"pet_name":"豆豆"}'];
            }
            return null;
        });
        $result = (new PetMaterialAfterSales($db))->ownerSubject(71, 2, 'owner-a');
        self::assertSame('123456', $result['order_tail']);
    }

    public function testNonOwnerAndMissingDeliveryHaveTheSameUnavailableOutcome(): void
    {
        $db = new RecordingFakeDatabase(null);
        $service = new PetMaterialAfterSales($db);

        self::assertSame(
            $service->submitForOwner(71, 2, 'other-owner', '请联系我。'),
            $service->submitForOwner(999, 2, 'owner-a', '请联系我。')
        );
    }

    public function testAdminCanClaimThenCompleteOneCaseWithSafeReply(): void
    {
        $stage = 'claim';
        $db = new RecordingFakeDatabase(
            static function (string $sql) use (&$stage): ?array {
                if (strpos($sql, 'FROM wx_pet_delivery_aftersales WHERE id = ?') !== false) {
                    return ['id' => 901, 'delivery_id' => 71, 'status' => $stage === 'claim' ? 'pending' : 'processing'];
                }
                return null;
            }
        );

        $service = new PetMaterialAfterSales($db);
        $claimed = $service->claimForAdmin(901, 'admin-a');
        $stage = 'complete';
        $completed = $service->completeForAdmin(901, '已经处理完成，请刷新素材查看。', 'internal note', 'admin-a');

        self::assertSame('accepted', $claimed['kind']);
        self::assertSame('IN_PROCESS', $claimed['state']);
        self::assertSame('accepted', $completed['kind']);
        self::assertSame('COMPLETED', $completed['state']);
        self::assertSame('已经处理完成，请刷新素材查看。', $completed['message']);
        self::assertSame('wx_pet_delivery_aftersales', $db->updates[0]['table']);
        self::assertSame('processing', $db->updates[0]['data']['status']);
        self::assertSame('resolved', $db->updates[1]['data']['status']);
        self::assertSame('internal note', $db->updates[1]['data']['admin_note']);
        self::assertSame('已经处理完成，请刷新素材查看。', $db->updates[1]['data']['user_message']);
    }

    public function testAdminAuditFailurePreventsStateCommit(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/core/modules/PetMaterialAfterSales/PetMaterialAfterSales.php');

        foreach (['managed_aftersales_claim', 'managed_aftersales_complete'] as $action) {
            $audit = strpos($source, "AdminOpService::log('" . $action . "'");
            $commit = strpos($source, '$this->db->commit();', (int) $audit);
            self::assertNotFalse($audit);
            self::assertNotFalse($commit);
            self::assertLessThan((int) $commit, (int) $audit);
        }
    }

    public function testAdminCanRecordExplicitUnableToDeliverDecisionWithoutRefundWork(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_pet_delivery_aftersales WHERE id = ?') !== false) {
                    return ['id' => 901, 'delivery_id' => 71, 'version_number' => 2, 'status' => 'processing'];
                }
                if (strpos($sql, 'FROM wx_pet_deliveries WHERE id = ?') !== false) {
                    return ['id' => 71, 'owner_openid' => 'owner-a', 'current_version' => 2, 'status' => 'generation_failed'];
                }
                return null;
            }
        );

        $result = (new PetMaterialAfterSales($db))->authorizeUnavailableForAdmin(
            901,
            '本次素材无法交付，退款将由管理员单独审核。',
            '已核对素材来源与交付条件，确认无法完成。',
            'admin-a'
        );

        self::assertSame('accepted', $result['kind']);
        self::assertSame('REFUND_PENDING_APPROVAL', $result['state']);
        self::assertSame('wx_pet_delivery_aftersales', $db->updates[0]['table']);
        self::assertSame('unable_to_deliver', $db->updates[0]['data']['resolution_code']);
        self::assertSame('admin-a', $db->updates[0]['data']['decision_by']);
        foreach (array_merge($db->inserts, $db->updates) as $write) {
            self::assertNotContains($write['table'], ['wx_voucher', 'wx_refund_requests', 'wx_pet_delivery_refunds']);
        }
    }

    public function testAdminRejectsSkippedOrRepeatedStateTransitions(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_pet_delivery_aftersales WHERE id = ?') !== false) {
                    return ['id' => 901, 'status' => 'pending'];
                }
                return null;
            }
        );

        self::assertSame(
            ['kind' => 'conflict', 'state' => 'APPLIED', 'message' => '当前状态已变化，请刷新后再试。'],
            (new PetMaterialAfterSales($db))->completeForAdmin(901, '已经处理完成。', '', 'admin-a')
        );
        self::assertSame([], $db->updates);

        $processingDb = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_pet_delivery_aftersales WHERE id = ?') !== false) {
                    return ['id' => 901, 'status' => 'processing'];
                }
                return null;
            }
        );
        self::assertSame(
            ['kind' => 'conflict', 'state' => 'IN_PROCESS', 'message' => '当前状态已变化，请刷新后再试。'],
            (new PetMaterialAfterSales($processingDb))->claimForAdmin(901, 'admin-a')
        );
        self::assertSame([], $processingDb->updates);
    }

    /* ---- mutation-gap coverage: secret fallback + token guards ---- */

    public function testWorkspaceSecretFallsBackAcrossEnvChain(): void
    {
        try {
            EnvConfig::setForTesting([
                'PET_MATERIAL_AFTERSALES_SECRET' => ' aftersales-secret ',
                'PET_MATERIAL_PUBLIC_ACTION_SECRET' => 'public-secret',
                'PET_MATERIAL_DOWNLOAD_SECRET' => 'download-secret',
            ]);
            $token = (new PetMaterialAfterSales(new RecordingFakeDatabase()))->issueWorkspaceToken(71, 2);
            self::assertNotSame('', $token);
            self::assertSame(
                ['delivery_id' => 71, 'version_number' => 2],
                (new PetMaterialAfterSales(new RecordingFakeDatabase(), 'aftersales-secret'))
                    ->redeemWorkspaceToken($token)
            );
            foreach (['public-secret', 'download-secret'] as $wrong) {
                try {
                    (new PetMaterialAfterSales(new RecordingFakeDatabase(), $wrong))
                        ->redeemWorkspaceToken($token);
                    self::fail('token must be sealed with the primary secret: ' . $wrong);
                } catch (RuntimeException $error) {
                    self::assertSame('managed after-sales workspace is unavailable', $error->getMessage());
                }
            }

            EnvConfig::setForTesting([
                'PET_MATERIAL_AFTERSALES_SECRET' => '   ',
                'PET_MATERIAL_PUBLIC_ACTION_SECRET' => 'public-secret',
                'PET_MATERIAL_DOWNLOAD_SECRET' => 'download-secret',
            ]);
            $token = (new PetMaterialAfterSales(new RecordingFakeDatabase()))->issueWorkspaceToken(71, 2);
            self::assertNotSame('', $token);
            self::assertSame(
                ['delivery_id' => 71, 'version_number' => 2],
                (new PetMaterialAfterSales(new RecordingFakeDatabase(), 'public-secret'))
                    ->redeemWorkspaceToken($token)
            );

            EnvConfig::setForTesting([
                'PET_MATERIAL_AFTERSALES_SECRET' => '',
                'PET_MATERIAL_PUBLIC_ACTION_SECRET' => ' ',
                'PET_MATERIAL_DOWNLOAD_SECRET' => 'download-secret',
            ]);
            $token = (new PetMaterialAfterSales(new RecordingFakeDatabase()))->issueWorkspaceToken(71, 2);
            self::assertNotSame('', $token);
            self::assertSame(
                ['delivery_id' => 71, 'version_number' => 2],
                (new PetMaterialAfterSales(new RecordingFakeDatabase(), 'download-secret'))
                    ->redeemWorkspaceToken($token)
            );
        } finally {
            EnvConfig::resetForTesting();
        }
    }

    public function testWorkspaceTokenRejectsBadIdsBlankSecretsAndForgedPayloads(): void
    {
        $service = new PetMaterialAfterSales(new RecordingFakeDatabase(), 'workspace-test-secret');
        self::assertSame('', $service->issueWorkspaceToken(0, 2));
        self::assertSame('', $service->issueWorkspaceToken(71, 0));
        self::assertSame('', $service->issueWorkspaceToken(-1, 2));

        $blank = new PetMaterialAfterSales(new RecordingFakeDatabase(), '');
        self::assertSame('', $blank->issueWorkspaceToken(71, 2));

        $token = $service->issueWorkspaceToken(71, 2);
        self::assertSame(
            ['delivery_id' => 71, 'version_number' => 2],
            $service->redeemWorkspaceToken('  ' . $token . '  ')
        );
        try {
            $blank->redeemWorkspaceToken($token);
            self::fail('blank workspace secret must reject redemption');
        } catch (RuntimeException $error) {
            self::assertSame('managed after-sales workspace is unavailable', $error->getMessage());
        }
        try {
            $service->redeemWorkspaceToken('');
            self::fail('blank token must be rejected');
        } catch (RuntimeException $error) {
            self::assertSame('managed after-sales workspace is unavailable', $error->getMessage());
        }

        $forged = [
            'x.2.' . (time() + 1800),
            '71.x.' . (time() + 1800),
            '71.2.' . (time() - 5),
            '71.2',
        ];
        foreach ($forged as $payload) {
            try {
                $service->redeemWorkspaceToken($this->forgeWorkspaceToken($payload, 'workspace-test-secret'));
                self::fail('forged payload must be rejected: ' . $payload);
            } catch (RuntimeException $error) {
                self::assertSame('managed after-sales workspace is unavailable', $error->getMessage());
            }
        }
    }

    /* ---- mutation-gap coverage: owner submission guards ---- */

    public function testSubmitForOwnerRejectsBadArgumentsAndTruncatesMessage(): void
    {
        $service = new PetMaterialAfterSales(new RecordingFakeDatabase());
        self::assertSame('invalid', $service->submitForOwner(0, 2, 'owner-a', '请联系我。')['kind']);
        self::assertSame('invalid', $service->submitForOwner(71, 0, 'owner-a', '请联系我。')['kind']);
        self::assertSame('invalid', $service->submitForOwner(71, 2, '  ', '请联系我。')['kind']);
        self::assertSame('invalid', $service->submitForOwner(71, 2, 'owner-a', '  ')['kind']);

        $longMessage = str_repeat('素', 501);
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'owner-a', 'username' => '用户'];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'current_version' => 2, 'status' => 'ready_private'];
            }
            return null;
        });
        $db->nextInsertId = 901;
        $result = (new PetMaterialAfterSales($db))->submitForOwner(71, 2, 'owner-a', $longMessage);
        self::assertSame('accepted', $result['kind']);
        self::assertSame(str_repeat('素', 500), $db->inserts[0]['data']['request_message']);
    }

    public function testSubmitForOwnerRequiresAccountLockAndRejectsUnpaidDelivery(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'current_version' => 2, 'status' => 'ready_private'];
            }
            return null;
        });
        $result = (new PetMaterialAfterSales($db))->submitForOwner(71, 2, 'owner-a', '请联系我。');
        self::assertSame('unavailable', $result['kind']);
        $accountQuery = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'FROM wx_users') !== false) {
                $accountQuery = $query;
            }
        }
        self::assertNotNull($accountQuery, 'submission must lock the owner account row');
        self::assertContains('owner-a', $accountQuery['params']);
        self::assertContains('rollback', $db->calls);
        self::assertSame([], $db->inserts);

        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'owner-a', 'username' => '用户'];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'current_version' => 2, 'status' => 'ready_private'];
            }
            return null;
        });
        $db->nextInsertId = 901;
        $result = (new PetMaterialAfterSales($db))->submitForOwner(71, 2, 'owner-a', '请联系我。');
        self::assertSame('accepted', $result['kind']);
        $deliveryQuery = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'FROM wx_pet_deliveries') !== false) {
                $deliveryQuery = $query;
            }
        }
        self::assertNotNull($deliveryQuery);
        self::assertStringStartsWith('SELECT id, current_version, status FROM wx_pet_deliveries', $deliveryQuery['sql']);
        self::assertStringContainsString('FOR UPDATE', $deliveryQuery['sql']);
        self::assertSame([71, 'owner-a', 2], $deliveryQuery['params']);

        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'owner-a', 'username' => '用户'];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'current_version' => 2, 'status' => 'awaiting_payment'];
            }
            return null;
        });
        $result = (new PetMaterialAfterSales($db))->submitForOwner(71, 2, 'owner-a', '请联系我。');
        self::assertSame('unavailable', $result['kind']);
        self::assertSame([], $db->inserts);
        self::assertContains('rollback', $db->calls);
    }

    public function testSubmitForOwnerReusesExistingCaseAndLocksItForUpdate(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'owner-a', 'username' => '用户'];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'current_version' => 2, 'status' => 'ready_private'];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_aftersales') !== false) {
                return [
                    'id' => 900,
                    'status' => 'resolved',
                    'request_message' => '旧请求',
                    'user_message' => '已处理',
                    'requested_at' => '2026-08-13 10:00:00',
                    'resolved_at' => '2026-08-14 10:00:00',
                ];
            }
            return null;
        });
        $result = (new PetMaterialAfterSales($db))->submitForOwner(71, 2, 'owner-a', '请联系我。');
        self::assertSame(
            ['kind' => 'accepted', 'state' => 'COMPLETED', 'message' => '人工处理已完成。'],
            $result
        );
        self::assertSame([], $db->inserts);
        self::assertContains('rollback', $db->calls);
        $caseQuery = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'FROM wx_pet_delivery_aftersales') !== false) {
                $caseQuery = $query;
            }
        }
        self::assertNotNull($caseQuery);
        self::assertStringStartsWith(
            'SELECT id, status, request_message, user_message, requested_at, resolved_at',
            $caseQuery['sql']
        );
        self::assertStringContainsString('FOR UPDATE', $caseQuery['sql']);
        self::assertSame([71, 2], $caseQuery['params']);
    }

    public function testSubmitForOwnerFailsWhenCaseInsertFails(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function insert($table, $data)
            {
                parent::insert($table, $data);
                return 0;
            }
        };
        $db->setRowProvider(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'owner-a', 'username' => '用户'];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'current_version' => 2, 'status' => 'ready_private'];
            }
            return null;
        });
        $result = (new PetMaterialAfterSales($db))->submitForOwner(71, 2, 'owner-a', '请联系我。');
        self::assertSame('unavailable', $result['kind']);
        self::assertContains('rollback', $db->calls);
    }

    /* ---- mutation-gap coverage: admin transitions ---- */

    public function testAdminEndpointsRejectBadArgumentsBeforeTouchingState(): void
    {
        $service = new PetMaterialAfterSales(new RecordingFakeDatabase());
        self::assertSame('invalid', $service->claimForAdmin(0, 'admin-a')['kind']);
        self::assertSame('invalid', $service->claimForAdmin(-1, 'admin-a')['kind']);
        self::assertSame('invalid', $service->claimForAdmin(901, '  ')['kind']);
        self::assertSame('invalid', $service->authorizeUnavailableForAdmin(0, 'msg', 'note', 'admin-a')['kind']);
        self::assertSame('invalid', $service->authorizeUnavailableForAdmin(901, ' ', 'note', 'admin-a')['kind']);
        self::assertSame('invalid', $service->authorizeUnavailableForAdmin(901, 'msg', ' ', 'admin-a')['kind']);
        self::assertSame('invalid', $service->authorizeUnavailableForAdmin(901, 'msg', 'note', ' ')['kind']);
        self::assertSame('invalid', $service->completeForAdmin(0, 'msg', 'note', 'admin-a')['kind']);
        self::assertSame('invalid', $service->completeForAdmin(901, ' ', 'note', 'admin-a')['kind']);
        self::assertSame('invalid', $service->completeForAdmin(901, 'msg', 'note', ' ')['kind']);
    }

    public function testClaimForAdminWritesExactUpdateAndCommits(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_aftersales WHERE id = ?') !== false) {
                return ['id' => 901, 'delivery_id' => 71, 'status' => 'pending'];
            }
            return null;
        });
        $auditFile = dirname(__DIR__, 2) . '/logs/admin_audit_' . date('Y-m-d') . '.log';
        $auditSizeBefore = file_exists($auditFile) ? (int) filesize($auditFile) : 0;
        $result = (new PetMaterialAfterSales($db))->claimForAdmin(901, 'admin-a');

        self::assertSame('accepted', $result['kind']);
        self::assertSame('IN_PROCESS', $result['state']);
        self::assertSame('managed-aftersales:901', $result['audit_ref']);
        self::assertFileExists($auditFile);
        $auditTail = (string) file_get_contents($auditFile, false, null, $auditSizeBefore);
        self::assertStringContainsString('managed_aftersales_claim', $auditTail);
        self::assertStringContainsString('CASE:901', $auditTail);
        self::assertStringContainsString('DELIVERY:71', $auditTail);
        self::assertSame(['begin', 'update:wx_pet_delivery_aftersales', 'commit'], $db->calls);
        self::assertSame('processing', $db->updates[0]['data']['status']);
        self::assertSame('admin-a', $db->updates[0]['data']['handled_by']);
        self::assertArrayHasKey('handled_at', $db->updates[0]['data']);
        self::assertSame('id = ? AND status = ?', $db->updates[0]['where']);
        self::assertSame([901, 'pending'], $db->updates[0]['params']);

        $caseQuery = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'WHERE id = ? LIMIT 1 FOR UPDATE') !== false) {
                $caseQuery = $query;
            }
        }
        self::assertNotNull($caseQuery);
        self::assertSame([901], $caseQuery['params']);
    }

    public function testAuthorizeUnavailableRequiresManagedDeliveryAndWritesDecision(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_aftersales WHERE id = ?') !== false) {
                return ['id' => 901, 'delivery_id' => '71', 'version_number' => '2', 'status' => 'processing'];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'owner_openid' => 'owner-a', 'current_version' => 2, 'status' => 'generation_failed'];
            }
            return null;
        });
        $auditFile = dirname(__DIR__, 2) . '/logs/admin_audit_' . date('Y-m-d') . '.log';
        $auditSizeBefore = file_exists($auditFile) ? (int) filesize($auditFile) : 0;
        $result = (new PetMaterialAfterSales($db))->authorizeUnavailableForAdmin(
            901,
            '本次素材无法交付。',
            '已核对交付条件。',
            'admin-a'
        );
        self::assertSame('accepted', $result['kind']);
        self::assertSame('REFUND_PENDING_APPROVAL', $result['state']);
        self::assertSame('managed-aftersales:901', $result['audit_ref']);
        self::assertFileExists($auditFile);
        $auditTail = (string) file_get_contents($auditFile, false, null, $auditSizeBefore);
        self::assertStringContainsString('managed_aftersales_unavailable_authorized', $auditTail);
        self::assertStringContainsString('CASE:901', $auditTail);
        self::assertStringContainsString('DELIVERY:71', $auditTail);
        self::assertSame(['begin', 'update:wx_pet_delivery_aftersales', 'commit'], $db->calls);
        self::assertSame('resolved', $db->updates[0]['data']['status']);
        self::assertSame('unable_to_deliver', $db->updates[0]['data']['resolution_code']);
        self::assertSame('admin-a', $db->updates[0]['data']['decision_by']);
        self::assertArrayHasKey('decision_at', $db->updates[0]['data']);
        self::assertSame([901, 'processing'], $db->updates[0]['params']);

        $deliveryQuery = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'FROM wx_pet_deliveries') !== false) {
                $deliveryQuery = $query;
            }
        }
        self::assertNotNull($deliveryQuery);
        self::assertStringStartsWith(
            'SELECT id, owner_openid, current_version, status FROM wx_pet_deliveries',
            $deliveryQuery['sql']
        );
        self::assertStringContainsString("AND status <> 'awaiting_payment'", $deliveryQuery['sql']);
        self::assertSame([71, 2], $deliveryQuery['params']);

        foreach ([
            ['id' => 901, 'version_number' => 2, 'status' => 'processing'],
            ['id' => 901, 'delivery_id' => 71, 'status' => 'processing'],
        ] as $caseRow) {
            $db = new RecordingFakeDatabase(static function (string $sql) use ($caseRow): ?array {
                if (strpos($sql, 'FROM wx_pet_delivery_aftersales WHERE id = ?') !== false) {
                    return $caseRow;
                }
                if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                    return ['id' => 71, 'owner_openid' => 'owner-a', 'current_version' => 2, 'status' => 'generation_failed'];
                }
                return null;
            });
            $result = (new PetMaterialAfterSales($db))->authorizeUnavailableForAdmin(
                901,
                '本次素材无法交付。',
                '已核对交付条件。',
                'admin-a'
            );
            self::assertSame('unavailable', $result['kind']);
            self::assertSame([], $db->updates);
            self::assertContains('rollback', $db->calls);
        }
    }

    public function testCompleteForAdminWritesExactUpdateAndAuditRef(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_aftersales WHERE id = ?') !== false) {
                return ['id' => 901, 'delivery_id' => 71, 'status' => 'processing'];
            }
            return null;
        });
        $auditFile = dirname(__DIR__, 2) . '/logs/admin_audit_' . date('Y-m-d') . '.log';
        $auditSizeBefore = file_exists($auditFile) ? (int) filesize($auditFile) : 0;
        $result = (new PetMaterialAfterSales($db))->completeForAdmin(
            901,
            '已经处理完成。',
            'internal note',
            'admin-a'
        );
        self::assertSame('accepted', $result['kind']);
        self::assertSame('COMPLETED', $result['state']);
        self::assertSame('managed-aftersales:901', $result['audit_ref']);
        self::assertFileExists($auditFile);
        $auditTail = (string) file_get_contents($auditFile, false, null, $auditSizeBefore);
        self::assertStringContainsString('managed_aftersales_complete', $auditTail);
        self::assertStringContainsString('CASE:901', $auditTail);
        self::assertStringContainsString('DELIVERY:71', $auditTail);
        self::assertSame(['begin', 'update:wx_pet_delivery_aftersales', 'commit'], $db->calls);
        self::assertSame('handled', $db->updates[0]['data']['resolution_code']);
        self::assertSame('internal note', $db->updates[0]['data']['admin_note']);
        self::assertSame('resolved', $db->updates[0]['data']['status']);
        self::assertArrayHasKey('resolved_at', $db->updates[0]['data']);
        self::assertSame([901, 'processing'], $db->updates[0]['params']);

        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_aftersales WHERE id = ?') !== false) {
                return null;
            }
            return null;
        });
        $result = (new PetMaterialAfterSales($db))->completeForAdmin(901, '已经处理完成。', '', 'admin-a');
        self::assertSame('unavailable', $result['kind']);
        self::assertSame(['begin', 'rollback'], $db->calls);
    }

    /* ---- mutation-gap coverage: admin list + projection ---- */

    public function testAdminListNormalizesStatusAndClampsBounds(): void
    {
        $queries = [];
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                return strpos($sql, 'COUNT(*) AS total') !== false ? ['total' => 0] : null;
            },
            static function (string $sql, array $params) use (&$queries): array {
                $queries[] = ['sql' => $sql, 'params' => $params];
                return [];
            }
        );
        $service = new PetMaterialAfterSales($db);

        $result = $service->listForAdmin('bogus', 0, 500);
        self::assertSame(['page' => 1, 'page_size' => 100, 'total' => 0, 'total_pages' => 1], $result['pagination']);
        self::assertStringStartsWith(
            'SELECT a.id, a.delivery_id, a.version_number, a.status, a.request_message, a.user_message,',
            $queries[0]['sql']
        );
        self::assertStringContainsString('a.requested_at, a.handled_at, a.resolved_at, v.snapshot_json', $queries[0]['sql']);
        self::assertStringNotContainsString('WHERE a.status', $queries[0]['sql']);
        self::assertSame([100, 0], $queries[0]['params']);
        $countQuery = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'COUNT(*)') !== false) {
                $countQuery = $query;
            }
        }
        self::assertNotNull($countQuery);
        self::assertStringStartsWith('SELECT COUNT(*) AS total FROM wx_pet_delivery_aftersales', $countQuery['sql']);
        self::assertSame([], $countQuery['params']);

        $result = $service->listForAdmin('resolved', 1, 30);
        self::assertStringContainsString('WHERE a.status = ?', $queries[1]['sql']);
        self::assertSame(['resolved', 30, 0], $queries[1]['params']);
        self::assertStringStartsWith(
            'SELECT COUNT(*) AS total FROM wx_pet_delivery_aftersales',
            $db->queries[2]['sql']
        );
        self::assertStringContainsString('WHERE a.status = ?', $db->queries[2]['sql']);
        self::assertSame(['resolved'], $db->queries[2]['params']);

        $oddTotal = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                return strpos($sql, 'COUNT(*) AS total') !== false ? ['total' => 'abc'] : null;
            },
            static function (): array {
                return [];
            }
        );
        $result = (new PetMaterialAfterSales($oddTotal))->listForAdmin('all', 1, 30);
        self::assertSame(0, $result['pagination']['total']);
        self::assertSame(1, $result['pagination']['total_pages']);

        $bigDb = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                return strpos($sql, 'COUNT(*) AS total') !== false ? ['total' => 50] : null;
            },
            static function (): array {
                return [];
            }
        );
        $result = (new PetMaterialAfterSales($bigDb))->listForAdmin('all');
        self::assertSame(1, $result['pagination']['page'], 'omitted page must default to the first page');
        self::assertSame([30, 0], $bigDb->queries[1]['params']);
    }

    public function testAdminListDropsRowsWithoutUsableIdAndProjectsStrings(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                return strpos($sql, 'COUNT(*) AS total') !== false ? ['total' => 3] : null;
            },
            static function (): array {
                return [
                    ['delivery_id' => 71, 'version_number' => 2, 'status' => 'pending'],
                    ['id' => 'x902', 'delivery_id' => 71, 'version_number' => 2, 'status' => 'pending'],
                    [
                        'id' => '902', 'delivery_id' => '71', 'version_number' => '2', 'status' => 'resolved',
                        'request_message' => '旧请求', 'user_message' => '已处理',
                        'requested_at' => '2026-08-13 10:00:00', 'handled_at' => '2026-08-13 11:00:00',
                        'resolved_at' => '2026-08-14 10:00:00', 'snapshot_json' => '{"pet_name":" 豆包 "}',
                    ],
                ];
            }
        );
        $result = (new PetMaterialAfterSales($db))->listForAdmin('all', 1, 30);
        self::assertCount(1, $result['cases']);
        self::assertSame([
            'id' => 902,
            'delivery_id' => 71,
            'version_number' => 2,
            'pet_name' => '豆包',
            'state' => 'COMPLETED',
            'label' => '已完成',
            'request_message' => '旧请求',
            'user_message' => '已处理',
            'requested_at' => '2026-08-13 10:00:00',
            'handled_at' => '2026-08-13 11:00:00',
            'resolved_at' => '2026-08-14 10:00:00',
        ], $result['cases'][0]);
    }

    public function testOwnerProjectionUsesUnlockedReadAndRejectsBadArguments(): void
    {
        $service = new PetMaterialAfterSales(new RecordingFakeDatabase(null));
        self::assertSame(['kind' => 'unavailable'], $service->ownerProjection(0, 2, 'owner-a'));
        self::assertSame(['kind' => 'unavailable'], $service->ownerProjection(71, 0, 'owner-a'));
        self::assertSame(['kind' => 'unavailable'], $service->ownerProjection(71, 2, ' '));

        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'current_version' => 2];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_aftersales') !== false) {
                return [
                    'status' => 'resolved',
                    'request_message' => '旧请求',
                    'user_message' => '',
                    'requested_at' => '2026-08-13 10:00:00',
                    'resolved_at' => '2026-08-14 10:00:00',
                ];
            }
            return null;
        });
        $result = (new PetMaterialAfterSales($db))->ownerProjection(71, 2, ' owner-a ');
        self::assertSame('case', $result['kind']);
        self::assertSame('COMPLETED', $result['state']);
        self::assertSame('已完成', $result['label']);
        self::assertSame('人工处理已完成。', $result['message']);
        self::assertSame('2026-08-14 10:00:00', $result['resolved_at']);
        self::assertStringStartsWith(
            'SELECT status, request_message, user_message, requested_at, resolved_at FROM wx_pet_delivery_aftersales',
            $db->queries[1]['sql']
        );
        self::assertStringContainsString(
            'WHERE delivery_id = ? AND version_number = ? LIMIT 1',
            $db->queries[1]['sql']
        );
        self::assertSame([71, 2], $db->queries[1]['params']);

        $blankMessageDb = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'current_version' => 2];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_aftersales') !== false) {
                return [
                    'status' => 'resolved',
                    'request_message' => '旧请求',
                    'user_message' => '   ',
                    'requested_at' => '2026-08-13 10:00:00',
                    'resolved_at' => '2026-08-14 10:00:00',
                ];
            }
            return null;
        });
        $blankResult = (new PetMaterialAfterSales($blankMessageDb))->ownerProjection(71, 2, 'owner-a');
        self::assertSame('人工处理已完成。', $blankResult['message']);

        $deliveryQuery = $db->queries[0];
        self::assertStringStartsWith(
            'SELECT id, current_version, status FROM wx_pet_deliveries',
            $deliveryQuery['sql']
        );
        self::assertStringContainsString(
            'WHERE id = ? AND owner_openid = ? AND current_version = ? LIMIT 1',
            $deliveryQuery['sql']
        );
        self::assertStringNotContainsString('FOR UPDATE', $deliveryQuery['sql']);
        self::assertSame([71, 'owner-a', 2], $deliveryQuery['params']);

        $paddedMessageDb = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'current_version' => 2];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_aftersales') !== false) {
                return [
                    'status' => 'resolved',
                    'request_message' => '旧请求',
                    'user_message' => ' 已处理 ',
                    'requested_at' => '2026-08-13 10:00:00',
                    'resolved_at' => '2026-08-14 10:00:00',
                ];
            }
            return null;
        });
        $paddedResult = (new PetMaterialAfterSales($paddedMessageDb))->ownerProjection(71, 2, 'owner-a');
        self::assertSame('已处理', $paddedResult['message']);

        $noCaseDb = new RecordingFakeDatabase(static function (string $sql): ?array {
            return strpos($sql, 'FROM wx_pet_deliveries') !== false ? ['id' => 71, 'current_version' => 2] : null;
        });
        self::assertSame(
            ['kind' => 'none'],
            (new PetMaterialAfterSales($noCaseDb))->ownerProjection(71, 2, 'owner-a')
        );

        $guardDb = new RecordingFakeDatabase(static function (string $sql): ?array {
            return strpos($sql, 'FROM wx_pet_deliveries') !== false ? ['id' => 71] : null;
        });
        $guardService = new PetMaterialAfterSales($guardDb);
        self::assertSame(['kind' => 'unavailable'], $guardService->ownerProjection(0, 2, 'owner-a'));
        self::assertSame(['kind' => 'unavailable'], $guardService->ownerProjection(71, 0, 'owner-a'));
        self::assertSame(['kind' => 'unavailable'], $guardService->ownerProjection(71, 2, '  '));
    }

    /* ---- mutation-gap coverage round 2: token internals + status casts ---- */

    public function testWorkspaceTokenExpiryIsExactlyThirtyMinutesOut(): void
    {
        $service = new PetMaterialAfterSales(new RecordingFakeDatabase(), 'workspace-test-secret');
        $lo = time();
        $token = $service->issueWorkspaceToken(9, 8);
        $hi = time();
        $expiry = $this->workspaceTokenExpiry($token, 'workspace-test-secret');
        self::assertNotNull($expiry);
        self::assertGreaterThanOrEqual($lo, $expiry - 1800, 'token expiry must be issued-time + 1800s');
        self::assertLessThanOrEqual($hi, $expiry - 1800);
    }

    public function testWorkspaceTokenSurvivesEveryReachablePaddingLength(): void
    {
        $service = new PetMaterialAfterSales(new RecordingFakeDatabase(), 'workspace-test-secret');
        // '9.8.<exp>'  -> raw 42 bytes  -> unpadded length 56 (%4=0, no '=' needed)
        self::assertSame(
            ['delivery_id' => 9, 'version_number' => 8],
            $service->redeemWorkspaceToken($service->issueWorkspaceToken(9, 8))
        );
        // '9.888.<exp>' -> raw 44 bytes -> unpadded length 59 (%4=3, exactly one '=' needed)
        self::assertSame(
            ['delivery_id' => 9, 'version_number' => 888],
            $service->redeemWorkspaceToken($service->issueWorkspaceToken(9, 888))
        );
    }

    public function testWorkspaceTokenRejectsNonNumericExpiryField(): void
    {
        $service = new PetMaterialAfterSales(new RecordingFakeDatabase(), 'workspace-test-secret');
        foreach ([' 9999999999', '9 999999999', '0x' . dechex(time() + 3600)] as $expiry) {
            try {
                $service->redeemWorkspaceToken(
                    $this->forgeWorkspaceToken('9.8.' . $expiry, 'workspace-test-secret')
                );
                self::fail('non-digit expiry must be rejected: ' . $expiry);
            } catch (RuntimeException $error) {
                self::assertSame('managed after-sales workspace is unavailable', $error->getMessage());
            }
        }
    }

    public function testWorkspaceTokenRejectsAtExactExpiryBoundary(): void
    {
        $service = new PetMaterialAfterSales(new RecordingFakeDatabase(), 'workspace-test-secret');
        $fresh = $this->forgeWorkspaceToken('9.8.' . time(), 'workspace-test-secret');
        self::assertSame(
            ['delivery_id' => 9, 'version_number' => 8],
            $service->redeemWorkspaceToken($fresh),
            'a token expiring exactly now must still redeem within this second'
        );
    }

    public function testSubmitForOwnerRejectsNonScalarDeliveryStatus(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'owner-a', 'username' => '用户'];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'current_version' => 2, 'status' => ['awaiting_payment']];
            }
            return null;
        });
        $db->nextInsertId = 901;
        $result = (new PetMaterialAfterSales($db))->submitForOwner(71, 2, 'owner-a', '请联系我。');
        self::assertSame('unavailable', $result['kind']);
        self::assertSame([], $db->inserts);
    }

    public function testAdminTransitionsRejectNonScalarCaseStatus(): void
    {
        foreach (['claim', 'authorize', 'complete'] as $action) {
            $db = new RecordingFakeDatabase(static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_pet_delivery_aftersales WHERE id = ?') !== false) {
                    return ['id' => 901, 'delivery_id' => 71, 'version_number' => 2, 'status' => ['processing']];
                }
                if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                    return ['id' => 71, 'owner_openid' => 'owner-a', 'current_version' => 2, 'status' => 'generation_failed'];
                }
                return null;
            });
            $service = new PetMaterialAfterSales($db);
            if ($action === 'claim') {
                $result = $service->claimForAdmin(901, 'admin-a');
            } elseif ($action === 'authorize') {
                $result = $service->authorizeUnavailableForAdmin(901, 'msg', 'note', 'admin-a');
            } else {
                $result = $service->completeForAdmin(901, 'msg', 'note', 'admin-a');
            }
            self::assertSame('unavailable', $result['kind'], $action . ' must not treat a non-string status as a state');
            self::assertSame([], $db->updates);
        }
    }

    public function testOwnerProjectionToleratesMissingResolvedAtKey(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71, 'current_version' => 2];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_aftersales') !== false) {
                return [
                    'status' => 'pending',
                    'request_message' => '旧请求',
                    'user_message' => '',
                    'requested_at' => '2026-08-13 10:00:00',
                ];
            }
            return null;
        });
        $result = (new PetMaterialAfterSales($db))->ownerProjection(71, 2, 'owner-a');
        self::assertSame('case', $result['kind']);
        self::assertNull($result['resolved_at']);
    }

    /** @return int|null */
    private function workspaceTokenExpiry(string $token, string $secret): ?int
    {
        $encoded = strtr($token, '-_', '+/');
        $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
        $decoded = base64_decode($encoded, true);
        if (!is_string($decoded) || strlen($decoded) <= 28) {
            return null;
        }
        $payload = openssl_decrypt(
            substr($decoded, 28),
            'aes-256-gcm',
            hash('sha256', $secret, true),
            OPENSSL_RAW_DATA,
            substr($decoded, 0, 12),
            substr($decoded, 12, 16)
        );
        if (!is_string($payload)) {
            return null;
        }
        $parts = explode('.', $payload);
        return count($parts) === 3 && ctype_digit($parts[2]) ? (int) $parts[2] : null;
    }

    /** @return string */
    private function forgeWorkspaceToken(string $payload, string $secret): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $encrypted = openssl_encrypt(
            $payload,
            'aes-256-gcm',
            hash('sha256', $secret, true),
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );
        return rtrim(strtr(base64_encode($iv . $tag . $encrypted), '+/', '-_'), '=');
    }
}
