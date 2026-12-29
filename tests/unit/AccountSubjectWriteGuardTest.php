<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/AccountSubject/AccountSubjectWriteGuard.php';

final class AccountSubjectWriteGuardTest extends TestCase
{
    public function testActiveAccountIsLockedInsideTransaction(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function getRow($sql, $params = [])
            {
                $this->calls[] = 'select:' . (string) $sql;
                return ['openid' => (string) ($params[0] ?? ''), 'username' => 'active'];
            }
        };
        $db->beginTransaction();

        $account = (new AccountSubjectWriteGuard($db))->lockActiveAccount('account-openid');

        self::assertSame('account-openid', $account['openid']);
        self::assertStringContainsString('FROM wx_users', $db->calls[1]);
        self::assertStringContainsString('FOR UPDATE', $db->calls[1]);
    }

    public function testActiveAccountGuardRequiresTransaction(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('requires an active transaction');

        (new AccountSubjectWriteGuard(new RecordingFakeDatabase()))->lockActiveAccount('account-openid');
    }

    /** @dataProvider unavailableAccountProvider */
    public function testMissingOrDeletedAccountIsRejected(?array $account): void
    {
        $db = new RecordingFakeDatabase($account);
        $db->beginTransaction();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('account subject is unavailable');

        (new AccountSubjectWriteGuard($db))->lockActiveAccount('account-openid');
    }

    /** @return array<string,array{0:array<string,string>|null}> */
    public static function unavailableAccountProvider(): array
    {
        return [
            'missing' => [null],
            'deleted' => [['openid' => 'account-openid', 'username' => '已注销']],
        ];
    }

    public function testCallbackRejectsDurableOwnerThatAppearsAfterSnapshot(): void
    {
        $db = new class extends RecordingFakeDatabase {
            private int $intentReads = 0;

            public function getRow($sql, $params = [])
            {
                $this->calls[] = 'select:' . (string) $sql;
                if (strpos((string) $sql, 'FROM wx_payment_intents') !== false) {
                    $this->intentReads++;
                    return $this->intentReads === 1
                        ? ['owner_openid' => '', 'draft_id' => null]
                        : ['phone' => '13900139000', 'owner_openid' => 'late-owner', 'draft_id' => null];
                }
                return null;
            }
        };
        $db->beginTransaction();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('payment intent subject changed during callback');

        (new AccountSubjectWriteGuard($db))->lockVoucherCreationSubject(
            '',
            '13900139000',
            'LATE_OWNER_INTENT'
        );
    }

    public function testCallbackRejectsDurableDraftThatAppearsAfterSnapshot(): void
    {
        $db = new class extends RecordingFakeDatabase {
            private int $intentReads = 0;

            public function getRow($sql, $params = [])
            {
                $this->calls[] = 'select:' . (string) $sql;
                if (strpos((string) $sql, 'FROM wx_users') !== false) {
                    return ['openid' => 'stable-owner', 'username' => 'active'];
                }
                if (strpos((string) $sql, 'FROM wx_payment_intents') !== false) {
                    $this->intentReads++;
                    return $this->intentReads === 1
                        ? ['owner_openid' => 'stable-owner', 'draft_id' => null]
                        : ['phone' => '13900139000', 'owner_openid' => 'stable-owner', 'draft_id' => 91];
                }
                return null;
            }
        };
        $db->beginTransaction();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('payment intent subject changed during callback');

        (new AccountSubjectWriteGuard($db))->lockVoucherCreationSubject(
            '',
            '13900139000',
            'LATE_DRAFT_INTENT'
        );
    }

    public function testRejectsOpenidExceedingDatabaseLimit(): void
    {
        $db = new RecordingFakeDatabase();
        $db->beginTransaction();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('account subject is unavailable');

        $longOpenid = str_repeat('a', 65);
        (new AccountSubjectWriteGuard($db))->lockActiveAccount($longOpenid);
    }

    public function testRejectsCallbackOpenidExceedingDatabaseLimit(): void
    {
        $db = new RecordingFakeDatabase();
        $db->beginTransaction();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('callback openid exceeds database limit');

        $longOpenid = str_repeat('a', 65);
        (new AccountSubjectWriteGuard($db))->lockVoucherCreationSubject(
            $longOpenid,
            '13900139000',
            ''
        );
    }

    public function testRejectsNegativeDraftIdInCallback(): void
    {
        $db = new RecordingFakeDatabase();
        $db->beginTransaction();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('draft_id cannot be negative');

        (new AccountSubjectWriteGuard($db))->lockVoucherCreationSubject(
            'test-openid',
            '13900139000',
            '',
            -1
        );
    }

    public function testRejectsWhitespaceOnlyOpenid(): void
    {
        $db = new RecordingFakeDatabase();
        $db->beginTransaction();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('account subject is unavailable');

        (new AccountSubjectWriteGuard($db))->lockActiveAccount('   ');
    }

    public function testRejectsOpenidWithNullBytes(): void
    {
        $db = new RecordingFakeDatabase();
        $db->beginTransaction();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('account subject is unavailable');

        $openidWithNull = "test\x00openid";
        (new AccountSubjectWriteGuard($db))->lockActiveAccount($openidWithNull);
    }

    public function testAcceptsMaximumValidOpenidLength(): void
    {
        $maxOpenid = str_repeat('a', 64);
        $db = new RecordingFakeDatabase(['openid' => $maxOpenid, 'username' => 'active']);
        $db->beginTransaction();

        $account = (new AccountSubjectWriteGuard($db))->lockActiveAccount($maxOpenid);

        self::assertSame($maxOpenid, $account['openid']);
    }

    public function testHandlesVeryLongOutTradeNo(): void
    {
        $db = new RecordingFakeDatabase();
        $db->beginTransaction();

        $veryLongTradeNo = str_repeat('x', 1000);
        $result = (new AccountSubjectWriteGuard($db))->lockVoucherCreationSubject(
            'test-openid',
            '13900139000',
            $veryLongTradeNo
        );

        self::assertSame('test-openid', $result['openid']);
    }

    public function testHandlesVeryLongPhone(): void
    {
        $db = new RecordingFakeDatabase();
        $db->beginTransaction();

        $veryLongPhone = str_repeat('1', 1000);
        $result = (new AccountSubjectWriteGuard($db))->lockVoucherCreationSubject(
            'test-openid',
            $veryLongPhone,
            ''
        );

        self::assertSame($veryLongPhone, $result['phone']);
    }

    public function testRejectsDraftIdWithoutOwner(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function getRow($sql, $params = [])
            {
                $this->calls[] = 'select:' . (string) $sql;
                if (strpos((string) $sql, 'FROM wx_payment_intents') !== false) {
                    return ['owner_openid' => '', 'draft_id' => 123];
                }
                return null;
            }
        };
        $db->beginTransaction();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('payment intent draft has no durable owner');

        (new AccountSubjectWriteGuard($db))->lockVoucherCreationSubject(
            'test-openid',
            '13900139000',
            'TEST_TRADE_NO'
        );
    }

    public function testRejectsIntentOwnerExceedingDatabaseLimit(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function getRow($sql, $params = [])
            {
                $this->calls[] = 'select:' . (string) $sql;
                if (strpos((string) $sql, 'FROM wx_payment_intents') !== false) {
                    return ['owner_openid' => str_repeat('a', 65), 'draft_id' => null];
                }
                return null;
            }
        };
        $db->beginTransaction();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('payment intent owner exceeds database limit');

        (new AccountSubjectWriteGuard($db))->lockVoucherCreationSubject(
            'test-openid',
            '13900139000',
            'TEST_TRADE_NO'
        );
    }

    public function testRejectsDraftOwnerExceedingDatabaseLimit(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function getRow($sql, $params = [])
            {
                $this->calls[] = 'select:' . (string) $sql;
                if (strpos((string) $sql, 'FROM wx_drafts') !== false) {
                    return ['status' => 'active', 'user_openid' => str_repeat('a', 65)];
                }
                return null;
            }
        };
        $db->beginTransaction();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('payment draft owner exceeds database limit');

        (new AccountSubjectWriteGuard($db))->lockVoucherCreationSubject(
            'test-openid',
            '13900139000',
            '',
            123
        );
    }

    public function testRejectsLockedIntentOwnerExceedingDatabaseLimit(): void
    {
        $db = new class extends RecordingFakeDatabase {
            private int $intentReads = 0;

            public function getRow($sql, $params = [])
            {
                $this->calls[] = 'select:' . (string) $sql;
                if (strpos((string) $sql, 'FROM wx_payment_intents') !== false) {
                    $this->intentReads++;
                    return $this->intentReads === 1
                        ? ['owner_openid' => str_repeat('a', 65), 'draft_id' => null]
                        : ['phone' => '13900139000', 'owner_openid' => str_repeat('a', 65), 'draft_id' => null];
                }
                return null;
            }
        };
        $db->beginTransaction();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('payment intent owner exceeds database limit');

        (new AccountSubjectWriteGuard($db))->lockVoucherCreationSubject(
            'test-openid',
            '13900139000',
            'TEST_TRADE_NO'
        );
    }

    public function testInvalidOpenidIsRejectedBeforeTouchingDatabase(): void
    {
        $db = new RecordingFakeDatabase(['openid' => 'x', 'username' => 'active']);
        $db->beginTransaction();

        try {
            (new AccountSubjectWriteGuard($db))->lockActiveAccount('');
            self::fail('empty openid must throw');
        } catch (RuntimeException $e) {
            self::assertSame('account subject is unavailable', $e->getMessage());
        }
        self::assertSame([], $db->queries, '非法 openid 必须在读库前被拒绝');
    }

    public function testAcceptsDraftOwnerAtMaximumDatabaseLength(): void
    {
        $owner64 = str_repeat('o', 64);
        $db = new class extends RecordingFakeDatabase {
            public function getRow($sql, $params = [])
            {
                $owner64 = str_repeat('o', 64);
                if (strpos((string) $sql, 'FROM wx_drafts') !== false) {
                    return ['id' => 7, 'status' => 'active', 'user_openid' => $owner64];
                }
                if (strpos((string) $sql, 'FROM wx_users') !== false) {
                    return ['openid' => $owner64, 'username' => 'active'];
                }
                return null;
            }
        };
        $db->beginTransaction();

        $result = (new AccountSubjectWriteGuard($db))->lockVoucherCreationSubject(
            'test-openid',
            '13900139000',
            '',
            7
        );

        self::assertSame($owner64, $result['openid'], '64 字符 draft owner 恰在库限内，必须被接受');
        self::assertSame(7, $result['draft_id']);
    }

    public function testDraftOwnerDriftBetweenSnapshotAndLockIsRejected(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function getRow($sql, $params = [])
            {
                $sqlStr = (string) $sql;
                if (strpos($sqlStr, 'FROM wx_drafts') !== false) {
                    if (strpos($sqlStr, 'FOR UPDATE') !== false) {
                        return ['id' => 7, 'status' => 'active', 'user_openid' => 'owner-swapped'];
                    }
                    return ['status' => 'active', 'user_openid' => 'owner-original'];
                }
                if (strpos($sqlStr, 'FROM wx_users') !== false) {
                    return ['openid' => 'owner-original', 'username' => 'active'];
                }
                return null;
            }
        };
        $db->beginTransaction();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('payment draft owner changed during callback');

        (new AccountSubjectWriteGuard($db))->lockVoucherCreationSubject(
            'test-openid',
            '13900139000',
            '',
            7
        );
    }

    public function testDraftOwnerIsTrimmedBeforeMatchingSnapshot(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function getRow($sql, $params = [])
            {
                $sqlStr = (string) $sql;
                if (strpos($sqlStr, 'FROM wx_drafts') !== false) {
                    if (strpos($sqlStr, 'FOR UPDATE') !== false) {
                        return ['id' => 7, 'status' => 'active', 'user_openid' => '  owner-a  '];
                    }
                    return ['status' => 'active', 'user_openid' => 'owner-a'];
                }
                if (strpos($sqlStr, 'FROM wx_users') !== false) {
                    return ['openid' => 'owner-a', 'username' => 'active'];
                }
                return null;
            }
        };
        $db->beginTransaction();

        $result = (new AccountSubjectWriteGuard($db))->lockVoucherCreationSubject(
            'test-openid',
            '13900139000',
            '',
            7
        );

        self::assertSame('owner-a', $result['openid'], 'draft owner 首尾空白须归一化后再比对');
        self::assertSame(7, $result['draft_id']);
    }

    public function testDeletedDraftReleasesLockAndSuppressesIdentity(): void
    {
        $db = new class extends RecordingFakeDatabase {
            public function getRow($sql, $params = [])
            {
                $sqlStr = (string) $sql;
                if (strpos($sqlStr, 'FROM wx_drafts') !== false) {
                    if (strpos($sqlStr, 'FOR UPDATE') !== false) {
                        return ['id' => 7, 'status' => 'deleted', 'user_openid' => 'owner-a'];
                    }
                    return ['status' => 'deleted', 'user_openid' => 'owner-a'];
                }
                if (strpos($sqlStr, 'FROM wx_users') !== false) {
                    return ['openid' => 'owner-a', 'username' => 'active'];
                }
                return null;
            }
        };
        $db->beginTransaction();

        $result = (new AccountSubjectWriteGuard($db))->lockVoucherCreationSubject(
            'test-openid',
            '13900139000',
            '',
            7
        );

        self::assertSame(0, $result['draft_id'], '已删除草稿不得回传可写 draft_id');
        self::assertSame('', $result['phone'], '已删除草稿须抹除手机号');
        self::assertTrue($result['suppress_identity']);
    }
}
