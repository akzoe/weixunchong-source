<?php

use PHPUnit\Framework\TestCase;

/**
 * 守护现行模块 DAG：非支付模块不得引用支付回调/收银台根类型。
 *
 * Dual delivery：PaymentOperations 可在无交付行时调用 VoucherLifecycle::createVoucher。
 * 现行托管路径先 confirmPetMaterialDeliveryIfManaged，成功则不得发券。
 */
final class LayerDependencyTest extends TestCase
{
    /** 支付根类型，禁止被非支付业务模块反向引用 */
    private const PAYMENT_CLASSES = [
        'WxpayJsapiService',
        'WechatNotifyHandler',
        'AlipayNotifyHandler',
        'PendingVouchersProcessor',
        'CheckoutGuard',
    ];

    public function testServiceLayerDoesNotReferencePaymentLayer(): void
    {
        $root = dirname(__DIR__, 2);
        $serviceDirectories = [
            'core/modules/HomePrefill',
            'core/modules/VoucherLifecycle',
            'core/modules/Submission',
            'core/modules/MomentsStudio',
            'core/modules/OrderBenefits',
            'core/modules/DraftPreview',
        ];

        $violations = [];
        foreach ($serviceDirectories as $relativeDirectory) {
            $directory = $root . '/' . $relativeDirectory;
            if (!is_dir($directory)) {
                continue;
            }
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
            foreach ($iterator as $fileInfo) {
                if (!$fileInfo->isFile() || $fileInfo->getExtension() !== 'php') {
                    continue;
                }
                $file = $fileInfo->getPathname();
                $content = (string) file_get_contents($file);
                $relPath = ltrim(str_replace($root, '', $file), '/');

                foreach (self::PAYMENT_CLASSES as $cls) {
                    if (preg_match('/\b' . preg_quote($cls, '/') . '\b/', $content)) {
                        $violations[] = "{$relPath} references '{$cls}' — non-payment modules must not import payment roots";
                    }
                }
            }
        }

        $this->assertSame(
            [],
            $violations,
            "检出非支付模块→PaymentOperations 反向依赖：\n" . implode("\n", $violations)
        );
    }

    public function testPaymentOperationsToVoucherLifecycleIsTheOnlyAllowedDirection(): void
    {
        // Historic unmanaged notify still creates a voucher after managed confirmation returns false.
        $paymentOperationsDir = dirname(__DIR__, 2) . '/core/modules/PaymentOperations';
        $found = false;
        foreach (glob($paymentOperationsDir . '/*.php') as $file) {
            $content = (string) file_get_contents($file);
            if (strpos($content, 'VoucherService::createVoucher') !== false) {
                $found = true;
                break;
            }
        }
        $this->assertTrue(
            $found,
            'PaymentOperations root → VoucherLifecycle 合法方向消失；'
            . '若因架构演进应同步更新 LayerDependencyTest 与 AGENTS.md'
        );
    }
}
