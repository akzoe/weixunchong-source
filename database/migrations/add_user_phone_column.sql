-- ============================================================
-- 微寻宠卡券表 - 添加手机号字段
-- 创建日期: 2024-12-24
-- 说明: 为支持H5用户购买，添加user_phone字段用于手机号绑定
-- 需求: 3.4 - 确保迁移文件包含幂等性检查，支持重复执行
-- ============================================================

-- 使用存储过程实现幂等性检查（支持重复执行）

DELIMITER //

DROP PROCEDURE IF EXISTS add_user_phone_column//

CREATE PROCEDURE add_user_phone_column()
BEGIN
    -- 1. 添加 user_phone 字段（如果尚未存在）
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND COLUMN_NAME = 'user_phone'
    ) THEN
        ALTER TABLE `wx_voucher`
        ADD COLUMN `user_phone` VARCHAR(20) DEFAULT NULL COMMENT '用户手机号（H5购买者）' AFTER `user_openid`;
    END IF;

    -- 2. 添加手机号索引（如果尚未存在）
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND INDEX_NAME = 'idx_user_phone'
    ) THEN
        CREATE INDEX `idx_user_phone` ON `wx_voucher`(`user_phone`);
    END IF;
END//

DELIMITER ;

CALL add_user_phone_column();

DROP PROCEDURE IF EXISTS add_user_phone_column;

-- ============================================================
-- 使用说明：
-- 1. 执行此脚本添加字段：mysql -u用户名 -p 数据库名 < add_user_phone_column.sql
-- 2. 或在 phpMyAdmin 中运行此脚本
-- 3. 此脚本支持重复执行，已存在的字段和索引会被跳过
-- ============================================================
