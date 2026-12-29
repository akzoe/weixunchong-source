<?php

use PHPUnit\Framework\TestCase;

/**
 * FE-01 / W7-7 守护：OrderBenefitService::buildBenefitsList 中的 desc 字段会被
 * views/pages/order/detail.php 按 raw HTML 输出（绕过 View::e()），任何用户可控字段
 * 出现在该方法源码内即构成 Stored XSS。本测试静态扫描源码、命中即 fail。
 *
 * 契约 PHPDoc 见 core/modules/OrderBenefits/OrderBenefitService.php buildBenefitsList / benefitCatalog。
 */
final class OrderBenefitServiceXssContractTest extends TestCase
{
    /** @var string */
    private static $sourceWindow = '';

    public static function setUpBeforeClass(): void
    {
        $path = __DIR__ . '/../../core/modules/OrderBenefits/OrderBenefitService.php';
        $full = file_get_contents($path);
        self::assertNotFalse($full, 'OrderBenefitService.php must be readable');

        $lines = file($path);
        self::assertIsArray($lines, 'OrderBenefitService.php must be readable as lines');
        foreach (['buildBenefitsList', 'benefitCatalog'] as $methodName) {
            try {
                $method = wxc_test_accessible(new ReflectionMethod(OrderBenefitService::class, $methodName));
                self::$sourceWindow .= implode('', array_slice(
                    $lines,
                    $method->getStartLine() - 1,
                    $method->getEndLine() - $method->getStartLine() + 1
                ));
            } catch (ReflectionException $e) {
                self::$sourceWindow = $full;
                break;
            }
        }
    }

    /** @return array<string, array{0:string}> */
    public static function forbiddenUserFieldsProvider(): array
    {
        return [
            'pay_petname'        => ['pay_petname'],
            'pay_name'           => ['pay_name'],
            'pay_lostarea'       => ['pay_lostarea'],
            'pay_lostlocation'   => ['pay_lostlocation'],
            'pay_content'        => ['pay_content'],
            'pay_furcolor'       => ['pay_furcolor'],
            'pay_petsize'        => ['pay_petsize'],
            'pay_pettype'        => ['pay_pettype'],
            'pay_petsex'         => ['pay_petsex'],
            'pay_photos'         => ['pay_photos'],
            'pay_number'         => ['pay_number'],
            'aftersales_request' => ['aftersales_request'],
            'aftersales_response' => ['aftersales_response'],
        ];
    }

    /** @dataProvider forbiddenUserFieldsProvider */
    public function testBuildBenefitsListMustNotReferenceUserControlledField(string $field): void
    {
        $this->assertStringNotContainsString(
            $field,
            self::$sourceWindow,
            "buildBenefitsList() 严禁引用用户可控字段 '$field'：desc 字段以 raw HTML 渲染，任何用户输入会立即变成 Stored XSS。如确需展示用户数据，必须经 view 端 View::e() 转义后再渲染，不得拼入 desc。"
        );
    }
}
