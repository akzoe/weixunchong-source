-- 流程简化 Phase A: 自动核销字段
-- 用于标记支付时用户是否请求自动核销卡券，以及指定物种
-- 支付回调从 attach/passback_params 提取标志写入，成功页读取后决定跳转

DELIMITER //

DROP PROCEDURE IF EXISTS patch_wx_voucher_auto_use_fields//

CREATE PROCEDURE patch_wx_voucher_auto_use_fields()
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND COLUMN_NAME = 'auto_use'
    ) THEN
        ALTER TABLE `wx_voucher`
        ADD COLUMN `auto_use` TINYINT(1) NOT NULL DEFAULT 0
        COMMENT '是否请求自动核销: 0=否, 1=是'
        AFTER `status`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND COLUMN_NAME = 'auto_use_species'
    ) THEN
        ALTER TABLE `wx_voucher`
        ADD COLUMN `auto_use_species` VARCHAR(10) DEFAULT NULL
        COMMENT '自动核销物种: CAT/DOG'
        AFTER `auto_use`;
    END IF;
END//

DELIMITER ;

CALL patch_wx_voucher_auto_use_fields();
DROP PROCEDURE IF EXISTS patch_wx_voucher_auto_use_fields;
