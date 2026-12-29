-- ============================================================
-- 为 wx_voucher 表添加 draft_id 字段
-- 创建日期: 2026-04-22
-- 说明: 追踪卡券与草稿的关联关系，支持转化率分析
-- ============================================================

DELIMITER //

DROP PROCEDURE IF EXISTS patch_wx_voucher_draft_id//

CREATE PROCEDURE patch_wx_voucher_draft_id()
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND COLUMN_NAME = 'draft_id'
    ) THEN
        ALTER TABLE `wx_voucher`
        ADD COLUMN `draft_id` INT DEFAULT NULL COMMENT '关联的草稿ID（如果从草稿转化）' AFTER `order_id`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND INDEX_NAME = 'idx_draft_id'
    ) THEN
        ALTER TABLE `wx_voucher` ADD INDEX `idx_draft_id` (`draft_id`);
    END IF;
END//

DELIMITER ;

CALL patch_wx_voucher_draft_id();
DROP PROCEDURE IF EXISTS patch_wx_voucher_draft_id;

-- ============================================================
-- 使用说明：
-- 1. 执行此脚本：mysql -u用户名 -p 数据库名 < alter_wx_voucher_add_draft_id.sql
-- 2. 或在 phpMyAdmin 中运行此脚本
-- 3. 历史数据的 draft_id 将为 NULL，不影响现有功能
-- ============================================================
