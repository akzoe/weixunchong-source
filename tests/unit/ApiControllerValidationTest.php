<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/ApiController.php';

/**
 * ApiController::validate 校验分发契约。
 *
 * 覆盖盲区：/api/validate 是前台内联校验（手机号/订单号/券码）的公开 JSON 端点，
 * 但 ApiController 无专属行为测试——别名归一（normalizeValidationType）与校验器分发
 * （VALIDATORS 常量）此前只被宽泛契约扫到。别名错配或校验器接错（如 phone 值走了订单号
 * 校验器）不会在任何阶段报错。本测试钉死两件事：① 别名归一表；② 每个受支持 type 分发到
 * 正确校验器（用已知合法/非法样本验证路由正确性）。纯逻辑，不触库/CSRF/限流。
 */
final class ApiControllerValidationTest extends TestCase
{
    /** @return array<string,array{0:string,1:string}> */
    public static function aliasProvider(): array
    {
        return [
            'contact_phone→phone'   => ['contact_phone', 'phone'],
            'mobile→phone'          => ['mobile', 'phone'],
            'phone_number→phone'    => ['phone_number', 'phone'],
            'order→order_number'    => ['order', 'order_number'],
            'voucher→voucher_code'  => ['voucher', 'voucher_code'],
            'canonical passthrough' => ['order_number', 'order_number'],
            'uppercase normalized'  => ['PHONE', 'phone'],
            'trim + case'           => ['  Order  ', 'order_number'],
            'unknown passthrough'   => ['nickname', 'nickname'],
            'empty passthrough'     => ['', ''],
        ];
    }

    /**
     * @dataProvider aliasProvider
     */
    public function testNormalizeValidationTypeMapsAliases(string $input, string $expected): void
    {
        $m = wxc_test_accessible(new ReflectionMethod(ApiController::class, 'normalizeValidationType'));
        $m->setAccessible(true);
        self::assertSame($expected, $m->invoke(null, $input), "别名归一 {$input} 应得 {$expected}");
    }

    /** @return array<string,array<int,mixed>> {type, value, expectedValid} */
    public static function dispatchProvider(): array
    {
        return [
            'phone valid'          => ['phone', '13800138000', true],
            'phone invalid len'    => ['phone', '138', false],
            'phone invalid prefix' => ['phone', '12800138000', false],
            'order valid 18d'      => ['order_number', '200101010101010101', true],
            'order valid hex'      => ['order_number', '20260701153000abcdef01', true],
            'order invalid'        => ['order_number', 'not-an-order', false],
            'voucher valid'        => ['voucher_code', 'XCABCDEFGH', true],
            'voucher invalid case' => ['voucher_code', 'xcabcdefgh', false],
            'voucher invalid len'  => ['voucher_code', 'XC123', false],
        ];
    }

    /**
     * @dataProvider dispatchProvider
     */
    public function testValidatorsDispatchToCorrectChecker(string $type, string $value, bool $expectedValid): void
    {
        $validators = (new ReflectionClass(ApiController::class))
            ->getReflectionConstant('VALIDATORS')
            ->getValue();

        self::assertArrayHasKey($type, $validators, "type {$type} 须在 VALIDATORS 分发表内");
        $result = call_user_func($validators[$type], $value);
        self::assertSame($expectedValid, $result, "type={$type} value={$value} 的校验结果错——可能分发到了错误校验器");
    }

    public function testSupportedValidationTypesAreExactlyThreeKnownFields(): void
    {
        $validators = (new ReflectionClass(ApiController::class))
            ->getReflectionConstant('VALIDATORS')
            ->getValue();

        // 严格钉死受支持集合：新增/删改校验类型须同步测试，防悄悄扩面（暴露非预期字段校验）。
        $keys = array_keys($validators);
        sort($keys);
        self::assertSame(['order_number', 'phone', 'voucher_code'], $keys, 'VALIDATORS 支持集合须恰为 phone/order_number/voucher_code');

        foreach ($validators as $type => $callable) {
            self::assertIsCallable($callable, "校验器 {$type} 须为可调用");
        }
    }

    public function testValidateRejectsWhenEitherTypeOrValueIsEmpty(): void
    {
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        // type 有值但 value 空：|| 短路语义必须拒绝（&& mutant 会放进校验器拿 200）
        $_POST = ['csrf_token' => CsrfProtection::refreshToken(), 'type' => 'phone', 'value' => ''];
        $controller = new ApiControllerValidateDouble(new Request());
        $response = $controller->validate([]);
        $payload = json_decode((string) wxc_test_accessible(new ReflectionProperty(Response::class, 'content'))->getValue($response), true);

        self::assertSame(400, $this->statusOf($response));
        self::assertSame('请补充要校验的内容', $payload['message'] ?? '');
        self::assertSame([['api_validate', 20]], $controller->rateLimitCalls);

        // value 有值但 type 空
        $_POST = ['csrf_token' => CsrfProtection::refreshToken(), 'type' => '', 'value' => '13800138000'];
        $second = new ApiControllerValidateDouble(new Request());
        $secondResponse = $second->validate([]);
        self::assertSame(400, $this->statusOf($secondResponse));

        // 两者齐 → 走校验器
        $_POST = ['csrf_token' => CsrfProtection::refreshToken(), 'type' => 'phone', 'value' => '13800138000'];
        $third = new ApiControllerValidateDouble(new Request());
        $thirdResponse = $third->validate([]);
        $thirdPayload = json_decode((string) wxc_test_accessible(new ReflectionProperty(Response::class, 'content'))->getValue($thirdResponse), true);
        self::assertSame(200, $this->statusOf($thirdResponse));
        self::assertTrue((bool) ($thirdPayload['data']['valid'] ?? $thirdPayload['valid'] ?? false));
    }

    use ReadsTestResponse;
}

final class ApiControllerValidateDouble extends ApiController
{
    /** @var list<array{0:string,1:int}> */
    public array $rateLimitCalls = [];

    protected function rateLimit(string $key, int $limit = 10, int $window = 60): ?Response
    {
        $this->rateLimitCalls[] = [$key, $limit];
        return null;
    }
}
