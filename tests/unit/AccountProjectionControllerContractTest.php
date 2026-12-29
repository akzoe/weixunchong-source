<?php

declare(strict_types=1);

require_once __DIR__ . '/../../controllers/AccountController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';

use PHPUnit\Framework\TestCase;

final class AccountProjectionControllerContractTest extends TestCase
{
    public function testAccountControllerBuildsSinglePageModelFromProjection(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/controllers/AccountController.php');

        $this->assertStringContainsString('require_once __DIR__ . \'/../core/modules/AccountActions/AccountActionProjection.php\';', $source);
        $this->assertStringContainsString('require_once __DIR__ . \'/../core/modules/AccountPage/AccountPageProjection.php\';', $source);
        $this->assertStringContainsString('require_once __DIR__ . \'/../core/modules/AccountTermination/AccountTerminationLifecycle.php\';', $source);
        $this->assertStringContainsString('$accountProjection = AccountActionProjection::buildForOpenid((string) $openid);', $source);
        $this->assertStringContainsString('$accountProjectionPage = AccountPageProjection::build(', $source);
        $this->assertStringContainsString('AccountPageProjection::profileForOpenid', $source);
        $this->assertStringNotContainsString('FROM wx_users', $source);
        $this->assertStringContainsString('$deletionPresentation = $this->accountTerminationLifecycle()->preflight((string) $openid)->toPresentation();', $source);
        $this->assertStringContainsString('$termination = $this->accountTerminationLifecycle()->terminate((string) $openid);', $source);
        $this->assertStringContainsString('$deletionPresentation', $source);
        $pageSource = (string) file_get_contents(APP_ROOT . '/core/modules/AccountPage/AccountPageProjection.php');
        $this->assertStringContainsString("'deletion' => \$deletion", $pageSource);
        $this->assertStringContainsString("'accountProjectionPage' => \$accountProjectionPage", $source);
        $this->assertStringContainsString("'projection_unavailable' => \$projectionUnavailable", $pageSource, '投影查询失败时必须进入单一展示模型');
        $this->assertStringNotContainsString("'accountSummary' =>", $source, '控制器不得继续向模板暴露旧 summary 兼容变量');
        $this->assertStringNotContainsString("'accountProjection' => \$accountProjection", $source, '控制器不得向模板泄漏领域投影结构');
        $this->assertStringNotContainsString("'accountProjectionUnavailable' =>", $source, '控制器不得并行维护第二套异常状态变量');
        $this->assertStringContainsString('$accountProjectionUnavailable = true;', $source, '查询异常不得伪装成正常零订单状态');
        $this->assertStringNotContainsString('countAccountSummaryByOpenid', $source, '账户页不得再自行拼接订单/凭证待办统计');
        $this->assertStringNotContainsString('countPendingByOpenid', $source, '账户页不得绕过投影单独统计待填写凭证');
        $this->assertStringContainsString('require_once __DIR__ . \'/../core/modules/PetMaterialDelivery/PetMaterialDelivery.php\';', $source);
        $this->assertStringContainsString('require_once __DIR__ . \'/../core/modules/PetMaterialClaim/PetMaterialClaim.php\';', $source);
        $this->assertStringContainsString('public function materials(): Response', $source);
        $this->assertStringContainsString("\$openid = \$this->requireAuthRedirect('/app/user/materials');", $source);
        $this->assertStringContainsString('loadOwnerWorkspace((string) $openid, $requestedOrder ?: null)', $source);
        $this->assertStringContainsString('public function requestMaterialClaimOtp(): Response', $source);
        $this->assertStringContainsString('public function verifyMaterialClaimOtp(): Response', $source);
        $this->assertStringNotContainsString('new OrderRepository', $source);
        $this->assertStringNotContainsString('new VoucherRepository', $source);
        $this->assertStringNotContainsString('new RefundRequestRepository', $source);
        $this->assertStringNotContainsString('beginTransaction', $source);
        $this->assertStringNotContainsString('anonymizeUserData', $source);
        $this->assertStringNotContainsString('private function buildSettingsPage', $source);
        $this->assertStringNotContainsString('private function buildAccountMenus', $source);
    }

    public function testOrderControllerUsesSubjectBoundOrderListProjection(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/controllers/OrderController.php');
        $projection = (string) file_get_contents(APP_ROOT . '/core/modules/OrderList/OrderListProjection.php');

        $this->assertStringContainsString("require_once __DIR__ . '/../core/modules/OrderList/OrderListProjection.php';", $source);
        $this->assertStringContainsString("\$cursor = (string) \$this->request->query('cursor', '');", $source);
        $this->assertStringContainsString("'pagination' => \$page['pagination']", $source);
        $this->assertStringNotContainsString('findAllByOpenid($openid, 100)', $source);
        $this->assertStringNotContainsString('findPendingVouchersAsOrderRows($openid, 100)', $source);
        $this->assertStringContainsString('findListPageByOpenid', $projection);
        $this->assertStringContainsString('AccountActionProjection::projectVoucherState', $projection);
    }

    public function testSettingsPageCarriesIdentityRecordCapAndFrozenDeletionModel(): void
    {
        $deletion = (new AccountTerminationLifecycle(new RecordingFakeDatabase()))
            ->preflight('account-openid')
            ->toPresentation();
        $longName = str_repeat('很长的微信昵称', 12);
        $page = AccountPageProjection::build([
            'username' => $longName,
            'avatar_url' => '',
        ], [
            'summary' => ['service_total' => 120],
            'primary_action' => [
                'label' => '查看售后与退款',
                'url' => '/app/orders?status=aftersales',
                'description' => '查看售后或退款处理进度。',
            ],
        ], false, '', $deletion, 1);

        $this->assertSame($longName, $page['identity']['username']);
        $this->assertSame('', $page['identity']['description']);
        $this->assertSame($deletion, $page['deletion']);
        $this->assertSame('服务', $page['menus'][0]['title']);
        $this->assertSame('帮助与支持', $page['menus'][1]['title']);
        $this->assertSame('协议与合规', $page['menus'][2]['title']);
        $this->assertFalse($page['menus'][0]['collapsed']);
        $this->assertFalse($page['menus'][1]['collapsed']);
        $this->assertTrue($page['menus'][2]['collapsed']);
        $this->assertSame('disclosure', $page['menus'][1]['items'][0]['kind']);
        $this->assertSame('联系我们', $page['menus'][1]['items'][0]['title']);
        $this->assertSame('account-contact-us', $page['menus'][1]['items'][0]['id']);
        $this->assertSame('支持公益寻宠', $page['menus'][1]['items'][1]['title']);
        $this->assertSame('素材', $page['menus'][0]['items'][0]['title']);
        $this->assertSame('/app/user/materials', $page['menus'][0]['items'][0]['href']);
        $this->assertSame('我的订单', $page['order_grids_title']);
        $this->assertSame(['全部', '待处理', '进行中', '已完成'], array_column($page['order_grids'], 'title'));
        $this->assertSame(['icon icon-81 f-black', 'icon icon-51 f-black', 'icon icon-21 f-black', 'icon icon-71 f-black'], array_column($page['order_grids'], 'icon'));
        $this->assertSame('/app/orders?status=all', $page['order_grids'][0]['href']);
    }

    public function testMissingSupportConfigurationProducesHonestNonLinkStatus(): void
    {
        EnvConfig::setForTesting([]);
        try {
            $menus = $this->accountMenus();
        } finally {
            EnvConfig::resetForTesting();
        }

        $this->assertSame(['account-menu-records', 'account-menu-support', 'account-menu-information'], array_column($menus, 'id'));
        $this->assertCount(1, $menus[0]['items']);
        $this->assertSame('/app/user/materials', $menus[0]['items'][0]['href']);
        $this->assertSame(['联系我们', '支持公益寻宠'], array_column($menus[1]['items'], 'title'));
        $this->assertSame(['disclosure', 'link'], array_column($menus[1]['items'], 'kind'));
        $this->assertNotContains('status', array_column($menus[1]['items'], 'kind'));
        $this->assertCount(2, $menus[1]['items']);
        $this->assertSame(['关注公众号'], array_column($menus[1]['items'][0]['items'], 'title'));
        $this->assertSame('/app/public/redirect/gongzhonghao.html', $menus[1]['items'][0]['items'][0]['href']);
        $this->assertSame('/app/public/redirect/gongyi.html', $menus[1]['items'][1]['href']);
        $this->assertCount(8, $menus[2]['items']);
        $this->assertTrue($menus[2]['collapsed']);
        $this->assertStringNotContainsString('暂未配置', json_encode($menus, JSON_UNESCAPED_UNICODE));
        $this->assertNotContains('/app/public/legal/agreement.html#contact', array_column($menus[1]['items'], 'href'));
    }

    public function testConfiguredSupportCommandsContainNoUnconfiguredPromise(): void
    {
        EnvConfig::setForTesting([
            'CUSTOMER_WECHAT_ID' => 'WXC_SUPPORT',
            'CUSTOMER_SUPPORT_EMAIL' => 'support@example.com',
        ]);
        try {
            $menus = $this->accountMenus();
        } finally {
            EnvConfig::resetForTesting();
        }

        $this->assertSame(['disclosure', 'link'], array_column($menus[1]['items'], 'kind'));
        $contactItems = $menus[1]['items'][0]['items'];
        $this->assertSame(['copy', 'external_command', 'link'], array_column($contactItems, 'kind'));
        $this->assertSame('email', $contactItems[1]['command']);
        $this->assertSame('mailto:support@example.com', $contactItems[1]['href']);
        $this->assertSame('', $contactItems[1]['description']);
        $this->assertSame('/app/public/redirect/gongzhonghao.html', $contactItems[2]['href']);
        $this->assertSame('/app/public/redirect/gongyi.html', $menus[1]['items'][1]['href']);
        $this->assertStringNotContainsString('工作日', json_encode($menus, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('小时内回复', json_encode($menus, JSON_UNESCAPED_UNICODE));
    }

    public function testAccountSettingsProvidesProductEntriesForPublicServicePages(): void
    {
        $menus = $this->accountMenus();
        $supportItems = $menus[1]['items'];
        $contactItems = $supportItems[0]['items'];

        self::assertSame('disclosure', $supportItems[0]['kind']);
        self::assertSame(
            ['/app/public/redirect/gongzhonghao.html'],
            array_column($contactItems, 'href')
        );
        self::assertSame(['关注公众号'], array_column($contactItems, 'title'));
        self::assertSame('/app/public/redirect/gongyi.html', $supportItems[1]['href']);
        self::assertSame('支持公益寻宠', $supportItems[1]['title']);
        self::assertSame('', (string) $contactItems[0]['description']);
        self::assertSame('', (string) $supportItems[1]['description']);
    }

    /** @return array<int,array<string,mixed>> */
    private function accountMenus(): array
    {
        return AccountPageProjection::build([], [
            'summary' => ['service_total' => 3],
            'primary_action' => AccountActionProjection::buildForRows([], [])['primary_action'],
        ], false, '', [
            'state' => 'available',
            'facts' => [],
            'message' => '',
            'fix_url' => '',
            'fix_label' => '',
        ], 1)['menus'];
    }
    public function testMaterialsWorkspaceOffersSafePublicLinkCopyAndWeChatForwardGuidance(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/views/pages/account/materials.php');
        $script = (string) file_get_contents(APP_ROOT . '/assets/js/pages/account-materials.js');

        self::assertStringContainsString('.flow-page.account-page .weui-cells__tips a.u-link{text-decoration:underline;text-underline-offset:2px;}', (string) file_get_contents(APP_ROOT . '/assets/css/common.css'));
        self::assertStringContainsString('data-material-copy-public-url', $view);
        self::assertStringContainsString('复制公开链接', $view);
        self::assertStringContainsString('点“复制公开链接”，再把链接发给朋友', $view);
        self::assertStringContainsString('在微信里点“查看公开页”，通过右上角菜单转发', $view);
        self::assertStringNotContainsString('请在微信内点右上角', $view);
        self::assertStringContainsString('navigator.clipboard.writeText', $script);
        self::assertStringContainsString("/^\\/p\\/[a-f0-9]{32}$/", $script);
        self::assertStringContainsString("window.location.origin + value", $script);
        self::assertStringContainsString('reloadOwnedProjection(form)', $script);
        self::assertStringContainsString('parsed.origin !== window.location.origin', $script);
        self::assertStringContainsString('data-material-return-url', $view);
        self::assertStringNotContainsString('out_trade_no', $view);
        self::assertStringNotContainsString('openid', $view);
    }
}
