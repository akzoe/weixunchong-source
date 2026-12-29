-- 2026-07-26: durable ownership for an in-flight provider refund dispatch.
-- A non-null token means the provider result is unknown until the execution module
-- records provider success evidence, receives a verified callback, or an operator reconciles it.

DELIMITER //

DROP PROCEDURE IF EXISTS add_wx_refund_dispatch_ownership//

CREATE PROCEDURE add_wx_refund_dispatch_ownership()
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'wx_refund_requests'
           AND COLUMN_NAME = 'dispatch_token'
    ) THEN
        ALTER TABLE `wx_refund_requests`
            ADD COLUMN `dispatch_token` VARCHAR(64) NULL
                COMMENT '渠道退款调用的不可重入 ownership token' AFTER `last_error`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'wx_refund_requests'
           AND COLUMN_NAME = 'dispatch_started_at'
    ) THEN
        ALTER TABLE `wx_refund_requests`
            ADD COLUMN `dispatch_started_at` DATETIME NULL
                COMMENT '渠道退款调用 ownership 领取时间' AFTER `dispatch_token`;
    END IF;
END//

DELIMITER ;

CALL add_wx_refund_dispatch_ownership();

DROP PROCEDURE IF EXISTS add_wx_refund_dispatch_ownership;
