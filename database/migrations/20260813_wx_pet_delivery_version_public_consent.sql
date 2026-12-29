-- Managed delivery public consent belongs to a specific version, not the whole delivery.
-- Existing managed rows are preserved and are never inferred from legacy voucher/order data.

DELIMITER //

DROP PROCEDURE IF EXISTS patch_wx_pet_delivery_version_public_consent_20260813//

CREATE PROCEDURE patch_wx_pet_delivery_version_public_consent_20260813()
BEGIN
    IF EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_pet_delivery_versions'
    ) AND NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_pet_delivery_versions'
          AND COLUMN_NAME = 'immediate_public_authorized'
    ) THEN
        ALTER TABLE `wx_pet_delivery_versions`
            ADD COLUMN `immediate_public_authorized` TINYINT(1) NOT NULL DEFAULT 0
            COMMENT '仅此版本三件套真实就绪后可自动公开'
            AFTER `snapshot_json`;
    END IF;
END//

DELIMITER ;

CALL patch_wx_pet_delivery_version_public_consent_20260813();
DROP PROCEDURE IF EXISTS patch_wx_pet_delivery_version_public_consent_20260813;
