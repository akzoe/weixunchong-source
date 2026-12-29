<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/AccountController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

final class AccountControllerMaterialsHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/user/materials';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        parent::tearDown();
    }

    public function testPaidGuideMatchesSpeciesAndPaymentEvidence(): void
    {
        foreach ([
            ['DOG', 'public', 198, 'FindMyDog'],
            ['cat', 'expired', 138, 'FindMyCat'],
            ['OTHER', 'generating', 138, 'FindMyPet'],
            ['CAT', 'refunded', 138, null],
            ['CAT', 'awaiting_payment', null, null],
            ['DOG', 'ready_private', null, null],
        ] as [$species, $status, $amount, $guide]) {
            $stubs = $this->controller();
            $stubs->delivery->workspace = ['kind' => 'workspace', 'deliveries' => [[
                'delivery_id' => 31, 'version_number' => 1, 'pet_name' => '豆豆', 'status' => $status, 'status_label' => $status,
                'plan_type' => $amount === 198 ? 'enhanced' : 'standard', 'species' => $species, 'paid_amount' => $amount,
            ]]];
            $_GET = ['claim_recovery' => str_repeat('ab', 16)];
            $html = $this->httpBody((new AccountControllerMaterialsDouble(
                new Request(), $stubs->delivery, $stubs->claim, $stubs->refund
            ))->materials());
            if ($guide === null) {
                self::assertStringNotContainsString('public/ebook/', $html);
            } else {
                self::assertStringContainsString('public/ebook/' . $guide . '.pdf', $html);
                self::assertSame(1, substr_count($html, 'public/ebook/'));
                self::assertStringContainsString($amount === 198 ? '高级版' : '标准版', $html);
            }
        }
    }

    public function testHiddenContactSuccessorDoesNotOfferIneffectiveContactChoice(): void
    {
        $stubs = $this->controller();
        $stubs->delivery->workspace = ['kind' => 'workspace', 'deliveries' => [[
            'delivery_id' => 37, 'version_number' => 2, 'pet_name' => '豆豆',
            'status_label' => '公开中（已隐藏电话）', 'status' => PetMaterialDelivery::CONTACT_HIDDEN,
            'action_token' => 'test-owner-token', 'pending_update' => true, 'pending_ready' => true,
            'expires_at' => '2027-05-12 17:00:00',
        ]]];
        $_GET = ['claim_recovery' => str_repeat('ab', 16)];
        $html = $this->httpBody((new AccountControllerMaterialsDouble(
            new Request(), $stubs->delivery, $stubs->claim, $stubs->refund
        ))->materials());
        self::assertStringContainsString('2027-05-12 17:00:00', $html);
        self::assertStringContainsString('公开此版本', $html);
        self::assertStringNotContainsString('name="share_contact"', $html);
        self::assertStringContainsString('新版仍隐藏联系方式', $html);
    }

    public function testPublicManagementActionsStayInsideOneAccessibleDisclosure(): void
    {
        $stubs = $this->controller();
        $stubs->delivery->workspace = ['kind' => 'workspace', 'deliveries' => [[
            'delivery_id' => 37, 'version_number' => 1, 'pet_name' => '豆豆',
            'status_label' => '公开中', 'status' => PetMaterialDelivery::PUBLIC,
            'action_token' => 'test-owner-token', 'public_contact_enabled' => true,
            'pending_update' => true, 'downloads' => ['page' => 'test-download'],
        ]]];
        $_GET = ['claim_recovery' => str_repeat('ab', 16)];
        $html = $this->httpBody((new AccountControllerMaterialsDouble(
            new Request(), $stubs->delivery, $stubs->claim, $stubs->refund
        ))->materials());
        $document = new DOMDocument();
        $prior = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($prior);
        $xpath = new DOMXPath($document);
        $details = $xpath->query('//details[@data-material-public-controls]');
        self::assertSame(1, $details->length);
        self::assertFalse($details->item(0)->hasAttribute('open'));
        self::assertSame(1, $xpath->query('./summary', $details->item(0))->length);
        $buttons = $xpath->query('.//button[@form]', $details->item(0));
        self::assertSame(4, $buttons->length);
        foreach ($buttons as $button) {
            $id = $button->getAttribute('form');
            $forms = $xpath->query('.//form[@id="' . $id . '"]', $details->item(0));
            self::assertSame(1, $forms->length, $id);
            self::assertSame('/app/user/materials/public', $forms->item(0)->getAttribute('action'));
            self::assertSame(1, $xpath->query('./button', $button->parentNode)->length);
            self::assertSame(1, $xpath->query('.//input[@name="csrf_token"]', $forms->item(0))->length);
        }
    }

    public function testPrivateFailedSuccessorExposesWithdrawWithoutPublicCloseActions(): void
    {
        $stubs = $this->controller();
        $stubs->delivery->workspace = ['kind' => 'workspace', 'deliveries' => [[
            'delivery_id' => 37, 'version_number' => 2, 'pet_name' => '豆豆',
            'status_label' => '生成遇到问题', 'status' => PetMaterialDelivery::GENERATION_FAILED,
            'action_token' => 'test-owner-token', 'pending_update' => true,
        ]]];
        $_GET = ['claim_recovery' => str_repeat('ab', 16)];
        $html = $this->httpBody((new AccountControllerMaterialsDouble(
            new Request(), $stubs->delivery, $stubs->claim, $stubs->refund
        ))->materials());

        self::assertStringContainsString('name="action" value="withdraw_update"', $html);
        self::assertStringContainsString('撤回未发布更新', $html);
        self::assertStringNotContainsString('name="action" value="close"', $html);
        self::assertStringNotContainsString('name="action" value="recovered"', $html);
    }

    public function testSettingsRendersUserCenterAndProjectionFailureFallback(): void
    {
        $ok = new RecordingFakeDatabase(
            ['username' => '小明', 'avatar_url' => '', 'admin_role' => ''],
            []
        );
        $html = $this->httpBody($this->withFakeDatabase($ok, function (): Response {
            $stubs = $this->controller();
            return (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->settings();
        }));
        // #407 基线：「用户中心」统一为「我的」。
        self::assertStringContainsString('>我的</h1>', $html);
        self::assertStringContainsString('小明', $html);
        self::assertStringNotContainsString('刷新账户记录', $html);
        self::assertStringNotContainsString('account-task-panel', $html);
        self::assertStringContainsString('noindex,nofollow', $html);

        $admin = new RecordingFakeDatabase(
            ['username' => '管', 'avatar_url' => '', 'admin_role' => 'admin'],
            []
        );
        $adminHtml = $this->httpBody($this->withFakeDatabase($admin, function (): Response {
            $stubs = $this->controller();
            return (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->settings();
        }));
        self::assertStringContainsString('/app/admin/index.php', $adminHtml);
        self::assertDoesNotMatchRegularExpression('/\/app\/admin\/index\.php\?(?!dt_)/', $adminHtml);

        $down = new RecordingFakeDatabase(
            ['username' => '小明', 'avatar_url' => '', 'admin_role' => ''],
            static function () {
                throw new RuntimeException('projection down');
            }
        );
        $failed = $this->httpBody($this->withFakeDatabase($down, function (): Response {
            $stubs = $this->controller();
            return (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->settings();
        }));
        self::assertStringContainsString('刷新账户记录', $failed);
        self::assertStringContainsString('role="alert"', $failed);
    }

    public function testMaterialsRendersWorkspaceAndStripsRefundedPrivateFacts(): void
    {
        $controller = $this->controller();
        $controller->delivery->workspace = [
            'kind' => 'workspace',
            'deliveries' => [
                [
                    'delivery_id' => 3,
                    'version_number' => 1,
                    'pet_name' => 'Mochi',
                    'status_label' => '可查看',
                    'status' => PetMaterialDelivery::READY_PRIVATE,
                    'action_token' => 'keep-me',
                    'aftersales_token' => 'as',
                    'downloads' => ['poster' => 'dl1'],
                    'public_url' => '/p/x',
                    'public_contact_enabled' => true,
                    'expires_at' => 'soon',
                    'recovery' => ['label' => '催促', 'message' => '可催', 'can_request' => true],
                ],
                [
                    'delivery_id' => 4,
                    'version_number' => 2,
                    'pet_name' => 'Refunded',
                    'status_label' => '已退款',
                    'status' => PetMaterialDelivery::REFUNDED,
                    'action_token' => 'hide-me',
                    'aftersales_token' => 'as2',
                    'downloads' => ['poster' => 'dl2'],
                    'public_url' => '/p/y',
                    'public_contact_enabled' => true,
                    'expires_at' => 'gone',
                ],
            ],
        ];
        $controller->refund->byId = [
            3 => ['kind' => 'none'],
            4 => ['kind' => 'refund', 'label' => '退款', 'message' => '已完成'],
        ];
        $_GET = [
            'n' => 'not-an-order',
            'claim_checkout' => 'zz',
            'claim_recovery' => str_repeat('ab', 16),
            'download' => 'failed',
        ];

        $response = (new AccountControllerMaterialsDouble(new Request(), $controller->delivery, $controller->claim, $controller->refund))->materials();
        $html = $this->httpBody($response);

        self::assertSame(200, $this->httpStatus($response));
        self::assertStringContainsString('我的素材', $html);
        self::assertStringContainsString('noindex,nofollow', $html);
        self::assertStringContainsString('下载链接已失效', $html);
        self::assertStringContainsString('Mochi', $html);
        self::assertStringContainsString('Refunded', $html);
        self::assertStringContainsString('退款', $html);
        // attachOwnerRefunds：已退款交付的私密字段（action_token 等）必须从 workspace 剥掉
        self::assertStringNotContainsString('hide-me', $html);
        self::assertStringNotContainsString('dl2', $html);
        self::assertStringContainsString('name="recovery_id"', $html);
        self::assertStringNotContainsString('name="checkout_id"', $html);
        self::assertStringContainsString(str_repeat('ab', 16), $html);
        self::assertStringNotContainsString('zz', $html);
        // L391/392 Coalesce：ownerProjection 必须收到真实 delivery_id/version_number
        self::assertSame([[3, 1, 'oOwner'], [4, 2, 'oOwner']], $controller->refund->calls);
        self::assertSame('no-store', $this->httpHeaders($response)['Cache-Control'] ?? '');
        self::assertSame('no-referrer', $this->httpHeaders($response)['Referrer-Policy'] ?? '');
        self::assertNull($controller->delivery->requestedOrder);
    }

    public function testMaterialsRendersChinesePurposeNamesForDownloadEntries(): void
    {
        // #472：下载入口展示中文用途，内部 page/phone/a4 键名不出现在链接名上。
        $stubs = $this->controller();
        $stubs->delivery->workspace = [
            'kind' => 'workspace',
            'deliveries' => [
                [
                    'delivery_id' => 3,
                    'version_number' => 1,
                    'pet_name' => '豆豆',
                    'status_label' => '素材已就绪',
                    'status' => PetMaterialDelivery::READY_PRIVATE,
                    'downloads' => ['page' => 't1', 'phone' => 't2', 'a4' => 't3'],
                ],
            ],
        ];
        $_GET = ['workspace' => '1', 'claim_recovery' => str_repeat('ab', 16)];

        $html = $this->httpBody(
            (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->materials()
        );

        foreach (['专属网页', '手机海报', 'A4可打印海报'] as $label) {
            self::assertStringContainsString($label, $html);
        }
        foreach (['page 素材', 'phone 素材', 'a4 素材'] as $internalName) {
            self::assertStringNotContainsString($internalName, $html);
        }
        // 读屏链接名须能区分到「哪一笔、哪种素材」
        self::assertStringContainsString('aria-label="下载豆豆的手机海报"', $html);
        self::assertStringContainsString('/app/user/materials/download?t=t2', $html);
    }

    public function testMaterialsGeneratingCardOffersQuietGuidanceAndRefresh(): void
    {
        // #474：正在生成卡给不承诺时长的安静指引 + 明确的可刷新动作；
        // 不造百分比，其余状态各自保留唯一主行动、不互伪装。
        $stubs = $this->controller();
        $stubs->delivery->workspace = [
            'kind' => 'workspace',
            'deliveries' => [
                [
                    'delivery_id' => 3,
                    'version_number' => 1,
                    'pet_name' => '豆豆',
                    'status_label' => '正在生成',
                    'status' => PetMaterialDelivery::GENERATING,
                    'aftersales_token' => 'as1',
                ],
                [
                    'delivery_id' => 4,
                    'version_number' => 1,
                    'pet_name' => '花花',
                    'status_label' => '生成遇到问题',
                    'status' => PetMaterialDelivery::GENERATION_FAILED,
                    'aftersales_token' => 'as2',
                    'action_token' => 'at2',
                    'recovery' => ['label' => '未催促', 'message' => '素材生成暂时失败。可催促加急处理。', 'can_request' => true],
                ],
            ],
        ];
        $_GET = ['workspace' => '1', 'n' => '20260810120000abcdef12', 'claim_recovery' => str_repeat('ab', 16)];

        $html = $this->httpBody(
            (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->materials()
        );

        self::assertStringContainsString('无需停留在本页', $html);
        self::assertSame(1, substr_count($html, '刷新查看进度'), '仅正在生成卡有刷新动作，失败卡不互伪装');
        self::assertStringContainsString('href="/app/user/materials?workspace=1&amp;n=20260810120000abcdef12"', $html);
        self::assertStringContainsString('催促加急处理', $html);
        self::assertStringContainsString('申请人工处理', $html);
    }

    public function testMaterialsSingleOwnedDeliveryDoesNotRequireHistoricalOrder(): void
    {
        $controller = $this->controller();
        $controller->delivery->activeOrders = ['20260604000000abcdef0a'];

        $response = $this->withFakeDatabase(new RecordingFakeDatabase(null), function () use ($controller): Response {
            return (new AccountControllerMaterialsDouble(new Request(), $controller->delivery, $controller->claim, $controller->refund))->materials();
        });

        self::assertSame(302, $this->httpStatus($response));
        self::assertSame('/app/order?n=20260604000000abcdef0a', $this->httpHeaders($response)['Location'] ?? '');
    }

    public function testExplicitClaimWorkspaceDoesNotRequireHistoricalOrderRecord(): void
    {
        $stubs = $this->controller();
        $_GET = ['workspace' => '1', 'n' => '20260604000000abcdef0a', 'claim_recovery' => str_repeat('ab', 16)];
        $response = $this->withFakeDatabase(new RecordingFakeDatabase(null), function () use ($stubs): Response {
            return (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->materials();
        });
        self::assertSame(200, $this->httpStatus($response));
        self::assertStringContainsString('我的素材', $this->httpBody($response));
        self::assertSame('20260604000000abcdef0a', $stubs->delivery->requestedOrder);
    }

    public function testMaterialsPublishedCardRedirectsToUniqueReadableOwnedOrder(): void
    {
        $controller = $this->controller();
        $controller->delivery->activeOrders = ['20260604000000abcdef0a'];

        $response = $this->withFakeDatabase(new RecordingFakeDatabase(['order_number' => '20260604000000abcdef0a']), function () use ($controller): Response {
            return (new AccountControllerMaterialsDouble(new Request(), $controller->delivery, $controller->claim, $controller->refund))->materials();
        });

        self::assertSame(302, $this->httpStatus($response));
        self::assertSame('/app/order?n=20260604000000abcdef0a', $this->httpHeaders($response)['Location'] ?? '');
    }

    public function testMaterialsGeneratingEntryRedirectsToInProgressListWhenSeveralOwned(): void
    {
        $controller = $this->controller();
        $controller->delivery->activeOrders = ['20260604000000abcdef08', '20260604000000abcdef0a', 'not-an-order'];

        $response = $this->withFakeDatabase(new RecordingFakeDatabase(['order_number' => 'any']), function () use ($controller): Response {
            return (new AccountControllerMaterialsDouble(new Request(), $controller->delivery, $controller->claim, $controller->refund))->materials();
        });

        self::assertSame(302, $this->httpStatus($response));
        self::assertSame('/app/orders?status=in_use', $this->httpHeaders($response)['Location'] ?? '');
    }

    public function testMaterialsSeveralOwnedDeliveriesIncludeClaimsWithoutHistoricalRows(): void
    {
        $controller = $this->controller();
        $controller->delivery->activeOrders = ['20260604000000abcdef08', '20260604000000abcdef0a'];
        $db = new RecordingFakeDatabase(static function ($sql, $params) {
            unset($sql);
            $order = (string) ($params[0] ?? '');
            return $order === '20260604000000abcdef0a' ? ['order_number' => $order] : null;
        });

        $response = $this->withFakeDatabase($db, function () use ($controller): Response {
            return (new AccountControllerMaterialsDouble(new Request(), $controller->delivery, $controller->claim, $controller->refund))->materials();
        });

        self::assertSame('/app/orders?status=in_use', $this->httpHeaders($response)['Location'] ?? '');
    }

    public function testLegacyWorkspaceFlagWithoutClaimCannotCreateASecondOrderSurface(): void
    {
        $stubs = $this->controller();
        $stubs->delivery->activeOrders = ['202607281234567890'];
        $_GET = ['workspace' => '1'];
        $response = (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->materials();
        self::assertSame(302, $this->httpStatus($response));
        self::assertSame('/app/order?n=202607281234567890', $this->httpHeaders($response)['Location'] ?? '');
    }

    public function testMaterialsEmptyListRedirectsToInProgressOrders(): void
    {
        $stubs = $this->controller();
        $response = $this->withFakeDatabase(new RecordingFakeDatabase(null), function () use ($stubs): Response {
            return (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->materials();
        });

        self::assertSame(302, $this->httpStatus($response));
        self::assertSame('/app/orders?status=in_use', $this->httpHeaders($response)['Location'] ?? '');
    }

    public function testMaterialsForwardsOwnedOrderNumberToOrderDetail(): void
    {
        $stubs = $this->controller();
        $stubs->delivery->activeOrders = ['202607281234567890', '20260604000000abcdef0a'];
        $_GET = ['n' => '202607281234567890'];
        $response = $this->withFakeDatabase(new RecordingFakeDatabase(['order_number' => '202607281234567890']), function () use ($stubs): Response {
            return (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->materials();
        });
        self::assertSame('/app/order?n=202607281234567890', $this->httpHeaders($response)['Location'] ?? '');
        self::assertNull($stubs->delivery->requestedOrder);
    }

    public function testMaterialsOwnedQueryWithoutHistoricalRowStillOpensDetail(): void
    {
        $stubs = $this->controller();
        $stubs->delivery->activeOrders = ['202607281234567890'];
        $_GET = ['n' => '202607281234567890'];
        $response = $this->withFakeDatabase(new RecordingFakeDatabase(null), function () use ($stubs): Response {
            return (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->materials();
        });
        self::assertSame('/app/order?n=202607281234567890', $this->httpHeaders($response)['Location'] ?? '');
    }

    public function testMaterialsUsesActiveRecoveryWhenQueryIsEmpty(): void
    {
        $stubs = $this->controller();
        $stubs->claim->activeRecovery = str_repeat('cd', 16);
        $stubs->claim->throwOnActive = false;
        $_GET = [];

        $response = (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->materials();
        $html = $this->httpBody($response);

        self::assertStringContainsString(str_repeat('cd', 16), $html);
        self::assertSame('no-store', $this->httpHeaders($response)['Cache-Control'] ?? '');
    }

    public function testMaterialsIgnoresBrokenActiveRecoveryLookup(): void
    {
        $stubs = $this->controller();
        $stubs->claim->throwOnActive = true;
        $_GET = ['claim_checkout' => 'zz'];

        $response = $this->withFakeDatabase(new RecordingFakeDatabase(null), function () use ($stubs): Response {
            return (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->materials();
        });

        self::assertSame(302, $this->httpStatus($response));
        self::assertSame('/app/orders?status=in_use', $this->httpHeaders($response)['Location'] ?? '');
        self::assertStringNotContainsString('zz', (string) ($this->httpHeaders($response)['Location'] ?? ''));
    }

    public function testDownloadMaterialRedirectsToArtifactOrFailed(): void
    {
        $ok = $this->controller();
        $_GET = ['t' => 'good'];
        $okResponse = (new AccountControllerMaterialsDouble(new Request(), $ok->delivery, $ok->claim, $ok->refund))->downloadMaterial();
        self::assertSame(302, $this->httpStatus($okResponse));
        self::assertSame('https://cdn.example/file', $this->httpHeaders($okResponse)['Location'] ?? '');

        $fail = $this->controller();
        $fail->delivery->throwOnArtifact = true;
        $_GET = ['t' => 'bad'];
        $failResponse = (new AccountControllerMaterialsDouble(new Request(), $fail->delivery, $fail->claim, $fail->refund))->downloadMaterial();
        self::assertSame('/app/user/materials?download=failed', $this->httpHeaders($failResponse)['Location'] ?? '');
    }

    public function testDownloadMaterialFailureKeepsOwnerOrderContextWhenTokenAuthentic(): void
    {
        // #477：验签成立且属主可解析 → 回到该单工作区保上下文+明确重试；
        // 签名无效、属主不可安全求得或解析故障 → 保守公共恢复页。
        $resolved = $this->controller();
        $resolved->delivery->throwOnArtifact = true;
        $resolved->delivery->downloadOrderNumber = '20260810120000abcdef12';
        $_GET = ['t' => 'expired-but-authentic'];
        $response = (new AccountControllerMaterialsDouble(new Request(), $resolved->delivery, $resolved->claim, $resolved->refund))->downloadMaterial();
        self::assertSame(
            '/app/order?n=20260810120000abcdef12&download=failed',
            $this->httpHeaders($response)['Location'] ?? ''
        );

        $unresolved = $this->controller();
        $unresolved->delivery->throwOnArtifact = true;
        $_GET = ['t' => 'forged'];
        $fallback = (new AccountControllerMaterialsDouble(new Request(), $unresolved->delivery, $unresolved->claim, $unresolved->refund))->downloadMaterial();
        self::assertSame('/app/user/materials?download=failed', $this->httpHeaders($fallback)['Location'] ?? '');

        $down = $this->controller();
        $down->delivery->throwOnArtifact = true;
        $down->delivery->throwOnDownloadOrderResolve = true;
        $_GET = ['t' => 'anything'];
        $failed = (new AccountControllerMaterialsDouble(new Request(), $down->delivery, $down->claim, $down->refund))->downloadMaterial();
        self::assertSame('/app/user/materials?download=failed', $this->httpHeaders($failed)['Location'] ?? '');

        // 属主解析出的编号若不是合法订单号，不得被写进 URL（绝不信任不可安全求得的主体）
        $weird = $this->controller();
        $weird->delivery->throwOnArtifact = true;
        $weird->delivery->downloadOrderNumber = 'not-an-order';
        $_GET = ['t' => 'authentic'];
        $invalid = (new AccountControllerMaterialsDouble(new Request(), $weird->delivery, $weird->claim, $weird->refund))->downloadMaterial();
        self::assertSame('/app/user/materials?download=failed', $this->httpHeaders($invalid)['Location'] ?? '');
    }

    /**
     * @dataProvider publicActionProvider
     */
    public function testPublicMaterialActionDispatchesKnownActions(string $action, string $expectedCall, bool $hasPublicUrl): void
    {
        $stubs = $this->controller();
        $this->bootPost(['t' => 'tok', 'action' => $action, 'share_contact' => '1']);
        $response = (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->publicMaterialAction();
        $payload = $this->httpJson($response);

        self::assertSame(200, $this->httpStatus($response));
        self::assertTrue($payload['success']);
        self::assertSame($expectedCall, $stubs->delivery->lastCall);
        if (in_array($action, ['publish', 'reopen'], true)) {
            self::assertTrue($stubs->delivery->lastShareContact);
        }
        if ($hasPublicUrl) {
            self::assertSame('/p/pub1', $payload['public_url'] ?? '');
        } else {
            self::assertArrayNotHasKey('public_url', $payload);
        }
    }

    /** @return array<string,array{0:string,1:string,2:bool}> */
    public static function publicActionProvider(): array
    {
        return [
            'publish' => ['publish', 'publishForOwner', true],
            'reopen' => ['reopen', 'reopenForOwner', true],
            'hide_contact' => ['hide_contact', 'hidePublicContactForOwner', false],
            'close' => ['close', 'closePublicForOwner', false],
            'recovered' => ['recovered', 'markRecoveredForOwner', false],
        ];
    }

    public function testPublicMaterialActionRejectsUnknownAction(): void
    {
        $stubs = $this->controller();
        $this->bootPost(['t' => 'tok', 'action' => 'explode']);
        $response = (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->publicMaterialAction();
        $payload = $this->httpJson($response);

        self::assertSame(422, $this->httpStatus($response));
        self::assertFalse($payload['success']);
        self::assertSame('暂时无法更新公开状态，请刷新后重试。', $payload['message'] ?? '');
    }

    public function testPublicMaterialActionReturnsLoginJsonWhenUnauthenticated(): void
    {
        $stubs = $this->controller();
        $this->bootPost(['t' => 'tok', 'action' => 'publish']);
        $controller = new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund);
        $controller->openid = null;
        $response = $controller->publicMaterialAction();
        $payload = $this->httpJson($response);

        self::assertSame(401, $this->httpStatus($response));
        self::assertFalse($payload['success']);
        self::assertSame('登录已失效，请重新登录后继续。', $payload['message'] ?? '');
        self::assertSame('/app/login?return=%2Fapp%2Fuser%2Fmaterials', $payload['login_url'] ?? '');
    }

    public function testPublishWithoutShareContactDoesNotSharePhone(): void
    {
        $stubs = $this->controller();
        $this->bootPost(['t' => 'tok', 'action' => 'publish']);
        $response = (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->publicMaterialAction();
        self::assertTrue($this->httpJson($response)['success']);
        self::assertFalse($stubs->delivery->lastShareContact);
    }

    public function testClueActionAcceptsOwnerDecision(): void
    {
        $stubs = $this->controller();
        $this->bootPost(['t' => 'tok', 'clue_id' => '9', 'action' => 'helpful']);
        $controller = new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund);
        $controller->cluesStub = new AccountMaterialsCluesStub();
        $controller->cluesStub->actionResult = ['kind' => 'accepted', 'message' => '已标记有用'];
        $response = $controller->clueAction();
        $payload = $this->httpJson($response);

        self::assertSame(200, $this->httpStatus($response));
        self::assertTrue($payload['success']);
        self::assertSame('已标记有用', $payload['message']);
        self::assertSame([[3, 1, 'oOwner', 9, 'helpful']], $controller->cluesStub->actionCalls);
    }

    public function testClueActionReturns422WhenCluesRejectOrThrow(): void
    {
        $stubs = $this->controller();
        $this->bootPost(['t' => 'tok', 'clue_id' => '1', 'action' => 'spam']);
        $reject = new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund);
        $reject->cluesStub = new AccountMaterialsCluesStub();
        $reject->cluesStub->actionResult = ['kind' => 'rejected', 'message' => '线索不存在'];
        $rejected = $this->httpJson($reject->clueAction());
        self::assertFalse($rejected['success']);
        self::assertSame('线索不存在', $rejected['message']);

        $boom = $this->controller();
        $boom->delivery->throwOnRedeem = true;
        $this->bootPost(['t' => 'tok', 'clue_id' => '1', 'action' => 'helpful']);
        $failed = $this->httpJson(
            (new AccountControllerMaterialsDouble(new Request(), $boom->delivery, $boom->claim, $boom->refund))->clueAction()
        );
        self::assertFalse($failed['success']);
        self::assertSame('暂时无法处理这条线索，请刷新后重试。', $failed['message']);
    }

    public function testExpediteReportsRequestedAndDuplicate(): void
    {
        $first = $this->controller();
        $this->bootPost(['t' => 'tok']);
        $requested = (new AccountControllerMaterialsDouble(new Request(), $first->delivery, $first->claim, $first->refund))->requestMaterialExpedite();
        self::assertSame('已催促处理，请留意「我的」。', $this->httpJson($requested)['message'] ?? '');
        self::assertTrue($this->httpJson($requested)['success']);

        $again = $this->controller();
        $again->delivery->expediteRequested = false;
        $this->bootPost(['t' => 'tok']);
        $duplicate = (new AccountControllerMaterialsDouble(new Request(), $again->delivery, $again->claim, $again->refund))->requestMaterialExpedite();
        self::assertSame('已记录催促，请留意「我的」。', $this->httpJson($duplicate)['message'] ?? '');
        self::assertTrue($this->httpJson($duplicate)['success']);
    }

    public function testExpediteMapsDomainFailureTo422(): void
    {
        $stubs = $this->controller();
        $stubs->delivery->throwOnRedeem = true;
        $this->bootPost(['t' => 'bad']);
        $response = (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->requestMaterialExpedite();

        self::assertSame(422, $this->httpStatus($response));
        self::assertFalse($this->httpJson($response)['success']);
        self::assertSame('暂时无法提交催促，请稍后重试。', $this->httpJson($response)['message'] ?? '');
    }

    public function testMaterialUpdateCallsOwnerUpdateAndMapsFailure(): void
    {
        $ok = $this->controller();
        $this->bootPost(['t' => 'tok', 'lost_location' => '南门', 'update_reason' => '地点变更']);
        $response = (new AccountControllerMaterialsDouble(new Request(), $ok->delivery, $ok->claim, $ok->refund))->requestMaterialUpdate();
        $payload = $this->httpJson($response);

        self::assertSame(200, $this->httpStatus($response));
        self::assertTrue($payload['success']);
        self::assertSame('requestOwnerUpdate', $ok->delivery->lastCall);
        self::assertSame(['lost_location' => '南门'], $ok->delivery->lastOverlay);
        self::assertSame(2, $payload['version_number'] ?? 0);

        $fail = $this->controller();
        $fail->delivery->throwOnRedeem = true;
        $this->bootPost(['t' => 'bad', 'update_reason' => '地点变更']);
        $failed = (new AccountControllerMaterialsDouble(new Request(), $fail->delivery, $fail->claim, $fail->refund))->requestMaterialUpdate();
        self::assertSame(422, $this->httpStatus($failed));
        self::assertFalse($this->httpJson($failed)['success']);
    }

    /**
     * @dataProvider otpRequestProvider
     */
    public function testClaimOtpRequestMapsKinds(string $field, string $kind, int $status, string $message): void
    {
        $stubs = $this->controller();
        $stubs->claim->otpKind = $kind;
        $this->bootPost([$field => str_repeat('11', 16)]);
        $response = (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->requestMaterialClaimOtp();

        $payload = $this->httpJson($response);
        self::assertSame($status, $this->httpStatus($response));
        self::assertSame($status === 200, $payload['success']);
        self::assertSame($message, $payload['message'] ?? '');
        self::assertSame($field === 'recovery_id' ? 'requestOtpFromRecovery' : 'requestOtpFromCheckout', $stubs->claim->lastCall);
    }

    /** @return array<string,array{0:string,1:string,2:int,3:string}> */
    public static function otpRequestProvider(): array
    {
        return [
            'checkout sent' => ['checkout_id', 'otp_sent', 200, '验证码已发送，请在十分钟内完成认领。'],
            'recovery sms down' => ['recovery_id', 'sms_unavailable', 503, '验证码服务暂未配置，请稍后再试。'],
            'checkout unavailable' => ['checkout_id', 'unavailable', 422, '暂时无法处理，请核对信息后重试。'],
        ];
    }

    public function testClaimOtpRequestMapsThrownErrorToUnavailable(): void
    {
        $stubs = $this->controller();
        $stubs->claim->throwOnOtp = true;
        $this->bootPost(['checkout_id' => str_repeat('11', 16)]);
        $response = (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->requestMaterialClaimOtp();

        self::assertSame(422, $this->httpStatus($response));
        self::assertFalse($this->httpJson($response)['success']);
        self::assertSame('暂时无法处理，请核对信息后重试。', $this->httpJson($response)['message'] ?? '');
    }

    public function testVerifyClaimOtpMapsClaimedAndFailed(): void
    {
        $ok = $this->controller();
        $this->bootPost(['checkout_id' => str_repeat('11', 16), 'otp' => '123456']);
        $claimed = (new AccountControllerMaterialsDouble(new Request(), $ok->delivery, $ok->claim, $ok->refund))->verifyMaterialClaimOtp();
        self::assertSame(200, $this->httpStatus($claimed));
        self::assertTrue($this->httpJson($claimed)['success']);
        self::assertSame('认领成功，正在刷新我的素材。', $this->httpJson($claimed)['message'] ?? '');
        self::assertSame('claimFromCheckout', $ok->claim->lastCall);

        $recovery = $this->controller();
        $recovery->claim->claimKind = 'mismatch';
        $this->bootPost(['recovery_id' => str_repeat('22', 16), 'otp' => '000000']);
        $failed = (new AccountControllerMaterialsDouble(new Request(), $recovery->delivery, $recovery->claim, $recovery->refund))->verifyMaterialClaimOtp();
        self::assertSame(422, $this->httpStatus($failed));
        self::assertFalse($this->httpJson($failed)['success']);
        self::assertSame('claimFromRecovery', $recovery->claim->lastCall);

        $boom = $this->controller();
        $boom->claim->throwOnClaim = true;
        $this->bootPost(['checkout_id' => str_repeat('11', 16), 'otp' => '1']);
        self::assertSame(422, $this->httpStatus(
            (new AccountControllerMaterialsDouble(new Request(), $boom->delivery, $boom->claim, $boom->refund))->verifyMaterialClaimOtp()
        ));
    }

    public function testMaterialsRedirectsUnauthenticatedUserToLogin(): void
    {
        // L64 InstanceOf_：未登录时 requireAuthRedirect 的 Response 必须直接返回；
        // 分支被删会把 Response 当 openid 传进 domain 层。
        $stubs = $this->controller();
        $controller = new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund);
        $controller->openid = null;
        $response = $controller->materials();

        self::assertSame(302, $this->httpStatus($response));
        self::assertSame('/app/login', $this->httpHeaders($response)['Location'] ?? '');
    }

    public function testDownloadMaterialRedirectsUnauthenticatedUserToLogin(): void
    {
        // L114 InstanceOf_
        $stubs = $this->controller();
        $controller = new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund);
        $controller->openid = null;
        $_GET = ['t' => 'tok'];
        $response = $controller->downloadMaterial();

        self::assertSame(302, $this->httpStatus($response));
        self::assertSame('/app/login', $this->httpHeaders($response)['Location'] ?? '');
    }

    /**
     * @dataProvider unauthJsonEndpointProvider
     */
    public function testJsonEndpointsReturn401WhenUnauthenticated(string $method): void
    {
        // L196/L229/L271/L311 InstanceOf_：JSON 端点未登录必须 401 而不是继续执行
        $stubs = $this->controller();
        $controller = new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund);
        $controller->openid = null;
        $this->bootPost(['t' => 'tok']);
        $response = $controller->{$method}();

        self::assertSame(401, $this->httpStatus($response));
        self::assertSame('登录已失效，请重新登录后继续。', $this->httpJson($response)['message'] ?? '');
    }

    /** @return array<string,array{0:string}> */
    public static function unauthJsonEndpointProvider(): array
    {
        return [
            'expedite' => ['requestMaterialExpedite'],
            'update' => ['requestMaterialUpdate'],
            'otp request' => ['requestMaterialClaimOtp'],
            'otp verify' => ['verifyMaterialClaimOtp'],
            'clue action' => ['clueAction'],
        ];
    }

    /**
     * 钉死各端点的限流参数（key, limit, window），Dec/Inc 漂移即失败。
     * @dataProvider rateLimitArgProvider
     */
    public function testRateLimitArgumentsArePinned(string $method, array $expected): void
    {
        $stubs = $this->controller();
        $controller = new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund);
        $this->bootPost(['t' => 'tok', 'checkout_id' => str_repeat('11', 16), 'otp' => '123456']);
        $controller->{$method}();

        self::assertSame([$expected], $controller->rateLimitCalls);
    }

    /** @return array<string,array{0:string,1:array{0:string,1:int,2:int}}> */
    public static function rateLimitArgProvider(): array
    {
        return [
            'publicMaterialAction 10/600' => ['publicMaterialAction', ['material_public_action', 10, 600]],
            'requestMaterialExpedite 3/600' => ['requestMaterialExpedite', ['material_expedite', 3, 600]],
            'requestMaterialUpdate 5/3600' => ['requestMaterialUpdate', ['material_update', 5, 3600]],
            'requestMaterialClaimOtp 3/600' => ['requestMaterialClaimOtp', ['material_claim_request', 3, 600]],
            'verifyMaterialClaimOtp 10/600' => ['verifyMaterialClaimOtp', ['material_claim_verify', 10, 600]],
            'clueAction 20/600' => ['clueAction', ['material_clue_action', 20, 600]],
        ];
    }

    public function testSettingsLoadsAccountSettingsScriptAndAdminTicketUrl(): void
    {
        // L57：settings 必须加载 account-settings.js
        $ok = new RecordingFakeDatabase(['username' => '小明', 'avatar_url' => '', 'admin_role' => ''], []);
        $html = $this->httpBody($this->withFakeDatabase($ok, function (): Response {
            $stubs = $this->controller();
            return (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->settings();
        }));
        // 注意：模板里有同名 HTML 注释，必须断言 <script src> 形态而非裸文件名
        self::assertStringContainsString('/js/pages/account-settings.js?v=', $html);
        self::assertStringContainsString('<title>我的 - 微寻宠</title>', $html);

        // L354：admin 入口 URL = '/app/admin/index.php' . '?' . $ticketQuery，
        // 两个 Concat mutant 分别会把 query 拼到 ? 前面或完全丢弃。
        EnvConfig::override('DASHBOARD_TICKET_SECRET', str_repeat('a', 32));
        $admin = new RecordingFakeDatabase(['username' => '管', 'avatar_url' => '', 'admin_role' => 'admin'], []);
        $adminHtml = $this->httpBody($this->withFakeDatabase($admin, function (): Response {
            $stubs = $this->controller();
            return (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->settings();
        }));
        self::assertMatchesRegularExpression('#/app/admin/index\.php\?dt_k=[a-f0-9]{32}#', $adminHtml);
        EnvConfig::resetForTesting();
    }

    public function testMaterialsPageIncludesTitleAndMaterialsScript(): void
    {
        // L94 pageTitle / L103 extraJs；download=failed 是 keepWorkspace 的最便宜合法触发（不触 DB）
        $_GET = ['download' => 'failed'];
        $stubs = $this->controller();
        $response = (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->materials();
        $html = $this->httpBody($response);

        self::assertStringContainsString('<title>我的素材 - 微寻宠</title>', $html);
        self::assertStringContainsString('/js/pages/account-materials.js?v=', $html);
    }

    public function testMaterialsOpaqueIdQueryRequiresExactly32Hex(): void
    {
        // L379 UnwrapTrim：前后空白必须 trim 后参与 32-hex 校验
        $stubs = $this->controller();
        $_GET = ['claim_checkout' => ' ' . str_repeat('ab', 16)];
        $trimmed = (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->materials();
        self::assertSame(200, $this->httpStatus($trimmed));
        self::assertStringContainsString(str_repeat('ab', 16), $this->httpBody($trimmed));

        // L380 PregMatchRemoveCaret：前导垃圾 + 32hex 不得通过
        $stubs2 = $this->controller();
        $_GET = ['claim_checkout' => 'x' . str_repeat('ab', 16)];
        $leading = (new AccountControllerMaterialsDouble(new Request(), $stubs2->delivery, $stubs2->claim, $stubs2->refund))->materials();
        self::assertSame(302, $this->httpStatus($leading));

        // L380 PregMatchRemoveDollar：32hex + 尾随垃圾不得通过
        $stubs3 = $this->controller();
        $_GET = ['claim_checkout' => str_repeat('ab', 16) . 'zz'];
        $trailing = (new AccountControllerMaterialsDouble(new Request(), $stubs3->delivery, $stubs3->claim, $stubs3->refund))->materials();
        self::assertSame(302, $this->httpStatus($trailing));
    }

    public function testMaterialsTrimsRequestedOrderAndRequiresOwnership(): void
    {
        // L68 UnwrapTrim：n 参数须 trim；L442 LogicalAnd：未持有的 order 不得直达详情
        $stubs = $this->controller();
        $stubs->delivery->activeOrders = ['202607281234567890', '20260604000000abcdef0a'];
        $_GET = ['n' => ' 202607281234567890 '];
        $response = $this->withFakeDatabase(new RecordingFakeDatabase(['order_number' => 'x']), function () use ($stubs): Response {
            return (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->materials();
        });
        self::assertSame('/app/order?n=202607281234567890', $this->httpHeaders($response)['Location'] ?? '');

        // L442：requestedOrder 非持有单时仍须走可读性扫描（owned 里有一条可读 → 直达该单）
        $stubs2 = $this->controller();
        $stubs2->delivery->activeOrders = ['20260604000000abcdef0a'];
        $_GET = ['n' => '202607281234567890'];
        $response2 = $this->withFakeDatabase(new RecordingFakeDatabase(static function ($sql, $params) {
            return ($params[0] ?? '') === '20260604000000abcdef0a' ? ['order_number' => 'x'] : null;
        }), function () use ($stubs2): Response {
            return (new AccountControllerMaterialsDouble(new Request(), $stubs2->delivery, $stubs2->claim, $stubs2->refund))->materials();
        });
        self::assertSame('/app/order?n=20260604000000abcdef0a', $this->httpHeaders($response2)['Location'] ?? '');
    }

    public function testMaterialsTrimsActiveOrderNumbers(): void
    {
        // L436 UnwrapTrim：ownerActiveOutTradeNos 返回值须 trim 后再校验/入 owned 表
        $stubs = $this->controller();
        $stubs->delivery->activeOrders = [' 202607281234567890 '];
        $_GET = ['n' => '202607281234567890'];
        $response = $this->withFakeDatabase(new RecordingFakeDatabase(['order_number' => 'x']), function () use ($stubs): Response {
            return (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->materials();
        });
        self::assertSame('/app/order?n=202607281234567890', $this->httpHeaders($response)['Location'] ?? '');
    }

    public function testMaterialUpdateTruncatesFieldsAtContractLengths(): void
    {
        // L245：description 上限 2000、其它字段 120；L254：update_reason 上限 200
        $stubs = $this->controller();
        $this->bootPost(['t' => 'tok', 'description' => str_repeat('描', 2001), 'lost_location' => str_repeat('位', 150), 'update_reason' => str_repeat('由', 201)]);
        (new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund))->requestMaterialUpdate();

        self::assertSame(2000, mb_strlen((string) ($stubs->delivery->lastOverlay['description'] ?? '')));
        self::assertSame(120, mb_strlen((string) ($stubs->delivery->lastOverlay['lost_location'] ?? '')));
        self::assertSame(200, mb_strlen($stubs->delivery->lastReason));
    }

    public function testMaterialsAttachesCluesToDeliveries(): void
    {
        // attachOwnerClues：L411 Foreach_ / L412 LogicalNot / L420 Identical+LogicalAnd /
        // L421 Continue_ / L426 ArrayOneItem / L416+L417 Coalesce
        $_GET = ['download' => 'failed'];
        $stubs = $this->controller();
        $clues = new AccountMaterialsCluesStub();
        $clues->result = ['items' => [['status_label' => '已收到', 'created_at' => '2026-07-01', 'body' => '在南门见过它']], 'notice' => null];
        $stubs->delivery->workspace = [
            'kind' => 'workspace',
            'deliveries' => [
                ['delivery_id' => 3, 'version_number' => 1, 'pet_name' => 'NoClues', 'status_label' => '可查看', 'status' => PetMaterialDelivery::READY_PRIVATE],
                ['delivery_id' => 4, 'version_number' => 2, 'pet_name' => 'HasClues', 'status_label' => '可查看', 'status' => PetMaterialDelivery::READY_PRIVATE],
            ],
        ];

        $controller = new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund);
        $controller->cluesStub = new class($clues) {
            private AccountMaterialsCluesStub $inner;
            public function __construct(AccountMaterialsCluesStub $inner)
            {
                $this->inner = $inner;
            }
            public function listForOwner(int $deliveryId, int $versionNumber, string $openid): array
            {
                // 只给 delivery_id=4 返回线索，验证 L421 break 语义（3 为空时不得中断）
                if ($deliveryId === 4) {
                    $this->inner->calls[] = [$deliveryId, $versionNumber, $openid];
                    return $this->inner->result;
                }
                $this->inner->calls[] = [$deliveryId, $versionNumber, $openid];
                return ['items' => [], 'notice' => null];
            }
        };

        $response = $controller->materials();
        $html = $this->httpBody($response);

        self::assertSame(200, $this->httpStatus($response));
        self::assertStringContainsString('在南门见过它', $html);
        self::assertContains([4, 2, 'oOwner'], $clues->calls);
    }

    public function testMaterialsAttachesNoticeOnlyClues(): void
    {
        // L420 LogicalAnd：items===[] 且 notice!==null 时也必须 attach（|| mutant 会跳过）
        $_GET = ['download' => 'failed'];
        $stubs = $this->controller();
        $clues = new AccountMaterialsCluesStub();
        $clues->result = ['items' => [], 'notice' => ['message' => '有新线索待查看']];
        $stubs->delivery->workspace = [
            'kind' => 'workspace',
            'deliveries' => [
                ['delivery_id' => 4, 'version_number' => 2, 'pet_name' => 'NoticeOnly', 'status_label' => '可查看', 'status' => PetMaterialDelivery::READY_PRIVATE],
            ],
        ];

        $controller = new AccountControllerMaterialsDouble(new Request(), $stubs->delivery, $stubs->claim, $stubs->refund);
        $controller->cluesStub = $clues;

        $html = $this->httpBody($controller->materials());
        self::assertStringContainsString('有新线索待查看', $html);
    }

    /** @param callable():Response $run */
    private function withFakeDatabase(RecordingFakeDatabase $fake, callable $run): Response
    {
        $dbProp = wxc_test_accessible((new ReflectionClass(Database::class))->getProperty('instance'));
        $authProp = wxc_test_accessible(new ReflectionProperty(Auth::class, 'db'));
        $previousDb = $dbProp->getValue();
        $previousAuth = $authProp->getValue();
        $dbProp->setValue(null, $fake);
        $authProp->setValue(null, $fake);
        try {
            return $run();
        } finally {
            $dbProp->setValue(null, $previousDb);
            $authProp->setValue(null, $previousAuth);
        }
    }

    /** @param array<string,string> $post */
    private function bootPost(array $post): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $post + ['csrf_token' => CsrfProtection::refreshToken()];
    }

    /** @return object{delivery:AccountMaterialsDeliveryStub,claim:AccountMaterialsClaimStub,refund:AccountMaterialsRefundStub} */
    private function controller(): object
    {
        return (object) [
            'delivery' => new AccountMaterialsDeliveryStub(),
            'claim' => new AccountMaterialsClaimStub(),
            'refund' => new AccountMaterialsRefundStub(),
        ];
    }

    private function httpStatus(Response $response): int
    {
        return (int) (wxc_test_accessible(new ReflectionProperty(Response::class, 'statusCode')))->getValue($response);
    }

    private function httpBody(Response $response): string
    {
        return (string) (wxc_test_accessible(new ReflectionProperty(Response::class, 'content')))->getValue($response);
    }

    /** @return array<string,string> */
    private function httpHeaders(Response $response): array
    {
        return (array) (wxc_test_accessible(new ReflectionProperty(Response::class, 'headers')))->getValue($response);
    }

    /** @return array<string,mixed> */
    private function httpJson(Response $response): array
    {
        $decoded = json_decode($this->httpBody($response), true);
        self::assertIsArray($decoded);
        return $decoded;
    }
}

final class AccountControllerMaterialsDouble extends AccountController
{
    /** @var string|null */
    public $openid = 'oOwner';

    /** @var AccountMaterialsDeliveryStub */
    private $deliveryStub;
    /** @var AccountMaterialsClaimStub */
    private $claimStub;
    /** @var AccountMaterialsRefundStub */
    private $refundStub;

    public function __construct(
        Request $request,
        AccountMaterialsDeliveryStub $deliveryStub,
        AccountMaterialsClaimStub $claimStub,
        AccountMaterialsRefundStub $refundStub
    ) {
        parent::__construct($request);
        $this->deliveryStub = $deliveryStub;
        $this->claimStub = $claimStub;
        $this->refundStub = $refundStub;
    }

    protected function requireAuthRedirect(?string $returnUrl = null)
    {
        return $this->openid ?? $this->redirect('/app/login');
    }

    protected function requireMaterialsAuthJson()
    {
        if ($this->openid === null) {
            return $this->json([
                'success' => false,
                'message' => '登录已失效，请重新登录后继续。',
                'login_url' => '/app/login?return=' . rawurlencode('/app/user/materials'),
            ], 401);
        }
        return $this->openid;
    }

    /** @var list<array{0:string,1:int,2:int}> */
    public array $rateLimitCalls = [];
    /** @var AccountMaterialsCluesStub|null */
    public $cluesStub = null;

    protected function rateLimit(string $key, int $limit = 10, int $window = 60): ?Response
    {
        $this->rateLimitCalls[] = [$key, $limit, $window];
        return null;
    }

    protected function petMaterialDelivery()
    {
        return $this->deliveryStub;
    }

    protected function materialClaim()
    {
        return $this->claimStub;
    }

    protected function petMaterialRefund()
    {
        return $this->refundStub;
    }

    protected function petMaterialClues()
    {
        return $this->cluesStub ?? new AccountMaterialsCluesStub();
    }
}

final class AccountMaterialsCluesStub
{
    /** @var array{items:array,notice:?array} */
    public array $result = ['items' => [], 'notice' => null];
    /** @var list<array{0:int,1:int,2:string}> */
    public array $calls = [];
    /** @var array{kind:string,message:string} */
    public array $actionResult = ['kind' => 'accepted', 'message' => 'ok'];
    /** @var list<array{0:int,1:int,2:string,3:int,4:string}> */
    public array $actionCalls = [];

    /** @return array{items:array,notice:?array} */
    public function listForOwner(int $deliveryId, int $versionNumber, string $openid): array
    {
        $this->calls[] = [$deliveryId, $versionNumber, $openid];
        return $this->result;
    }

    /** @return array{kind:string,message:string} */
    public function actForOwner(int $deliveryId, int $versionNumber, string $openid, int $clueId, string $action): array
    {
        $this->actionCalls[] = [$deliveryId, $versionNumber, $openid, $clueId, $action];
        return $this->actionResult;
    }
}

final class AccountMaterialsDeliveryStub
{
    /** @var array<string,mixed> */
    public array $workspace = ['deliveries' => []];
    /** @var list<string> */
    public array $activeOrders = [];
    public $requestedOrder = null;
    public bool $throwOnRedeem = false;
    public bool $throwOnArtifact = false;
    public string $downloadOrderNumber = '';
    public bool $throwOnDownloadOrderResolve = false;
    public bool $expediteRequested = true;
    public string $lastCall = '';
    /** @var mixed */
    public $lastShareContact = null;
    /** @var array<string,mixed> */
    public array $lastOverlay = [];
    public string $lastReason = '';

    public function ownerActiveOutTradeNos($openid): array
    {
        unset($openid);
        return $this->activeOrders;
    }

    public function loadOwnerWorkspace($openid, $order)
    {
        unset($openid);
        $this->requestedOrder = $order;
        return $this->workspace;
    }

    public function redeemPrivateArtifactToken($token, $openid): string
    {
        unset($token, $openid);
        if ($this->throwOnArtifact) {
            throw new RuntimeException('artifact gone');
        }
        return 'https://cdn.example/file';
    }

    public function ownedOutTradeNoForDownloadToken($token, $openid): string
    {
        unset($token, $openid);
        if ($this->throwOnDownloadOrderResolve) {
            throw new RuntimeException('resolve down');
        }
        return $this->downloadOrderNumber;
    }

    /** @return array<string,int> */
    public function redeemWorkspacePublicActionToken($token, $openid): array
    {
        unset($token, $openid);
        if ($this->throwOnRedeem) {
            throw new RuntimeException('token gone');
        }
        return ['delivery_id' => 3, 'version_number' => 1];
    }

    /** @return array<string,mixed> */
    public function publishForOwner($id, $version, $openid, $shareContact): array
    {
        unset($id, $version, $openid);
        $this->lastCall = 'publishForOwner';
        $this->lastShareContact = $shareContact;
        return ['public_id' => 'pub1'];
    }

    /** @return array<string,mixed> */
    public function reopenForOwner($id, $version, $openid, $shareContact): array
    {
        unset($id, $version, $openid);
        $this->lastCall = 'reopenForOwner';
        $this->lastShareContact = $shareContact;
        return ['public_id' => 'pub1'];
    }

    /** @return array<string,mixed> */
    public function hidePublicContactForOwner($id, $version, $openid): array
    {
        unset($id, $version, $openid);
        $this->lastCall = 'hidePublicContactForOwner';
        return [];
    }

    /** @return array<string,mixed> */
    public function closePublicForOwner($id, $version, $openid): array
    {
        unset($id, $version, $openid);
        $this->lastCall = 'closePublicForOwner';
        return [];
    }

    /** @return array<string,mixed> */
    public function markRecoveredForOwner($id, $version, $openid): array
    {
        unset($id, $version, $openid);
        $this->lastCall = 'markRecoveredForOwner';
        return [];
    }

    /** @return array<string,mixed> */
    public function requestExpediteForOwner($id, $version, $openid): array
    {
        unset($id, $version, $openid);
        $this->lastCall = 'requestExpediteForOwner';
        return ['requested' => $this->expediteRequested];
    }

    /** @return array<string,mixed> */
    public function requestOwnerUpdate($id, $openid, $overlay, $reason): array
    {
        unset($id, $openid);
        $this->lastCall = 'requestOwnerUpdate';
        $this->lastOverlay = is_array($overlay) ? $overlay : [];
        $this->lastReason = (string) $reason;
        return ['delivery_id' => 3, 'version_number' => 2, 'status' => 'public'];
    }
}

final class AccountMaterialsClaimStub
{
    public string $activeRecovery = '';
    public bool $throwOnActive = false;
    public bool $throwOnOtp = false;
    public bool $throwOnClaim = false;
    public string $otpKind = 'otp_sent';
    public string $claimKind = 'claimed';
    public string $lastCall = '';

    public function activeRecoveryId(): string
    {
        if ($this->throwOnActive) {
            throw new RuntimeException('recovery down');
        }
        return $this->activeRecovery;
    }

    /** @return array<string,string> */
    public function requestOtpFromRecovery($recoveryId, $openid, $sessionId, $ip): array
    {
        unset($recoveryId, $openid, $sessionId, $ip);
        $this->lastCall = 'requestOtpFromRecovery';
        if ($this->throwOnOtp) {
            throw new RuntimeException('otp down');
        }
        return ['kind' => $this->otpKind];
    }

    /** @return array<string,string> */
    public function requestOtpFromCheckout($checkoutId, $openid, $sessionId, $ip): array
    {
        unset($checkoutId, $openid, $sessionId, $ip);
        $this->lastCall = 'requestOtpFromCheckout';
        if ($this->throwOnOtp) {
            throw new RuntimeException('otp down');
        }
        return ['kind' => $this->otpKind];
    }

    /** @return array<string,string> */
    public function claimFromRecovery($recoveryId, $otp, $openid, $sessionId, $ip): array
    {
        unset($recoveryId, $otp, $openid, $sessionId, $ip);
        $this->lastCall = 'claimFromRecovery';
        if ($this->throwOnClaim) {
            throw new RuntimeException('claim down');
        }
        return ['kind' => $this->claimKind];
    }

    /** @return array<string,string> */
    public function claimFromCheckout($checkoutId, $otp, $openid, $sessionId, $ip): array
    {
        unset($checkoutId, $otp, $openid, $sessionId, $ip);
        $this->lastCall = 'claimFromCheckout';
        if ($this->throwOnClaim) {
            throw new RuntimeException('claim down');
        }
        return ['kind' => $this->claimKind];
    }
}

final class AccountMaterialsRefundStub
{
    /** @var array<int,array<string,mixed>> */
    public array $byId = [];

    /** @var list<array{0:int,1:int,2:string}> 记录实参，证明 id/version 透传 */
    public array $calls = [];

    /** @return array<string,mixed> */
    public function ownerProjection($deliveryId, $version, $openid): array
    {
        $this->calls[] = [(int) $deliveryId, (int) $version, (string) $openid];
        return $this->byId[(int) $deliveryId] ?? ['kind' => 'none'];
    }
}
