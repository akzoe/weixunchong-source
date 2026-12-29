-- 为 wx_pending_vouchers 添加 next_retry_at 列
-- 用于实现指数退避重试机制
-- 幂等性: 使用存储过程检查列是否已存在

DELIMITER //

DROP PROCEDURE IF EXISTS add_next_retry_at_column//

CREATE PROCEDURE add_next_retry_at_column()
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_NAME = 'wx_pending_vouchers'
        AND COLUMN_NAME = 'next_retry_at'
        AND TABLE_SCHEMA = DATABASE()
    ) THEN
        ALTER TABLE `wx_pending_vouchers`
            ADD COLUMN `next_retry_at` TIMESTAMP NULL DEFAULT NULL
            COMMENT '下次重试时间（指数退避）'
            AFTER `last_error`;
        ALTER TABLE `wx_pending_vouchers`
            ADD KEY `idx_next_retry` (`next_retry_at`);
    END IF;
END//

CALL add_next_retry_at_column()//

DROP PROCEDURE IF EXISTS add_next_retry_at_column//

DELIMITER ;
