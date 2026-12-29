<?php
/**
 * 内页统一顶栏（flow/visual 页面共用）
 *
 * 统一 17 个非首页页面的顶栏结构：左返回、中标题、右操作。
 * 只做 markup 收敛，不改任何既有文案与 aria 语义。
 *
 * @var string $backHref        返回链接（默认 /app/）
 * @var string $backLabel       返回链接文字（默认 首页）
 * @var string $backAriaLabel   返回链接 aria-label（默认 返回{backLabel}）
 * @var string $backHtml        自定义返回链接 HTML（给出时忽略 backHref/backLabel）
 * @var string $title           标题文字
 * @var string $titleTag        标题标签 h1|p（默认 h1）
 * @var bool   $titleAriaHidden 标题是否 aria-hidden（装饰性标题，默认 false）
 * @var string $titleClass      标题附加类（默认 f-black；传空串可去掉）
 * @var string $rightHtml       右侧操作 HTML（空则渲染 aria-hidden 占位）
 * @var bool   $rightAriaHidden 右侧占位是否 aria-hidden（rightHtml 为空时生效，默认 true）
 * @var string $class           顶栏附加类（如 account-header）
 *
 * 用法：
 *   <?php echo View::component('page-header', [
 *       'backHref' => '/app/orders', 'backLabel' => '订单',
 *       'backAriaLabel' => '返回订单列表', 'title' => '订单详情',
 *   ]); ?>
 */

$backHref = (string) ($backHref ?? '/app/');
$backLabel = (string) ($backLabel ?? '首页');
$backAriaLabel = (string) ($backAriaLabel ?? ('返回' . $backLabel));
$backHtml = (string) ($backHtml ?? '');
$title = (string) ($title ?? '');
$titleTag = (string) ($titleTag ?? 'h1');
$titleAriaHidden = !empty($titleAriaHidden);
$titleClass = isset($titleClass) ? trim((string) $titleClass) : 'f-black';
$rightHtml = (string) ($rightHtml ?? '');
$rightAriaHidden = isset($rightAriaHidden) ? (bool) $rightAriaHidden : true;
$headerClass = trim('weui-header bg-white ' . (string) ($class ?? ''));
$titleTag = in_array($titleTag, ['h1', 'h2', 'p'], true) ? $titleTag : 'h1';

$backMarkup = $backHtml !== ''
    ? $backHtml
    : '<a class="f-black" href="' . View::e($backHref) . '" aria-label="' . View::e($backAriaLabel) . '">' . View::e($backLabel) . '</a>';
?>
    <header class="<?php echo View::e($headerClass); ?>">
      <nav class="weui-header-left" aria-label="页面导航"><?php echo View::trustedHtml($backMarkup); ?></nav>
      <<?php echo $titleTag; ?> class="<?php echo View::e(trim('weui-header-title ' . $titleClass)); ?>"<?php echo $titleAriaHidden ? ' aria-hidden="true"' : ''; ?>><?php echo View::e($title); ?></<?php echo $titleTag; ?>>
      <div class="weui-header-right"<?php echo $rightHtml === '' && $rightAriaHidden ? ' aria-hidden="true"' : ''; ?>><?php echo View::trustedHtml($rightHtml); ?></div>
    </header>
