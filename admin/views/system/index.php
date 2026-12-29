<?php
/** Operations Workspace：按任务分区，资金动作与只读诊断分别拥有 feedback。 */
$diskFree = $systemInfo['disk_free'] ?? false;
$diskTotal = $systemInfo['disk_total'] ?? false;
$diskFreeGb = $diskFree === false ? null : round(((float) $diskFree) / 1073741824, 2);
$diskTotalGb = $diskTotal === false ? null : round(((float) $diskTotal) / 1073741824, 2);
$idxWx = !empty($indexStatus['idx_wx_transaction_id']);
$idxTrade = !empty($indexStatus['idx_out_trade_no']);
$indexCheckFailed = ($indexStatus['status'] ?? '') === 'error';
$indexCheckMessage = (string) ($indexStatus['message'] ?? '数据库索引状态暂时无法读取，请稍后重试或查看日志。');
$task = (string) $operationsWorkspace['key'];
$activeTab = isset($operationsTasks[$task]) ? $task : 'overview';
$ticket = dashboard_ticket_query();
?>
<nav id="operationsTasks" class="admin-filter admin-filter--system weui-navbar" aria-label="运维任务">
    <?php foreach ($operationsTasks as $key => $definition): ?>
    <a class="admin-filter__item weui-navbar__item <?= $activeTab === $key ? 'weui-bar__item_on' : '' ?>" href="?page=system&amp;task=<?= $key ?><?= $ticket ?>"<?= $activeTab === $key ? ' aria-current="location"' : '' ?>><?= htmlspecialchars((string) $definition['label']) ?></a>
    <?php endforeach; ?>
</nav>
<section class="admin-panel weui-panel" data-operations-workspace="<?= htmlspecialchars((string) $operationsWorkspace['key'], ENT_QUOTES) ?>" aria-labelledby="workspaceTitle">
    <div class="weui-panel__hd"><h2 id="workspaceTitle"><?= htmlspecialchars((string) $operationsWorkspace['title']) ?></h2></div>
    <div class="weui-panel__bd">
    <p id="operationsStatus" class="admin-muted admin-task-bar" role="status" aria-live="polite"><?= htmlspecialchars((string) $operationsWorkspace['status'], ENT_QUOTES) ?></p>
<?php if ($task === 'overview'): ?>
    <?php if ($healthSignals === []): ?>
        <div class="admin-empty weui-msg" role="status"><div class="weui-msg__text-area"><h3 class="weui-msg__title">当前没有需要处理的运行异常</h3></div><div class="weui-msg__opr-area"><a class="admin-btn weui-btn weui-btn_default" data-primary-task href="?page=system&amp;task=runtime<?= $ticket ?>">查看运行诊断</a></div></div>
    <?php else: ?>
        <?php $primaryHealthKey = array_key_first($healthSignals); ?>
        <?php require __DIR__ . '/../components/health-signals.php'; ?>
    <?php endif; ?>
    <p><a href="?page=system&amp;task=legacy_contact<?= $ticket ?>">核对历史订单联系请求</a> · <a href="?page=system&amp;task=legacy_expiry<?= $ticket ?>">核对过期凭证</a></p>
<?php elseif (!empty($operationsWorkspace['review'])): ?>
    <?php if ($reviewQueue === null): ?>
        <p role="alert">记录暂时无法读取，请稍后刷新。</p>
    <?php elseif (!$reviewQueue['items']): ?>
        <p>当前没有待核对记录。</p>
    <?php else: ?>
        <ul>
        <?php foreach ($reviewQueue['items'] as $item): ?>
            <li>记录 #<?= (int) $item['id'] ?> · <?= htmlspecialchars($item['event_time']) ?><?php if (isset($item['category'])): ?> · <?= htmlspecialchars($item['category']) ?><?php endif; ?></li>
        <?php endforeach; ?>
        </ul>
        <?php if ($reviewQueue['next'] !== null): ?>
            <a href="?page=system&amp;task=<?= htmlspecialchars($task) ?>&amp;before=<?= (int) $reviewQueue['next'] ?><?= $ticket ?>">查看更早记录</a>
        <?php endif; ?>
    <?php endif; ?>
    <p><a class="admin-btn weui-btn weui-btn_default" data-primary-task href="?page=system&amp;task=<?= htmlspecialchars($task) ?><?= $ticket ?>">刷新记录</a></p>
<?php elseif ($task === 'payments_attention'): ?>
    <p>请在支付渠道核对订单号、金额和交易结果。若已扣款但未交付，请把记录编号交给技术人员，核查回调验签结果。</p>
    <p>金额匹配不能证明已付款。请勿手填凭据，也不要因超时要求用户再次付款。</p>
    <?php if ($paymentAttention === null): ?>
        <p class="admin-alert admin-alert--danger" role="alert">支付明细暂时无法读取，请稍后刷新。</p>
    <?php elseif (!$paymentAttention['items']): ?>
        <p class="admin-muted">暂无待核对的支付记录。</p>
    <?php else: ?>
        <div class="weui-cells">
        <?php foreach ($paymentAttention['items'] as $item): ?>
            <div class="weui-cell"><div class="weui-cell__bd">
                <p>记录 #<?= (int) $item['id'] ?> · 订单号 ****<?= htmlspecialchars($item['order_tail']) ?> · <?= htmlspecialchars($item['channel']) ?> · 应付 <?= htmlspecialchars($item['amount']) ?> 元</p>
                <p class="weui-cell__desc">创建于 <?= htmlspecialchars($item['created_at']) ?> · <?= htmlspecialchars($item['reason']) ?></p>
            </div></div>
        <?php endforeach; ?>
        </div>
        <?php if ($paymentAttention['next'] !== null): ?>
            <a class="admin-btn weui-btn weui-btn_default" href="?page=system&amp;task=payments_attention&amp;before=<?= (int) $paymentAttention['next'] ?><?= $ticket ?>">查看更早的待核对记录</a>
        <?php endif; ?>
    <?php endif; ?>
    <p><a class="admin-btn weui-btn weui-btn_default" data-primary-task href="?page=system&amp;task=payments_attention<?= $ticket ?>">刷新待核对支付明细</a></p>
<?php elseif ($task === 'compensation'): ?>
    <p>高风险任务：最多处理 10 条已过期且有支付凭证的卡券。需二级密码，每笔结果写入审计日志。</p>
    <div class="weui-grids admin-compensation-grids" aria-label="退款补偿统计">
        <div class="weui-grid"><span class="admin-metric__label">今日已退款</span><span class="admin-metric__value" id="todayAmount">未加载</span><span class="admin-metric__sub"><span id="todayCount">未加载</span> 条</span></div>
        <div class="weui-grid"><span class="admin-metric__label">过期待核对</span><span class="admin-metric__value" id="pendingCount">未加载</span><span class="admin-metric__sub" id="pendingAmount">未加载</span></div>
        <a class="weui-grid" href="?page=orders&amp;status=expired<?= $ticket ?>"><span class="admin-metric__label">待补偿重试 →</span><span class="admin-metric__value" id="expiredCount">未加载</span><span class="admin-metric__sub" id="expiredAmount">未加载</span></a>
    </div>
    <div id="compensationScope" role="region" aria-label="本次资金补偿处理范围" aria-live="polite"><p class="admin-muted">处理范围尚未加载，不能执行资金补偿。</p></div>
    <div class="admin-actions"><button type="button" class="admin-btn weui-btn weui-btn_default" data-primary-task data-action="load-refund-stats">刷新退款统计</button><button type="button" class="admin-btn weui-btn weui-btn_warn" id="retryRefundBtn" data-action="execute-refund" data-mode="retry" disabled aria-describedby="statsFeedback compensationScope">执行资金补偿（最多 10 条）</button></div>
    <p id="statsFeedback" role="status" aria-live="polite" aria-atomic="true">统计尚未加载。</p>
    <p id="compensationFeedback" role="status" aria-live="assertive" aria-atomic="true">尚未执行资金动作。</p>
    <dl id="compensationSummary" class="admin-dl" aria-label="资金补偿批次结果"></dl>
    <div id="compensationDetails" role="region" aria-label="资金补偿逐笔结果"></div>
    <p id="compensationRecovery" class="admin-muted">先刷新统计；结果不确定时，查看审计日志后再决定是否重试。</p>
<?php elseif ($task === 'logs'): ?>
    <p>只读。需二级密码。日志隐藏主体敏感信息。</p>
    <div id="logContainer" role="region" aria-label="最近操作日志" aria-busy="false"><p class="admin-muted">点击“刷新日志”后输入二级密码查看。</p></div>
    <p><button type="button" class="admin-btn weui-btn weui-btn_default" data-primary-task data-action="load-logs">刷新日志</button></p>
    <p id="logsFeedback" role="status" aria-live="polite" aria-atomic="true">日志尚未加载。</p>
<?php else: ?>
    <?php if ($indexCheckFailed): ?><p class="admin-alert admin-alert--danger" role="alert"><strong>索引检查失败：</strong><?= htmlspecialchars($indexCheckMessage) ?></p><?php endif; ?>
    <dl class="admin-dl"><dt>PHP</dt><dd><?= htmlspecialchars($systemInfo['php_version']) ?></dd><dt>MySQL</dt><dd><?= htmlspecialchars($systemInfo['mysql_version']) ?></dd><dt>服务器时间</dt><dd><?= htmlspecialchars($systemInfo['server_time']) ?></dd><dt>磁盘</dt><dd><?= $diskFreeGb === null || $diskTotalGb === null ? '未采集' : $diskFreeGb . 'GB / ' . $diskTotalGb . 'GB 可用' ?></dd><dt>idx_wx_transaction_id</dt><dd><?= $indexCheckFailed ? '检查失败：状态未确认' : ($idxWx ? '正常：已创建' : '警告：未创建') ?></dd><dt>uk_out_trade_no</dt><dd><?= $indexCheckFailed ? '检查失败：状态未确认' : ($idxTrade ? '正常：已创建' : '警告：未创建') ?></dd></dl>
<?php endif; ?>
    </div>
</section>
<p><?php if ($task !== 'overview'): ?><a class="admin-btn admin-btn--ghost weui-btn weui-btn_default"<?= $task === 'runtime' ? ' data-primary-task' : '' ?> href="?page=system&amp;task=overview<?= $ticket ?>">返回异常概览</a><?php else: ?><a class="admin-btn admin-btn--ghost weui-btn weui-btn_default" href="?page=home<?= $ticket ?>">返回今日工作</a><?php endif; ?></p>
