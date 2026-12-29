<?php
$status = (string) ($viewData['status'] ?? 'pending');
$cases = is_array($viewData['cases'] ?? null) ? $viewData['cases'] : [];
$pagination = is_array($viewData['pagination'] ?? null) ? $viewData['pagination'] : [
  'page' => 1, 'total_pages' => 1, 'total' => count($cases),
];
$reportedClues = $viewData['reported_clues'] ?? null;
$reportedPage = (int) ($viewData['reported_page'] ?? 1);
$reportedPages = (int) ($reportedClues['total_pages'] ?? 1);
$baseUrl = '?page=aftersales&status=' . rawurlencode($status);
$reportedUrl = $baseUrl . '&p=' . (int) $pagination['page'] . '&reported_p=';
$filters = ['all' => '全部', 'pending' => '待接单', 'processing' => '处理中', 'resolved' => '已完成'];
?>
<form class="admin-search weui-cells weui-cells_form" method="get" role="search">
  <input type="hidden" name="page" value="aftersales">
  <input type="hidden" name="reported_p" value="<?= $reportedPage ?>">
  <div class="admin-field weui-cell weui-cell_select"><div class="weui-cell__hd"><label class="admin-field__label weui-label" for="managedAfterSalesStatus">处理状态</label></div><div class="weui-cell__bd"><select id="managedAfterSalesStatus" class="admin-input weui-select" name="status"><?php foreach ($filters as $key => $label): ?><option value="<?= htmlspecialchars($key, ENT_QUOTES) ?>"<?= $key === $status ? ' selected' : '' ?>><?= htmlspecialchars($label) ?></option><?php endforeach; ?></select></div></div>
  <button class="admin-btn admin-btn--primary weui-btn weui-btn_primary" type="submit">查看队列</button>
</form>
<section id="adminActionReceipt" class="admin-panel weui-form-preview" role="status" aria-live="polite" tabindex="-1" hidden></section>
<?php if ($cases === []): ?>
  <div class="admin-empty weui-msg"><div class="weui-msg__text-area"><h2 class="weui-msg__title">当前没有对应的人工诉求</h2><p class="weui-msg__desc"><?= $status === 'all' ? '暂无记录，有新记录时会在这里显示。' : '当前筛选下没有记录，可以查看全部状态。' ?></p></div><?php if ($status !== 'all'): ?><div class="weui-msg__opr-area"><a class="weui-btn weui-btn_default" href="?page=aftersales&amp;status=all&amp;reported_p=<?= $reportedPage ?>">查看全部售后</a></div><?php endif; ?></div>
<?php else: ?>
  <section class="admin-list" aria-label="素材售后队列">
  <?php foreach ($cases as $case): ?>
    <article class="admin-list__item weui-form-preview" data-status="<?= htmlspecialchars((string) $case['state'], ENT_QUOTES) ?>">
      <div class="weui-form-preview__hd"><div class="weui-form-preview__item"><label class="weui-form-preview__label">素材</label><em class="weui-form-preview__value"><?= htmlspecialchars((string) ($case['pet_name'] ?: '寻宠素材'), ENT_QUOTES) ?></em></div></div>
      <div class="weui-form-preview__bd">
        <div class="weui-form-preview__item"><label class="weui-form-preview__label">状态</label><span class="weui-form-preview__value"><span class="admin-badge admin-badge--<?= $case['state'] === 'COMPLETED' ? 'brand' : ($case['state'] === 'IN_PROCESS' ? 'warning' : 'danger') ?>"><?= htmlspecialchars((string) $case['label'], ENT_QUOTES) ?></span></span></div>
        <div class="weui-form-preview__item"><label class="weui-form-preview__label">用户说明</label><span class="weui-form-preview__value"><?= htmlspecialchars((string) $case['request_message'], ENT_QUOTES) ?></span></div>
        <div class="weui-form-preview__item"><label class="weui-form-preview__label">提交时间</label><span class="weui-form-preview__value"><?= htmlspecialchars((string) $case['requested_at'], ENT_QUOTES) ?></span></div>
        <?php if ((string) $case['user_message'] !== ''): ?><div class="weui-form-preview__item"><label class="weui-form-preview__label">用户回复</label><span class="weui-form-preview__value"><?= htmlspecialchars((string) $case['user_message'], ENT_QUOTES) ?></span></div><?php endif; ?>
      </div>
      <div class="weui-form-preview__ft">
          <?php if ($case['state'] === 'APPLIED'): ?><button type="button" class="admin-btn weui-btn weui-btn_primary weui-form-preview__btn weui-form-preview__btn_primary" data-managed-aftersales-action="claim" data-case-id="<?= (int) $case['id'] ?>">接单</button><?php endif; ?>
          <?php if ($case['state'] === 'IN_PROCESS'): ?><button type="button" class="admin-btn weui-btn weui-btn_primary weui-form-preview__btn weui-form-preview__btn_primary" data-managed-aftersales-action="complete" data-case-id="<?= (int) $case['id'] ?>">回复并完成</button><button type="button" class="admin-btn weui-btn weui-btn_warn weui-form-preview__btn weui-form-preview__btn_default" data-managed-aftersales-action="unavailable" data-case-id="<?= (int) $case['id'] ?>">记录无法交付</button><?php endif; ?>
          <button type="button" class="admin-btn weui-btn weui-btn_default weui-form-preview__btn weui-form-preview__btn_default" data-managed-aftersales-action="candidate" data-case-id="<?= (int) $case['id'] ?>" data-delivery-id="<?= (int) $case['delivery_id'] ?>">安排生成替代版本</button>
      </div>
    </article>
  <?php endforeach; ?>
  </section>
  <?php $pagination = ['page' => $pagination['page'], 'total_pages' => $pagination['total_pages'], 'total' => $pagination['total'], 'label' => '条人工诉求', 'base_url' => $baseUrl . '&reported_p=' . $reportedPage . '&p=']; include __DIR__ . '/../components/pagination.php'; ?>
<?php endif; ?>
<section id="reported-clues" class="admin-list" aria-label="公开寻宠页收到的被举报线索">
  <p class="admin-muted admin-task-bar" role="status">举报线索已隐藏；请勿将正文写入审计日志。</p>
  <?php if ($reportedClues === null): ?>
    <p class="admin-alert admin-alert--danger" role="alert">举报线索暂时无法加载，请稍后刷新重试。</p>
  <?php elseif ($reportedClues['items'] === []): ?>
    <div class="admin-empty weui-msg"><div class="weui-msg__text-area"><h2 class="weui-msg__title">当前没有被举报线索</h2></div></div>
  <?php else: ?>
    <?php foreach ($reportedClues['items'] as $clue): ?>
      <?php if (!is_array($clue)) { continue; } ?>
      <article class="admin-list__item weui-form-preview">
        <div class="weui-form-preview__bd">
          <div class="weui-form-preview__item"><label class="weui-form-preview__label">编号</label><span class="weui-form-preview__value"><?= (int) ($clue['id'] ?? 0) ?></span></div>
          <div class="weui-form-preview__item"><label class="weui-form-preview__label">提交时间</label><span class="weui-form-preview__value"><?= htmlspecialchars((string) ($clue['created_at'] ?? ''), ENT_QUOTES) ?></span></div>
          <div class="weui-form-preview__item"><label class="weui-form-preview__label">线索</label><span class="weui-form-preview__value"><?= htmlspecialchars((string) ($clue['body'] ?? ''), ENT_QUOTES) ?></span></div>
          <?php if (trim((string) ($clue['contact'] ?? '')) !== ''): ?>
            <div class="weui-form-preview__item"><label class="weui-form-preview__label">联系方式</label><span class="weui-form-preview__value"><?= htmlspecialchars((string) $clue['contact'], ENT_QUOTES) ?></span></div>
          <?php endif; ?>
        </div>
      </article>
    <?php endforeach; ?>
  <?php endif; ?>
  <?php if ($reportedPages > 1): ?>
    <nav class="admin-actions" aria-label="举报线索分页">
      <?php if ($reportedPage > 1): ?><a class="admin-btn weui-btn weui-btn_default" href="<?= htmlspecialchars($reportedUrl . ($reportedPage - 1), ENT_QUOTES) ?>#reported-clues">上一页</a><?php endif; ?>
      <span class="admin-muted">第 <?= $reportedPage ?> / <?= $reportedPages ?> 页</span>
      <?php if ($reportedPage < $reportedPages): ?><a class="admin-btn weui-btn weui-btn_default" href="<?= htmlspecialchars($reportedUrl . ($reportedPage + 1), ENT_QUOTES) ?>#reported-clues">下一页</a><?php endif; ?>
    </nav>
  <?php endif; ?>
</section>
<dialog id="managedAfterSalesModal"<?= $cases === [] ? ' hidden inert' : '' ?> aria-labelledby="managedAfterSalesModalTitle" aria-describedby="managedAfterSalesModalDesc managedAfterSalesError">
  <form method="dialog">
    <div class="weui-dialog">
      <div class="weui-dialog__hd"><h2 class="weui-dialog__title" id="managedAfterSalesModalTitle">处理人工诉求</h2></div>
      <div class="weui-dialog__bd">
        <p id="managedAfterSalesModalDesc" class="admin-muted"></p>
        <div id="managedAfterSalesReplyField" class="admin-field admin-field--stack weui-cell" hidden><div class="weui-cell__hd"><label class="admin-field__label weui-label" for="managedAfterSalesReply">给用户的回复</label></div><div class="weui-cell__bd"><textarea id="managedAfterSalesReply" class="admin-textarea weui-textarea" rows="3" maxlength="500"></textarea></div></div>
        <div id="managedAfterSalesNoteField" class="admin-field admin-field--stack weui-cell" hidden><div class="weui-cell__hd"><label id="managedAfterSalesNoteLabel" class="admin-field__label weui-label" for="managedAfterSalesNote">内部备注（可选）</label></div><div class="weui-cell__bd"><textarea id="managedAfterSalesNote" class="admin-textarea weui-textarea" rows="2" maxlength="500"></textarea></div></div>
        <div id="managedAfterSalesCandidateFields" hidden>
          <div class="admin-field admin-field--stack weui-cell"><div class="weui-cell__hd"><label class="admin-field__label weui-label" for="managedAfterSalesReplacement">替代寻宠说明</label></div><div class="weui-cell__bd"><textarea id="managedAfterSalesReplacement" class="admin-textarea weui-textarea" rows="3" maxlength="2000"></textarea></div></div>
          <div class="admin-field admin-field--stack weui-cell"><div class="weui-cell__hd"><label class="admin-field__label weui-label" for="managedAfterSalesUpdateReason">入队原因</label></div><div class="weui-cell__bd"><input id="managedAfterSalesUpdateReason" class="admin-input weui-input" maxlength="200"></div></div>
          <div class="admin-field admin-field--stack weui-cell weui-cell_select"><div class="weui-cell__hd"><label class="admin-field__label weui-label" for="managedAfterSalesAuthSource">授权来源</label></div><div class="weui-cell__bd"><select id="managedAfterSalesAuthSource" class="admin-input weui-select"><option value="owner_ticket">主人工单授权</option><option value="owner_immediate_public">主人即时公开授权</option></select></div></div>
          <label class="weui-agree"><input id="managedAfterSalesImmediate" class="weui-agree__checkbox" type="checkbox" value="1"> <span class="weui-agree__text">该版本生成完成后可即时公开</span></label>
        </div>
        <div class="admin-field admin-field--stack weui-cell"><div class="weui-cell__hd"><label class="admin-field__label weui-label" for="managedAfterSalesPassword">二级密码</label></div><div class="weui-cell__bd"><input id="managedAfterSalesPassword" class="admin-input weui-input" type="password" autocomplete="off" required></div></div>
        <p id="managedAfterSalesError" class="admin-alert admin-alert--danger" hidden inert aria-hidden="true"></p>
      </div>
      <div class="weui-dialog__ft admin-dialog__actions"><button type="button" class="weui-dialog__btn weui-dialog__btn_default admin-btn weui-btn weui-btn_default" data-managed-aftersales-cancel>取消</button><button id="managedAfterSalesConfirm" type="button" class="weui-dialog__btn weui-dialog__btn_primary admin-btn admin-btn--primary weui-btn weui-btn_primary">确认</button></div>
    </div>
  </form>
</dialog>
