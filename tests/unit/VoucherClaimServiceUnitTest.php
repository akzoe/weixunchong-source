<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/VoucherLifecycle/VoucherClaimService.php';

final class VoucherClaimServiceUnitTest extends TestCase
{
    /** @var mixed */
    private $previousInstance;

    protected function tearDown(): void
    {
        $prop = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        $prop->setValue(null, $this->previousInstance);
        parent::tearDown();
    }

    /** @return mixed */
    private function withFakeDb(RecordingFakeDatabase $fake, callable $fn)
    {
        $prop = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        $this->previousInstance = $prop->getValue();
        $prop->setValue(null, $fake);
        try {
            return $fn();
        } finally {
            $prop->setValue(null, $this->previousInstance);
        }
    }

    /**
     * verifyClaimToken 任一空参数必须短路返回 false 且不触库。
     * mutant: `||`→`&&` 会让空 token 落库查询。
     */
    public function testVerifyClaimTokenShortCircuitsWithoutQueryWhenEitherParamEmpty(): void
    {
        $fake = new RecordingFakeDatabase(['claim_token_hash' => hash('sha256', 'tok')]);

        $withEmptyToken = $this->withFakeDb($fake, function () {
            return VoucherClaimService::verifyClaimToken('XCABCD0001', '');
        });
        self::assertFalse($withEmptyToken);
        self::assertSame([], $fake->queries);

        $withEmptyCode = $this->withFakeDb($fake, function () {
            return VoucherClaimService::verifyClaimToken('', 'tok');
        });
        self::assertFalse($withEmptyCode);
        self::assertSame([], $fake->queries);
    }

    /**
     * claim() 成功路径必须把 voucher_code / order_number 透传给调用方。
     * mutant: UnwrapArrayMerge 会丢 $base 里的 voucher_code / order_number。
     */
    public function testClaimSuccessPreservesVoucherCodeAndOrderNumber(): void
    {
        $fake = new RecordingFakeDatabase(function (string $sql, array $params) {
            if (strpos($sql, 'wx_voucher') !== false) {
                return [
                    'id' => 9,
                    'voucher_code' => 'XCCLAIM001',
                    'user_openid' => null,
                    'status' => 'pending',
                    'expire_time' => date('Y-m-d H:i:s', time() + 3600),
                    'claim_token_hash' => hash('sha256', 'tok-claim'),
                    'out_trade_no' => 'ORD-CLAIM-1',
                ];
            }
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => 'o_claim_1', 'username' => 'user1'];
            }
            return null;
        });

        $result = $this->withFakeDb($fake, function () {
            return VoucherClaimService::claim('XCCLAIM001', 'tok-claim', 'o_claim_1');
        });

        self::assertTrue($result['success']);
        self::assertSame(VoucherClaimService::REASON_OK, $result['reason']);
        self::assertSame('XCCLAIM001', $result['voucher_code']);
        self::assertSame('ORD-CLAIM-1', $result['order_number']);
    }

    /**
     * buildClaimUrl 必须保持 '/app/voucher/claim?code=..' 结构。
     * mutant: Concat 交换顺序生成 'code=..&token=../app/voucher/claim?'。
     */
    public function testBuildClaimUrlKeepsPathBeforeQuery(): void
    {
        $url = VoucherClaimService::buildClaimUrl('XCCLAIM002', 'tok-xyz');

        self::assertStringContainsString('/app/voucher/claim?', $url);
        self::assertMatchesRegularExpression(
            '#/app/voucher/claim\?code=XCCLAIM002&token=tok-xyz$#',
            $url
        );
    }
}
