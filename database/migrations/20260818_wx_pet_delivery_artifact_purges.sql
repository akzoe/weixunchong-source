-- 账号注销后 private COS 素材的耐久擦除队列；只记录 opaque artifact ref，不保留用户或订单资料。

CREATE TABLE IF NOT EXISTS `wx_pet_delivery_artifact_purges` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `artifact_ref` VARCHAR(500) NOT NULL,
    `artifact_ref_hash` CHAR(64) NOT NULL,
    `status` ENUM('queued','running','succeeded','failed') NOT NULL DEFAULT 'queued',
    `attempt_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `lease_token_hash` CHAR(64) NULL,
    `lease_expires_at` DATETIME NULL,
    `next_attempt_at` DATETIME NULL,
    `completed_at` DATETIME NULL,
    `safe_error` VARCHAR(200) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_artifact_ref_hash` (`artifact_ref_hash`),
    KEY `idx_status_next_attempt` (`status`, `next_attempt_at`),
    KEY `idx_status_lease` (`status`, `lease_expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='账号注销后待删除的 managed 私有 COS 素材';
