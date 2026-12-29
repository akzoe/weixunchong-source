-- #279 durable lease, retry scheduling and independently verifiable material receipts.
-- This is additive only: no historic delivery, voucher, payment or snapshot is backfilled.

DELIMITER //

DROP PROCEDURE IF EXISTS patch_wx_pet_delivery_worker_receipts_20260816//

CREATE PROCEDURE patch_wx_pet_delivery_worker_receipts_20260816()
BEGIN
    IF EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_delivery_jobs'
    ) THEN
        IF NOT EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_delivery_jobs' AND COLUMN_NAME = 'lease_token_hash'
        ) THEN
            ALTER TABLE `wx_pet_delivery_jobs`
                ADD COLUMN `lease_token_hash` CHAR(64) NULL COMMENT '当前 worker lease token 的 SHA-256' AFTER `started_at`,
                ADD COLUMN `lease_expires_at` DATETIME NULL COMMENT '崩溃后允许回收的 lease 到期时间' AFTER `lease_token_hash`,
                ADD COLUMN `next_attempt_at` DATETIME NULL COMMENT '失败重试的最早领取时间' AFTER `lease_expires_at`,
                ADD COLUMN `artifact_checksum` CHAR(64) NULL COMMENT '已验证 artifact 的 SHA-256' AFTER `artifact_ref`,
                ADD COLUMN `artifact_bytes` BIGINT UNSIGNED NULL COMMENT '已验证 artifact 字节数' AFTER `artifact_checksum`,
                ADD COLUMN `artifact_content_type` VARCHAR(100) NULL COMMENT 'artifact MIME 类型' AFTER `artifact_bytes`,
                ADD COLUMN `generated_at` DATETIME NULL COMMENT 'renderer 完成时间' AFTER `artifact_content_type`,
                ADD COLUMN `generator_version` VARCHAR(100) NULL COMMENT '受控 renderer 版本' AFTER `generated_at`;
        END IF;

        IF NOT EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_delivery_jobs' AND INDEX_NAME = 'idx_status_next_attempt'
        ) THEN
            ALTER TABLE `wx_pet_delivery_jobs`
                ADD KEY `idx_status_next_attempt` (`status`, `next_attempt_at`);
        END IF;

        IF NOT EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_delivery_jobs' AND INDEX_NAME = 'idx_status_lease'
        ) THEN
            ALTER TABLE `wx_pet_delivery_jobs`
                ADD KEY `idx_status_lease` (`status`, `lease_expires_at`);
        END IF;
    END IF;
END//

DELIMITER ;

CALL patch_wx_pet_delivery_worker_receipts_20260816();
DROP PROCEDURE IF EXISTS patch_wx_pet_delivery_worker_receipts_20260816;
