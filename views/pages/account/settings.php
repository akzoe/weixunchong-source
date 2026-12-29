<?php
$deletion = is_array($accountProjectionPage['deletion'] ?? null)
    ? $accountProjectionPage['deletion']
    : [];
$deletionState = (string) ($deletion['state'] ?? 'unavailable');
if (!in_array($deletionState, ['ready', 'blocked', 'unavailable'], true)) {
    $deletionState = 'unavailable';
}
$deletionFacts = [];
if (is_array($deletion['facts'] ?? null)) {
    foreach ($deletion['facts'] as $fact) {
        if (is_string($fact) && trim($fact) !== '') {
            $deletionFacts[] = trim($fact);
        }
    }
}
$deletionMessage = trim((string) ($deletion['message'] ?? ''));
$deletionFixUrl = trim((string) ($deletion['fix_url'] ?? ''));
$deletionFixLabel = trim((string) ($deletion['fix_label'] ?? ''));
$identityDescription = trim((string) ($accountProjectionPage['identity']['description'] ?? ''));
if ($deletionState !== 'ready') {
    if ($deletionMessage === '') {
        $deletionMessage = '暂时无法确认注销条件，请刷新账户状态后再试。';
    }
    if (preg_match('#^/app(?:/|$)#', $deletionFixUrl) !== 1) {
        $deletionFixUrl = '/app/user';
    }
    if ($deletionFixLabel === '') {
        $deletionFixLabel = '刷新账户状态';
    }
}

if (!function_exists('account_render_menu_items')) {
    function account_render_menu_items(array $items): void
    {
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $kind = (string) ($item['kind'] ?? '');
            $itemId = (string) ($item['id'] ?? '');
            $title = (string) ($item['title'] ?? '');
            $description = (string) ($item['description'] ?? '');
            $meta = (string) ($item['meta'] ?? '');
            if ($kind === 'disclosure') {
                $nested = is_array($item['items'] ?? null) ? $item['items'] : [];
                ?>
                <details<?= $itemId !== '' ? ' data-od-id="' . View::e($itemId) . '"' : '' ?>>
                  <summary class="weui-cell weui-cell_access">
                    <span class="weui-cell__bd"><?= View::e($title) ?></span>
                    <span class="weui-cell__ft"></span>
                  </summary>
                  <?php account_render_menu_items($nested); ?>
                </details>
                <?php
                continue;
            }
            if ($kind === 'copy') {
                ?>
              <div class="weui-cell account-menu-item account-copy-row">
                <div class="weui-cell__bd">
                  <p><?= View::e($title) ?></p>
                  <?php if ($description !== ''): ?><p class="weui-media-box__desc account-menu-description"><?= View::e($description) ?></p><?php endif; ?>
                  <p class="weui-media-box__desc flow-wrap" data-copy-value><?= View::e((string) ($item['value'] ?? '')) ?></p>
                </div>
                <div class="weui-cell__ft">
                  <button type="button" class="weui-btn weui-btn_mini weui-btn_plain-primary flow-top-action account-copy-action" data-action="copy-wechat" data-wechat="<?= View::e((string) ($item['value'] ?? '')) ?>"><span data-busy-label>复制</span></button>
                </div>
              </div>
              <div id="accountCopyStatus" class="weui-cells__tips" role="status" aria-live="polite" aria-atomic="true" hidden></div>
                <?php
                continue;
            }
            if ($kind === 'status') {
                ?>
              <div<?= $itemId !== '' ? ' data-od-id="' . View::e($itemId) . '"' : '' ?> class="weui-cell account-menu-item" data-item-kind="status">
                <div class="weui-cell__bd">
                  <p><?= View::e($title) ?></p>
                  <?php if ($description !== ''): ?><p class="weui-media-box__desc account-menu-description"><?= View::e($description) ?></p><?php endif; ?>
                </div>
                <span class="weui-cell__ft account-menu-meta flow-wrap"><?= View::e($meta) ?></span>
              </div>
                <?php
                continue;
            }
            ?>
              <a<?= $itemId !== '' ? ' data-od-id="' . View::e($itemId) . '"' : '' ?> class="weui-cell weui-cell_access account-menu-item" href="<?= View::e((string) ($item['href'] ?? '')) ?>">
                <div class="weui-cell__bd">
                  <p><?= View::e($title) ?></p>
                  <?php if ($description !== ''): ?><p class="weui-media-box__desc account-menu-description"><?= View::e($description) ?></p><?php endif; ?>
                </div>
                <span class="weui-cell__ft account-menu-meta flow-wrap"><?= View::e($meta) ?></span>
              </a>
            <?php
        }
    }
}
?>
<div class="flow-page account-page visual-page page">
  <div class="flow-shell">
    <?php echo View::component('page-header', [
      'class' => 'account-header',
      'backHref' => '/app/', 'backLabel' => '首页', 'backAriaLabel' => '返回首页',
      'title' => '我的',
    ]); ?>

    <div class="flow-content">
      <div id="accountSettingsStatus" class="weui-cells__tips" role="status" aria-live="polite" aria-atomic="true" hidden></div>
      <div id="accountLogoutStatus" class="weui-cells__tips" role="status" aria-live="polite" aria-atomic="true" hidden></div>

      <section data-od-id="account-section-identity" class="weui-cells" aria-labelledby="account-identity-title">
        <div class="weui-media-box weui-media-box_appmsg">
          <div class="weui-media-box__hd">
            <?php if ($accountProjectionPage['identity']['avatar_url'] !== ''): ?>
              <span class="weui-avatar-circle"><img class="weui-media-box__thumb" src="<?= View::e($accountProjectionPage['identity']['avatar_url']) ?>" alt="" referrerpolicy="no-referrer"></span>
            <?php else: ?>
              <span class="weui-avatar-circle bg-green f-white" aria-hidden="true">微</span>
            <?php endif; ?>
          </div>
          <div class="weui-media-box__bd">
            <h2 id="account-identity-title" class="weui-media-box__title flow-wrap"><span class="wrap"><?= View::e($accountProjectionPage['identity']['username']) ?></span></h2>
            <?php if ($identityDescription !== ''): ?>
              <p class="weui-media-box__desc flow-wrap"><?= View::e($identityDescription) ?></p>
            <?php endif; ?>
          </div>
        </div>
      </section>

      <?php if (!empty($accountProjectionPage['has_pending_task'])): ?>
      <section data-od-id="account-section-next" class="weui-msg account-task-panel" aria-labelledby="account-next-action-title">
        <div class="weui-msg__icon-area"><i class="<?= !empty($accountProjectionPage['projection_unavailable']) ? 'weui-icon-warn' : 'weui-icon-info' ?> weui-icon_msg" aria-hidden="true"></i></div>
        <div class="weui-msg__text-area">
          <h2 id="account-next-action-title" class="weui-msg__title"><?= View::e($accountProjectionPage['primary_action']['label']) ?></h2>
          <p class="weui-msg__desc account-action-description"<?= $accountProjectionPage['projection_unavailable'] ? ' role="alert"' : ' aria-live="polite"' ?>><?= View::e($accountProjectionPage['primary_action']['description']) ?></p>
        </div>
        <div class="weui-msg__opr-area">
          <p class="weui-btn-area">
            <a data-od-id="account-primary-action" class="<?= View::e($accountProjectionPage['primary_action_class']) ?>" href="<?= View::e($accountProjectionPage['primary_action']['url']) ?>"><span class="account-action-title"><?= View::e($accountProjectionPage['primary_action']['label']) ?></span></a>
          </p>
        </div>
      </section>
      <?php endif; ?>

      <?php if (!empty($accountProjectionPage['order_grids'])): ?>
      <h2 id="account-order-grids-title" class="weui-cells__title"><?= View::e($accountProjectionPage['order_grids_title']) ?></h2>
      <nav class="weui-grids" data-od-id="account-order-grids" aria-labelledby="account-order-grids-title">
        <?php foreach ($accountProjectionPage['order_grids'] as $grid): ?>
          <a class="weui-grid"<?= $grid['id'] !== '' ? ' data-od-id="' . View::e($grid['id']) . '"' : '' ?> href="<?= View::e($grid['href']) ?>">
            <div class="weui-grid__icon" aria-hidden="true"><span class="<?= View::e($grid['icon']) ?>"></span></div>
            <p class="weui-grid__label"><?= View::e($grid['title']) ?></p>
          </a>
        <?php endforeach; ?>
      </nav>
      <?php endif; ?>

      <details class="weui-cells">
        <summary class="weui-cell weui-cell_access">
          <span class="weui-cell__bd">找回已付订单</span>
          <span class="weui-cell__ft"></span>
        </summary>
        <form class="weui-cells_form" method="post" action="/app/user/materials/recover/verify" data-material-claim-form data-recovery-request="/app/user/materials/recover/request">
          <input type="hidden" name="csrf_token" value="<?= View::e($accountProjectionPage['csrf_token']) ?>">
          <p class="weui-cells__tips">仅限尚未绑定微信的订单。验证后，订单将绑定到当前微信，不能再次绑定。</p>
          <div class="weui-cell">
            <label class="weui-label" for="recoverOrder">订单号</label>
            <div class="weui-cell__bd"><input id="recoverOrder" class="weui-input" type="text" name="order_number" required maxlength="32" autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="粘贴付款成功页的订单号"></div>
          </div>
          <div class="weui-cell">
            <label class="weui-label" for="recoverPhone">原手机号</label>
            <div class="weui-cell__bd"><input id="recoverPhone" class="weui-input" type="tel" name="phone" required maxlength="11" pattern="1[3-9][0-9]{9}" autocomplete="tel-national" placeholder="下单时填写的手机号"></div>
          </div>
          <div class="weui-cell weui-cell_vcode">
            <label class="weui-label" for="recoverOtp">验证码</label>
            <div class="weui-cell__bd"><input id="recoverOtp" class="weui-input" type="text" name="otp" required inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" placeholder="6 位数字"></div>
            <div class="weui-cell__ft"><button type="button" class="weui-vcode-btn">获取验证码</button></div>
          </div>
          <p id="materialClaimStatus" class="weui-cells__tips" role="status" aria-live="polite"></p>
          <div class="weui-btn-area"><button type="submit" class="weui-btn weui-btn_default">验证并绑定当前微信</button></div>
          <p class="weui-cells__tips">找不到订单号或收不到短信？请在下方「联系我们」向客服提供付款凭证。请勿告诉他人验证码。</p>
        </form>
      </details>

      <?php foreach ($accountProjectionPage['menus'] as $menu): ?>
        <?php $menuCollapsed = !empty($menu['collapsed']); ?>
        <?php if (!$menuCollapsed): ?>
        <h2 id="<?= View::e($menu['id']) ?>-title" class="weui-cells__title"><?= View::e($menu['title']) ?></h2>
        <?php endif; ?>
        <section id="<?= View::e($menu['id']) ?>" data-od-id="<?= View::e($menu['id']) ?>" class="weui-cells"<?= $menuCollapsed ? '' : ' aria-labelledby="' . View::e($menu['id']) . '-title"' ?>>
          <?php if ($menuCollapsed): ?>
          <details>
            <summary class="weui-cell weui-cell_access">
              <span class="weui-cell__bd"><?= View::e($menu['title']) ?></span>
              <span class="weui-cell__ft"></span>
            </summary>
            <?php account_render_menu_items(is_array($menu['items'] ?? null) ? $menu['items'] : []); ?>
          </details>
          <?php else: ?>
            <?php account_render_menu_items(is_array($menu['items'] ?? null) ? $menu['items'] : []); ?>
          <?php endif; ?>
        </section>
      <?php endforeach; ?>

      <h2 id="account-security-title" class="weui-cells__title">账户与安全</h2>
      <section data-od-id="account-security" class="weui-cells" aria-labelledby="account-security-title">
          <details id="delete-section">
            <summary class="weui-cell weui-cell_access u-danger-panel__hd" aria-controls="delete-section-body">
              <span class="weui-cell__bd">注销账户</span><span class="weui-cell__ft"></span>
            </summary>
            <div id="delete-section-body" data-account-deletion-state="<?= View::e($deletionState) ?>">
              <div id="account-deletion-facts" class="weui-cells__tips account-delete-notes">
                <?php foreach ($deletionFacts as $fact): ?><p>· <?= View::e($fact) ?></p><?php endforeach; ?>
              </div>
              <?php if ($deletionState === 'ready'): ?>
                <div class="weui-cells weui-cells_checkbox account-delete-confirm">
                  <label class="weui-cell weui-check__label" for="delete-account-agree">
                    <div class="weui-cell__hd">
                      <input id="delete-account-agree" class="weui-check" type="checkbox">
                      <i class="weui-icon-checked"></i>
                    </div>
                    <div class="weui-cell__bd"><p>我已阅读并了解以上注销影响</p></div>
                  </label>
                </div>
                <div class="weui-btn-area">
                  <input type="hidden" name="csrf_token" value="<?= View::e($accountProjectionPage['csrf_token']) ?>">
                  <button id="submitDeleteBtn" class="weui-btn weui-btn_warn" type="button" disabled aria-disabled="true">确认注销</button>
                </div>
              <?php else: ?>
                <div id="delete-account-blocker" class="weui-cells weui-cells_form" role="status" aria-live="polite">
                  <div class="weui-cell<?= $deletionState === 'unavailable' ? ' weui-cell_warn' : '' ?>">
                    <div class="weui-cell__bd"><p><?= View::e($deletionMessage) ?></p></div>
                    <?php if ($deletionState === 'unavailable'): ?><div class="weui-cell__ft"><i class="weui-icon-warn" aria-hidden="true"></i></div><?php endif; ?>
                  </div>
                  <a class="weui-cell weui-cell_access" data-action="resolve-delete-blocker" href="<?= View::e($deletionFixUrl) ?>">
                    <div class="weui-cell__bd"><p><?= View::e($deletionFixLabel) ?></p></div>
                    <span class="weui-cell__ft"></span>
                  </a>
                </div>
              <?php endif; ?>
            </div>
          </details>
        <form class="account-logout-form" action="/app/user/logout" method="post">
          <input type="hidden" name="csrf_token" value="<?= View::e($accountProjectionPage['csrf_token']) ?>">
          <div class="weui-btn-area">
            <button type="submit" class="weui-btn weui-btn_default">退出登录</button>
          </div>
        </form>
      </section>

      <?php if ($accountProjectionPage['admin_dashboard_url'] !== ''): ?>
      <div class="weui-footer">
        <p class="weui-footer__text"><a href="<?= View::e($accountProjectionPage['admin_dashboard_url']) ?>">管理后台</a></p>
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<!-- P3 W3-1（2026-05-03）：inline JS 已移到 assets/js/pages/account-settings.js -->

<!-- PV 埋点 -->
<img src="<?= View::e($accountProjectionPage['tracking_pixel_url']) ?>" class="is-tracking-pixel" alt="" aria-hidden="true">
