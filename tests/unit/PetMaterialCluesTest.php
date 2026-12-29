<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/PetMaterialClues/PetMaterialClues.php';

final class PetMaterialCluesTest extends TestCase
{
    public function testPublicSubmitStoresOwnerBoundClueWithoutJobTableWrites(): void
    {
        $publicId = str_repeat('a', 32);
        $visitor = str_repeat('b', 64);
        $db = new RecordingFakeDatabase(
            static function (string $sql) use ($publicId): ?array {
                if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                    return ['id' => 71];
                }
                if (strpos($sql, 'FROM wx_pet_delivery_clues') !== false) {
                    return ['n' => 1];
                }
                return null;
            }
        );
        $db->nextInsertId = 501;

        $result = (new PetMaterialClues($db))->submitFromPublic(
            $publicId,
            '刚才在小区门口看到一只像照片里的猫。',
            '13800138000',
            '2026-09-20',
            $visitor,
            '',
            true
        );

        self::assertSame(['kind' => 'accepted', 'message' => PetMaterialClues::VISITOR_MESSAGE, 'stored' => true], $result);
        self::assertSame(['begin', 'insert:wx_pet_delivery_clues', 'commit'], $db->calls);
        self::assertSame('wx_pet_delivery_clues', $db->inserts[0]['table']);
        self::assertSame(71, $db->inserts[0]['data']['delivery_id']);
        self::assertSame($publicId, $db->inserts[0]['data']['public_id']);
        self::assertSame('刚才在小区门口看到一只像照片里的猫。', $db->inserts[0]['data']['body']);
        self::assertSame('13800138000', $db->inserts[0]['data']['contact_phone']);
        self::assertSame('new', $db->inserts[0]['data']['status']);
        self::assertStringNotContainsString('openid', json_encode($db->inserts[0]['data']));
        foreach ($db->inserts as $insert) {
            self::assertNotContains($insert['table'], ['wx_pet_delivery_jobs', 'wx_voucher', 'wx_refund_requests']);
        }
    }

    public function testClosedPublicPageAndHourlyCapStillReturnTheSameSafeAck(): void
    {
        $publicId = str_repeat('a', 32);
        $visitor = str_repeat('b', 64);
        $closed = new RecordingFakeDatabase(null);
        $capped = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                    return ['id' => 71];
                }
                if (strpos($sql, 'COUNT(*) AS n') !== false) {
                    return ['n' => 3];
                }
                return null;
            }
        );

        $service = new PetMaterialClues($closed);
        $closedResult = $service->submitFromPublic($publicId, '看见了', '', '', $visitor, '', true);
        $cappedResult = (new PetMaterialClues($capped))->submitFromPublic($publicId, '看见了', '', '', $visitor, '', true);
        $honeypot = (new PetMaterialClues($capped))->submitFromPublic($publicId, '看见了', '', '', $visitor, 'bot', true);

        self::assertSame($closedResult['message'], $cappedResult['message']);
        self::assertSame($closedResult['message'], $honeypot['message']);
        self::assertFalse($closedResult['stored']);
        self::assertFalse($cappedResult['stored']);
        self::assertFalse($honeypot['stored']);
        self::assertSame([], $closed->inserts);
        self::assertSame([], $capped->inserts);
    }

    public function testOwnerListOmitsReportedCluesAndNoticeNeverContainsBody(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                    return ['id' => 71];
                }
                return null;
            },
            static function (): array {
                return [
                    [
                        'id' => 8,
                        'body' => '秘密正文不应进入通知',
                        'contact_phone' => '13800138000',
                        'seen_at' => '2026-09-20 00:00:00',
                        'status' => 'new',
                        'created_at' => '2026-09-20 11:00:00',
                    ],
                ];
            }
        );

        $result = (new PetMaterialClues($db))->listForOwner(71, 2, 'owner-a');

        self::assertSame('有人留下了寻宠线索，请在下方查看。', $result['notice']['message']);
        self::assertSame(1, $result['notice']['new_count']);
        self::assertStringNotContainsString('秘密正文不应进入通知', $result['notice']['message']);
        self::assertStringNotContainsString('13800138000', $result['notice']['message']);
        self::assertSame('秘密正文不应进入通知', $result['items'][0]['body']);
        self::assertSame('13800138000', $result['items'][0]['contact']);
        self::assertStringContainsString("status IN ('new','archived','useful')", $db->queries[1]['sql']);
        self::assertStringNotContainsString('reported', $db->queries[1]['sql']);
    }

    public function testOwnerReportHidesClueFromWorkspaceAndKeepsAdminMinimumRecord(): void
    {
        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_users') !== false) {
                    return ['openid' => 'owner-a', 'username' => '用户'];
                }
                if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                    return ['id' => 71];
                }
                if (strpos($sql, 'FROM wx_pet_delivery_clues') !== false) {
                    return ['id' => 8, 'status' => 'new'];
                }
                return null;
            }
        );

        $result = (new PetMaterialClues($db))->actForOwner(71, 2, 'owner-a', 8, 'report');

        self::assertSame('accepted', $result['kind']);
        self::assertSame('已举报，这条线索已从工作区隐藏。', $result['message']);
        self::assertSame('wx_pet_delivery_clues', $db->updates[0]['table']);
        self::assertSame('reported', $db->updates[0]['data']['status']);
        self::assertSame([8, 71], $db->updates[0]['params']);
    }

    public function testHttpAndViewsWirePublicClueIntoPrivateWorkspace(): void
    {
        $routes = (string) file_get_contents(APP_ROOT . '/config/routes/delivery.php');
        $accountRoutes = (string) file_get_contents(APP_ROOT . '/config/routes/account.php');
        $publicView = (string) file_get_contents(APP_ROOT . '/views/pages/delivery/public.php');
        $recovered = (string) file_get_contents(APP_ROOT . '/views/pages/delivery/recovered.php');
        $workspace = (string) file_get_contents(APP_ROOT . '/views/pages/account/materials.php');
        $controller = (string) file_get_contents(APP_ROOT . '/controllers/ManagedPublicController.php');
        $account = (string) file_get_contents(APP_ROOT . '/controllers/AccountController.php');
        $admin = (string) file_get_contents(APP_ROOT . '/admin/controllers/AdminManagedAfterSalesController.php');
        $adminView = (string) file_get_contents(APP_ROOT . '/admin/views/managed-aftersales/index.php');
        $module = (string) file_get_contents(APP_ROOT . '/core/modules/PetMaterialClues/PetMaterialClues.php');

        self::assertStringContainsString("post('/delivery/public/{publicId:[a-f0-9]{32}}/clue'", $routes);
        self::assertStringContainsString("post('/user/materials/clue'", $accountRoutes);
        self::assertStringContainsString('submitFromPublic', $controller);
        self::assertStringContainsString('clue_body', $publicView);
        self::assertStringContainsString('name="clue_seen" max="<?php echo View::e(date(\'Y-m-d\')); ?>"', $publicView);
        self::assertStringContainsString('clue_contact', $publicView);
        self::assertStringContainsString('company', $publicView);
        self::assertStringContainsString('hidden inert aria-hidden="true"', $publicView);
        self::assertStringContainsString('感谢您提供线索。', $publicView);
        self::assertStringNotContainsString('clue_body', $recovered);
        self::assertStringContainsString('data-material-clue-form', $workspace);
        self::assertStringContainsString('AccountPageProjection::enrichMaterialWorkspace', $account);
        self::assertStringContainsString("[\$this->petMaterialClues(), 'listForOwner']", $account);
        self::assertStringContainsString('listReportedForAdmin', $admin);
        self::assertStringContainsString('公开寻宠页收到的被举报线索', $adminView);
        $publicForm = (string) file_get_contents(__DIR__ . '/../../views/pages/delivery/public.php');
        self::assertStringContainsString('处理举报的管理员也能查看', $publicForm);
        self::assertStringNotContainsString('只发给主人', $publicForm);
        self::assertStringContainsString("AdminOpService::log('managed_clues_review'", $module);
        self::assertStringNotContainsString('wx_pet_delivery_jobs', $module);
        foreach (['out_trade_no', 'owner_openid'] as $private) {
            self::assertStringNotContainsString($private, $publicView);
            self::assertStringNotContainsString($private, $workspace);
        }
        self::assertStringNotContainsString('contact_phone', $workspace);
        self::assertStringNotContainsString('owner_openid', $workspace);
    }

    /* ---- mutation-gap coverage: public intake guard chain ---- */

    public function testPublicIdMustBeExactlyThirtyTwoLowerHex(): void
    {
        $publicId = str_repeat('a', 32);
        $visitor = str_repeat('b', 64);
        $rejected = [
            $publicId . 'z',
            'z' . $publicId,
            $publicId . 'f',
            substr($publicId, 0, 31),
            $publicId . $publicId,
            strtoupper($publicId),
            ' ' . $publicId,
        ];
        foreach ($rejected as $candidate) {
            $db = $this->openClueDb();
            $result = (new PetMaterialClues($db))->submitFromPublic(
                $candidate, '看见了', '', '', $visitor, '', true
            );
            self::assertFalse($result['stored'], $candidate);
            self::assertSame([], $db->calls, 'rejected public id must never open a transaction: ' . $candidate);
            self::assertSame([], $db->inserts);
        }

        $db = $this->openClueDb();
        $result = (new PetMaterialClues($db))->submitFromPublic(
            $publicId, '看见了', '', '', $visitor, '', true
        );
        self::assertTrue($result['stored']);
        self::assertSame(
            ['kind' => 'accepted', 'message' => PetMaterialClues::VISITOR_MESSAGE, 'stored' => true],
            $result
        );
    }

    public function testHoneypotChallengeAndBodyGuardsHoldAtBoundaries(): void
    {
        $publicId = str_repeat('a', 32);
        $visitor = str_repeat('b', 64);

        $db = $this->openClueDb();
        $result = (new PetMaterialClues($db))->submitFromPublic(
            $publicId, '看见了', '', '', $visitor, '   ', true
        );
        self::assertTrue($result['stored'], 'blank-after-trim honeypot must pass');

        foreach (['x', 'bot'] as $honeypot) {
            $db = $this->openClueDb();
            $result = (new PetMaterialClues($db))->submitFromPublic(
                $publicId, '看见了', '', '', $visitor, $honeypot, true
            );
            self::assertFalse($result['stored']);
            self::assertSame([], $db->inserts);
        }

        $db = $this->openClueDb();
        $result = (new PetMaterialClues($db))->submitFromPublic(
            $publicId, '看见了', '', '', $visitor, '', false
        );
        self::assertFalse($result['stored']);
        self::assertSame([], $db->calls, 'failed challenge must not open a transaction');

        $db = $this->openClueDb();
        $result = (new PetMaterialClues($db))->submitFromPublic(
            $publicId, '看', '', '', $visitor, '', true
        );
        self::assertFalse($result['stored'], 'single-char body must be rejected');

        $db = $this->openClueDb();
        $result = (new PetMaterialClues($db))->submitFromPublic(
            $publicId, '看看', '', '', $visitor, '', true
        );
        self::assertTrue($result['stored'], 'two-char body must be accepted');
        self::assertSame('看看', $db->inserts[0]['data']['body']);

        $db = $this->openClueDb();
        $result = (new PetMaterialClues($db))->submitFromPublic(
            $publicId, str_repeat('看', 501), '', '', $visitor, '', true
        );
        self::assertTrue($result['stored']);
        self::assertSame(str_repeat('看', 500), $db->inserts[0]['data']['body']);
    }

    public function testVisitorHashIsNormalizedThenStrictlyChecked(): void
    {
        $publicId = str_repeat('a', 32);
        $visitor = str_repeat('b', 64);

        $db = $this->openClueDb();
        $result = (new PetMaterialClues($db))->submitFromPublic(
            $publicId, '看见了', '', '', '  ' . strtoupper($visitor) . ' ', '', true
        );
        self::assertTrue($result['stored'], 'padded uppercase visitor hash must normalize and pass');
        self::assertSame($visitor, $db->inserts[0]['data']['visitor_hash']);

        foreach ([str_repeat('b', 63), $visitor . 'c', str_repeat('g', 64), ''] as $bad) {
            $db = $this->openClueDb();
            $result = (new PetMaterialClues($db))->submitFromPublic(
                $publicId, '看见了', '', '', $bad, '', true
            );
            self::assertFalse($result['stored'], $bad);
            self::assertSame([], $db->inserts);
        }
    }

    public function testContactPhoneFallsBackToNullAndSeenAtNormalizes(): void
    {
        $publicId = str_repeat('a', 32);
        $visitor = str_repeat('b', 64);

        $db = $this->openClueDb();
        $result = (new PetMaterialClues($db))->submitFromPublic(
            $publicId, '看见了', 'not-a-phone', '', $visitor, '', true
        );
        self::assertTrue($result['stored']);
        self::assertNull($db->inserts[0]['data']['contact_phone']);

        $db = $this->openClueDb();
        $result = (new PetMaterialClues($db))->submitFromPublic(
            $publicId, '看见了', '138001380001', '', $visitor, '', true
        );
        self::assertTrue($result['stored']);
        self::assertSame('13800138000', $db->inserts[0]['data']['contact_phone']);

        $seenAt = [
            '2026-09-20' => '2026-09-20 00:00:00',
            '2026-09-20T10:30' => '2026-09-20 10:30:00',
            '2026-09-20 10:30:45' => '2026-09-20 10:30:45',
            ' 2026-09-21 ' => '2026-09-21 00:00:00',
            'x2026-09-20' => null,
            'garbage' => null,
            '09/20/2026' => null,
            '2026-02-30' => null,
        ];
        $today = date('Y-m-d');
        $seenAt[$today] = $today . ' 00:00:00';
        $seenAt[date('Y-m-d', strtotime('+2 days'))] = null;
        $seenAt[date('Y-m-d H:i:s', strtotime('+2 hours'))] = null;
        foreach ($seenAt as $input => $expected) {
            $db = $this->openClueDb();
            $result = (new PetMaterialClues($db))->submitFromPublic(
                $publicId, '看见了', '', $input, $visitor, '', true
            );
            self::assertTrue($result['stored'], (string) $input);
            self::assertSame($expected, $db->inserts[0]['data']['seen_at'], (string) $input);
        }
    }

    public function testDeliveryLookupAndHourlyCapGuardTheInsert(): void
    {
        $publicId = str_repeat('a', 32);
        $visitor = str_repeat('b', 64);

        foreach ([null, [], ['owner_openid' => 'x'], ['id' => 0], ['id' => 'x7'], ['id' => null]] as $delivery) {
            $db = new RecordingFakeDatabase(static function (string $sql) use ($delivery): ?array {
                if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                    return $delivery;
                }
                return null;
            });
            $result = (new PetMaterialClues($db))->submitFromPublic(
                $publicId, '看见了', '', '', $visitor, '', true
            );
            self::assertFalse($result['stored']);
            self::assertSame([], $db->inserts);
            self::assertContains('rollback', $db->calls);
        }

        $db = $this->openClueDb(3);
        $result = (new PetMaterialClues($db))->submitFromPublic(
            $publicId, '看见了', '', '', $visitor, '', true
        );
        self::assertFalse($result['stored'], 'third-per-hour boundary must reject');
        self::assertSame([], $db->inserts);
        self::assertContains('rollback', $db->calls);
        self::assertSame([$publicId, $visitor], $db->queries[1]['params']);

        $nonNumericHourly = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71];
            }
            if (strpos($sql, 'COUNT(*) AS n') !== false) {
                return ['n' => 'x'];
            }
            return null;
        });
        $result = (new PetMaterialClues($nonNumericHourly))->submitFromPublic(
            $publicId, '看见了', '', '', $visitor, '', true
        );
        self::assertTrue($result['stored'], 'non-numeric hourly count must not trip the cap');
        self::assertCount(1, $nonNumericHourly->inserts);

        $db = $this->openClueDb(2);
        $result = (new PetMaterialClues($db))->submitFromPublic(
            $publicId, '看见了', '', '', $visitor, '', true
        );
        self::assertTrue($result['stored']);
        self::assertSame(71, $db->inserts[0]['data']['delivery_id']);
        self::assertStringStartsWith(
            'SELECT COUNT(*) AS n FROM wx_pet_delivery_clues',
            $db->queries[1]['sql']
        );
        $deliveryQuery = $db->queries[0];
        self::assertStringStartsWith('SELECT id FROM wx_pet_deliveries', $deliveryQuery['sql']);
        self::assertStringContainsString("status IN ('public', 'contact_hidden')", $deliveryQuery['sql']);
        self::assertStringContainsString('expires_at IS NULL OR expires_at > NOW()', $deliveryQuery['sql']);
        self::assertStringContainsString('FOR UPDATE', $deliveryQuery['sql']);
        self::assertSame([$publicId], $deliveryQuery['params']);

        $db = new class extends RecordingFakeDatabase {
            public function insert($table, $data)
            {
                parent::insert($table, $data);
                return 0;
            }
        };
        $db->setRowProvider(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71];
            }
            if (strpos($sql, 'COUNT(*) AS n') !== false) {
                return ['n' => 0];
            }
            return null;
        });
        $result = (new PetMaterialClues($db))->submitFromPublic(
            $publicId, '看见了', '', '', $visitor, '', true
        );
        self::assertFalse($result['stored'], 'failed insert must stay a safe ack');
        self::assertContains('rollback', $db->calls);
        self::assertNotContains('commit', $db->calls);
    }

    /* ---- mutation-gap coverage: owner workspace + actions ---- */

    public function testOwnerListNoticeOnlyForNewCluesAndSkipsBadRows(): void
    {
        $guardDb = new RecordingFakeDatabase(null);
        $service = new PetMaterialClues($guardDb);
        self::assertSame(
            ['kind' => 'workspace', 'notice' => null, 'items' => []],
            $service->listForOwner(0, 2, 'owner-a')
        );
        self::assertSame(
            ['kind' => 'workspace', 'notice' => null, 'items' => []],
            $service->listForOwner(71, 0, 'owner-a')
        );
        self::assertSame(
            ['kind' => 'workspace', 'notice' => null, 'items' => []],
            $service->listForOwner(71, 2, ' ')
        );
        self::assertSame([], $guardDb->queries, 'invalid arguments must not reach the database');

        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                    return ['id' => 71];
                }
                return null;
            },
            static function (): array {
                return [
                    ['status' => 'archived', 'body' => 'no-id-row'],
                    ['id' => 'x9', 'status' => 'new', 'body' => 'bad-id-row'],
                    [
                        'id' => '9', 'body' => '归档线索', 'contact_phone' => ' 13800138000 ',
                        'seen_at' => ' 2026-09-20 00:00:00 ', 'status' => 'archived',
                        'created_at' => '2026-09-20 11:00:00',
                    ],
                ];
            }
        );
        $result = (new PetMaterialClues($db))->listForOwner(71, 2, ' owner-a ');

        self::assertNull($result['notice'], 'archived-only workspace must not raise the new-clue notice');
        self::assertCount(1, $result['items']);
        self::assertSame(9, $result['items'][0]['id']);
        self::assertSame('13800138000', $result['items'][0]['contact']);
        self::assertSame('2026-09-20 00:00:00', $result['items'][0]['seen_at']);
        self::assertSame('已归档', $result['items'][0]['status_label']);

        $deliveryQuery = $db->queries[0];
        self::assertStringNotContainsString('FOR UPDATE', $deliveryQuery['sql']);
        self::assertSame([71, 'owner-a', 2], $deliveryQuery['params']);
        self::assertStringStartsWith(
            'SELECT id, body, contact_phone, seen_at, status, created_at FROM wx_pet_delivery_clues',
            $db->queries[1]['sql']
        );
        self::assertSame([71], $db->queries[1]['params']);

        $db = new RecordingFakeDatabase(
            static function (string $sql): ?array {
                if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                    return ['id' => 71];
                }
                return null;
            },
            static function (): array {
                return [
                    [
                        'id' => '9', 'status' => 'useful', 'body' => '有用线索',
                        'contact_phone' => '', 'seen_at' => '', 'created_at' => '2026-09-20 11:00:00',
                    ],
                    [
                        'id' => '10', 'status' => 'new', 'body' => '新线索内容',
                        'contact_phone' => '', 'seen_at' => '', 'created_at' => '2026-09-20 12:00:00',
                    ],
                ];
            }
        );
        $result = (new PetMaterialClues($db))->listForOwner(71, 2, 'owner-a');
        self::assertSame('workspace', $result['kind']);
        self::assertSame(
            [
                'label' => '新线索',
                'message' => '有人留下了寻宠线索，请在下方查看。',
                'new_count' => 1,
            ],
            $result['notice']
        );
        self::assertSame('有用', $result['items'][0]['status_label']);
        self::assertSame('新线索', $result['items'][1]['status_label']);
        self::assertSame('2026-09-20 11:00:00', $result['items'][0]['created_at']);
    }

    public function testOwnerListStringifiesNonStringRowFields(): void
    {
        $cases = [
            'status int' => ['status', '0', ['id' => '9', 'status' => 0, 'body' => 'b', 'contact_phone' => '', 'seen_at' => '', 'created_at' => '']],
            'contact int' => ['contact', '123', ['id' => '9', 'status' => 'new', 'body' => 'b', 'contact_phone' => 123, 'seen_at' => '', 'created_at' => '']],
            'body int' => ['body', '123', ['id' => '9', 'status' => 'new', 'body' => 123, 'contact_phone' => '', 'seen_at' => '', 'created_at' => '']],
            'seen_at int' => ['seen_at', '123', ['id' => '9', 'status' => 'new', 'body' => 'b', 'contact_phone' => '', 'seen_at' => 123, 'created_at' => '']],
            'created_at int' => ['created_at', '123', ['id' => '9', 'status' => 'new', 'body' => 'b', 'contact_phone' => '', 'seen_at' => '', 'created_at' => 123]],
        ];
        foreach ($cases as $label => [$field, $expected, $row]) {
            $db = new RecordingFakeDatabase(
                static function (string $sql): ?array {
                    if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                        return ['id' => 71];
                    }
                    return null;
                },
                static function () use ($row): array {
                    return [$row];
                }
            );
            $result = (new PetMaterialClues($db))->listForOwner(71, 2, 'owner-a');
            self::assertCount(1, $result['items'], $label);
            self::assertSame($expected, $result['items'][0][$field], $label);
        }
    }

    public function testActForOwnerGuardsArgumentsLocksAndTransitions(): void
    {
        $guardDb = new RecordingFakeDatabase();
        $service = new PetMaterialClues($guardDb);
        self::assertSame('invalid', $service->actForOwner(71, 2, 'owner-a', 0, 'report')['kind']);
        self::assertSame('invalid', $service->actForOwner(71, 2, 'owner-a', -1, 'report')['kind']);
        self::assertSame('invalid', $service->actForOwner(71, 2, 'owner-a', 8, 'bogus')['kind']);
        self::assertSame('unavailable', $service->actForOwner(0, 2, 'owner-a', 8, 'report')['kind']);
        self::assertSame('unavailable', $service->actForOwner(71, 2, ' ', 8, 'report')['kind']);
        foreach ($guardDb->queries as $query) {
            self::assertStringNotContainsString('wx_pet_deliveries', (string) $query['sql']);
            self::assertStringNotContainsString('wx_pet_delivery_clues', (string) $query['sql']);
        }

        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_clues') !== false) {
                return ['id' => 8, 'status' => 'new'];
            }
            return null;
        });
        $result = (new PetMaterialClues($db))->actForOwner(71, 2, 'owner-a', 8, 'report');
        self::assertSame('unavailable', $result['kind'], 'missing account row must abort');
        $accountQuery = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'FROM wx_users') !== false) {
                $accountQuery = $query;
            }
        }
        self::assertNotNull($accountQuery, 'owner action must lock the account row');
        self::assertSame(['owner-a'], $accountQuery['params']);
        self::assertSame([], $db->updates);

        $db = $this->ownerActionDb('reported');
        $result = (new PetMaterialClues($db))->actForOwner(71, 2, 'owner-a', 8, 'report');
        self::assertSame('unavailable', $result['kind'], 'already-reported clue must reject');
        self::assertSame([], $db->updates);
        self::assertContains('rollback', $db->calls);

        $db = $this->ownerActionDb('new');
        $result = (new PetMaterialClues($db))->actForOwner(71, 2, 'owner-a', 8, 'archive');
        self::assertSame('accepted', $result['kind']);
        self::assertSame('已归档。', $result['message']);
        self::assertSame(['begin', 'update:wx_pet_delivery_clues', 'commit'], $db->calls);
        self::assertSame('archived', $db->updates[0]['data']['status']);
        self::assertSame(
            "id = ? AND delivery_id = ? AND status IN ('new','archived','useful')",
            $db->updates[0]['where']
        );
        self::assertSame([8, 71], $db->updates[0]['params']);
        $deliveryQuery = null;
        foreach ($db->queries as $query) {
            if (strpos($query['sql'], 'FROM wx_pet_deliveries') !== false) {
                $deliveryQuery = $query;
            }
        }
        self::assertNotNull($deliveryQuery);
        self::assertStringContainsString('FOR UPDATE', $deliveryQuery['sql']);
        self::assertSame([71, 'owner-a', 2], $deliveryQuery['params']);

        $db = $this->ownerActionDb('archived');
        $result = (new PetMaterialClues($db))->actForOwner(71, 2, 'owner-a', 8, 'useful');
        self::assertSame('accepted', $result['kind']);
        self::assertSame('已标记为有用。', $result['message']);
        self::assertSame('useful', $db->updates[0]['data']['status']);
    }

    public function testReportedListAndAnonymizationSkipUnusableRows(): void
    {
        $db = new RecordingFakeDatabase(null, static function (): array {
            return [
                ['delivery_id' => 71, 'body' => 'no-id'],
                ['id' => 'x5', 'delivery_id' => 71, 'body' => 'bad-id'],
                ['id' => '5', 'delivery_id' => '71', 'body' => '举报内容', 'contact_phone' => ' 13800138000 ', 'created_at' => 't'],
            ];
        });
        $items = (new PetMaterialClues($db))->listReportedForAdmin()['items'];
        self::assertCount(1, $items);
        self::assertSame(5, $items[0]['id']);
        self::assertSame(71, $items[0]['delivery_id']);
        self::assertSame('13800138000', $items[0]['contact']);

        $db = new RecordingFakeDatabase(null, static function (): array {
            return [
                ['delivery_id' => 71],
                ['id' => 'x7'],
                ['id' => '7'],
            ];
        });
        $changed = (new PetMaterialClues($db))->anonymizeFinderContactsAfterRecovery();
        self::assertSame(1, $changed);
        self::assertCount(1, $db->updates);
        self::assertSame('wx_pet_delivery_clues', $db->updates[0]['table']);
        self::assertNull($db->updates[0]['data']['contact_phone']);
        self::assertSame('id = ?', $db->updates[0]['where']);
        self::assertSame([7], $db->updates[0]['params']);
    }

    /* ---- mutation-gap coverage round 2: unusable ledger facts ---- */

    public function testSubmitRollsBackWhenDeliveryRowHasNoUsableId(): void
    {
        $publicId = str_repeat('a', 32);
        $visitor = str_repeat('b', 64);
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => null];
            }
            if (strpos($sql, 'COUNT(*) AS n') !== false) {
                return ['n' => 0];
            }
            return null;
        });
        $result = (new PetMaterialClues($db))->submitFromPublic($publicId, '看见了', '', '', $visitor, '', true);
        self::assertFalse($result['stored']);
        self::assertSame([], $db->inserts);
    }

    public function testSubmitTreatsNonNumericHourlyCountAsZeroButNonNumericInsertIdAsFailure(): void
    {
        $publicId = str_repeat('a', 32);
        $visitor = str_repeat('b', 64);
        $db = new RecordingFakeDatabase(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71];
            }
            if (strpos($sql, 'COUNT(*) AS n') !== false) {
                return ['n' => 'x'];
            }
            return null;
        });
        $result = (new PetMaterialClues($db))->submitFromPublic($publicId, '看见了', '', '', $visitor, '', true);
        self::assertTrue($result['stored'], 'a malformed COUNT(*) must not silently consume the hourly budget');

        $db = new class(static function (string $sql): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71];
            }
            if (strpos($sql, 'COUNT(*) AS n') !== false) {
                return ['n' => 0];
            }
            return null;
        }) extends RecordingFakeDatabase {
            public function insert($table, $data)
            {
                parent::insert($table, $data);
                return 'x';
            }
        };
        $result = (new PetMaterialClues($db))->submitFromPublic($publicId, '看见了', '', '', $visitor, '', true);
        self::assertFalse($result['stored']);
        self::assertContains('rollback', $db->calls);
        self::assertNotContains('commit', $db->calls);
    }

    private function openClueDb(int $hourly = 0): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) use ($hourly): ?array {
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => '71'];
            }
            if (strpos($sql, 'COUNT(*) AS n') !== false) {
                return ['n' => $hourly];
            }
            return null;
        });
    }

    private function ownerActionDb(string $clueStatus): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) use ($clueStatus): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['openid' => 'owner-a', 'username' => '用户'];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                return ['id' => 71];
            }
            if (strpos($sql, 'FROM wx_pet_delivery_clues') !== false) {
                return ['id' => 8, 'status' => $clueStatus];
            }
            return null;
        });
    }
}
