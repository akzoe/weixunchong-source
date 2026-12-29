<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/AdminCompensation/AdminCompensation.php';
require_once APP_ROOT . '/core/modules/AdminSecurity/DashboardConfig.php';
require_once APP_ROOT . '/core/modules/AdminSecurity/AdminActor.php';

final class AdminCompensationBoundaryTest extends TestCase
{
    private $previousConfigPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousConfigPath = getenv('DASHBOARD_CONFIG_PATH');
        putenv('DASHBOARD_CONFIG_PATH=' . APP_ROOT . '/tests/integration/fixtures/dashboard_config_test.php');
        $_SESSION = [
            'admin_username' => 'boundary-admin',
            'admin_openid' => 'oBOUNDARY_ADMIN',
            'admin_role' => 'admin',
        ];
    }

    protected function tearDown(): void
    {
        if ($this->previousConfigPath === false) {
            putenv('DASHBOARD_CONFIG_PATH');
        } else {
            putenv('DASHBOARD_CONFIG_PATH=' . $this->previousConfigPath);
        }
        DashboardConfig::reload();
        $_SESSION = [];
        parent::tearDown();
    }

    public function testFloatingPointPrecisionWithRepeatingDecimals(): void
    {
        // 测试浮点数精度问题：0.1 * 3 = 0.3 但浮点数可能产生误差
        $candidates = [
            ['id' => 1, 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 0.10],
            ['id' => 2, 'voucher_code' => 'TEST002', 'status' => 'expired', 'price' => 0.10],
            ['id' => 3, 'voucher_code' => 'TEST003', 'status' => 'expired', 'price' => 0.10],
        ];

        $snapshot = AdminCompensation::confirmableSnapshot($candidates);

        // 验证金额应该是 0.30 而不是 0.29 或 0.31
        self::assertSame(0.30, $snapshot['selected_amount']);
    }

    public function testFloatingPointPrecisionWithVerySmallValues(): void
    {
        // 测试极小值的浮点数精度
        $candidates = [
            ['id' => 1, 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 0.01],
            ['id' => 2, 'voucher_code' => 'TEST002', 'status' => 'expired', 'price' => 0.01],
        ];

        $snapshot = AdminCompensation::confirmableSnapshot($candidates);

        self::assertSame(0.02, $snapshot['selected_amount']);
    }

    public function testEmptyStringAndNullHandling(): void
    {
        // 测试空字符串和 null 处理
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid compensation candidate');

        $candidates = [
            ['id' => 1, 'voucher_code' => '', 'status' => 'expired', 'price' => 10.00],
        ];

        AdminCompensation::confirmableSnapshot($candidates);
    }

    public function testNullVoucherCodeHandling(): void
    {
        // 测试 null voucher_code 处理
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid compensation candidate');

        $candidates = [
            ['id' => 1, 'voucher_code' => null, 'status' => 'expired', 'price' => 10.00],
        ];

        AdminCompensation::confirmableSnapshot($candidates);
    }

    public function testWhitespaceOnlyVoucherCode(): void
    {
        // 测试纯空格的 voucher_code
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid compensation candidate');

        $candidates = [
            ['id' => 1, 'voucher_code' => '   ', 'status' => 'expired', 'price' => 10.00],
        ];

        AdminCompensation::confirmableSnapshot($candidates);
    }

    public function testInvalidIdZero(): void
    {
        // 测试 id 为 0 的情况
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid compensation candidate');

        $candidates = [
            ['id' => 0, 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 10.00],
        ];

        AdminCompensation::confirmableSnapshot($candidates);
    }

    public function testInvalidIdNegative(): void
    {
        // 测试负数 id
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid compensation candidate');

        $candidates = [
            ['id' => -1, 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 10.00],
        ];

        AdminCompensation::confirmableSnapshot($candidates);
    }

    public function testInvalidIdNonNumericString(): void
    {
        // 非数值字符串 id：强转 int 后为 0，必须同样 fail-closed
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid compensation candidate');

        $candidates = [
            ['id' => 'abc', 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 10.00],
        ];

        AdminCompensation::confirmableSnapshot($candidates);
    }

    public function testInvalidIdFractionalString(): void
    {
        // (0,1) 区间数值字符串 id：(int) 强转为 0，必须 fail-closed 拒绝
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid compensation candidate');

        $candidates = [
            ['id' => '0.5', 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 10.00],
        ];

        AdminCompensation::confirmableSnapshot($candidates);
    }

    public function testNegativePrice(): void
    {
        // 测试负数价格
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid compensation candidate');

        $candidates = [
            ['id' => 1, 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => -10.00],
        ];

        AdminCompensation::confirmableSnapshot($candidates);
    }

    public function testZeroPrice(): void
    {
        // 测试 0 价格（应该被拒绝，因为 priceCents <= 0 检查会失败）
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid compensation candidate');

        $candidates = [
            ['id' => 1, 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 0.00],
        ];

        AdminCompensation::confirmableSnapshot($candidates);
    }

    public function testVeryLargeAmountAccumulation(): void
    {
        // 测试大金额累加（不会溢出，但测试边界）
        $candidates = [];
        for ($i = 1; $i <= 100; $i++) {
            $candidates[] = [
                'id' => $i,
                'voucher_code' => 'TEST' . str_pad((string)$i, 3, '0', STR_PAD_LEFT),
                'status' => 'expired',
                'price' => 999.99,
            ];
        }

        $snapshot = AdminCompensation::confirmableSnapshot($candidates);

        // 100 * 999.99 = 99999.00
        self::assertSame(100, $snapshot['selected_count']);
        self::assertSame(99999.00, $snapshot['selected_amount']);
    }

    public function testTtlBoundaryMin(): void
    {
        // 测试 TTL 最小边界
        $candidates = [
            ['id' => 1, 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 10.00],
        ];

        $snapshot = AdminCompensation::confirmableSnapshot($candidates, 0);

        // TTL 应该被限制为至少 1
        $now = time();
        self::assertGreaterThanOrEqual($now + 1, $snapshot['expires_at']);
    }

    public function testTtlBoundaryMax(): void
    {
        // 测试 TTL 最大边界（MAX_TTL_SECONDS = 300）
        $candidates = [
            ['id' => 1, 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 10.00],
        ];

        $snapshot = AdminCompensation::confirmableSnapshot($candidates, 1000);

        // TTL 应该被限制为最多 300
        $now = time();
        self::assertLessThanOrEqual($now + 300, $snapshot['expires_at']);
    }

    public function testEmptyCandidates(): void
    {
        // 测试空候选数组
        $candidates = [];

        $snapshot = AdminCompensation::confirmableSnapshot($candidates);

        self::assertSame(0, $snapshot['selected_count']);
        self::assertSame(0.0, $snapshot['selected_amount']);
    }

    public function testInvalidBase64Token(): void
    {
        // 测试无效的 base64 token
        $candidates = [
            ['id' => 1, 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 10.00],
        ];

        $result = AdminCompensation::verifySnapshot('invalid-base64!!!', $candidates);

        self::assertFalse($result['valid']);
        self::assertSame('scope_invalid', $result['reason']);
    }

    public function testTamperedToken(): void
    {
        // 测试被篡改的 token
        $candidates = [
            ['id' => 1, 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 10.00],
        ];

        $snapshot = AdminCompensation::confirmableSnapshot($candidates);
        // 修改 token 的最后一个字符
        $tamperedToken = substr($snapshot['scope_token'], 0, -1) . 'X';

        $result = AdminCompensation::verifySnapshot($tamperedToken, $candidates);

        self::assertFalse($result['valid']);
        self::assertSame('scope_invalid', $result['reason']);
    }

    public function testExpiredToken(): void
    {
        // 测试过期的 token
        $candidates = [
            ['id' => 1, 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 10.00],
        ];

        // 创建一个已经过期的 token（使用过去的时间）
        $pastTime = time() - 1000;
        $snapshot = AdminCompensation::confirmableSnapshot($candidates, 120, $pastTime);

        $result = AdminCompensation::verifySnapshot($snapshot['scope_token'], $candidates);

        self::assertFalse($result['valid']);
        self::assertSame('scope_expired', $result['reason']);
    }

    public function testScopeDriftDetection(): void
    {
        // 测试范围漂移检测
        $candidates = [
            ['id' => 1, 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 10.00],
        ];

        $snapshot = AdminCompensation::confirmableSnapshot($candidates);

        // 修改候选列表
        $changedCandidates = [
            ['id' => 1, 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 20.00],
        ];

        $result = AdminCompensation::verifySnapshot($snapshot['scope_token'], $changedCandidates);

        self::assertFalse($result['valid']);
        self::assertSame('scope_drift', $result['reason']);
    }

    public function testVeryLongVoucherCode(): void
    {
        // 测试很长的 voucher_code
        $longCode = str_repeat('A', 1000);
        $candidates = [
            ['id' => 1, 'voucher_code' => $longCode, 'status' => 'expired', 'price' => 10.00],
        ];

        $snapshot = AdminCompensation::confirmableSnapshot($candidates);

        self::assertSame(1, $snapshot['selected_count']);
        self::assertSame(10.00, $snapshot['selected_amount']);
    }

    public function testSpecialCharactersInVoucherCode(): void
    {
        // 测试包含特殊字符的 voucher_code
        $candidates = [
            ['id' => 1, 'voucher_code' => 'TEST-001_测试@#$', 'status' => 'expired', 'price' => 10.00],
        ];

        $snapshot = AdminCompensation::confirmableSnapshot($candidates);

        self::assertSame(1, $snapshot['selected_count']);
        self::assertSame(10.00, $snapshot['selected_amount']);
    }

    /** @return array<int,array<string,mixed>> */
    private static function validCandidates(): array
    {
        return [
            ['id' => 1, 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 10.00],
        ];
    }

    /** @return array<int,string> */
    private static function decodeToken(string $token): array
    {
        $decoded = base64_decode(strtr($token, '-_', '+/'), true);
        self::assertIsString($decoded);
        return explode('|', $decoded);
    }

    public function testDefaultTtlIs120SecondsAndMinClampIsOne(): void
    {
        $default = (new ReflectionMethod(AdminCompensation::class, 'confirmableSnapshot'))
            ->getParameters()[1]->getDefaultValue();
        self::assertSame(120, $default, 'confirmableSnapshot 默认 TTL 必须为 120 秒');

        $snapshot = AdminCompensation::confirmableSnapshot(self::validCandidates(), 1, 1000);
        self::assertSame(1001, $snapshot['expires_at'], 'TTL=1 必须保留为 1 秒而不是被抬到 2');
    }

    public function testScopeTokenIsBase64UrlWithoutPadding(): void
    {
        // price=1.00 时解码长度 mod 3 = 2，干净源码会 rtrim 掉 '=' 填充
        $snapshot = AdminCompensation::confirmableSnapshot([
            ['id' => 1, 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 1.00],
        ], 120, 1000);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $snapshot['scope_token']);
    }

    public function testVerifyHonoursInjectedNowForExpiry(): void
    {
        $candidates = self::validCandidates();
        $snapshot = AdminCompensation::confirmableSnapshot($candidates, 120, 1000);

        $fresh = AdminCompensation::verifySnapshot($snapshot['scope_token'], $candidates, 1000);
        self::assertTrue($fresh['valid']);
        self::assertSame('snapshot_matches', $fresh['reason']);

        $atBoundary = AdminCompensation::verifySnapshot($snapshot['scope_token'], $candidates, 1120);
        self::assertTrue($atBoundary['valid'], 'expires_at 等于 now 时仍应有效（仅严格小于才过期）');

        $expired = AdminCompensation::verifySnapshot($snapshot['scope_token'], $candidates, 1121);
        self::assertFalse($expired['valid']);
        self::assertSame('scope_expired', $expired['reason']);
    }

    public function testFingerprintDriftIsDetectedEvenWhenCountAndAmountMatch(): void
    {
        $snapshot = AdminCompensation::confirmableSnapshot(self::validCandidates(), 120, 1000);

        $sameCountSameAmountDifferentIdentity = [
            ['id' => 2, 'voucher_code' => 'TEST002', 'status' => 'expired', 'price' => 10.00],
        ];
        $result = AdminCompensation::verifySnapshot($snapshot['scope_token'], $sameCountSameAmountDifferentIdentity, 1000);

        self::assertFalse($result['valid']);
        self::assertSame('scope_drift', $result['reason']);
    }

    public function testCandidateMissingIdIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AdminCompensation::confirmableSnapshot([
            ['voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 10.00],
        ]);
    }

    public function testCandidateNonNumericIdIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AdminCompensation::confirmableSnapshot([
            ['id' => 'abc', 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 10.00],
        ]);
    }

    public function testCandidateMissingPriceIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AdminCompensation::confirmableSnapshot([
            ['id' => 1, 'voucher_code' => 'TEST001', 'status' => 'expired'],
        ]);
    }

    public function testFingerprintIsSensitiveToStatusAndId(): void
    {
        $base = AdminCompensation::confirmableSnapshot(self::validCandidates(), 120, 1000);

        $otherStatus = AdminCompensation::confirmableSnapshot([
            ['id' => 1, 'voucher_code' => 'TEST001', 'status' => 'used', 'price' => 10.00],
        ], 120, 1000);
        self::assertNotSame($base['scope_token'], $otherStatus['scope_token'], 'status 必须进入指纹');

        $otherId = AdminCompensation::confirmableSnapshot([
            ['id' => 2, 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 10.00],
        ], 120, 1000);
        self::assertNotSame($base['scope_token'], $otherId['scope_token'], 'id 必须进入指纹');
    }

    public function testSnapshotIsOrderIndependent(): void
    {
        $a = ['id' => 1, 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 10.00];
        $b = ['id' => 2, 'voucher_code' => 'TEST002', 'status' => 'expired', 'price' => 20.00];

        $first = AdminCompensation::confirmableSnapshot([$a, $b], 120, 1000);
        $second = AdminCompensation::confirmableSnapshot([$b, $a], 120, 1000);

        self::assertSame($first['scope_token'], $second['scope_token'], '候选顺序不得影响签名指纹');
    }

    public function testAmountTextUsesTwoDecimalPlaces(): void
    {
        $snapshot = AdminCompensation::confirmableSnapshot(self::validCandidates(), 120, 1000);
        $parts = self::decodeToken($snapshot['scope_token']);
        self::assertCount(6, $parts);
        self::assertSame('10.00', $parts[2], '金额文本必须为两位小数');
    }

    public function testHalfCentPriceRoundsUp(): void
    {
        $snapshot = AdminCompensation::confirmableSnapshot([
            ['id' => 1, 'voucher_code' => 'TEST001', 'status' => 'expired', 'price' => 0.105],
        ], 120, 1000);
        self::assertSame(0.11, $snapshot['selected_amount'], '0.105 元应四舍五入到 0.11');
    }

    public function testTokenSubjectAndSignatureAreDerivedFromActorAndSecret(): void
    {
        $snapshot = AdminCompensation::confirmableSnapshot(self::validCandidates(), 120, 1000);
        $parts = self::decodeToken($snapshot['scope_token']);

        $expectedSubject = hash('sha256', AdminActor::current() . '|' . (string) ($_SESSION['admin_role'] ?? ''));
        self::assertSame($expectedSubject, $parts[4], 'subject 必须绑定当前 admin actor 与角色');

        $config = DashboardConfig::reload();
        $secret = (string) ($config['auth']['secondary_password_hash'] ?? '');
        $expectedSignature = hash_hmac(
            'sha256',
            implode('|', array_slice($parts, 0, 5)),
            hash('sha256', 'admin-compensation|' . $secret, true)
        );
        self::assertSame($expectedSignature, $parts[5], '签名必须使用加盐后的 secondary_password_hash');
    }

    public function testSubjectDiffersAcrossActors(): void
    {
        $first = AdminCompensation::confirmableSnapshot(self::validCandidates(), 120, 1000);

        $previousUsername = $_SESSION['admin_username'];
        $_SESSION['admin_username'] = 'other-admin';
        AdminActor::establishPassword('other-admin');
        try {
            $second = AdminCompensation::confirmableSnapshot(self::validCandidates(), 120, 1000);
        } finally {
            $_SESSION['admin_username'] = $previousUsername;
            AdminActor::establishPassword((string) $previousUsername);
        }

        $partsA = self::decodeToken($first['scope_token']);
        $partsB = self::decodeToken($second['scope_token']);
        self::assertNotSame($partsA[4], $partsB[4], '不同 admin 的 subject 必须不同');
        self::assertNotSame($first['scope_token'], $second['scope_token']);
    }
}
