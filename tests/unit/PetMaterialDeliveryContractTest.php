<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PetMaterialDelivery.php';
require_once APP_ROOT . '/core/modules/PetMaterialDelivery/PublicExpiryMaintenance.php';

final class PetMaterialDeliveryContractTest extends TestCase
{
    public function testOwnerActiveOutTradeNosSkipsRefundedAndEmptyOpenid(): void
    {
        $db = new RecordingFakeDatabase(null, [
            ['out_trade_no' => '20260810120000abcdef12'],
            ['out_trade_no' => '20260810120000abcdef12'],
            ['out_trade_no' => 'not-an-order'],
            ['out_trade_no' => '20260810120000abcdef13'],
        ]);
        $delivery = new PetMaterialDelivery($db);
        self::assertSame([], $delivery->ownerActiveOutTradeNos(''));
        self::assertSame(
            ['20260810120000abcdef12', 'not-an-order', '20260810120000abcdef13'],
            $delivery->ownerActiveOutTradeNos('owner-a')
        );
        self::assertStringContainsString('FROM wx_pet_deliveries', $db->queries[0]['sql']);
        self::assertStringContainsString('owner_openid = ?', $db->queries[0]['sql']);
        self::assertStringContainsString("status <> ?", $db->queries[0]['sql']);
        self::assertSame(['owner-a', PetMaterialDelivery::REFUNDED], $db->queries[0]['params']);
    }

    public function testRefundedDeliveryCannotIssueNewPrivateArtifactUrl(): void
    {
        $db = new RecordingFakeDatabase(null);
        $delivery = new PetMaterialDelivery(
            $db,
            null,
            static function (): string {
                return 'https://example.test/private-artifact';
            },
            null,
            'test-download-secret'
        );

        try {
            $token = $delivery->issueWorkspaceDownloadToken(701, 1, PetMaterialDelivery::MATERIAL_PAGE);
            $delivery->redeemPrivateArtifactToken($token, 'owner-a');
            self::fail('refunded delivery must not issue a private artifact URL');
        } catch (RuntimeException $error) {
            self::assertSame('pet material artifact is unavailable', $error->getMessage());
        }
        self::assertStringContainsString("d.status <> 'refunded'", $db->queries[0]['sql']);
        self::assertStringContainsString('d.private_access_revoked_at IS NULL', $db->queries[0]['sql']);
    }

    public function testOwnerWorkspaceHidesExpiredPublicLinkBeforeExpiryCronWritesTerminalState(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                    return null;
                }
                return null;
            },
            static function (string $sql): array {
                if (strpos($sql, 'FROM wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions v') !== false) {
                    return [[
                        'id' => 701,
                        'out_trade_no' => '20260810120000abcdef12',
                        'status' => PetMaterialDelivery::PUBLIC,
                        'current_version' => 1,
                        'public_id' => str_repeat('a', 32),
                        'public_contact_enabled' => 1,
                        'expires_at' => date('Y-m-d H:i:s', time() - 1),
                        'snapshot_json' => json_encode([
                            'species' => 'DOG',
                            'pet_name' => '团团',
                            'description' => '请帮忙留意。',
                            'contact_name' => '王女士',
                            'contact_phone' => '13800138000',
                            'photos' => [],
                        ], JSON_UNESCAPED_UNICODE),
                    ]];
                }
                return [];
            }
        );

        $workspace = (new PetMaterialDelivery($db))->loadOwnerWorkspace('openid-owner');
        $delivery = $workspace['deliveries'][0];

        self::assertSame(PetMaterialDelivery::EXPIRED, $delivery['status']);
        self::assertSame('公开已到期', $delivery['status_label']);
        self::assertArrayNotHasKey('public_url', $delivery);
        self::assertArrayNotHasKey('public_href', $delivery);
        self::assertArrayNotHasKey('public_contact_enabled', $delivery);
        self::assertArrayNotHasKey('expires_at', $delivery);
    }

    public function testOwnerWorkspaceExposesVisitorPublicHrefForLivePublicCards(): void
    {
        $publicId = str_repeat('b', 32);
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'wx_pet_delivery_escalations') !== false) {
                    return null;
                }
                return null;
            },
            static function (string $sql) use ($publicId): array {
                if (strpos($sql, 'FROM wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions v') !== false) {
                    return [[
                        'id' => 702,
                        'out_trade_no' => '20260810120000abcdef13',
                        'status' => PetMaterialDelivery::PUBLIC,
                        'current_version' => 1,
                        'public_id' => $publicId,
                        'public_contact_enabled' => 1,
                        'expires_at' => date('Y-m-d H:i:s', time() + 86400),
                        'snapshot_json' => json_encode([
                            'species' => 'CAT',
                            'pet_name' => '团团',
                            'description' => '请帮忙留意。',
                            'contact_name' => '王女士',
                            'contact_phone' => '13800138000',
                            'photos' => [],
                        ], JSON_UNESCAPED_UNICODE),
                    ]];
                }
                return [];
            }
        );

        $delivery = (new PetMaterialDelivery($db))->loadOwnerWorkspace('openid-owner')['deliveries'][0];

        self::assertSame('/p/' . $publicId, $delivery['public_url']);
        self::assertSame('/p/' . $publicId, $delivery['public_href']);
    }

    public function testCheckoutCreatesImmutableAwaitingPaymentDelivery(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return null;
            }
            if (strpos($sql, 'wx_payment_intents') !== false) {
                return [
                    'id' => 88,
                    'out_trade_no' => '20260810120000abcdef12',
                    'phone' => '13800138000',
                    'plan_type' => 'standard',
                    'owner_openid' => '',
                ];
            }
            return null;
        });
        $db->nextInsertId = 701;

        $result = (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12',
            'standard',
            '13800138000',
            $this->snapshot(),
            false
        );

        self::assertSame([
            'delivery_id' => 701,
            'created' => true,
            'status' => PetMaterialDelivery::AWAITING_PAYMENT,
        ], $result);
        self::assertSame(['begin', 'insert:wx_pet_deliveries', 'insert:wx_pet_delivery_versions', 'commit'], $db->calls);
        self::assertSame(2, count($db->inserts));
        self::assertSame('wx_pet_deliveries', $db->inserts[0]['table']);
        self::assertSame(0, $db->inserts[0]['data']['auto_public_authorized']);
        self::assertNull($db->inserts[0]['data']['owner_openid']);
        self::assertSame(PetMaterialDelivery::AWAITING_PAYMENT, $db->inserts[0]['data']['status']);
        self::assertSame('wx_pet_delivery_versions', $db->inserts[1]['table']);
        self::assertSame(701, $db->inserts[1]['data']['delivery_id']);
        self::assertSame(1, $db->inserts[1]['data']['version_number']);

        $savedSnapshot = json_decode((string) $db->inserts[1]['data']['snapshot_json'], true);
        self::assertSame($this->snapshot(), $savedSnapshot);
    }

    public function testCheckoutStoresImmediatePublicConsentOnInitialVersionOnly(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return null;
            }
            return [
                'id' => 88,
                'out_trade_no' => '20260810120000abcdef12',
                'phone' => '13800138000',
                'plan_type' => 'standard',
                'owner_openid' => '',
            ];
        });
        $db->nextInsertId = 701;

        (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12',
            'standard',
            '13800138000',
            $this->snapshot(),
            true
        );

        self::assertSame(0, $db->inserts[0]['data']['auto_public_authorized']);
        self::assertSame(1, $db->inserts[1]['data']['immediate_public_authorized']);
        self::assertArrayNotHasKey('immediate_public_authorized', $db->inserts[0]['data']);
    }

    public function testCheckoutRejectsMissingPhotoOrDescriptionBeforeAnyWrite(): void
    {
        $db = new RecordingFakeDatabase();
        $delivery = new PetMaterialDelivery($db);

        $withoutPhoto = $this->snapshot();
        $withoutPhoto['photos'] = [];
        try {
            $delivery->createAwaitingPayment('20260810120000abcdef12', 'standard', '13800138000', $withoutPhoto, false);
            self::fail('missing photo must fail');
        } catch (InvalidArgumentException $e) {
            self::assertSame('pet material delivery checkout facts are invalid', $e->getMessage());
        }

        $withoutDescription = $this->snapshot();
        $withoutDescription['description'] = '';
        $this->expectException(InvalidArgumentException::class);
        $delivery->createAwaitingPayment('20260810120000abcdef12', 'standard', '13800138000', $withoutDescription, false);
    }

    public function testCheckoutRetryReturnsExistingDeliveryWithoutRewritingSnapshot(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 701,
            'status' => PetMaterialDelivery::AWAITING_PAYMENT,
        ]);

        $result = (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12',
            'standard',
            '13800138000',
            $this->snapshot(),
            true
        );

        self::assertSame([
            'delivery_id' => 701,
            'created' => false,
            'status' => PetMaterialDelivery::AWAITING_PAYMENT,
        ], $result);
        self::assertSame(['begin', 'commit'], $db->calls);
        self::assertSame([], $db->inserts);
    }

    public function testClosedAdmissionRejectsNewCheckoutWithoutInsert(): void
    {
        EnvConfig::override('PET_MATERIAL_ADMISSION_CLOSED', true);
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return null;
            }
            if (strpos($sql, 'wx_payment_intents') !== false) {
                return [
                    'id' => 88,
                    'out_trade_no' => '20260810120000abcdef12',
                    'phone' => '13800138000',
                    'plan_type' => 'standard',
                    'owner_openid' => '',
                ];
            }
            return null;
        });

        try {
            (new PetMaterialDelivery($db))->createAwaitingPayment(
                '20260810120000abcdef12',
                'standard',
                '13800138000',
                $this->snapshot(),
                false
            );
            self::fail('closed admission must reject a new managed checkout');
        } catch (RuntimeException $error) {
            self::assertSame('pet material delivery admission is closed', $error->getMessage());
        } finally {
            EnvConfig::override('PET_MATERIAL_ADMISSION_CLOSED', false);
        }

        self::assertSame([], $db->inserts);
        self::assertSame(['begin', 'rollback'], $db->calls);
    }

    public function testClosedAdmissionStillReturnsExistingCheckoutAndStartsJobs(): void
    {
        EnvConfig::override('PET_MATERIAL_ADMISSION_CLOSED', true);
        try {
            $retryDb = new RecordingFakeDatabase([
                'id' => 701,
                'status' => PetMaterialDelivery::AWAITING_PAYMENT,
            ]);
            $retry = (new PetMaterialDelivery($retryDb))->createAwaitingPayment(
                '20260810120000abcdef12',
                'standard',
                '13800138000',
                $this->snapshot(),
                true
            );
            self::assertSame([
                'delivery_id' => 701,
                'created' => false,
                'status' => PetMaterialDelivery::AWAITING_PAYMENT,
            ], $retry);
            self::assertSame([], $retryDb->inserts);

            $confirmDb = new RecordingFakeDatabase([
                'id' => 701,
                'status' => PetMaterialDelivery::AWAITING_PAYMENT,
                'current_version' => 1,
            ]);
            $started = (new PetMaterialDelivery($confirmDb))->confirmVerifiedPaymentIfManaged('20260810120000abcdef12');
            self::assertSame('managed', $started['kind']);
            self::assertTrue($started['started']);
            self::assertSame(PetMaterialDelivery::GENERATING, $started['status']);
        } finally {
            EnvConfig::override('PET_MATERIAL_ADMISSION_CLOSED', false);
        }
    }

    public function testVerifiedPaymentStartsExactlyThreeFixedJobsOnce(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 701,
            'status' => PetMaterialDelivery::AWAITING_PAYMENT,
            'current_version' => 1,
        ]);

        $result = (new PetMaterialDelivery($db))->confirmVerifiedPaymentIfManaged('20260810120000abcdef12');

        self::assertSame([
            'kind' => 'managed',
            'delivery_id' => 701,
            'started' => true,
            'status' => PetMaterialDelivery::GENERATING,
        ], $result);
        self::assertSame('wx_pet_deliveries', $db->updates[0]['table']);
        self::assertSame(PetMaterialDelivery::GENERATING, $db->updates[0]['data']['status']);
        self::assertCount(3, $db->inserts);
        self::assertSame(PetMaterialDelivery::MATERIALS, array_map(static function (array $record): string {
            return (string) $record['data']['material'];
        }, $db->inserts));
        foreach ($db->inserts as $record) {
            self::assertSame('wx_pet_delivery_jobs', $record['table']);
            self::assertSame(PetMaterialDelivery::JOB_QUEUED, $record['data']['status']);
            self::assertSame(64, strlen((string) $record['data']['idempotency_key']));
        }
    }

    public function testVerifiedPaymentExplicitlyKeepsHistoricalOrderUnmanaged(): void
    {
        $db = new RecordingFakeDatabase(null);

        self::assertSame(
            ['kind' => 'unmanaged'],
            (new PetMaterialDelivery($db))->confirmVerifiedPaymentIfManaged(
                '20260810120000abcdef12'
            )
        );
        self::assertSame(['begin', 'commit'], $db->calls);
        self::assertSame([], $db->updates);
        self::assertSame([], $db->inserts);
    }

    public function testVerifiedPaymentExplicitlyStartsManagedDelivery(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 701,
            'status' => PetMaterialDelivery::AWAITING_PAYMENT,
            'current_version' => 1,
        ]);

        self::assertSame([
            'kind' => 'managed',
            'delivery_id' => 701,
            'started' => true,
            'status' => PetMaterialDelivery::GENERATING,
        ], (new PetMaterialDelivery($db))->confirmVerifiedPaymentIfManaged(
            '20260810120000abcdef12'
        ));
        self::assertCount(3, $db->inserts);
    }

    public function testVerifiedPaymentReplayKeepsManagedDeliveryWithoutWrites(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 701,
            'status' => PetMaterialDelivery::GENERATING,
            'current_version' => 1,
        ]);

        self::assertSame([
            'kind' => 'managed',
            'delivery_id' => 701,
            'started' => false,
            'status' => PetMaterialDelivery::GENERATING,
        ], (new PetMaterialDelivery($db))->confirmVerifiedPaymentIfManaged(
            '20260810120000abcdef12'
        ));
        self::assertSame(['begin', 'commit'], $db->calls);
        self::assertSame([], $db->updates);
        self::assertSame([], $db->inserts);
        self::assertStringContainsString('wx_pet_deliveries', $db->queries[0]['sql']);
        self::assertStringContainsString('FOR UPDATE', $db->queries[0]['sql']);
    }

    public function testVerifiedPaymentRejectsBlankOrderBeforeOpeningTransaction(): void
    {
        $db = new RecordingFakeDatabase();

        try {
            (new PetMaterialDelivery($db))->confirmVerifiedPaymentIfManaged('   ');
            self::fail('blank order number must fail');
        } catch (InvalidArgumentException $e) {
            self::assertSame('pet material delivery order number is required', $e->getMessage());
        }

        self::assertSame([], $db->calls);
        self::assertSame([], $db->queries);
        self::assertSame([], $db->updates);
        self::assertSame([], $db->inserts);
    }

    public function testRefundedDeliveryKeepsPaymentConfirmed(): void
    {
        $projection = (new PetMaterialDelivery(new RecordingFakeDatabase()))
            ->paymentStatusProjection(PetMaterialDelivery::REFUNDED);

        self::assertTrue($projection['success']);
        self::assertTrue($projection['payment_confirmed']);
        self::assertSame(PetMaterialDelivery::REFUNDED, $projection['status']);
        self::assertSame('付款已确认，退款已完成', $projection['msg']);
    }

    public function testPaymentReturnProjectionOnlyExposesManagedStatus(): void
    {
        $db = new RecordingFakeDatabase([
            'status' => PetMaterialDelivery::GENERATION_FAILED,
            'owner_openid' => 'openid-secret',
            'contact_phone' => '13800138000',
            'snapshot_json' => '{"photos":["private"]}',
            'payment_intent_id' => 88,
        ]);

        $projection = (new PetMaterialDelivery($db))->loadPaymentReturnProjection(
            '20260810120000abcdef12'
        );

        self::assertSame([
            'kind' => 'managed',
            'status' => PetMaterialDelivery::GENERATION_FAILED,
        ], $projection);
        self::assertCount(1, $db->queries);
        self::assertSame(
            'SELECT status, expires_at FROM wx_pet_deliveries WHERE out_trade_no = ? LIMIT 1',
            $db->queries[0]['sql']
        );
        self::assertSame(['20260810120000abcdef12'], $db->queries[0]['params']);
        foreach (['JOIN', 'wx_payment_intents', 'owner_openid', 'contact_phone', 'snapshot_json', 'payment_intent_id'] as $privateToken) {
            self::assertStringNotContainsString($privateToken, $db->queries[0]['sql']);
        }
        foreach (['owner_openid', 'contact_phone', 'snapshot_json', 'payment_intent_id'] as $privateField) {
            self::assertArrayNotHasKey($privateField, $projection);
        }
    }

    public function testPaymentPollTreatsDuePublicLinkAsExpiredBeforeWriteback(): void
    {
        foreach ([PetMaterialDelivery::PUBLIC, PetMaterialDelivery::CONTACT_HIDDEN] as $status) {
            $db = new RecordingFakeDatabase([
                'status' => $status,
                'expires_at' => date('Y-m-d H:i:s', time() - 60),
            ]);
            $poll = (new PetMaterialDelivery($db))->pollPaymentStatus('20260810120000abcdef12');
            self::assertTrue($poll['payment_confirmed']);
            self::assertSame(PetMaterialDelivery::EXPIRED, $poll['status']);
            self::assertSame('付款已确认，公开已到期，素材仍可在私有区查看', $poll['msg']);
            self::assertStringContainsString('expires_at', $db->queries[0]['sql']);
        }

        $live = (new PetMaterialDelivery(new RecordingFakeDatabase([
            'status' => PetMaterialDelivery::PUBLIC,
            'expires_at' => date('Y-m-d H:i:s', time() + 3600),
        ])))->pollPaymentStatus('20260810120000abcdef12');
        self::assertSame(PetMaterialDelivery::PUBLIC, $live['status']);
        self::assertTrue($live['payment_confirmed']);
        self::assertSame('付款已确认，寻宠素材正在公开', $live['msg']);
    }

    public function testPaymentReturnProjectionKeepsMissingOrInvalidDeliveryUnmanaged(): void
    {
        self::assertSame(
            ['kind' => 'unmanaged'],
            (new PetMaterialDelivery(new RecordingFakeDatabase(null)))
                ->loadPaymentReturnProjection('20260810120000abcdef12')
        );
        self::assertSame(
            ['kind' => 'unmanaged'],
            (new PetMaterialDelivery(new RecordingFakeDatabase(['status' => 'tampered'])))
                ->loadPaymentReturnProjection('20260810120000abcdef12')
        );
    }

    public function testRepeatedPaymentConfirmationDoesNotCreateDuplicateJobs(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 701,
            'status' => PetMaterialDelivery::GENERATING,
            'current_version' => 1,
        ]);

        $result = (new PetMaterialDelivery($db))->confirmVerifiedPaymentIfManaged('20260810120000abcdef12');

        self::assertSame([
            'kind' => 'managed',
            'delivery_id' => 701,
            'started' => false,
            'status' => PetMaterialDelivery::GENERATING,
        ], $result);
        self::assertSame(['begin', 'commit'], $db->calls);
        self::assertSame([], $db->updates);
        self::assertSame([], $db->inserts);
    }

    public function testCheckoutLocksPaymentIntentBeforeCheckingExistingDelivery(): void
    {
        $queries = [];
        $db = new RecordingFakeDatabase(function (string $sql) use (&$queries): ?array {
            $queries[] = $sql;
            if (strpos($sql, 'wx_payment_intents') !== false) {
                return [
                    'id' => 88,
                    'phone' => '13800138000',
                    'plan_type' => 'standard',
                    'owner_openid' => '',
                ];
            }
            return [
                'id' => 701,
                'status' => PetMaterialDelivery::AWAITING_PAYMENT,
            ];
        });

        $result = (new PetMaterialDelivery($db))->createAwaitingPayment(
            '20260810120000abcdef12',
            'standard',
            '13800138000',
            $this->snapshot(),
            false
        );

        self::assertFalse($result['created']);
        self::assertStringContainsString('wx_payment_intents', $queries[0]);
        self::assertStringContainsString('FOR UPDATE', $queries[0]);
        self::assertStringContainsString('wx_pet_deliveries', $queries[1]);
    }

    public function testConfirmedPaymentUsesCurrentVersionInEachJobKey(): void
    {
        $db = new RecordingFakeDatabase([
            'id' => 701,
            'status' => PetMaterialDelivery::AWAITING_PAYMENT,
            'current_version' => 2,
        ]);

        (new PetMaterialDelivery($db))->confirmVerifiedPaymentIfManaged('20260810120000abcdef12');

        self::assertCount(3, $db->inserts);
        foreach ($db->inserts as $record) {
            $material = (string) $record['data']['material'];
            self::assertSame(
                hash('sha256', '701:2:' . $material),
                $record['data']['idempotency_key']
            );
        }
    }

    public function testWorkspaceExpediteUsesOpaqueOwnerAndVersionLocator(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries WHERE id = ?') !== false) {
                return ['id' => 701, 'current_version' => 1, 'status' => PetMaterialDelivery::GENERATION_FAILED];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_escalations') !== false) {
                return null;
            }
            return null;
        });
        $delivery = new PetMaterialDelivery($db, null, null, null, null, 'public-action-secret');

        self::assertSame([
            'delivery_id' => 701,
            'version_number' => 1,
            'requested' => true,
            'status' => 'pending',
        ], $delivery->requestExpediteForOwner(701, 1, 'openid-owner'));
        self::assertSame('wx_pet_delivery_escalations', $db->inserts[0]['table']);
        self::assertSame('openid-owner', $db->inserts[0]['data']['requested_by_openid']);
        self::assertStringContainsString('owner_openid = ?', $db->queries[0]['sql']);
        self::assertStringContainsString('current_version = ?', $db->queries[0]['sql']);
        self::assertStringNotContainsString('out_trade_no', $db->queries[0]['sql']);
    }

    public function testUserRequestedExpediteIsRecoveredIntoTheGenerationQueue(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_escalations WHERE delivery_id') !== false) {
                return ['id' => 31];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries WHERE id') !== false) {
                return ['id' => 701];
            }
            return null;
        });

        self::assertSame(
            ['delivery_id' => 701, 'version_number' => 1, 'recovered' => true],
            (new PetMaterialDelivery($db))->recoverExpeditedDelivery(701, 1)
        );
        self::assertSame('wx_pet_delivery_jobs', $db->updates[0]['table']);
        self::assertSame(PetMaterialDelivery::JOB_QUEUED, $db->updates[0]['data']['status']);
        self::assertSame(0, $db->updates[0]['data']['attempt_count']);
        self::assertSame('wx_pet_deliveries', $db->updates[1]['table']);
        self::assertSame(PetMaterialDelivery::GENERATING, $db->updates[1]['data']['status']);
        self::assertSame('wx_pet_delivery_escalations', $db->updates[2]['table']);
        self::assertSame('processing', $db->updates[2]['data']['status']);
        self::assertNull($db->updates[2]['data']['requested_by_openid']);
        self::assertStringContainsString('requested_by_openid IS NOT NULL', $db->updates[2]['where']);
    }
    public function testRecoveredExpediteConsumesOwnerRequestOnce(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_delivery_escalations WHERE delivery_id') !== false) {
                return ['id' => 31];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries WHERE id') !== false) {
                return ['id' => 701];
            }
            return null;
        });

        (new PetMaterialDelivery($db))->recoverExpeditedDelivery(701, 1);

        self::assertSame('processing', $db->updates[2]['data']['status']);
        self::assertNull($db->updates[2]['data']['requested_by_openid']);
        self::assertStringContainsString('requested_by_openid IS NOT NULL', $db->updates[2]['where']);
    }

    public function testOwnerCanReactivateResolvedExpediteWithANewRequest(): void
    {
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries WHERE id = ?') !== false) {
                return ['id' => 701, 'current_version' => 1, 'status' => PetMaterialDelivery::GENERATION_FAILED];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_escalations') !== false) {
                return ['id' => 31, 'status' => 'resolved', 'requested_by_openid' => null];
            }
            return null;
        });

        self::assertSame([
            'delivery_id' => 701,
            'version_number' => 1,
            'requested' => true,
            'status' => 'pending',
        ], (new PetMaterialDelivery($db))->requestExpediteForOwner(701, 1, 'openid-owner'));
        self::assertSame('pending', $db->updates[0]['data']['status']);
        self::assertSame('openid-owner', $db->updates[0]['data']['requested_by_openid']);
        self::assertNull($db->updates[0]['data']['resolved_at']);
    }

    public function testExpiredPublicDeliveriesCloseEvenWhenNoReminderReachedTerminalState(): void
    {
        $db = new RecordingFakeDatabase();

        self::assertSame(1, (new PublicExpiryMaintenance($db))->expireDueDeliveries());
        self::assertSame(PetMaterialDelivery::EXPIRED, $db->updates[0]['data']['status']);
        self::assertNull($db->updates[0]['data']['public_id']);
        self::assertSame(0, $db->updates[0]['data']['public_contact_enabled']);
        self::assertStringContainsString('expires_at <= NOW()', $db->updates[0]['where']);
        self::assertStringNotContainsString('wx_pet_delivery_public_expiry_reminders', $db->updates[0]['where']);
    }

    /** @return array<string,mixed> */
    private function snapshot(): array
    {
        return [
            'species' => 'DOG',
            'pet_name' => '团团',
            'breed' => '金毛',
            'gender' => '公',
            'color' => '金色',
            'size' => '中型',
            'lost_date' => '2026-08-10',
            'lost_area' => '浦东新区',
            'lost_location' => '世纪公园北门',
            'photos' => ['https://img.weixunchong.com/pet.jpg'],
            'description' => '请帮忙留意。',
            'contact_name' => '王女士',
            'contact_phone' => '13800138000',
        ];
    }
}
