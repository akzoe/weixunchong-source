<?php
/** Admin pagination — WeUI + common.css runtime (2026-06-10) */
if (!isset($pagination) || !is_array($pagination)) {
    return;
}
$totalPages = max(1, (int) ($pagination['total_pages'] ?? 1));
$currentPage = min($totalPages, max(1, (int) ($pagination['page'] ?? 1)));
if ($totalPages <= 1) {
    return;
}
$paginationLabel = (string) ($pagination['label'] ?? '条');
$baseUrl = (string) ($pagination['base_url'] ?? '');
$hasPrev = $currentPage > 1;
$hasNext = $currentPage < $totalPages;
?>
<p class="admin-muted admin-mt-4" aria-live="polite">
    <?php if (isset($pagination['total'])): ?>
        共 <?= (int) $pagination['total'] ?> <?= htmlspecialchars($paginationLabel) ?>，第 <?= $currentPage ?> / <?= $totalPages ?> 页
    <?php else: ?>
        第 <?= $currentPage ?> / <?= $totalPages ?> 页
    <?php endif; ?>
</p>
<nav class="admin-actions" role="navigation" aria-label="分页导航">
    <?php if ($hasPrev): ?>
        <a class="admin-btn weui-btn weui-btn_default" href="<?= htmlspecialchars($baseUrl . ($currentPage - 1)) ?>">上一页</a>
    <?php else: ?>
        <button class="admin-btn weui-btn weui-btn_default" type="button" disabled aria-disabled="true">上一页</button>
    <?php endif; ?>
    <?php if ($hasNext): ?>
        <a class="admin-btn weui-btn weui-btn_default" href="<?= htmlspecialchars($baseUrl . ($currentPage + 1)) ?>">下一页</a>
    <?php else: ?>
        <button class="admin-btn weui-btn weui-btn_default" type="button" disabled aria-disabled="true">下一页</button>
    <?php endif; ?>
</nav>
