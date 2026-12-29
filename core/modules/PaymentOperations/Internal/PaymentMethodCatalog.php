<?php

/**
 * 支付方式目录（纯策略模块）
 *
 * 给定渲染上下文（由 UA 推导出的 context：wechat_inapp / alipay_inapp / pc / mobile），
 * 决定：可选支付方式、默认选中项、以及把请求里的方式别名规范化为具体渠道。
 *
 * 纯函数：不读 Request / Session，不依赖 EnvDetector / Auth / DB。
 * 'wechat' 别名的分流不再查 EnvDetector::isWechat()，改由 context 决定
 * （wechat_inapp→jsapi、pc→native、其余→h5，与旧实现等价）。
 *
 * @phpstan-type PaymentMethod array{key:string,label:string,desc:string,method:string,icon:string,tone:string}
 */
class PaymentMethodCatalog
{
    /**
     * 指定 context 下暴露的支付方式列表（顺序即展示顺序）。
     *
     * @return array<int,array{key:string,label:string,desc:string,method:string,icon:string,tone:string}>
     */
    public static function methodsFor(string $context): array
    {
        if ($context === 'wechat_inapp') {
            return [self::methodDefinition('wechat_jsapi')];
        }

        if ($context === 'alipay_inapp') {
            return [self::methodDefinition('alipay_inapp')];
        }

        if ($context === 'pc') {
            return [
                self::methodDefinition('wechat_native'),
                self::methodDefinition('alipay'),
            ];
        }

        return [
            self::methodDefinition('alipay'),
            self::methodDefinition('wechat_h5'),
        ];
    }

    /**
     * @return array{key:string,label:string,desc:string,method:string,icon:string,tone:string}
     */
    private static function methodDefinition(string $key): array
    {
        $methods = [
            'wechat_jsapi' => [
                'key' => 'wechat_jsapi',
                'label' => '微信支付',
                'desc' => '',
                'method' => 'wechat_jsapi',
                'icon' => '微',
                'tone' => 'wechat',
            ],
            'alipay_inapp' => [
                'key' => 'alipay',
                'label' => '支付宝支付',
                'desc' => '支付宝内完成付款',
                'method' => 'alipay',
                'icon' => '支',
                'tone' => 'alipay',
            ],
            'alipay' => [
                'key' => 'alipay',
                'label' => '支付宝支付',
                'desc' => '',
                'method' => 'alipay',
                'icon' => '支',
                'tone' => 'alipay',
            ],
            'wechat_native' => [
                'key' => 'wechat_native',
                'label' => '微信支付',
                'desc' => '',
                'method' => 'wechat_native',
                'icon' => '扫',
                'tone' => 'wechat',
            ],
            'wechat_h5' => [
                'key' => 'wechat_h5',
                'label' => '微信支付',
                'desc' => '',
                'method' => 'wechat_h5',
                'icon' => '微',
                'tone' => 'wechat',
            ],
        ];

        return $methods[$key];
    }

    /**
     * 默认选中项：优先沿用当前 active 方式（须在可选集内）；
     * mobile 默认支付宝；否则取首项。
     *
     * @param array<int,array<string,mixed>> $methods
     */
    public static function defaultKey(string $context, array $methods, string $activeMethod): string
    {
        if ($activeMethod !== '') {
            foreach ($methods as $method) {
                $key = (string) ($method['key'] ?? '');
                $concrete = (string) ($method['method'] ?? '');
                if ($activeMethod === $key || $activeMethod === $concrete) {
                    return $key;
                }
            }
        }

        if ($context === 'mobile') {
            foreach ($methods as $method) {
                if (($method['key'] ?? '') === 'alipay') {
                    return 'alipay';
                }
            }
        }

        if (!empty($methods) && is_array($methods[0])) {
            return (string) ($methods[0]['key'] ?? '');
        }

        return '';
    }

    /**
     * 将请求事实归一为支付方式上下文。
     *
     * UA 只用于识别内置支付容器；其余环境判断由调用方以 detect() 结果传入，
     * 保持目录本身不依赖 Request / EnvDetector。
     */
    public static function resolveContext(string $userAgent, string $environment): string
    {
        if (strpos($userAgent, 'MicroMessenger') !== false) {
            return 'wechat_inapp';
        }
        if (strpos($userAgent, 'AlipayClient') !== false) {
            return 'alipay_inapp';
        }

        return in_array($environment, ['wechat', 'alipay', 'h5'], true) ? 'mobile' : 'pc';
    }

    /**
     * 把任意输入规范化为具体支付渠道（不校验是否在 context 可选集内）。
     * 'wechat' 别名按 context 分流；数组等非法输入返回 ''。
     *
     * @param mixed $value
     */
    public static function normalize($value, string $context): string
    {
        if (is_array($value)) {
            return '';
        }

        $method = strtolower(trim((string) $value));
        if ($method === 'wechat') {
            if ($context === 'pc') {
                return 'wechat_native';
            }
            return $context === 'wechat_inapp' ? 'wechat_jsapi' : 'wechat_h5';
        }

        static $aliases = [
            'wechat_jsapi' => 'wechat_jsapi',
            'jsapi' => 'wechat_jsapi',
            'wechat_h5' => 'wechat_h5',
            'h5' => 'wechat_h5',
            'wechat_native' => 'wechat_native',
            'native' => 'wechat_native',
            'alipay' => 'alipay',
            'select' => 'select',
        ];

        return $aliases[$method] ?? '';
    }

    /**
     * 旧购买入口的预选值归一化。
     *
     * 保持历史 checkout session 语义：空值默认当前环境微信方式，未知值保留
     * trim/lowercase 后的文本；数组沿用 PHP 标量转换后的 "array"，以免旧链接
     * 经重构后改变已签发收银台快照。
     *
     * @param mixed $value
     */
    public static function normalizeLegacyEntry($value, string $context): string
    {
        if (is_array($value)) {
            return 'array';
        }

        $method = strtolower(trim((string) $value));
        if ($method === '') {
            return self::normalize('wechat', $context);
        }

        $normalized = self::normalize($method, $context);
        return $normalized === '' ? $method : $normalized;
    }

    /**
     * Legacy checkout query 的 mode alias，仅保留历史 mode=h5 合同。
     *
     * @param mixed $value
     */
    public static function normalizeLegacyMode($value): string
    {
        if (is_array($value)) {
            return '';
        }

        return strtolower(trim((string) $value)) === 'h5' ? 'wechat_h5' : '';
    }

    /** 支付方式选择提示。 */
    public static function contextHint(string $context): string
    {
        if ($context === 'wechat_inapp') {
            return '当前微信内支付';
        }
        if ($context === 'alipay_inapp') {
            return '当前支付宝内支付';
        }
        if ($context === 'pc') {
            return '支持扫码支付';
        }
        return '请选择可用方式';
    }

    /** 规范支付方式的展示标签。 */
    public static function labelFor(string $method): string
    {
        foreach (['wechat_jsapi', 'wechat_h5', 'wechat_native'] as $wechatMethod) {
            if ($method === $wechatMethod) {
                return self::methodDefinition($wechatMethod)['label'];
            }
        }
        if ($method === 'alipay') {
            return self::methodDefinition('alipay')['label'];
        }
        return '';
    }

    /** 网关页面标题。 */
    public static function gatewayTitleFor(string $method): string
    {
        $label = self::labelFor($method);
        return $label !== '' ? $label : '完成支付';
    }

    /**
     * POST 提交的支付方式规范化：结果必须落在 context 的可选集内，否则返回 ''。
     *
     * @param mixed $value
     */
    public static function normalizePosted($value, string $context): string
    {
        if (is_array($value)) {
            return '';
        }

        $requested = strtolower(trim((string) $value));

        foreach (self::methodsFor($context) as $method) {
            $key = (string) ($method['key'] ?? '');
            $concrete = (string) ($method['method'] ?? $key);
            if ($requested === $key || $requested === $concrete) {
                return $concrete;
            }
        }

        $legacy = self::normalize($requested, $context);
        if ($legacy !== '' && $legacy !== 'select') {
            foreach (self::methodsFor($context) as $method) {
                if ($legacy === (string) ($method['method'] ?? '')) {
                    return $legacy;
                }
            }
        }

        return '';
    }
}
