-- ============================================================
-- 微寻宠卡券表 - 添加缺失的数据库索引
-- 创建日期: 2025-01-15
-- 说明: 为 wx_voucher 表添加 out_trade_no 索引和 wx_transaction_id 唯一索引
-- 需求: 3.2 - 确保频繁查询的列具有适当的索引
-- ============================================================

-- 使用存储过程实现幂等性索引添加（支持重复执行）

DELIMITER //

DROP PROCEDURE IF EXISTS add_voucher_indexes//

CREATE PROCEDURE add_voucher_indexes()
BEGIN
    -- 1. 为 out_trade_no 添加普通索引（checkStatus 按此列查询）
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND INDEX_NAME = 'idx_out_trade_no'
    ) THEN
        ALTER TABLE `wx_voucher` ADD INDEX `idx_out_trade_no` (`out_trade_no`);
    END IF;

    -- 2. 为 wx_transaction_id 添加唯一索引（幂等性检查需要快速查找）
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND INDEX_NAME = 'uk_wx_transaction_id'
    ) THEN
        ALTER TABLE `wx_voucher` ADD UNIQUE INDEX `uk_wx_transaction_id` (`wx_transaction_id`);
    END IF;
END//

DELIMITER ;

CALL add_voucher_indexes();

DROP PROCEDURE IF EXISTS add_voucher_indexes;

-- ============================================================
-- 使用说明：
-- 1. 执行此脚本添加索引：mysql -u用户名 -p 数据库名 < add_voucher_indexes.sql
-- 2. 或在 phpMyAdmin 中运行此脚本
-- 3. 此脚本支持重复执行，已存在的索引会被跳过
-- ============================================================
