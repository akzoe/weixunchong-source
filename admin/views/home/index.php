<?php
/** Admin 今日工作：先呈现待处理事项，运行健康按需展开。 */
$gmvToday        = htmlspecialchars($viewData['gmv_today'] ?? '未采集', ENT_QUOTES);
$generatedAtValue = (string) ($viewData['generated_at'] ?? '未采集');
$generatedAt     = htmlspecialchars($generatedAtValue, ENT_QUOTES);
$tasks           = $viewData['tasks'] ?? [];
$healthSignals   = $viewData['health_signals'] ?? [];
$ticket = dashboard_ticket_query();
$taskStatus = $generatedAtValue === '未采集'
    ? '部分状态未采集，请检查运行环境。'
    : ($tasks === []
        ? '今日没有待处理事项。'
        : '当前有 ' . count($tasks) . ' 类待办与运行提示');
?>

<p id="todayWorkStatus" class="admin-muted admin-task-bar" role="status" aria-live="polite"<?= $taskStatus === '今日没有待处理事项。' ? ' hidden' : '' ?>><?= htmlspecialchars($taskStatus, ENT_QUOTES) ?></p>
<section class="admin-panel weui-panel" aria-labelledby="todayWorkTitle">
    <div class="weui-panel__hd"><h2 id="todayWorkTitle">今日工作</h2></div>
    <div class="weui-panel__bd">
    <?php if ($tasks !== []): ?>
        <div class="weui-cells">
        <?php foreach ($tasks as $index => $task): ?>
            <a class="weui-cell weui-cell_access" <?= $index === 0 ? 'data-primary-task' : '' ?> href="<?= htmlspecialchars((string) $task['route'], ENT_QUOTES) ?><?= $ticket ?>" title="<?= htmlspecialchars((string) $task['primary_action'], ENT_QUOTES) ?>">
                <span class="weui-cell__bd"><strong><?= htmlspecialchars((string) $task['name']) ?></strong><br><span class="admin-muted"><?= htmlspecialchars((string) $task['impact']) ?></span></span>
                <span class="weui-cell__ft"><?php if ($task['priority'] !== 'low'): ?><span class="admin-task-priority" aria-label="<?= $task['priority'] === 'high' ? '优先处理' : '中优先级' ?>"><?= $task['priority'] === 'high' ? '优先' : '较高' ?></span><?php endif; ?><span class="admin-badge admin-badge--<?= $task['priority'] === 'high' ? 'danger' : ($task['priority'] === 'medium' ? 'warning' : 'brand') ?>"><?= htmlspecialchars((string) $task['value']) ?></span></span>
            </a>
        <?php endforeach; ?>
        </div>
    <?php else: ?>
        <div class="weui-msg"><div class="weui-msg__text-area"><h3 class="weui-msg__title">当前没有待处理事项</h3></div><div class="weui-msg__opr-area"><a class="admin-btn admin-btn--primary weui-btn weui-btn_primary" href="?page=orders<?= $ticket ?>">查找订单</a></div></div>
    <?php endif; ?>
    </div>
</section>

<details class="admin-health-details">
    <summary>运行健康</summary>
    <h3 class="is-visually-hidden">核心健康信号</h3>
    <?php require __DIR__ . '/../components/health-signals.php'; ?>
</details>

<p class="admin-muted admin-mt-5">
    <small>
        今日确认购买额（未扣退款）¥<?= $gmvToday ?> · 健康信号更新时间 <?= $generatedAt ?>（统计缓存 60 秒）
    </small>
</p>
