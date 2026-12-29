-- Public-page visitor clues for managed delivery. Not a generation job table.
CREATE TABLE IF NOT EXISTS `wx_pet_delivery_clues` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `delivery_id` INT UNSIGNED NOT NULL,
    `public_id` CHAR(32) NOT NULL,
    `visitor_hash` CHAR(64) NOT NULL,
    `body` VARCHAR(500) NOT NULL,
    `contact_phone` VARCHAR(11) DEFAULT NULL,
    `seen_at` DATETIME DEFAULT NULL,
    `status` ENUM('new','archived','useful','reported') NOT NULL DEFAULT 'new',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_delivery_status` (`delivery_id`, `status`),
    KEY `idx_public_visitor_created` (`public_id`, `visitor_hash`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='Owner-bound public clues; never a worker job or voucher row';
