<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/PaymentOperations/Internal/PaymentMethodCatalog.php';

/**
 * PaymentMethodCatalog 纯策略目录契约：
 *  - methodsFor/defaultKey 决定可选集与默认选中
 *  - normalize/resolveContext 决定请求别名归一化
 *  - labelFor/gatewayTitleFor 决定展示文本
 */
final class PaymentMethodCatalogTest extends TestCase
{
    public function testMethodsForEachContext(): void
    {
        self::assertSame(['wechat_jsapi'], array_column(PaymentMethodCatalog::methodsFor('wechat_inapp'), 'key'));
        self::assertSame(['alipay'], array_column(PaymentMethodCatalog::methodsFor('alipay_inapp'), 'key'));
        self::assertSame(['wechat_native', 'alipay'], array_column(PaymentMethodCatalog::methodsFor('pc'), 'key'));
        self::assertSame(['alipay', 'wechat_h5'], array_column(PaymentMethodCatalog::methodsFor('mobile'), 'key'));
    }

    public function testDefaultKeyPrefersActiveMethodWithinSet(): void
    {
        $methods = PaymentMethodCatalog::methodsFor('pc');
        self::assertSame('alipay', PaymentMethodCatalog::defaultKey('pc', $methods, 'alipay'));
        self::assertSame('wechat_native', PaymentMethodCatalog::defaultKey('pc', $methods, 'wechat_native'));
    }

    public function testDefaultKeyFallsThroughWhenActiveNotInSet(): void
    {
        $methods = [
            ['key' => 'wechat_h5', 'method' => 'wechat_h5'],
            ['key' => 'alipay', 'method' => 'alipay'],
        ];
        // active 不在可选集：mobile 语境必须落到 alipay，而不是首个 key
        self::assertSame('alipay', PaymentMethodCatalog::defaultKey('mobile', $methods, 'bogus'));
    }

    public function testDefaultKeyMobilePrefersAlipayOverFirstEntry(): void
    {
        $methods = [
            ['key' => 'wechat_h5', 'method' => 'wechat_h5'],
            ['key' => 'alipay', 'method' => 'alipay'],
        ];
        self::assertSame('alipay', PaymentMethodCatalog::defaultKey('mobile', $methods, ''));
    }

    public function testDefaultKeyWithoutAlipayFallsBackToFirstKey(): void
    {
        $methods = [
            ['key' => 'wechat_h5', 'method' => 'wechat_h5'],
        ];
        self::assertSame('wechat_h5', PaymentMethodCatalog::defaultKey('mobile', $methods, ''));
        self::assertSame('', PaymentMethodCatalog::defaultKey('mobile', [], ''));
    }

    public function testResolveContextByContainerUaAndEnvironment(): void
    {
        self::assertSame('wechat_inapp', PaymentMethodCatalog::resolveContext('Mozilla MicroMessenger/8.0', 'pc'));
        self::assertSame('alipay_inapp', PaymentMethodCatalog::resolveContext('Mozilla AlipayClient/10', 'pc'));
        self::assertSame('mobile', PaymentMethodCatalog::resolveContext('ua', 'wechat'));
        self::assertSame('mobile', PaymentMethodCatalog::resolveContext('ua', 'alipay'));
        self::assertSame('mobile', PaymentMethodCatalog::resolveContext('ua', 'h5'));
        self::assertSame('pc', PaymentMethodCatalog::resolveContext('ua', 'pc'));
        self::assertSame('pc', PaymentMethodCatalog::resolveContext('ua', 'desktop'));
    }

    public function testNormalizeWechatAliasSplitsByContext(): void
    {
        self::assertSame('wechat_native', PaymentMethodCatalog::normalize('wechat', 'pc'));
        self::assertSame('wechat_jsapi', PaymentMethodCatalog::normalize('wechat', 'wechat_inapp'));
        self::assertSame('wechat_h5', PaymentMethodCatalog::normalize('wechat', 'mobile'));
        self::assertSame('wechat_h5', PaymentMethodCatalog::normalize('wechat', 'alipay_inapp'));
    }

    public function testNormalizeTrimsAndLowercasesInput(): void
    {
        self::assertSame('wechat_h5', PaymentMethodCatalog::normalize('  WeChat  ', 'mobile'));
        self::assertSame('wechat_h5', PaymentMethodCatalog::normalize('WECHAT', 'mobile'));
        self::assertSame('wechat_jsapi', PaymentMethodCatalog::normalize(' wechat_jsapi ', 'pc'));
        self::assertSame('wechat_jsapi', PaymentMethodCatalog::normalize('JSAPI', 'pc'));
        self::assertSame('wechat_h5', PaymentMethodCatalog::normalize('H5', 'pc'));
        self::assertSame('wechat_native', PaymentMethodCatalog::normalize('NATIVE', 'pc'));
        self::assertSame('alipay', PaymentMethodCatalog::normalize('Alipay', 'pc'));
        self::assertSame('select', PaymentMethodCatalog::normalize('select', 'pc'));
    }

    public function testNormalizeRejectsUnknownAndArrayInput(): void
    {
        self::assertSame('', PaymentMethodCatalog::normalize('bogus', 'pc'));
        self::assertSame('', PaymentMethodCatalog::normalize(['wechat'], 'pc'));
        self::assertSame('', PaymentMethodCatalog::normalize('', 'pc'));
    }

    public function testNormalizeLegacyEntrySemantics(): void
    {
        self::assertSame('array', PaymentMethodCatalog::normalizeLegacyEntry(['x'], 'pc'));
        self::assertSame('wechat_native', PaymentMethodCatalog::normalizeLegacyEntry('', 'pc'));
        self::assertSame('wechat_h5', PaymentMethodCatalog::normalizeLegacyEntry('', 'mobile'));
        self::assertSame('wechat_jsapi', PaymentMethodCatalog::normalizeLegacyEntry('', 'wechat_inapp'));
        self::assertSame('alipay', PaymentMethodCatalog::normalizeLegacyEntry(' Alipay ', 'pc'));
        self::assertSame('unknown-text', PaymentMethodCatalog::normalizeLegacyEntry(' Unknown-Text ', 'pc'));
    }

    public function testNormalizeLegacyModeOnlyKeepsH5(): void
    {
        self::assertSame('wechat_h5', PaymentMethodCatalog::normalizeLegacyMode('H5'));
        self::assertSame('wechat_h5', PaymentMethodCatalog::normalizeLegacyMode(' h5 '));
        self::assertSame('', PaymentMethodCatalog::normalizeLegacyMode('pc'));
        self::assertSame('', PaymentMethodCatalog::normalizeLegacyMode(['h5']));
    }

    public function testLabelForCoversAllConcreteMethods(): void
    {
        self::assertSame('微信支付', PaymentMethodCatalog::labelFor('wechat_jsapi'));
        self::assertSame('微信支付', PaymentMethodCatalog::labelFor('wechat_h5'));
        self::assertSame('微信支付', PaymentMethodCatalog::labelFor('wechat_native'));
        self::assertSame('支付宝支付', PaymentMethodCatalog::labelFor('alipay'));
        self::assertSame('', PaymentMethodCatalog::labelFor('select'));
        self::assertSame('', PaymentMethodCatalog::labelFor('bogus'));
    }

    public function testGatewayTitleForFallsBackToGeneric(): void
    {
        self::assertSame('微信支付', PaymentMethodCatalog::gatewayTitleFor('wechat_native'));
        self::assertSame('完成支付', PaymentMethodCatalog::gatewayTitleFor('bogus'));
    }

    public function testNormalizePostedMustLandInContextSet(): void
    {
        self::assertSame('alipay', PaymentMethodCatalog::normalizePosted('alipay', 'mobile'));
        self::assertSame('wechat_native', PaymentMethodCatalog::normalizePosted('wechat_native', 'pc'));
        self::assertSame('wechat_h5', PaymentMethodCatalog::normalizePosted(' h5 ', 'mobile'));
        self::assertSame('wechat_h5', PaymentMethodCatalog::normalizePosted('H5', 'mobile'));
        self::assertSame('wechat_jsapi', PaymentMethodCatalog::normalizePosted('jsapi', 'wechat_inapp'));
        self::assertSame('wechat_native', PaymentMethodCatalog::normalizePosted('wechat', 'pc'));
        // 不在可选集内 → ''
        self::assertSame('', PaymentMethodCatalog::normalizePosted('wechat_native', 'mobile'));
        self::assertSame('', PaymentMethodCatalog::normalizePosted('jsapi', 'pc'));
        self::assertSame('', PaymentMethodCatalog::normalizePosted('select', 'mobile'));
        self::assertSame('', PaymentMethodCatalog::normalizePosted(['alipay'], 'mobile'));
        self::assertSame('', PaymentMethodCatalog::normalizePosted('bogus', 'mobile'));
    }
}
