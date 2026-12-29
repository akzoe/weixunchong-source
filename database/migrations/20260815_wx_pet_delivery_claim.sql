-- #278 anonymous material claim hardening. Existing candidate rows are invalidated;
-- no legacy payment, voucher, submitted-info, or historic order fact is backfilled.

CREATE TABLE IF NOT EXISTS `wx_pet_delivery_claim_limits` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `scope_hash` CHAR(64) NOT NULL,
    `window_started_at` DATETIME NOT NULL,
    `request_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_scope_window` (`scope_hash`, `window_started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='匿名交付认领验证码的短窗口限流计数';

DELIMITER //

DROP PROCEDURE IF EXISTS patch_wx_pet_delivery_claim_20260815//

CREATE PROCEDURE patch_wx_pet_delivery_claim_20260815()
BEGIN
    IF EXISTS (
        SELECT 1 FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_pet_delivery_binding_candidates'
    ) THEN
        IF NOT EXISTS (
            SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'wx_pet_delivery_binding_candidates'
              AND COLUMN_NAME = 'purpose'
        ) THEN
            ALTER TABLE `wx_pet_delivery_binding_candidates`
                ADD COLUMN `purpose` VARCHAR(32) NOT NULL DEFAULT ''
                COMMENT '短时绑定用途，禁止跨业务复用'
                AFTER `delivery_id`;
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'wx_pet_delivery_binding_candidates'
              AND COLUMN_NAME = 'candidate_openid_hash'
        ) THEN
            ALTER TABLE `wx_pet_delivery_binding_candidates`
                ADD COLUMN `candidate_openid_hash` CHAR(64) NOT NULL DEFAULT ''
                COMMENT '候选微信身份 HMAC'
                AFTER `session_hash`;
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'wx_pet_delivery_binding_candidates'
              AND COLUMN_NAME = 'otp_hash'
        ) THEN
            ALTER TABLE `wx_pet_delivery_binding_candidates`
                ADD COLUMN `otp_hash` CHAR(64) NOT NULL DEFAULT ''
                COMMENT '十分钟 OTP HMAC'
                AFTER `candidate_openid_hash`;
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'wx_pet_delivery_binding_candidates'
              AND COLUMN_NAME = 'sent_at'
        ) THEN
            ALTER TABLE `wx_pet_delivery_binding_candidates`
                ADD COLUMN `sent_at` DATETIME DEFAULT NULL
                AFTER `otp_hash`;
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'wx_pet_delivery_binding_candidates'
              AND COLUMN_NAME = 'invalidated_at'
        ) THEN
            ALTER TABLE `wx_pet_delivery_binding_candidates`
                ADD COLUMN `invalidated_at` DATETIME DEFAULT NULL
                AFTER `consumed_at`;
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'wx_pet_delivery_binding_candidates'
              AND COLUMN_NAME = 'attempt_count'
        ) THEN
            ALTER TABLE `wx_pet_delivery_binding_candidates`
                ADD COLUMN `attempt_count` INT UNSIGNED NOT NULL DEFAULT 0
                AFTER `invalidated_at`;
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'wx_pet_delivery_binding_candidates'
              AND COLUMN_NAME = 'request_ip_hash'
        ) THEN
            ALTER TABLE `wx_pet_delivery_binding_candidates`
                ADD COLUMN `request_ip_hash` CHAR(64) NOT NULL DEFAULT ''
                COMMENT '请求来源 HMAC'
                AFTER `attempt_count`;
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'wx_pet_delivery_binding_candidates'
              AND INDEX_NAME = 'idx_claim_request'
        ) THEN
            ALTER TABLE `wx_pet_delivery_binding_candidates`
                ADD INDEX `idx_claim_request` (`delivery_id`, `purpose`, `sent_at`);
        END IF;
    END IF;
END//

DELIMITER ;

CALL patch_wx_pet_delivery_claim_20260815();
DROP PROCEDURE IF EXISTS patch_wx_pet_delivery_claim_20260815;
