<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 登录页交互契约（Q-07 拆桶：login 域测试自 InteractionValidityContractTest 迁出，断言零变）。
 */
final class LoginInteractionContractTest extends TestCase
{
    private const REPO_ROOT = APP_ROOT;

    /**
     * 登录页协议门反馈守卫（2026-07-02）。
     *
     * /app/login 采用「软禁用」模式：按钮不可用裸 disabled（点击无任何反馈，
     * 用户无法理解为什么点不动），改为 weui-btn_disabled + aria-disabled 视觉门，
     * 未勾选点击必须给持久内联错误 + 协议区错误脉冲；勾选后跳转须有 loading 防双击。
     */
    public function testLoginAgreementGateGivesFeedbackInsteadOfHardDisable(): void
    {
        $view = (string) file_get_contents(self::REPO_ROOT . '/views/pages/auth/wechat.php');
        self::assertDoesNotMatchRegularExpression(
            '/id="authEnter"[^>]*(?<!aria-)\bdisabled\b/',
            $view,
            '登录按钮不得用裸 disabled 属性（点击零反馈）；用 weui-btn_disabled 软禁用'
        );
        self::assertStringContainsString('weui-btn_disabled', $view, '初始未勾选须有视觉禁用态');
        self::assertStringContainsString('aria-disabled="true"', $view, '软禁用须同步 aria-disabled');
        self::assertStringContainsString('微信一键登录', $view, '按钮文案须传达微信登录动作');
        self::assertStringContainsString('id="weuiAgreeError"', $view, '协议校验须有持久内联错误节点');
        self::assertStringNotContainsString('id="weuiAgreeError" class="agreement-error" role="alert"', $view);
        self::assertStringContainsString('aria-describedby="weuiAgreeText weuiAgreeError"', $view, 'checkbox 须关联协议正文与错误说明');
        // 2026-11-21 前端重构：登录页顶栏复用 page-header 组件（原生 weui-header + 唯一 h1）。
        self::assertStringContainsString("View::component('page-header'", $view, '登录页顶栏须复用 page-header 组件');
        self::assertStringContainsString("'title' => '微信登录'", $view, '页面标题须为「微信登录」');
        self::assertStringContainsString("'backAriaLabel' => '返回首页'", $view, '登录页须有返回首页路径');
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        $loginHeader = View::component('page-header', [
            'backHref' => '/app/', 'backLabel' => '首页', 'backAriaLabel' => '返回首页',
            'title' => '微信登录',
        ]);
        self::assertStringContainsString('<header class="weui-header bg-white">', $loginHeader, '登录页须使用原生 WeUI header');
        self::assertStringContainsString('<nav class="weui-header-left" aria-label="页面导航">', $loginHeader, '登录页须提供一致且不重复 landmark 的可见返回导航');
        self::assertStringContainsString('class="f-black" href="/app/"', $loginHeader, '登录页须有返回首页路径');
        self::assertStringContainsString('<h1 class="weui-header-title f-black">微信登录</h1>', $loginHeader, '页面标题须使用唯一 h1');
        self::assertStringContainsString('class="weui-msg login-task"', $view, '登录说明须使用原生 WeUI msg');
        self::assertStringContainsString('id="login-purpose-title" class="weui-msg__title">登录后继续</h2>', $view, '正式登录页须采用单一任务标题');
        self::assertStringContainsString('用微信登录后，您可以查看订单和寻宠素材', $view, '登录任务须说明微信身份确认及后续去向');
        self::assertStringContainsString('class="agreement-field login-agreement"', $view, '协议区须使用原生 WeUI agree 组件');
        self::assertStringContainsString('class="weui-msg__opr-area"', $view, '协议与主 CTA 须收进 WeUI msg 操作区');
        self::assertStringContainsString('class="login-brand-logo" src="/app/assets/img/logo.png"', $view, '登录门须使用现有品牌 logo');
        self::assertStringNotContainsString('flow-header--green', $view, '极简登录门不得增加渐变品牌条');
        self::assertStringNotContainsString('<main class="flow-content">', $view, 'base layout 已拥有 main landmark，登录页不得嵌套 main');

        $script = (string) file_get_contents(self::REPO_ROOT . '/assets/js/pages/auth-wechat.js');
        self::assertStringContainsString('is-error-pulse', $script, '未勾选点击须触发协议区错误脉冲');
        self::assertStringContainsString("setAttribute('aria-invalid', 'true')", $script, '未勾选时须标记 checkbox 无效');
        self::assertStringContainsString('error.hidden = false', $script, '未勾选时须展示持久错误说明');
        self::assertStringContainsString("setAttribute('role', 'alert')", $script, '展示时才进入无障碍通知流');
        self::assertStringContainsString("setAttribute('aria-live', 'assertive')", $script);
        self::assertStringContainsString('checkbox.focus', $script, '校验失败须把焦点移到 checkbox');
        self::assertDoesNotMatchRegularExpression('/notify|toast/', $script, '局部校验不得调用带全屏 mask 的 toast');
        self::assertStringContainsString('weui-btn_loading', $script, '跳转 OAuth 须有 loading 防双击');
        self::assertStringContainsString('action="/app/login/start"', $view, 'OAuth 入口不得漂移');
        self::assertStringContainsString('weui-btn_disabled', $script, '勾选状态须切换视觉禁用类');

        $css = (string) file_get_contents(self::REPO_ROOT . '/assets/css/common.css');
        self::assertStringContainsString('.flow-page .agreement-field.is-error', $css, '协议区错误态须覆盖 flow-page');
        self::assertStringContainsString('.flow-page .agreement-error', $css, '协议内联错误须有可读样式');
        self::assertMatchesRegularExpression('/\.flow-page \.is-error-pulse\{animation:form-error-pulse/', $css, '错误脉冲动画须覆盖 flow-page');
        self::assertMatchesRegularExpression('/prefers-reduced-motion[^}]*\{[^@]*\.flow-page \.is-error-pulse/s', $css, 'reduce-motion 下 flow-page 脉冲须关闭');
    }

    /**
     * 登录页 bfcache 返回恢复守卫（2026-07-03）。
     *
     * 点击「微信一键登录」后按钮进入 loading（redirecting=true + weui-btn_loading +
     * 文案「正在跳转微信…」）再跳 OAuth。微信 webview / iOS Safari 从授权页返回时命中
     * bfcache，页面连同 JS 状态原样复原：按钮永久卡 loading、redirecting 吞掉所有后续
     * 点击 → 用户回到登录页后无法再次登录。JS 必须监听 pageshow(persisted) 重置状态机。
     */
    public function testLoginOauthLoadingStateRecoversFromBfcacheRestore(): void
    {
        $script = (string) file_get_contents(self::REPO_ROOT . '/assets/js/pages/auth-wechat.js');

        self::assertStringContainsString("'pageshow'", $script, '须监听 pageshow 处理 bfcache 返回');
        self::assertStringContainsString('persisted', $script, '须按 event.persisted 识别 bfcache 复原');
        self::assertMatchesRegularExpression(
            '/redirecting\s*=\s*false/',
            $script,
            'bfcache 复原须重置 redirecting 防双击锁，否则按钮永久失效'
        );
        self::assertMatchesRegularExpression(
            '/classList\.remove\([^)]*weui-btn_loading/',
            $script,
            'bfcache 复原须摘除 loading 态恢复按钮可用'
        );
    }
}
