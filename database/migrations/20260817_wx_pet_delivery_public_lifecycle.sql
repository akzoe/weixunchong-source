-- #280 managed public lifecycle. Additive only; legacy order-number posters are untouched.

DELIMITER //

DROP PROCEDURE IF EXISTS patch_wx_pet_delivery_public_lifecycle_20260817//

CREATE PROCEDURE patch_wx_pet_delivery_public_lifecycle_20260817()
BEGIN
    IF EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_deliveries'
    ) THEN
        IF NOT EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_deliveries' AND COLUMN_NAME = 'public_id'
        ) THEN
            ALTER TABLE `wx_pet_deliveries` ADD COLUMN `public_id` CHAR(32) NULL COMMENT '随机不可枚举的 managed 公开标识' AFTER `public_version`;
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_deliveries' AND COLUMN_NAME = 'public_contact_enabled'
        ) THEN
            ALTER TABLE `wx_pet_deliveries` ADD COLUMN `public_contact_enabled` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'owner 明确选择才公开联系方式' AFTER `public_id`;
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_deliveries' AND COLUMN_NAME = 'closed_at'
        ) THEN
            ALTER TABLE `wx_pet_deliveries` ADD COLUMN `closed_at` DATETIME NULL AFTER `contact_hidden_at`;
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_deliveries' AND COLUMN_NAME = 'recovered_at'
        ) THEN
            ALTER TABLE `wx_pet_deliveries` ADD COLUMN `recovered_at` DATETIME NULL AFTER `closed_at`;
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_deliveries' AND COLUMN_TYPE LIKE '%recovered%'
        ) THEN
            ALTER TABLE `wx_pet_deliveries`
                MODIFY COLUMN `status` ENUM('awaiting_payment','generating','ready_private','generation_failed','public','contact_hidden','recovered','closed','expired') NOT NULL DEFAULT 'awaiting_payment';
        END IF;

        IF NOT EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_deliveries' AND INDEX_NAME = 'uk_public_id'
        ) THEN
            ALTER TABLE `wx_pet_deliveries` ADD UNIQUE KEY `uk_public_id` (`public_id`);
        END IF;

        IF NOT EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_deliveries' AND INDEX_NAME = 'idx_public_lifecycle'
        ) THEN
            ALTER TABLE `wx_pet_deliveries` ADD KEY `idx_public_lifecycle` (`status`, `expires_at`);
        END IF;
    END IF;
END//

DELIMITER ;

CALL patch_wx_pet_delivery_public_lifecycle_20260817();
DROP PROCEDURE IF EXISTS patch_wx_pet_delivery_public_lifecycle_20260817;
