<?php
/** @var array<string,array<string,mixed>> $healthSignals */
$severityPresentation = [
    'normal' => ['label' => '正常', 'tone' => 'success'],
    'warning' => ['label' => '警告', 'tone' => 'warning'],
    'danger' => ['label' => '危险', 'tone' => 'danger'],
    'unknown' => ['label' => '未采集', 'tone' => 'info'],
];
?>
<?php if ($healthSignals === []): ?>
    <p class="admin-muted" role="status">暂无运行数据。请检查监控是否正常。</p>
<?php else: ?>
    <div class="weui-cells" aria-label="核心健康信号">
    <?php foreach ($healthSignals as $signalKey => $signal): ?>
        <?php $severity = $severityPresentation[(string) $signal['severity']] ?? $severityPresentation['unknown']; ?>
        <div class="weui-cell">
            <div class="weui-cell__bd">
                <p><?= htmlspecialchars((string) $signal['name']) ?></p>
                <p class="weui-cell__desc"><span class="admin-badge admin-badge--<?= htmlspecialchars($severity['tone']) ?>"><?= htmlspecialchars($severity['label']) ?></span> <?= htmlspecialchars((string) $signal['value']) ?> · 更新时间 <?= htmlspecialchars((string) $signal['updated_at']) ?></p>
            </div>
            <div class="weui-cell__ft">
                <?php if ($signal['severity'] === 'normal'): ?>
                    <span><?= htmlspecialchars((string) $signal['next_step']) ?></span>
                <?php else: ?>
                    <a class="admin-health-action"<?= isset($primaryHealthKey) && $signalKey === $primaryHealthKey ? ' data-primary-task' : '' ?> href="<?= htmlspecialchars((string) $signal['route'], ENT_QUOTES) ?>"><?= htmlspecialchars((string) $signal['next_step']) ?></a>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
    </div>
<?php endif; ?>
