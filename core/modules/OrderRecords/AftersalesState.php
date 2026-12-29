<?php
/**
 * AftersalesState — `wx_submitted_info.aftersales_state` 值域常量集中地。
 *
 * 状态生命周期：
 *   NOT_APPLIED → APPLIED → IN_PROCESS → COMPLETED
 *
 * 历史背景（重要）：
 * - 数据库中 NOT_APPLIED 当前实际存储为中文 "未申请"（历史数据）
 * - 本类常量已用英文标识符；DB 迁移到英文是 P3 W2-4 的独立 migration
 * - 在 migration 落地之前，`isApplied()` 把英文 NOT_APPLIED 与中文遗留「未申请」都视为未申请
 */
final class AftersalesState
{
    public const NOT_APPLIED  = 'NOT_APPLIED';
    public const APPLIED      = 'APPLIED';
    public const IN_PROCESS   = 'IN_PROCESS';
    public const COMPLETED    = 'COMPLETED';

    /**
     * 中文遗留值域（migration 前的 DB 实际存储）。
     * 仅用于 isApplied() 兼容判断；新代码不应直接消费。
     */
    public const LEGACY_NOT_APPLIED_CN = '未申请';

    /** @var string[] 全量值域（英文规范，迁移后 DB 应只存这些） */
    public const ALL = [
        self::NOT_APPLIED,
        self::APPLIED,
        self::IN_PROCESS,
        self::COMPLETED,
    ];

    public static function isApplied(?string $state): bool
    {
        if ($state === null || $state === '') {
            return false;
        }
        return $state !== self::NOT_APPLIED && $state !== self::LEGACY_NOT_APPLIED_CN;
    }

    /**
     * 枚举值 → 用户可见中文文案。
     * 兼容中文遗留值与未知值（未知值原样返回，避免硬阻断）。
     */
    public static function label(?string $state): string
    {
        if ($state === null || $state === '' || $state === self::NOT_APPLIED || $state === self::LEGACY_NOT_APPLIED_CN) {
            return '未申请';
        }
        switch ($state) {
            case self::APPLIED:    return '审核中';
            case self::IN_PROCESS: return '处理中';
            case self::COMPLETED:  return '已完成';
        }
        return $state;
    }

    /** 禁止实例化 */
    private function __construct() {}
}
