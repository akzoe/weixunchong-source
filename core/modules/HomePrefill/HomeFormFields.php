<?php
/**
 * HomeFormFields — 首页表单字段值域常量集中地。
 *
 * 设计同 OrderState / VoucherStatus（PHP 7.4 final class + const，模拟 enum）。
 *
 * 涉及字段：
 *   - species：物种值域（CAT / DOG），单一数据源仍是 `config/species.php` + `ConfigLoader::getSpecies()`
 *     此类仅暴露 isValidSpecies() 便捷判定，避免调用方重复 `array_keys(getSpecies())`
 *   - gender / size：中文 canonical 单轨（C4 值域单轨化 2026-07-03）——
 *     运行时活轨全程中文（首页 option 值 → HomePrefillService 白名单 → wx_submitted_info 存储
 *     → publish radio → E2E 断言）；历史英文枚举轨（male/small… + LabelCn 映射）为不可达死代码，已删除。
 *
 * 使用原则：
 * - 性别/体型用 `in_array($v, HomeFormFields::GENDERS, true)` / `SIZES`，
 *   不写散落的硬编码数组
 * - HTML form option 的 value 必须与此类常量值逐字节一致（前后端一致）
 */
final class HomeFormFields
{
    // ── Species ───────────────────────────────────────────────
    public const SPECIES_CAT = 'CAT';
    public const SPECIES_DOG = 'DOG';

    // ── Gender（中文 canonical）───────────────────────────────
    /** @var string[] */
    public const GENDERS = ['公', '母', '未知'];

    // ── Size（中文 canonical）─────────────────────────────────
    /** @var string[] */
    public const SIZES = ['小型', '中型', '大型'];

    // ── Predicates ────────────────────────────────────────────
    public static function isValidSpecies(string $species): bool
    {
        return in_array(strtoupper($species), array_keys(ConfigLoader::getSpecies()), true);
    }

    /** 禁止实例化 */
    private function __construct() {}
}
