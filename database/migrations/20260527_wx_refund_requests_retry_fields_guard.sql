-- 2026-05-27: guard refund retry fields after historical multi-column ALTER drift.
-- If an older environment recorded 20260423 as applied after a partial manual patch,
-- this migration fills any missing retry columns/index one by one.

DELIMITER $$

DROP PROCEDURE IF EXISTS patch_wx_refund_requests_retry_fields$$
CREATE PROCEDURE patch_wx_refund_requests_retry_fields()
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'wx_refund_requests'
           AND COLUMN_NAME = 'retry_count'
    ) THEN
        ALTER TABLE `wx_refund_requests`
          ADD COLUMN `retry_count` INT UNSIGNED NOT NULL DEFAULT 0
            COMMENT '退款 API 发起失败的重试次数,达 5 后置 failed' AFTER `refund_time`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'wx_refund_requests'
           AND COLUMN_NAME = 'next_retry_at'
    ) THEN
        ALTER TABLE `wx_refund_requests`
          ADD COLUMN `next_retry_at` DATETIME NULL
            COMMENT '下次重试时间,null 表示立即可拉取' AFTER `retry_count`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'wx_refund_requests'
           AND COLUMN_NAME = 'last_error'
    ) THEN
        ALTER TABLE `wx_refund_requests`
          ADD COLUMN `last_error` VARCHAR(500) NULL
            COMMENT '上次 executor 失败原因(截断 500 字符)' AFTER `next_retry_at`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'wx_refund_requests'
           AND INDEX_NAME = 'idx_retry_scan'
    ) THEN
        CREATE INDEX `idx_retry_scan` ON `wx_refund_requests` (`status`, `retry_count`, `next_retry_at`);
    END IF;
END$$

CALL patch_wx_refund_requests_retry_fields()$$
DROP PROCEDURE IF EXISTS patch_wx_refund_requests_retry_fields$$

DELIMITER ;