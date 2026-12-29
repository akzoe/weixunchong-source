<?php

use PHPUnit\Framework\TestCase;

/**
 * L-002 法务合规守护：机主电话公开授权 UI 不得回潮。
 *
 * 历史：2026-05-08 法务审查发现 home 页电话输入框旁原文案为「您的号码将被隐藏保护，
 * 仅在必要时向对方展示」，但实际号码会公开显示在寻宠海报让陌生人扫码看到。属于
 * 反向误导，违反《个人信息保护法》§17 明确告知原则。
 *
 * 修复（2026-08-10）：
 * 1. 必选的 agreement_confirmed 继续只覆盖协议与本服务个人信息使用；
 * 2. auto_public_authorized 是独立、默认不勾选的公开授权，明确说明公开称呼和手机号；
 * 3. BuyController::pay() 只强制校验 agreement_confirmed，绝不把公开授权变成付款前置。
 *
 * 本测试静态扫描 home view 与 BuyController，防止误导文案、强制公开或旧字段回潮。
 */
final class PhoneDisclosureConsentTest extends TestCase
{
    private function homeView(): string
    {
        $path = dirname(__DIR__, 2) . '/views/pages/home/index.php';
        return file_get_contents($path) ?: '';
    }

    private function buyController(): string
    {
        $path = dirname(__DIR__, 2) . '/controllers/BuyController.php';
        return file_get_contents($path) ?: '';
    }

    public function testMisleadingPhoneShieldCopyRemoved(): void
    {
        $html = $this->homeView();
        $this->assertStringNotContainsString(
            '您的号码将被隐藏保护',
            $html,
            'home 页禁止出现「号码隐藏保护」误导文案（实际号码公开于海报，违反个保法 §17）'
        );
        $this->assertStringNotContainsString(
            '仅在必要时向对方展示',
            $html,
            '同上：禁止使用暗示号码受保护的措辞'
        );
    }

    public function testHomeViewDisclosesPersonalInfoServiceUse(): void
    {
        $html = $this->homeView();
        $this->assertStringContainsString(
            '我已知晓并同意将我的称呼、手机号等个人信息用于本服务',
            $html,
            'home 页必须明示称呼、手机号等个人信息将用于本服务'
        );
    }

    public function testAgreementAndPublicDisclosureConsentsStaySeparate(): void
    {
        $html = $this->homeView();
        self::assertStringContainsString('name="agreement_confirmed"', $html);
        self::assertStringContainsString('name="auto_public_authorized"', $html);
        self::assertMatchesRegularExpression(
            '/name="auto_public_authorized"(?![^>]*\schecked)/',
            $html,
            '自动公开授权必须默认不勾选'
        );
        self::assertStringContainsString(
            '（可选）我同意在素材生成后，自动公开我的寻宠信息、称呼和手机号。',
            $html
        );
        self::assertStringContainsString(
            '不勾选，寻宠信息就不会自动公开',
            $html,
            '自动公开默认不勾选，须说明不勾选的后果'
        );
        self::assertStringNotContainsString(
            'phone_disclosure_consent',
            $html,
            '不得恢复已废弃的 phone_disclosure_consent 字段'
        );
    }

    public function testAgreementConsentUsesWeuiNativeAgreeComponent(): void
    {
        $html = $this->homeView();
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/home/home.css');
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/js/pages/home.js');

        // 2026-07-07 原生收敛：WeUI demo/form2.html 的协议勾选即 weui-agree，
        // common.css 只保留业务错误态外壳，不再自绘 checkbox/icon/text。
        $this->assertStringContainsString('class="app-agreement-field"', $html);
        $this->assertStringContainsString('class="weui-agree"', $html);
        $this->assertStringContainsString('class="weui-agree__checkbox"', $html);
        $this->assertStringContainsString('class="weui-agree__text"', $html);
        $this->assertStringNotContainsString('class="weui-form-checkbox" name="agreement_confirmed"', $html);
        $this->assertStringNotContainsString('class="weui-icon-checkbox"', $html);
        $this->assertStringNotContainsString('weui-wa-hotarea', $html);
        $this->assertStringNotContainsString('agreement-row', $html);
        $this->assertStringNotContainsString('agreement-area', $html);
        $this->assertStringNotContainsString('agreementAgree', $html);
        $this->assertStringNotContainsString('.agreement-label', $css);
        $this->assertStringNotContainsString('.agreement-text', $css);
        $this->assertStringNotContainsString('.agreement-row', $css);
        $this->assertStringNotContainsString('.agreement-area', $css);
        $this->assertStringNotContainsString('weui-agree_warn', $js);
        $this->assertStringNotContainsString('weui-agree_animate', $js);
    }

    public function testAgreementConsentCopyExpandsCheckboxLabelWhileLinksStayOutside(): void
    {
        $html = $this->homeView();

        self::assertSame(2, substr_count($html, 'class="weui-agree__text"'));
        self::assertMatchesRegularExpression(
            '/<label for="agreementConfirmed">.*<span id="agreementConsentText">已阅读并同意<\/span>.*<\/label>\s*<span class="weui-agree__text" id="agreementConfirmedText">《<a /s',
            $html,
            '同意命令文字须扩展 checkbox 命中区，协议链接须保持在 label 外'
        );
        $this->assertStringContainsString('aria-labelledby="agreementConsentText agreementConfirmedText"', $html);
    }

    // ── 用户中心扩展（G-user AC3）：账户页 PII 披露契约 ─────────────

    public function testAccountSettingsNeverSelectsOrRendersPhonePii(): void
    {
        $root = dirname(__DIR__, 2);
        $controller = (string) file_get_contents($root . '/controllers/AccountController.php');
        $projection = (string) file_get_contents($root . '/core/modules/AccountPage/AccountPageProjection.php');
        $view = (string) file_get_contents($root . '/views/pages/account/settings.php');

        $this->assertStringContainsString(
            'SELECT username, avatar_url FROM wx_users',
            $projection,
            '账户页画像查询白名单仅 username/avatar_url，不得扩到手机号等 PII'
        );
        foreach ([$controller, $projection] as $source) {
            $this->assertDoesNotMatchRegularExpression(
                '/SELECT[^;]{0,200}(pay_number|user_phone|\bphone\b)[^;]{0,200}FROM/i',
                $source,
                '账户页路径不得查询手机号列'
            );
        }
        foreach (['user_phone', 'pay_number', 'maskedPhone'] as $needle) {
            $this->assertStringNotContainsString($needle, $view, "账户页不得渲染 {$needle}（PII 最小披露）");
        }
    }

    public function testAccountDeleteDisclosesDataRetentionHonestly(): void
    {
        $root = dirname(__DIR__, 2);
        $lifecycle = (string) file_get_contents($root . '/core/modules/AccountTermination/AccountTerminationLifecycle.php');
        $controller = (string) file_get_contents($root . '/controllers/AccountController.php');
        $view = (string) file_get_contents($root . '/views/pages/account/settings.php');
        $facts = [
            '账号昵称和头像地址会被清除；草稿内容、订单中的姓名、电话、照片地址、宠物名称与详细寻宠内容、售后联系方式与描述会被清除或匿名化。',
            '已上传的图片文件当前不会随账号注销自动删除；已保存的原始图片链接可能仍可访问。',
            '订单、支付与退款的业务状态、账号关联标识，以及核对交易所需的宠物种类和省市等概括信息会保留。',
            '无法从现有记录证明属于该账号的独立支付联系方式不会按手机号批量删除。',
            '当前会话会结束，已注销的微信身份无法再次登录。',
        ];
        foreach ($facts as $fact) {
            $this->assertStringContainsString($fact, $lifecycle, '注销事实须由 lifecycle 统一给出');
            $this->assertStringNotContainsString($fact, $view, '模板不得复制 lifecycle 的事实文案');
        }

        $this->assertStringContainsString("findTerminationBlockingVoucher(\$openid", $lifecycle, '待用凭证事实须来自运行时 repository 查询');
        $this->assertStringContainsString("findDeletionBlockingOrderByOpenid(\$openid)", $lifecycle, '进行中订单事实须来自运行时 repository 查询');
        $this->assertStringContainsString('accountTerminationLifecycle()->preflight', $controller);
        $this->assertStringContainsString('foreach ($deletionFacts as $fact)', $view, '模板须迭代注入的事实列表');
        $this->assertStringContainsString('View::e($fact)', $view, '注入事实须转义输出');
        $this->assertDoesNotMatchRegularExpression('/保留.{0,12}(?:\d+|[一二三四五六七八九十]+)\s*(?:天|月|年)/u', $lifecycle, '代码未证实时不得臆造保留期限');
        $this->assertDoesNotMatchRegularExpression('/依法|法律法规|法定义务|监管要求/u', $lifecycle, '代码未证实时不得臆造保留理由');
        $this->assertDoesNotMatchRegularExpression('/注销后.{0,20}(?:可查|可访问|可登录|仍可)/u', $lifecycle, '不得承诺注销后的记录访问能力');
    }

    public function testBuyControllerUsesSingleAgreementConsentOnly(): void
    {
        $code = $this->buyController();
        $this->assertStringContainsString(
            "post('agreement_confirmed'",
            $code,
            'BuyController::pay() 必须强制校验 agreement_confirmed'
        );
        $this->assertStringNotContainsString(
            'phone_disclosure_consent',
            $code,
            'BuyController::pay() 不得继续强制校验已删除的 phone_disclosure_consent'
        );
    }
}
