<?php
/**
 * 结果/空态/说明卡（flow 页面共用）
 *
 * 统一全站 weui-msg 结果区：图标 + 标题 + 说明 + 备注 + 操作。
 * `card` 为 true 时套 white card 外壳（flow-card），为 false 时保持调用页原有外壳类。
 *
 * @var bool   $card        是否套 flow-card 白卡（默认 false）
 * @var string $class       附加类（默认 weui-msg；会与 flow-card 组合）
 * @var string $titleId     标题 id（用于 aria-labelledby）
 * @var string $title       标题
 * @var string $headingTag  标题标签 h2|h1（默认 h2）
 * @var string $desc        说明
 * @var string $note        备注（muted 小字）
 * @var string $icon        success|warn|info|waiting|''（空则不渲染图标区）
 * @var string $iconHtml    自定义图标 HTML（给出时忽略 icon）
 * @var string $iconId      图标元素 id
 * @var string $bodyHtml    说明区追加的自定义 HTML
 * @var string $attrs       section 上的自定义属性（已转义拼接，调用方保证安全）
 * @var array  $actions     操作数组：href/label/variant(primary|default)/attrs/id
 * @var string $oprHtml     操作区自定义 HTML（给出时优先于 actions）
 * @var string $oprClass    操作区附加类（默认 weui-msg__opr-area）
 *
 * 用法：
 *   <?php echo View::component('result-card', [
 *       'card' => true, 'icon' => 'info',
 *       'titleId' => 'empty-title', 'title' => '还没有订单',
 *       'desc' => '买过的会出现在这里。',
 *       'actions' => [['href' => '/app/', 'label' => '去首页', 'variant' => 'primary']],
 *   ]);; ?>
 */

$card = !empty($card);
$class = trim((string) ($class ?? 'weui-msg'));
$sectionClass = $card ? trim('flow-card ' . $class) : $class;
$titleId = (string) ($titleId ?? '');
$title = (string) ($title ?? '');
$headingTag = ($headingTag ?? 'h2') === 'h1' ? 'h1' : 'h2';
$desc = (string) ($desc ?? '');
$note = (string) ($note ?? '');
$icon = (string) ($icon ?? '');
$iconHtml = (string) ($iconHtml ?? '');
$iconId = (string) ($iconId ?? '');
$bodyHtml = (string) ($bodyHtml ?? '');
$attrs = (string) ($attrs ?? '');
$actions = is_array($actions ?? null) ? $actions : [];
$oprHtml = (string) ($oprHtml ?? '');
$oprClass = trim((string) ($oprClass ?? 'weui-msg__opr-area'));
$ariaLabelledby = (string) ($ariaLabelledby ?? $titleId);

if ($iconHtml === '' && $icon !== '') {
    $iconIdAttr = $iconId !== '' ? ' id="' . View::e($iconId) . '"' : '';
    if ($icon === 'waiting') {
        $iconHtml = '<span class="weui-loading"' . $iconIdAttr . ' aria-hidden="true"></span>';
    } else {
        $iconMap = [
            'success' => 'weui-icon-success',
            'warn' => 'weui-icon-warn',
            'info' => 'weui-icon-info',
            'waiting' => 'weui-icon-info',
        ];
        $iconClass = $iconMap[$icon] ?? 'weui-icon-info';
        $iconHtml = '<i class="' . $iconClass . ' weui-icon_msg"' . $iconIdAttr . ' aria-hidden="true"></i>';
    }
}
?>
      <section class="<?php echo View::e($sectionClass); ?>"<?php echo $attrs !== '' ? View::trustedHtml($attrs) : ''; ?><?php echo $ariaLabelledby !== '' ? ' aria-labelledby="' . View::e($ariaLabelledby) . '"' : ''; ?>>
        <?php if ($iconHtml !== ''): ?>
        <div class="weui-msg__icon-area"><?php echo View::trustedHtml($iconHtml); ?></div>
        <?php endif; ?>
        <div class="weui-msg__text-area">
          <<?php echo $headingTag; ?> class="weui-msg__title"<?php echo $titleId !== '' ? ' id="' . View::e($titleId) . '"' : ''; ?>><?php echo View::e($title); ?></<?php echo $headingTag; ?>>
          <?php if ($desc !== ''): ?>
          <p class="weui-msg__desc"><?php echo View::e($desc); ?></p>
          <?php endif; ?>
          <?php if ($note !== ''): ?>
          <p class="flow-note"><?php echo View::e($note); ?></p>
          <?php endif; ?>
          <?php echo View::trustedHtml($bodyHtml); ?>
        </div>
        <?php if ($oprHtml !== ''): ?>
        <div class="<?php echo View::e($oprClass); ?>"><?php echo View::trustedHtml($oprHtml); ?></div>
        <?php elseif ($actions !== []): ?>
        <div class="<?php echo View::e($oprClass); ?>">
          <p class="weui-btn-area">
            <?php foreach ($actions as $action): ?>
              <?php
                $variant = (string) ($action['variant'] ?? 'default');
                $btnClass = $variant === 'primary' ? 'weui-btn weui-btn_primary' : 'weui-btn weui-btn_default';
                $extraAttrs = (string) ($action['attrs'] ?? '');
                $idAttr = (string) ($action['id'] ?? '') !== '' ? ' id="' . View::e((string) $action['id']) . '"' : '';
              ?>
              <a class="<?php echo View::e($btnClass); ?>" href="<?php echo View::e((string) ($action['href'] ?? '#')); ?>"<?php echo $idAttr; ?><?php echo $extraAttrs !== '' ? View::trustedHtml($extraAttrs) : ''; ?>><?php echo View::e((string) ($action['label'] ?? '')); ?></a>
            <?php endforeach; ?>
          </p>
        </div>
        <?php endif; ?>
      </section>
