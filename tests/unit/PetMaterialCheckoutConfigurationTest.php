<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';

final class PetMaterialCheckoutConfigurationTest extends TestCase
{
    private array $previous;

    protected function setUp(): void
    {
        $this->previous = EnvConfig::all();
        EnvConfig::setForTesting(['ENV' => 'production']);
    }

    protected function tearDown(): void
    {
        EnvConfig::setForTesting($this->previous);
    }

    public function testMissingProductionConfigurationRejectsBeforeAnyPersistence(): void
    {
        $db = new RecordingFakeDatabase(['id' => 1]);
        try {
            (new PetMaterialDelivery($db))->createAwaitingPayment('20261018000000abcdef12', 'standard', '13800138000', [
                'species' => 'CAT', 'description' => '测试', 'contact_name' => '测试用户',
                'contact_phone' => '13800138000', 'photos' => ['https://example.invalid/photo.jpg'],
            ], false, 'owner');
            self::fail('Unconfigured checkout must not reach provider admission');
        } catch (RuntimeException $error) {
            self::assertSame('pet material delivery configuration is unavailable', $error->getMessage());
        }
        self::assertSame([], $db->queries);
        self::assertSame([], $db->inserts);
        self::assertSame([], $db->updates);
    }

    public function testAnonymousCheckoutAlsoRequiresApprovedClaimSmsConfiguration(): void
    {
        foreach (['PET_MATERIAL_COS_SECRET_ID', 'PET_MATERIAL_COS_SECRET_KEY', 'PET_MATERIAL_COS_REGION',
            'PET_MATERIAL_COS_BUCKET', 'PET_MATERIAL_DOWNLOAD_SECRET', 'PET_MATERIAL_CLAIM_SECRET'] as $key) {
            EnvConfig::override($key, 'test-only');
        }
        EnvConfig::override('PET_MATERIAL_RENDERER_BIN', PHP_BINARY);
        self::assertSame(['ready' => true, 'missing' => []], PetMaterialDelivery::checkoutConfiguration(false));
        self::assertSame(['ready' => false, 'missing' => ['delivery_claim_sms']], PetMaterialDelivery::checkoutConfiguration(true));
        $example = (string) file_get_contents(APP_ROOT . '/.env.php.example');
        EnvConfig::override('SMS_PROVIDER', 'tencent');
        foreach (['SMS_TENCENT_SECRET_ID', 'SMS_TENCENT_SECRET_KEY', 'SMS_TENCENT_SDK_APP_ID',
            'SMS_TENCENT_SIGN_NAME', 'SMS_TENCENT_TEMPLATE_DELIVERY_CLAIM_OTP'] as $key) {
            self::assertStringContainsString("'{$key}'", $example);
            if ($key === 'SMS_TENCENT_TEMPLATE_DELIVERY_CLAIM_OTP') {
                EnvConfig::override($key, '');
                self::assertFalse(PetMaterialDelivery::checkoutConfiguration(true)['ready']);
                self::assertTrue(PetMaterialDelivery::checkoutConfiguration(false)['ready']);
            }
            EnvConfig::override($key, 'test-only');
        }
        self::assertSame(['ready' => true, 'missing' => []], PetMaterialDelivery::checkoutConfiguration(true));
        EnvConfig::override('PET_MATERIAL_RENDERER_BIN', '/does-not-exist');
        self::assertContains('PET_MATERIAL_RENDERER_BIN', PetMaterialDelivery::checkoutConfiguration()['missing']);
    }

    public function testConfigurationLossDoesNotDiscardExistingVerifiedPayment(): void
    {
        $db = new RecordingFakeDatabase(['id' => 7, 'status' => 'awaiting_payment', 'current_version' => 1]);
        $result = (new PetMaterialDelivery($db))->confirmVerifiedPaymentIfManaged('20261018000000abcdef12');
        self::assertTrue($result['started']);
        self::assertCount(3, $db->inserts);
    }
}
