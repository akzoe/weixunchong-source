-- ============================================================
-- wx_submitted_info 表 — 新增 AI 润色相关字段
-- 创建日期: 2026-04-16
-- 说明: Phase 11 接入 AI 润色服务，落地列用于存储润色结果与状态
--       此脚本幂等，可重复执行
-- ============================================================

DELIMITER //

DROP PROCEDURE IF EXISTS patch_wx_submitted_info_ai//

CREATE PROCEDURE patch_wx_submitted_info_ai()
BEGIN
    -- AI 润色结果文本
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'ai_polished_text'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `ai_polished_text` TEXT DEFAULT NULL COMMENT 'AI 润色后的寻宠文案';
    END IF;

    -- AI 润色完成时间
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'ai_polished_at'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `ai_polished_at` DATETIME DEFAULT NULL COMMENT 'AI 润色完成时间';
    END IF;

    -- AI 润色处理状态: pending / done / failed / skipped
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'ai_polish_status'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `ai_polish_status` VARCHAR(16) DEFAULT NULL COMMENT 'AI 润色状态: pending/done/failed/skipped';
    END IF;
END//

DELIMITER ;

CALL patch_wx_submitted_info_ai();
DROP PROCEDURE IF EXISTS patch_wx_submitted_info_ai;
