<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/AccountController.php';
require_once APP_ROOT . '/controllers/BuyController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

final class MaterialOrderRecoveryTest extends TestCase
{
    private const ORDER = '20261216121212abcdef1234567890';
    private const PHONE = '13800138000';

    protected function setUp(): void
    {
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_SESSION = $_GET = $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger';
    }

    protected function tearDown(): void
    {
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }

    public function testMyPageHasIndependentRecoveryEvenWithNoOrders(): void
    {
        $html = View::renderPartial('pages/account/settings', [
            'accountProjectionPage' => AccountPageProjection::build([], [], false, '', []),
        ]);
        self::assertStringContainsString('找回已付订单', $html);
        self::assertStringContainsString('name="order_number"', $html);
        self::assertStringContainsString('name="phone"', $html);
        self::assertStringContainsString('autocomplete="one-time-code"', $html);
        $routes = (string) file_get_contents(APP_ROOT . '/config/routes/account.php');
        foreach (['request', 'verify'] as $step) {
            self::assertStringContainsString('/app/user/materials/recover/' . $step, $html);
            self::assertStringContainsString("post('/user/materials/recover/{$step}', 'Account@{$step}MaterialRecoveryOtp'", $routes);
        }
    }

    public function testPaidReceiptWithNoRecoveryProofStillOffersOrderNumberAndSupport(): void
    {
        $controller = new class(new Request()) extends BuyController {
            protected function petMaterialClaim()
            {
                throw new RuntimeException('proof unavailable');
            }

            public function receipt(string $status, string $order): Response
            {
                return $this->renderPetMaterialDeliverySuccess($status, str_repeat('a', 32), $order);
            }
        };
        $response = $controller->receipt(PetMaterialDelivery::GENERATING, self::ORDER);
        $body = $this->content($response);
        self::assertStringContainsString('>' . self::ORDER . '</span>', $body);
        self::assertStringContainsString('复制订单号', $body);
        self::assertStringContainsString('找回已付订单', $body);
        self::assertStringContainsString('客服', $body);
        self::assertStringNotContainsString('data-claim-endpoint', $body);
        $headers = wxc_test_accessible(new ReflectionProperty(Response::class, 'headers'))->getValue($response);
        self::assertSame('no-store', $headers['Cache-Control']);
        self::assertSame('no-referrer', $headers['Referrer-Policy']);
        foreach ([PetMaterialDelivery::AWAITING_PAYMENT, PetMaterialDelivery::REFUNDED] as $status) {
            self::assertStringNotContainsString('找回已付订单', $this->content($controller->receipt($status, self::ORDER)));
        }
    }

    public function testFreshWechatSessionNeedsOriginalPhoneOtpAndCanClaimOnlyOnce(): void
    {
        self::assertTrue(method_exists(AccountController::class, 'requestMaterialRecoveryOtp'));
        $db = new RecordingFakeDatabase();
        $db->setRowProvider(static function (string $sql, array $params) use ($db): ?array {
            if (strpos($sql, 'FROM wx_users') !== false) {
                return ['id' => 1];
            }
            if (strpos($sql, 'FROM wx_pet_deliveries') !== false) {
                $matches = array_slice($params, 0, 2) === [self::ORDER, self::PHONE];
                return $matches && !in_array('update:wx_pet_deliveries', $db->calls, true) ? ['id' => 71] : null;
            }
            if (strpos($sql, 'SELECT id, otp_hash') !== false) {
                foreach ($db->inserts as $insert) {
                    if ($insert['table'] === 'wx_pet_delivery_binding_candidates') {
                        return array_merge($insert['data'], ['id' => 1, 'sent_at' => date('Y-m-d H:i:s')]);
                    }
                }
            }
            return null;
        });
        $sent = [];
        $claim = new PetMaterialClaim($db, static function (string $phone, string $otp) use (&$sent): array {
            $sent[$phone] = $otp;
            return ['success' => true];
        }, 'test-secret');
        $facts = ['order_number' => self::ORDER, 'phone' => self::PHONE];
        $request = 'requestMaterialRecoveryOtp';
        $verify = 'verifyMaterialRecoveryOtp';
        foreach ([$request, $verify] as $method) {
            self::assertSame(401, $this->post($claim, $method, $facts, null)[0]);
        }
        $miss = $this->post($claim, $request, ['phone' => '13900139000'] + $facts);
        self::assertSame([], $sent);
        $hit = $this->post($claim, $request, $facts);
        self::assertSame($miss, $hit);
        self::assertSame(200, $hit[0]);
        self::assertStringNotContainsString(self::PHONE, $hit[1]);
        self::assertStringNotContainsString(self::ORDER, $hit[1]);
        self::assertArrayHasKey(self::PHONE, $sent);
        $valid = $facts + ['otp' => $sent[self::PHONE]];
        $bad = $this->post($claim, $verify, $facts + ['otp' => '000000']);
        self::assertSame(422, $bad[0]);
        self::assertSame($bad, $this->post($claim, $verify, ['phone' => '13900139000'] + $valid));
        self::assertSame($bad, $this->post($claim, $verify, $valid, 'other-wechat'));
        self::assertNotContains('update:wx_pet_deliveries', $db->calls);
        self::assertSame(200, $this->post($claim, $verify, $valid)[0]);
        self::assertSame($bad, $this->post($claim, $verify, $valid));
        $sent = [];
        self::assertSame($miss, $this->post($claim, $request, $facts));
        self::assertSame([], $sent);
        $writes = array_values(array_filter($db->updates, static fn(array $row): bool => $row['table'] === 'wx_pet_deliveries'));
        self::assertCount(1, $writes);
        self::assertSame(['owner_openid' => 'current-wechat'], $writes[0]['data']);
        self::assertSame('id = ? AND owner_openid IS NULL', $writes[0]['where']);
    }

    private function post(PetMaterialClaim $claim, string $method, array $post, ?string $openid = 'current-wechat'): array
    {
        $_POST = $post + ['csrf_token' => CsrfProtection::refreshToken()];
        $controller = new class(new Request()) extends AccountController {
            public PetMaterialClaim $claim;
            public ?string $openid;
            public array $limits = [];

            protected function getOpenId(): ?string
            {
                return $this->openid;
            }

            protected function materialClaim()
            {
                return $this->claim;
            }

            protected function rateLimit(string $key, int $limit = 10, int $window = 60): ?Response
            {
                $this->limits[] = [$key, $limit, $window];
                return null;
            }
        };
        $controller->claim = $claim;
        $controller->openid = $openid;
        $response = $controller->{$method}();
        if ($openid !== null) {
            $limit = $method === 'requestMaterialRecoveryOtp' ? ['material_claim_request', 3, 600] : ['material_claim_verify', 10, 600];
            self::assertSame([$limit], $controller->limits);
        }
        return [wxc_test_accessible(new ReflectionProperty(Response::class, 'statusCode'))->getValue($response), $this->content($response)];
    }

    private function content(Response $response): string
    {
        return wxc_test_accessible(new ReflectionProperty(Response::class, 'content'))->getValue($response);
    }
}
