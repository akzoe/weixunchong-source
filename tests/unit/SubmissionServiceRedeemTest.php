<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * SubmissionService::redeemVoucher 的核销前置守卫测试。
 *
 * Database::getInstance() 是私有静态单例：测试用反射注入 RecordingFakeDatabase，
 * tearDown 恢复，避免污染同进程其他测试。
 */
final class SubmissionServiceRedeemTest extends TestCase
{
    /** @var Database|null */
    private $originalInstance = null;

    protected function setUp(): void
    {
        $prop = new ReflectionProperty(Database::class, 'instance');
        $prop->setAccessible(true);
        $this->originalInstance = $prop->getValue();
    }

    protected function tearDown(): void
    {
        $prop = new ReflectionProperty(Database::class, 'instance');
        $prop->setAccessible(true);
        $prop->setValue(null, $this->originalInstance);
        $_POST = [];
        $_GET = [];
    }

    private function injectDb(RecordingFakeDatabase $db): void
    {
        $prop = new ReflectionProperty(Database::class, 'instance');
        $prop->setAccessible(true);
        $prop->setValue(null, $db);
    }

    private function request(array $post): Request
    {
        $_POST = $post;
        $_GET = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/voucher/redeem';
        return new Request();
    }

    /** @return array<string,mixed> */
    private static function pendingVoucherRow(string $code, string $status = 'pending'): array
    {
        return [
            'id' => 5,
            'voucher_code' => $code,
            'status' => $status,
            'plan_type' => 'standard',
            'price' => 138,
            'draft_id' => null,
            'user_openid' => 'openid-owner',
            'expire_time' => date('Y-m-d H:i:s', time() + 86400),
            'purchase_time' => date('Y-m-d H:i:s', time() - 100),
        ];
    }

    public function testSinglePendingVoucherFallsThroughToExplicitRedeemPath(): void
    {
        $db = new RecordingFakeDatabase(function (string $sql, array $params) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => 'openid-owner', 'username' => 'u'];
            }
            return null;
        }, function (string $sql, array $params): array {
            if (strpos($sql, 'wx_voucher') !== false && strpos($sql, 'pending') !== false) {
                return [self::pendingVoucherRow('XCSINGLE01')];
            }
            return [];
        });
        $this->injectDb($db);

        // 只有一张待使用卡券时必须继续走核销流程（而非误报"多张"），
        // 最终因 FOR UPDATE 快照不存在而落在 voucher_unavailable。
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(SubmissionService::FAILURE_VOUCHER_UNAVAILABLE);

        SubmissionService::redeemVoucher('openid-owner', $this->request(['photos' => ['https://www.weixunchong.com/app/upload/a.jpg']]));
    }

    public function testBlockingRefundPreventsRedeemBeforeStateCheck(): void
    {
        $db = new RecordingFakeDatabase(function (string $sql, array $params) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => 'openid-owner', 'username' => 'u'];
            }
            if (strpos($sql, 'wx_refund_requests') !== false) {
                return ['id' => 9, 'voucher_id' => 5, 'status' => 'pending'];
            }
            if (strpos($sql, 'wx_voucher') !== false && strpos($sql, 'FOR UPDATE') !== false) {
                return self::pendingVoucherRow('XCUSED001', 'used');
            }
            return null;
        });
        $this->injectDb($db);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(SubmissionService::FAILURE_VOUCHER_REFUNDING);

        SubmissionService::redeemVoucher('openid-owner', $this->request([
            'voucher_code' => 'XCUSED001',
            'species' => 'cat',
            'phone' => '13800138000',
            'lost_area' => '朝阳区',
            'lost_location' => '望京SOHO',
            'lost_time' => '2026-05-20',
            'pet_name' => '小白',
            'photos' => ['https://www.weixunchong.com/app/upload/a.jpg'],
        ]));
    }

    public function testUsedVoucherYieldsAlreadyUsedOutcome(): void
    {
        $db = new RecordingFakeDatabase(function (string $sql, array $params) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => 'openid-owner', 'username' => 'u'];
            }
            if (strpos($sql, 'wx_refund_requests') !== false) {
                return null;
            }
            if (strpos($sql, 'wx_voucher') !== false && strpos($sql, 'FOR UPDATE') !== false) {
                return self::pendingVoucherRow('XCUSED001', 'used');
            }
            return null;
        });
        $this->injectDb($db);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(SubmissionService::FAILURE_VOUCHER_ALREADY_USED);

        SubmissionService::redeemVoucher('openid-owner', $this->request([
            'voucher_code' => 'XCUSED001',
            'species' => 'cat',
            'phone' => '13800138000',
            'lost_area' => '朝阳区',
            'lost_location' => '望京SOHO',
            'lost_time' => '2026-05-20',
            'pet_name' => '小白',
            'photos' => ['https://www.weixunchong.com/app/upload/a.jpg'],
        ]));
    }

    /**
     * 变异测试补缺：空 code 的待使用卡券兜底查询必须 LIMIT 2——
     * 上限漂移会让"多张待使用"判定窗口失真（fetch 越多越浪费，语义即 2）。
     */
    public function testPendingVoucherFallbackQueriesExactlyTwoRows(): void
    {
        $db = new RecordingFakeDatabase(
            function (string $sql, array $params) {
                return null;
            },
            function (string $sql, array $params): array {
                return []; // 无待使用卡券 → 落 '未找到可用卡券'
            }
        );
        $this->injectDb($db);

        try {
            SubmissionService::redeemVoucher('openid-owner', $this->request([]));
            self::fail('空 code 且无待使用卡券时应抛异常');
        } catch (Exception $e) {
            self::assertStringContainsString('未找到可用卡券', $e->getMessage());
        }

        $pendingQueries = array_values(array_filter($db->queries, static function (array $q): bool {
            return strpos($q['sql'], 'wx_voucher') !== false && strpos($q['sql'], 'pending') !== false;
        }));
        self::assertCount(1, $pendingQueries, '空 code 时必须查询一次待使用卡券兜底');
        self::assertStringContainsString('LIMIT 2', $pendingQueries[0]['sql'], '兜底查询上限必须是 2（>1 即提示用户多选）');
    }

    /**
     * 变异测试补缺：核销成功后关联草稿须以 int id + status='active' 条件
     * 标记 converted，并向 voucher 日志写「Draft <id> marked as converted」审计行。
     */
    public function testRedeemMarksLinkedDraftConvertedWithIntIdAndAuditLog(): void
    {
        $logDir = sys_get_temp_dir() . '/wxc_redeem_log_' . bin2hex(random_bytes(4));
        Logger::setLogDir($logDir);
        try {
            $db = new RecordingFakeDatabase(function (string $sql, array $params) {
                if (strpos($sql, 'wx_users') !== false) {
                    return ['openid' => 'openid-owner', 'username' => 'u'];
                }
                if (strpos($sql, 'wx_refund_requests') !== false) {
                    return null;
                }
                if (strpos($sql, 'wx_voucher') !== false && strpos($sql, 'FOR UPDATE') !== false) {
                    $row = self::pendingVoucherRow('XCDRAFT01');
                    $row['draft_id'] = '7'; // DB 字符串形态，须 (int) 归一化后绑定
                    return $row;
                }
                return null;
            });
            $this->injectDb($db);

            $result = SubmissionService::redeemVoucher('openid-owner', $this->request([
                'voucher_code' => 'XCDRAFT01',
                'species' => 'cat',
                'phone' => '13800138000',
                'lost_area' => '朝阳区',
                'lost_location' => '望京SOHO',
                'lost_time' => '2026-05-20',
                'pet_name' => '小白',
                'photos' => ['https://www.weixunchong.com/app/upload/a.jpg'],
            ]));

            self::assertTrue($result['success']);

            $draftUpdates = array_values(array_filter($db->updates, static function (array $u): bool {
                return $u['table'] === 'wx_drafts';
            }));
            self::assertCount(1, $draftUpdates, '关联草稿须有一次 update');
            self::assertSame('converted', $draftUpdates[0]['data']['status']);
            self::assertSame([7, 'active'], $draftUpdates[0]['params'], 'draft_id 须 (int) 绑定且 status 限定 active');

            $log = (string) @file_get_contents($logDir . '/voucher.log');
            self::assertStringContainsString(
                '[SubmissionService] Draft 7 marked as converted',
                $log,
                '审计日志须含完整「Draft <id> marked as converted」行'
            );
        } finally {
            Logger::reset();
        }
    }

    public function testStringPhotoInputIsWrappedAndKept(): void
    {
        $result = SubmissionService::validateSubmitForm($this->request([
            'species' => 'cat',
            'phone' => '13800138000',
            'lost_area' => '朝阳区',
            'lost_location' => '望京SOHO',
            'lost_time' => '2026-05-20',
            'pet_name' => '小白',
            'photos' => 'https://www.weixunchong.com/app/upload/one.jpg',
        ]));

        self::assertSame(
            ['https://www.weixunchong.com/app/upload/one.jpg'],
            json_decode($result['photos'], true)
        );
    }

    public function testSuccessfulRedeemMarksLinkedDraftConvertedWithIntId(): void
    {
        $voucher = self::pendingVoucherRow('XCHAPPY01');
        $voucher['draft_id'] = '7';

        $db = new RecordingFakeDatabase(function (string $sql, array $params) use ($voucher) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => 'openid-owner', 'username' => 'u'];
            }
            if (strpos($sql, 'wx_refund_requests') !== false) {
                return null;
            }
            if (strpos($sql, 'wx_voucher') !== false && strpos($sql, 'FOR UPDATE') !== false) {
                return $voucher;
            }
            return null;
        });
        $this->injectDb($db);

        $result = SubmissionService::redeemVoucher('openid-owner', $this->request([
            'voucher_code' => 'XCHAPPY01',
            'species' => 'cat',
            'phone' => '13800138000',
            'lost_area' => '朝阳区',
            'lost_location' => '望京SOHO',
            'lost_time' => '2026-05-20',
            'pet_name' => '小白',
            'photos' => ['https://www.weixunchong.com/app/upload/a.jpg'],
        ]));

        self::assertIsArray($result);
        $draftUpdates = array_values(array_filter($db->updates, function (array $u): bool {
            return $u['table'] === 'wx_drafts';
        }));
        self::assertCount(1, $draftUpdates);
        self::assertSame('converted', $draftUpdates[0]['data']['status']);
        // draft_id 必须以 int 下参：去除 (int) cast 的 mutant 会传入字符串 '7'
        self::assertSame(7, $draftUpdates[0]['params'][0]);
        self::assertSame('active', $draftUpdates[0]['params'][1]);
    }

    public function testWhitespaceOnlyPhotoInputNormalizesToEmptyArray(): void
    {
        // '   ' 经 trim 后归一为空数组，随后触发"至少1张照片"校验；
        // 去掉 trim 的 mutant 会把空白字符串当作有效照片继续流转。
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('请至少上传 1 张宠物照片');

        SubmissionService::validateSubmitForm($this->request([
            'species' => 'cat',
            'phone' => '13800138000',
            'lost_area' => '朝阳区',
            'lost_location' => '望京SOHO',
            'lost_time' => '2026-05-20',
            'pet_name' => '小白',
            'photos' => '   ',
        ]));
    }
}
