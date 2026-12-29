-- Only business references. No phone, openid, visitor text or provider payload.
-- A worker reserves "unknown" before external I/O. Never replay uncertain sends.
CREATE TABLE IF NOT EXISTS `wx_sms_notices` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `event_type` VARCHAR(40) NOT NULL,
    `source_id` INT UNSIGNED NOT NULL,
    `occurrence` VARCHAR(32) NOT NULL DEFAULT '',
    `status` ENUM('queued','unknown','accepted','skipped','failed') NOT NULL DEFAULT 'queued',
    `available_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_sms_event` (`event_type`, `source_id`, `occurrence`),
    KEY `idx_sms_due` (`status`, `available_at`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
