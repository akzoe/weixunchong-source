<?php
/**
 * Radio Group 通用组件（WeUIX weui-form-radio）
 *
 * @var string $name        radio input name 属性
 * @var array  $options     选项数组：
 *   - 索引数组 ['全额退款','部分退款']：自动用 index 作 id 后缀，value=label=元素
 *   - 关联数组 ['boy'=>'公','girl'=>'母']：用 key 作 id 后缀，value=label=元素值
 * @var string $checked     当前选中 value（可选）
 * @var string $idPrefix    id 前缀（可选，默认 = $name）
 * @var string $containerId container id 属性（可选）
 *
 * 使用示例：
 *   <?= View::component('radio-group', [
 *       'name' => 'gender',
 *       'idPrefix' => 'gender',
 *       'options' => ['boy' => '公', 'girl' => '母', 'unknown' => '未知'],
 *       'checked' => $genderValue,
 *   ]) ?>
 */

$name        = $name ?? '';
$options     = is_array($options ?? null) ? $options : [];
$checked     = (string)($checked ?? '');
$idPrefix    = (string)($idPrefix ?? $name);
$containerId = (string)($containerId ?? '');
// a11y：可选组语义。传 ariaLabel（或 ariaLabelledby 指向可视标题 id）后，
// 容器渲染 role="radiogroup" + 组名，读屏可播报整组用途而非仅逐项。
$ariaLabel       = (string)($ariaLabel ?? '');
$ariaLabelledby  = (string)($ariaLabelledby ?? '');
$ariaInvalid     = (bool)($ariaInvalid ?? false);
$ariaDescribedby = (string)($ariaDescribedby ?? '');
$groupAttr = '';
if ($ariaLabel !== '' || $ariaLabelledby !== '') {
    $groupAttr = ' role="radiogroup"';
    if ($ariaLabelledby !== '') {
        $groupAttr .= ' aria-labelledby="' . htmlspecialchars($ariaLabelledby, ENT_QUOTES) . '"';
    } else {
        $groupAttr .= ' aria-label="' . htmlspecialchars($ariaLabel, ENT_QUOTES) . '"';
    }
    if ($ariaInvalid) {
        $groupAttr .= ' aria-invalid="true"';
        if ($ariaDescribedby !== '') {
            $groupAttr .= ' aria-describedby="' . htmlspecialchars($ariaDescribedby, ENT_QUOTES) . '"';
        }
    }
}
?>
<div class="weui-form-div"<?= $containerId !== '' ? ' id="' . htmlspecialchars($containerId, ENT_QUOTES) . '"' : '' ?><?= $groupAttr ?>>
<?php foreach ($options as $key => $opt):
    $optId  = $idPrefix . '-' . $key;
    $optVal = (string)$opt;
?>
    <div class="weui-form-radio-li">
        <input class="weui-form-radio" type="radio" name="<?= htmlspecialchars($name, ENT_QUOTES) ?>" id="<?= htmlspecialchars($optId, ENT_QUOTES) ?>" value="<?= htmlspecialchars($optVal, ENT_QUOTES) ?>"<?= $checked === $optVal ? ' checked' : '' ?><?= $ariaInvalid ? ' aria-invalid="true"' : '' ?><?= $ariaInvalid && $ariaDescribedby !== '' ? ' aria-describedby="' . htmlspecialchars($ariaDescribedby, ENT_QUOTES) . '"' : '' ?>>
        <label for="<?= htmlspecialchars($optId, ENT_QUOTES) ?>"><span class="weui-form-text"><?= htmlspecialchars($optVal) ?></span></label>
    </div>
<?php endforeach; ?>
</div>
