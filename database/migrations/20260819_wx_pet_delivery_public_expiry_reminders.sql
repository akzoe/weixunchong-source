-- Managed 公开到期提醒的耐久发送队列。仅保留 delivery 定位与发送状态；手机号仍只保存在受限 delivery 根记录。

CREATE TABLE IF NOT EXISTS `wx_pet_delivery_public_expiry_reminders` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `delivery_id` INT UNSIGNED NOT NULL,
    `status` ENUM('queued','running','sent','failed') NOT NULL DEFAULT 'queued',
    `attempt_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `lease_token_hash` CHAR(64) NULL,
    `lease_expires_at` DATETIME NULL,
    `next_attempt_at` DATETIME NULL,
    `sent_at` DATETIME NULL,
    `safe_error` VARCHAR(200) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_delivery_id` (`delivery_id`),
    KEY `idx_status_next_attempt` (`status`, `next_attempt_at`),
    KEY `idx_status_lease` (`status`, `lease_expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='managed 公开页到期提醒的耐久发送状态';
