<?php
declare(strict_types=1);

/** PaymentGateway and CheckoutContext caller contract. */
final class PaymentGatewayContractTest extends \PHPUnit\Framework\TestCase
{
    public function testCheckoutContextCarriesAllFields(): void
    {
        $ctx = new CheckoutContext(
            '20260421120000abcdef01',
            'standard',
            9.9,
            '测试服务',
            '13800138000',
            'tok',
            'co_1',
            1,
            'CAT',
            321,
            'oOpenid'
        );

        self::assertSame('20260421120000abcdef01', $ctx->orderNumber);
        self::assertSame('standard', $ctx->planType);
        self::assertSame(9.9, $ctx->price);
        self::assertSame('测试服务', $ctx->orderName);
        self::assertSame('13800138000', $ctx->phone);
        self::assertSame('tok', $ctx->agreementToken);
        self::assertSame('co_1', $ctx->checkoutId);
        self::assertSame(1, $ctx->autoUse);
        self::assertSame('CAT', $ctx->species);
        self::assertSame(321, $ctx->draftId);
        self::assertSame('oOpenid', $ctx->openid);
    }

    public function testCheckoutContextOpenidDefaultsEmptyAndDraftNullable(): void
    {
        $ctx = new CheckoutContext('20260421120000abcdef01', 'standard', 9.9, '测试', '13800138000', 'tok', '', 0, '', null);
        self::assertSame('', $ctx->openid);
        self::assertNull($ctx->draftId);
    }

    public function testInterfaceContractAcceptsCheckoutContextAndReturnsArray(): void
    {
        $gateway = new class implements PaymentGateway {
            public function build(CheckoutContext $ctx): array
            {
                return ['type' => 'fake', 'theme' => 'wechat', 'gateway' => ['order' => $ctx->orderNumber], 'extraJs' => []];
            }
        };

        $ctx = new CheckoutContext('20260421120000abcdef01', 'standard', 9.9, '测试', '13800138000', 'tok', '', 0, '', null);
        $payload = $gateway->build($ctx);

        self::assertSame('fake', $payload['type']);
        self::assertSame('20260421120000abcdef01', $payload['gateway']['order']);
    }
}
