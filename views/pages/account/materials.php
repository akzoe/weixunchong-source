<?php
$isOrderDetail = !empty($isOrderDetail);
$deliveries = is_array($workspace['deliveries'] ?? null) ? $workspace['deliveries'] : [];
$claimCheckout = (string) ($claimCheckout ?? '');
$claimRecovery = (string) ($claimRecovery ?? '');
$claimProofName = $claimRecovery !== '' ? 'recovery_id' : 'checkout_id';
$claimProofValue = $claimRecovery !== '' ? $claimRecovery : $claimCheckout;
$materialsUrl = (string) ($materialsUrl ?? '/app/user/materials?workspace=1');
?>
<div class="flow-page account-page material-workspace-page visual-page page" data-material-return-url="<?= View::e($materialsUrl) ?>">
  <div class="flow-shell">
    <?php echo View::component('page-header', [
      'class' => 'account-header',
      'backHref' => $isOrderDetail ? '/app/orders' : '/app/user',
      'backLabel' => $isOrderDetail ? '订单' : '我的',
      'backAriaLabel' => $isOrderDetail ? '返回订单列表' : '返回我的',
      'title' => $isOrderDetail ? '订单详情' : '我的素材',
      'rightHtml' => $isOrderDetail ? '' : '<a class="u-link" href="/app/orders">历史订单</a>',
      'rightAriaHidden' => false,
    ]); ?>
    <div class="flow-content">
      <?php if ($isOrderDetail): ?>
      <p class="weui-cells__tips flow-wrap">订单号：<?= View::e((string) ($orderNumber ?? '')) ?>。下方显示这笔订单中各项素材的生成进度。</p>
      <?php endif; ?>
      <?php if ($downloadFeedback === 'failed'): ?>
        <?php echo View::component('result-card', [
          'icon' => 'warn', 'titleId' => 'materials-download-failed-title',
          'title' => '下载链接已失效',
          'desc' => '素材仍在。请在下方重新选择要下载的素材。',
        ]); ?>
      <?php endif; ?>

      <?php if ($deliveries === []): ?>
        <?php
          $emptyDesc = $claimProofValue !== ''
              ? '请用付款时填写的手机号接收验证码，认领素材。'
              : '历史寻宠启事海报请到订单列表查看。';
          $emptyActions = $claimProofValue === ''
              ? [['href' => '/app/orders', 'label' => '去订单列表', 'variant' => 'default']]
              : [];
        ?>
        <?php echo View::component('result-card', [
          'icon' => 'info', 'titleId' => 'materials-empty-title',
          'title' => '暂时没有可查看的寻宠素材',
          'desc' => $emptyDesc,
          'actions' => $emptyActions,
        ]); ?>
      <?php else: ?>
        <section aria-label="我的交付列表">
          <?php foreach ($deliveries as $delivery): ?>
            <?php
              $petName = (string) ($delivery['pet_name'] ?: '寻宠素材');
              $publicHref = (string) ($delivery['public_href'] ?? '');
              $deliveryId = (int) ($delivery['delivery_id'] ?? 0);
              $actionToken = (string) ($delivery['action_token'] ?? '');
              $hasRecovery = !empty($delivery['recovery']) && is_array($delivery['recovery']);
              $hasRefund = !empty($delivery['refund']) && is_array($delivery['refund']);
              $hasDownloads = !empty($delivery['downloads']) && is_array($delivery['downloads']);
              $hasClueNotice = !empty($delivery['clues']['notice']) && is_array($delivery['clues']['notice']);
              $hasClueItems = !empty($delivery['clues']['items']) && is_array($delivery['clues']['items']);
              $hasAftersales = !empty($delivery['aftersales_token']);
              $hasActionToken = $actionToken !== '';
              $status = (string) ($delivery['status'] ?? '');
              $planName = ConfigLoader::getPlans((string) ($delivery['plan_type'] ?? ''))['name_short'] ?? '';
              $hasGuide = !$hasRefund && is_numeric($delivery['paid_amount'] ?? null)
                  && !in_array($status, [PetMaterialDelivery::REFUNDED, PetMaterialDelivery::AWAITING_PAYMENT], true);
              $guide = ['DOG' => 'FindMyDog', 'CAT' => 'FindMyCat'][strtoupper((string) ($delivery['species'] ?? ''))] ?? 'FindMyPet';
              $pendingStatus = (string) ($delivery['pending_status'] ?? '');
              $pendingLabel = [
                  PetMaterialDelivery::GENERATING => '正在生成新版',
                  PetMaterialDelivery::GENERATION_FAILED => '新版生成失败',
                  PetMaterialDelivery::READY_PRIVATE => '新版已就绪，等待您公开',
              ][$pendingStatus] ?? '';
              $canExpedite = !empty($delivery['recovery']['can_request']);
              $isReadyPrivate = $status === PetMaterialDelivery::READY_PRIVATE;
              $isPublicFamily = in_array($status, [PetMaterialDelivery::PUBLIC, PetMaterialDelivery::CONTACT_HIDDEN], true);
              $isClosedFamily = in_array($status, [PetMaterialDelivery::CLOSED, PetMaterialDelivery::RECOVERED, PetMaterialDelivery::EXPIRED], true);
              $canUpdate = $hasActionToken
                  && empty($delivery['pending_update'])
                  && in_array($status, [
                      PetMaterialDelivery::READY_PRIVATE,
                      PetMaterialDelivery::PUBLIC,
                      PetMaterialDelivery::CONTACT_HIDDEN,
                      PetMaterialDelivery::GENERATION_FAILED,
                  ], true);
              $showPublishAgree = $hasActionToken && ($isReadyPrivate || ($isPublicFamily && !empty($delivery['pending_ready']))
                  || ($isClosedFamily && (empty($delivery['pending_update']) || !empty($delivery['pending_ready']))));
              $publishAction = $isClosedFamily ? 'reopen' : 'publish';
              $publishLabel = $isClosedFamily ? '重新公开' : '公开此版本';
              $publishFormId = 'material-publish-' . $deliveryId;
              $expediteFormId = 'material-expedite-' . $deliveryId;
              $hasExtra = $publicHref !== ''
                  || $hasRecovery
                  || $hasRefund
                  || $hasDownloads
                  || $hasGuide
                  || $hasAftersales
                  || $hasActionToken
                  || $hasClueItems
                  || $hasClueNotice;
            ?>
            <div class="weui-panel" id="material-<?= $deliveryId ?>" tabindex="-1" data-material-card>
              <div class="weui-panel__bd">
                <?php if ($hasActionToken && $canExpedite): ?>
                <form id="<?= View::e($expediteFormId) ?>" method="post" action="/app/user/materials/expedite" data-material-expedite-form data-material-public-controls>
                  <input type="hidden" name="csrf_token" value="<?= View::e(CsrfProtection::getToken()) ?>">
                  <input type="hidden" name="t" value="<?= View::e($actionToken) ?>">
                </form>
                <?php elseif ($showPublishAgree): ?>
                <form id="<?= View::e($publishFormId) ?>" method="post" action="/app/user/materials/public" data-material-public-form data-material-public-controls>
                  <input type="hidden" name="csrf_token" value="<?= View::e(CsrfProtection::getToken()) ?>">
                  <input type="hidden" name="t" value="<?= View::e($actionToken) ?>">
                  <input type="hidden" name="action" value="<?= View::e($publishAction) ?>">
                </form>
                <?php endif; ?>

                <div class="weui-form-preview">
                  <?php if ($publicHref !== ''): ?>
                  <a class="f-black" href="<?= View::e($publicHref) ?>" aria-label="打开<?= View::e($petName) ?>">
                  <?php endif; ?>
                  <div class="weui-form-preview__hd">
                    <div class="weui-form-preview__item">
                      <label class="weui-form-preview__label">素材</label>
                      <?php if ($publicHref !== ''): ?>
                      <span class="weui-form-preview__value"><?= View::e($petName) ?></span>
                      <?php else: ?>
                      <em class="weui-form-preview__value"><?= View::e($petName) ?></em>
                      <?php endif; ?>
                    </div>
                  </div>
                  <div class="weui-form-preview__bd">
                    <div class="weui-form-preview__item">
                      <?php if ($planName !== '' && is_numeric($delivery['paid_amount'] ?? null)): ?>
                      <label class="weui-form-preview__label">工具包</label>
                      <span class="weui-form-preview__value"><?= View::e($planName) ?> · 实付 ¥<?= number_format((float) $delivery['paid_amount'], 2, '.', '') ?></span>
                    </div>
                    <div class="weui-form-preview__item">
                      <?php endif; ?>
                      <label class="weui-form-preview__label">状态</label>
                      <span class="weui-form-preview__value"><?= View::e((string) $delivery['status_label']) ?></span>
                    </div>
                    <?php if ($pendingLabel !== ''): ?>
                    <div class="weui-form-preview__item">
                      <label class="weui-form-preview__label">更正进度</label>
                      <span class="weui-form-preview__value"><?= View::e($pendingLabel) ?></span>
                    </div>
                    <?php endif; ?>
                    <?php if ($isPublicFamily && !empty($delivery['expires_at'])): ?>
                    <div class="weui-form-preview__item">
                      <label class="weui-form-preview__label">公开至</label>
                      <span class="weui-form-preview__value"><?= View::e((string) $delivery['expires_at']) ?></span>
                    </div>
                    <?php endif; ?>
                  </div>
                  <?php if ($publicHref !== ''): ?>
                  </a>
                  <?php endif; ?>

                  <?php if ($hasExtra): ?>
                  <p
                    class="weui-cells__tips"
                    data-material-feedback
                    role="status"
                    aria-live="polite"
                    aria-atomic="true"
                    <?php if (!$hasRecovery): ?>hidden<?php endif; ?>
                  ><?php if ($hasRecovery): ?><?= View::e((string) $delivery['recovery']['label']) ?>：<?= View::e((string) $delivery['recovery']['message']) ?><?php endif; ?></p>
                  <?php if ($hasRefund): ?>
                    <p class="weui-cells__tips" role="status" aria-live="polite"><?= View::e((string) $delivery['refund']['label']) ?>：<?= View::e((string) $delivery['refund']['message']) ?></p>
                  <?php endif; ?>
                  <?php if ($hasClueNotice): ?>
                    <p class="weui-cells__tips" role="status"><?= View::e((string) $delivery['clues']['notice']['message']) ?></p>
                  <?php endif; ?>

                  <?php if ($showPublishAgree && $status === PetMaterialDelivery::CONTACT_HIDDEN): ?>
                  <p class="weui-cells__tips">新版仍隐藏联系方式。如需公开电话，请先关闭公开，再重新公开并勾选“同时公开联系方式”。</p>
                  <?php elseif ($showPublishAgree): ?>
                  <label class="weui-agree"><input form="<?= View::e($publishFormId) ?>" class="weui-agree__checkbox" type="checkbox" name="share_contact" value="1"> <span class="weui-agree__text">同时公开联系方式</span></label>
                  <?php endif; ?>

                  <?php if ($publicHref !== ''): ?>
                  <div class="weui-form-preview__ft">
                    <a class="weui-form-preview__btn weui-form-preview__btn_default" href="<?= View::e($publicHref) ?>">查看公开页</a>
                    <button class="weui-form-preview__btn weui-form-preview__btn_primary" type="button" data-material-copy-public-url="<?= View::e($publicHref) ?>">复制公开链接</button>
                  </div>
                  <p class="weui-cells__tips">点“复制公开链接”，再把链接发给朋友。也可以在微信里点“查看公开页”，通过右上角菜单转发。</p>
                  <?php endif; ?>
                  <?php if ($hasActionToken && $canExpedite): ?>
                  <div class="weui-form-preview__ft">
                    <button form="<?= View::e($expediteFormId) ?>" class="weui-form-preview__btn weui-form-preview__btn_primary" type="submit">申请加急</button>
                  </div>
                  <?php endif; ?>
                  <?php if ($showPublishAgree && ($publicHref === '' || !empty($delivery['pending_ready']))): ?>
                  <div class="weui-form-preview__ft">
                    <button form="<?= View::e($publishFormId) ?>" class="weui-form-preview__btn weui-form-preview__btn_primary" type="submit"><?= View::e($publishLabel) ?></button>
                  </div>
                  <?php endif; ?>
                  <?php endif; ?>
                  <?php if ($status === PetMaterialDelivery::GENERATING || $pendingStatus === PetMaterialDelivery::GENERATING): ?>
                  <p class="weui-cells__tips">无需停留在本页，稍后可从「我的订单」返回本单查看进度。</p>
                  <div class="weui-form-preview__ft">
                    <a class="weui-form-preview__btn weui-form-preview__btn_primary" href="<?= View::e($materialsUrl) ?>">刷新查看进度</a>
                  </div>
                  <?php endif; ?>
                </div>

                <?php if ($hasDownloads || $hasGuide || $hasAftersales): ?>
                <h2 class="weui-cells__title" id="material-downloads-<?= $deliveryId ?>">素材与服务</h2>
                <div class="weui-cells" aria-labelledby="material-downloads-<?= $deliveryId ?>">
                  <?php if ($hasDownloads): ?>
                    <?php foreach ($delivery['downloads'] as $material => $token): ?>
                      <?php
                        $downloadHref = '/app/user/materials/download?t=' . rawurlencode((string) $token);
                        $materialLabel = PetMaterialDelivery::materialLabel((string) $material);
                      ?>
                      <a class="weui-cell weui-cell_access" href="<?php echo htmlspecialchars($downloadHref, ENT_QUOTES, 'UTF-8'); ?>" aria-label="下载<?= View::e($petName) ?>的<?= View::e($materialLabel) ?>">
                        <div class="weui-cell__bd"><p><?php echo htmlspecialchars($materialLabel, ENT_QUOTES, 'UTF-8'); ?></p></div>
                        <span class="weui-cell__ft"></span>
                      </a>
                    <?php endforeach; ?>
                  <?php endif; ?>
                  <?php if ($hasGuide): ?>
                    <a class="weui-cell weui-cell_access" href="/app/public/ebook/<?= View::e($guide) ?>.pdf" download>
                      <div class="weui-cell__bd"><p>下载寻宠指南电子书（PDF）</p></div>
                      <span class="weui-cell__ft"></span>
                    </a>
                  <?php endif; ?>
                  <?php if ($hasAftersales): ?>
                    <a class="weui-cell weui-cell_access" href="/app/delivery/aftersales?t=<?= rawurlencode((string) $delivery['aftersales_token']) ?>">
                      <div class="weui-cell__bd"><p>申请人工处理</p></div>
                      <span class="weui-cell__ft"></span>
                    </a>
                  <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php if ($hasClueItems): ?>
                  <h2 class="weui-cells__title">收到的线索</h2>
                  <?php foreach ($delivery['clues']['items'] as $clue): ?>
                    <?php if (!is_array($clue)) { continue; } ?>
                    <?php
                      $clueId = (int) ($clue['id'] ?? 0);
                      $archiveFormId = 'material-clue-archive-' . $deliveryId . '-' . $clueId;
                      $usefulFormId = 'material-clue-useful-' . $deliveryId . '-' . $clueId;
                      $reportFormId = 'material-clue-report-' . $deliveryId . '-' . $clueId;
                    ?>
                    <div class="weui-media-box weui-media-box_text">
                      <h4 class="weui-media-box__title"><?= View::e((string) ($clue['status_label'] ?? '')) ?> · <?= View::e((string) ($clue['created_at'] ?? '')) ?></h4>
                      <p class="weui-media-box__desc flow-wrap"><?= nl2br(View::e((string) ($clue['body'] ?? '')), false) ?></p>
                      <?php if (trim((string) ($clue['contact'] ?? '')) !== ''): ?>
                        <p class="weui-media-box__desc">联系方式 <?= View::e((string) $clue['contact']) ?></p>
                      <?php endif; ?>
                      <?php if (trim((string) ($clue['seen_at'] ?? '')) !== ''): ?>
                        <p class="weui-media-box__desc">看到它的日期 <?= View::e((string) $clue['seen_at']) ?></p>
                      <?php endif; ?>
                      <?php if ($hasActionToken): ?>
                      <form id="<?= View::e($archiveFormId) ?>" method="post" action="/app/user/materials/clue" data-material-clue-form>
                        <input type="hidden" name="csrf_token" value="<?= View::e(CsrfProtection::getToken()) ?>">
                        <input type="hidden" name="t" value="<?= View::e($actionToken) ?>">
                        <input type="hidden" name="clue_id" value="<?= $clueId ?>">
                        <input type="hidden" name="action" value="archive">
                      </form>
                      <form id="<?= View::e($usefulFormId) ?>" method="post" action="/app/user/materials/clue" data-material-clue-form>
                        <input type="hidden" name="csrf_token" value="<?= View::e(CsrfProtection::getToken()) ?>">
                        <input type="hidden" name="t" value="<?= View::e($actionToken) ?>">
                        <input type="hidden" name="clue_id" value="<?= $clueId ?>">
                        <input type="hidden" name="action" value="useful">
                      </form>
                      <form id="<?= View::e($reportFormId) ?>" method="post" action="/app/user/materials/clue" data-material-clue-form>
                        <input type="hidden" name="csrf_token" value="<?= View::e(CsrfProtection::getToken()) ?>">
                        <input type="hidden" name="t" value="<?= View::e($actionToken) ?>">
                        <input type="hidden" name="clue_id" value="<?= $clueId ?>">
                        <input type="hidden" name="action" value="report">
                      </form>
                      <div class="weui-form-preview">
                        <div class="weui-form-preview__ft">
                          <button form="<?= View::e($archiveFormId) ?>" class="weui-form-preview__btn weui-form-preview__btn_default" type="submit">归档</button>
                          <button form="<?= View::e($usefulFormId) ?>" class="weui-form-preview__btn weui-form-preview__btn_primary" type="submit">有用</button>
                          <button form="<?= View::e($reportFormId) ?>" class="weui-form-preview__btn weui-form-preview__btn_default" type="submit">举报</button>
                        </div>
                      </div>
                      <?php endif; ?>
                    </div>
                  <?php endforeach; ?>
                <?php endif; ?>

                <?php if ($hasActionToken && ($isPublicFamily || !empty($delivery['pending_update']))): ?>
                <?php
                  $hideFormId = 'material-hide-' . $deliveryId;
                  $withdrawFormId = 'material-withdraw-' . $deliveryId;
                  $recoveredFormId = 'material-recovered-' . $deliveryId;
                  $closeFormId = 'material-close-' . $deliveryId;
                  $secondaryBtns = [];
                  if ($status === PetMaterialDelivery::PUBLIC && !empty($delivery['public_contact_enabled'])) {
                      $secondaryBtns[] = ['id' => $hideFormId, 'action' => 'hide_contact', 'label' => '隐藏电话', 'class' => 'weui-form-preview__btn weui-form-preview__btn_default'];
                  }
                  if (!empty($delivery['pending_update'])) {
                      $secondaryBtns[] = ['id' => $withdrawFormId, 'action' => 'withdraw_update', 'label' => '撤回未发布更新', 'class' => 'weui-form-preview__btn weui-form-preview__btn_default'];
                  }
                  if ($isPublicFamily) {
                      $secondaryBtns[] = ['id' => $recoveredFormId, 'action' => 'recovered', 'label' => '已找回', 'class' => 'weui-form-preview__btn weui-form-preview__btn_default'];
                      $secondaryBtns[] = ['id' => $closeFormId, 'action' => 'close', 'label' => '关闭公开', 'class' => 'weui-form-preview__btn weui-form-preview__btn_default'];
                  }
                ?>
                <details class="weui-cells material-management" data-material-public-controls>
                  <summary class="weui-cell weui-cell_access"><span class="weui-cell__bd">公开与素材管理</span><span class="weui-cell__ft"></span></summary>
                  <?php foreach ($secondaryBtns as $btn): ?>
                  <form id="<?= View::e($btn['id']) ?>" method="post" action="/app/user/materials/public" data-material-public-form>
                    <input type="hidden" name="csrf_token" value="<?= View::e(CsrfProtection::getToken()) ?>">
                    <input type="hidden" name="t" value="<?= View::e($actionToken) ?>">
                    <?php if ($btn['action'] === 'withdraw_update'): ?>
                    <input type="hidden" name="action" value="withdraw_update">
                    <?php else: ?>
                    <input type="hidden" name="action" value="<?= View::e($btn['action']) ?>">
                    <?php endif; ?>
                  </form>
                  <?php endforeach; ?>
                  <div class="weui-form-preview">
                      <?php foreach ($secondaryBtns as $btn): ?>
                    <div class="weui-form-preview__ft">
                      <button form="<?= View::e($btn['id']) ?>" class="<?= View::e($btn['class']) ?>" type="submit"><?= View::e($btn['label']) ?></button>
                    </div>
                      <?php endforeach; ?>
                  </div>
                </details>
                <?php endif; ?>

                <?php if ($canUpdate): ?>
                <div class="weui-cells">
                  <details>
                    <summary class="weui-cell weui-cell_access">
                      <span class="weui-cell__bd">更正走失资料</span>
                      <span class="weui-cell__ft"></span>
                    </summary>
                    <form method="post" action="/app/user/materials/update" data-material-update-form>
                      <input type="hidden" name="csrf_token" value="<?= View::e(CsrfProtection::getToken()) ?>">
                      <input type="hidden" name="t" value="<?= View::e($actionToken) ?>">
                      <div class="weui-cells weui-cells_form">
                        <div class="weui-cell">
                          <div class="weui-cell__hd"><label class="weui-label" for="lost-location-<?= $deliveryId ?>">走失地点</label></div>
                          <div class="weui-cell__bd"><input id="lost-location-<?= $deliveryId ?>" class="weui-input" name="lost_location" maxlength="120" value="<?= View::e((string) ($delivery['lost_location'] ?? '')) ?>"></div>
                        </div>
                        <div class="weui-cell">
                          <div class="weui-cell__hd"><label class="weui-label" for="lost-area-<?= $deliveryId ?>">走失地区</label></div>
                          <div class="weui-cell__bd"><input id="lost-area-<?= $deliveryId ?>" class="weui-input" name="lost_area" maxlength="120" value="<?= View::e(View::lostAreaDisplay((string) ($delivery['lost_area'] ?? ''))) ?>"></div>
                        </div>
                        <div class="weui-cell">
                          <div class="weui-cell__hd"><label class="weui-label" for="lost-date-<?= $deliveryId ?>">走失日期</label></div>
                          <div class="weui-cell__bd"><input id="lost-date-<?= $deliveryId ?>" class="weui-input" name="lost_date" maxlength="120" value="<?= View::e((string) ($delivery['lost_date'] ?? '')) ?>"></div>
                        </div>
                        <div class="weui-cell">
                          <div class="weui-cell__bd">
                            <textarea class="weui-textarea" name="description" maxlength="2000" rows="3" aria-label="寻宠启事正文"><?= View::e((string) ($delivery['description'] ?? '')) ?></textarea>
                          </div>
                        </div>
                        <div class="weui-cell">
                          <div class="weui-cell__hd"><label class="weui-label" for="update-reason-<?= $deliveryId ?>">更正原因</label></div>
                          <div class="weui-cell__bd"><input id="update-reason-<?= $deliveryId ?>" class="weui-input" name="update_reason" maxlength="200" required placeholder="例如地点变更"></div>
                        </div>
                      </div>
                      <div class="weui-btn-area"><button class="weui-btn weui-btn_default" type="submit">提交资料更新</button></div>
                    </form>
                    <p class="weui-cells__tips">提交后，系统会重新生成素材。在您公开新版前，公开页仍显示原版。</p>
                  </details>
                </div>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </section>
      <?php endif; ?>

      <?php if ($claimProofValue !== ''): ?>
      <h2 class="weui-cells__title" id="claim-title">认领未绑定素材</h2>
      <section class="weui-cells weui-cells_form" aria-labelledby="claim-title">
          <p class="weui-cells__tips">验证码只会发到付款时填写的手机。</p>
          <form data-material-claim-form action="/app/user/materials/claim/request" method="post">
            <input type="hidden" name="csrf_token" value="<?= View::e(CsrfProtection::getToken()) ?>">
            <input type="hidden" name="<?= View::e($claimProofName) ?>" value="<?= View::e($claimProofValue) ?>">
            <div class="weui-btn-area"><button class="weui-btn weui-btn_primary" type="submit">发送验证码</button></div>
          </form>
          <form data-material-claim-form action="/app/user/materials/claim/verify" method="post">
            <input type="hidden" name="csrf_token" value="<?= View::e(CsrfProtection::getToken()) ?>">
            <input type="hidden" name="<?= View::e($claimProofName) ?>" value="<?= View::e($claimProofValue) ?>">
            <div class="weui-cell">
              <div class="weui-cell__hd"><label class="weui-label" for="claim-otp">验证码</label></div>
              <div class="weui-cell__bd"><input id="claim-otp" class="weui-input" name="otp" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required></div>
            </div>
            <div class="weui-btn-area"><button class="weui-btn weui-btn_default" type="submit">完成认领</button></div>
          </form>
        <p class="weui-cells__tips">验证码十分钟有效，只能使用一次。</p>
        <p id="materialClaimStatus" class="weui-cells__tips" role="status" aria-live="polite" aria-atomic="true" hidden></p>
      </section>
      <?php endif; ?>
    </div>
  </div>
</div>
