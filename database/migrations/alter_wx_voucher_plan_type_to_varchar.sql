-- ============================================================
-- wx_voucher 表 — plan_type ENUM → VARCHAR(32)
-- 创建日期: 2026-04-13
-- 说明: ENUM('standard','enhanced') 硬编码限制了套餐扩展
--       改为 VARCHAR(32) 以支持未来新增套餐类型
-- ============================================================

DELIMITER //

DROP PROCEDURE IF EXISTS alter_voucher_plan_type//

CREATE PROCEDURE alter_voucher_plan_type()
BEGIN
    DECLARE col_type VARCHAR(255);

    SELECT COLUMN_TYPE INTO col_type
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'wx_voucher'
      AND COLUMN_NAME = 'plan_type';

    -- 仅当当前是 ENUM 类型时才修改
    IF col_type IS NOT NULL AND col_type LIKE 'enum%' THEN
        ALTER TABLE `wx_voucher`
        MODIFY COLUMN `plan_type` VARCHAR(32) NOT NULL COMMENT '套餐类型（standard/enhanced/...）';
    END IF;
END//

DELIMITER ;

CALL alter_voucher_plan_type();

DROP PROCEDURE IF EXISTS alter_voucher_plan_type;

-- ============================================================
-- 使用说明：
-- mysql -u用户名 -p 数据库名 < alter_wx_voucher_plan_type_to_varchar.sql
-- 此脚本幂等，可安全重复执行
-- 注意: ALTER MODIFY 会保留已有数据，不会丢失
-- ============================================================
