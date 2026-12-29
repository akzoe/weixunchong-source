-- Managed delivery after-sales is separate from legacy vouchers and refunds.
-- One current delivery version has at most one active human case; a later refund
-- decision remains a separate Issue #301 flow and must not be inferred here.
CREATE TABLE IF NOT EXISTS `wx_pet_delivery_aftersales` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `delivery_id` INT UNSIGNED NOT NULL,
    `version_number` INT UNSIGNED NOT NULL,
    `status` ENUM('pending','processing','resolved') NOT NULL DEFAULT 'pending',
    `request_message` VARCHAR(500) NOT NULL,
    `user_message` VARCHAR(500) DEFAULT NULL COMMENT 'safe reply visible to the owner',
    `admin_note` VARCHAR(500) DEFAULT NULL COMMENT 'internal operator note only',
    `handled_by` VARCHAR(64) DEFAULT NULL COMMENT 'stable admin actor',
    `requested_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `handled_at` DATETIME DEFAULT NULL,
    `resolved_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_delivery_version` (`delivery_id`, `version_number`),
    KEY `idx_status_requested` (`status`, `requested_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='Managed delivery after-sales human cases; never a voucher or refund request';
