-- Successor-version publish control. Actions record authorization, never snapshot body.
CREATE TABLE IF NOT EXISTS `wx_pet_delivery_version_actions` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `delivery_id` INT UNSIGNED NOT NULL,
    `target_version` INT UNSIGNED NOT NULL,
    `action` ENUM('owner_update','admin_candidate','withdraw','publish') NOT NULL,
    `actor_kind` ENUM('owner','admin','system') NOT NULL,
    `actor` VARCHAR(64) NOT NULL,
    `authorization_source` VARCHAR(64) NOT NULL,
    `reason` VARCHAR(500) NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_delivery_created` (`delivery_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='Version replace/publish audit; no material body copy';
