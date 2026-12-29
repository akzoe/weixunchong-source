-- #301 managed delivery refund facts. Additive only; never reuses voucher refund rows.
DELIMITER //

DROP PROCEDURE IF EXISTS patch_wx_pet_delivery_refunds_20260821//

CREATE PROCEDURE patch_wx_pet_delivery_refunds_20260821()
BEGIN
    IF EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_payment_intents'
    ) THEN
        IF NOT EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_payment_intents' AND COLUMN_NAME = 'provider_transaction_id'
        ) THEN
            ALTER TABLE `wx_payment_intents` ADD COLUMN `provider_transaction_id` VARCHAR(128) NULL AFTER `status`;
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_payment_intents' AND COLUMN_NAME = 'payment_confirmed_at'
        ) THEN
            ALTER TABLE `wx_payment_intents` ADD COLUMN `payment_confirmed_at` DATETIME NULL AFTER `provider_transaction_id`;
        END IF;
    END IF;

    IF EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_delivery_aftersales'
    ) THEN
        IF NOT EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_delivery_aftersales' AND COLUMN_NAME = 'resolution_code'
        ) THEN
            ALTER TABLE `wx_pet_delivery_aftersales` ADD COLUMN `resolution_code` ENUM('handled','unable_to_deliver') NULL AFTER `status`;
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_delivery_aftersales' AND COLUMN_NAME = 'decision_by'
        ) THEN
            ALTER TABLE `wx_pet_delivery_aftersales` ADD COLUMN `decision_by` VARCHAR(64) NULL AFTER `handled_by`;
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_delivery_aftersales' AND COLUMN_NAME = 'decision_at'
        ) THEN
            ALTER TABLE `wx_pet_delivery_aftersales` ADD COLUMN `decision_at` DATETIME NULL AFTER `decision_by`;
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_delivery_aftersales' AND COLUMN_NAME = 'decision_note'
        ) THEN
            ALTER TABLE `wx_pet_delivery_aftersales` ADD COLUMN `decision_note` VARCHAR(500) NULL AFTER `decision_at`;
        END IF;
    END IF;

    IF EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_deliveries'
          AND COLUMN_NAME = 'status' AND COLUMN_TYPE NOT LIKE '%refunded%'
    ) THEN
        ALTER TABLE `wx_pet_deliveries`
            MODIFY COLUMN `status` ENUM('awaiting_payment','generating','ready_private','generation_failed','public','contact_hidden','recovered','closed','expired','refunded') NOT NULL DEFAULT 'awaiting_payment';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_deliveries'
          AND COLUMN_NAME = 'private_access_revoked_at'
    ) THEN
        ALTER TABLE `wx_pet_deliveries` ADD COLUMN `private_access_revoked_at` DATETIME NULL AFTER `recovered_at`;
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_deliveries'
          AND COLUMN_NAME = 'refund_completed_at'
    ) THEN
        ALTER TABLE `wx_pet_deliveries` ADD COLUMN `refund_completed_at` DATETIME NULL AFTER `private_access_revoked_at`;
    END IF;

    IF EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_delivery_jobs'
          AND COLUMN_NAME = 'status' AND COLUMN_TYPE NOT LIKE '%cancelled%'
    ) THEN
        ALTER TABLE `wx_pet_delivery_jobs`
            MODIFY COLUMN `status` ENUM('queued','running','succeeded','failed','cancelled') NOT NULL DEFAULT 'queued';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_delivery_jobs'
          AND COLUMN_NAME = 'cancelled_at'
    ) THEN
        ALTER TABLE `wx_pet_delivery_jobs` ADD COLUMN `cancelled_at` DATETIME NULL AFTER `completed_at`;
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wx_pet_delivery_jobs'
          AND COLUMN_NAME = 'cancel_reason'
    ) THEN
        ALTER TABLE `wx_pet_delivery_jobs` ADD COLUMN `cancel_reason` VARCHAR(64) NULL AFTER `cancelled_at`;
    END IF;
END//

DELIMITER ;

CALL patch_wx_pet_delivery_refunds_20260821();
DROP PROCEDURE IF EXISTS patch_wx_pet_delivery_refunds_20260821;

CREATE TABLE IF NOT EXISTS `wx_pet_delivery_refunds` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `aftersales_case_id` INT UNSIGNED NOT NULL,
    `delivery_id` INT UNSIGNED NOT NULL,
    `version_number` INT UNSIGNED NOT NULL,
    `payment_intent_id` INT UNSIGNED NOT NULL,
    `out_trade_no` VARCHAR(64) NOT NULL,
    `payment_channel` VARCHAR(16) NOT NULL,
    `provider_transaction_id` VARCHAR(128) NOT NULL,
    `refund_amount` DECIMAL(10,2) NOT NULL,
    `refund_no` VARCHAR(64) NOT NULL,
    `status` ENUM('approved','retry_pending','refunding','reconciliation_required','failed_review','completed') NOT NULL DEFAULT 'approved',
    `provider_refund_id` VARCHAR(128) DEFAULT NULL,
    `provider_succeeded_at` DATETIME DEFAULT NULL,
    `approved_by` VARCHAR(64) NOT NULL,
    `approved_at` DATETIME NOT NULL,
    `retry_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `next_retry_at` DATETIME DEFAULT NULL,
    `last_error` VARCHAR(500) DEFAULT NULL,
    `dispatch_token` VARCHAR(64) DEFAULT NULL,
    `dispatch_started_at` DATETIME DEFAULT NULL,
    `refund_time` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_aftersales_case_id` (`aftersales_case_id`),
    UNIQUE KEY `uk_payment_intent_id` (`payment_intent_id`),
    UNIQUE KEY `uk_out_trade_no` (`out_trade_no`),
    UNIQUE KEY `uk_refund_no` (`refund_no`),
    KEY `idx_status_next_retry` (`status`, `next_retry_at`),
    KEY `idx_delivery_version` (`delivery_id`, `version_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='Managed delivery refunds; separate from voucher-shaped wx_refund_requests';
