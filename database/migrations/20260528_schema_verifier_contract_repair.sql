-- schema verifier contract repair
-- 2026-05-28
--
-- Repairs drift reported by tools/verify-db-schema.php when historical migration
-- tracker rows exist but the live wx_* schema is missing contract-required objects.

CREATE TABLE IF NOT EXISTS `wx_sms_verifications` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键',
    `phone` VARCHAR(20) NOT NULL COMMENT '手机号（11 位大陆号码）',
    `code_hash` CHAR(64) NOT NULL COMMENT '验证码 sha256 hash（绝不存明文）',
    `purpose` VARCHAR(32) NOT NULL COMMENT '用途：order_bind_verification',
    `attempts` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '已尝试次数（上限 3）',
    `expires_at` DATETIME NOT NULL COMMENT '过期时间（通常 +5 分钟）',
    `consumed_at` DATETIME DEFAULT NULL COMMENT '消费时间（验证成功后写入）',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
    `request_ip` VARCHAR(45) DEFAULT NULL COMMENT '请求 IP',
    `request_openid` VARCHAR(64) DEFAULT NULL COMMENT '请求绑定时的当前 openid',
    PRIMARY KEY (`id`),
    KEY `idx_phone_purpose_created` (`phone`, `purpose`, `created_at`),
    KEY `idx_openid_created` (`request_openid`, `created_at`),
    KEY `idx_expires_unconsumed` (`expires_at`, `consumed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='短信验证码记录（订单绑定用，非登录验证码）';

DELIMITER //

DROP PROCEDURE IF EXISTS patch_schema_verifier_contract_20260528//

CREATE PROCEDURE patch_schema_verifier_contract_20260528()
BEGIN
    IF EXISTS (
        SELECT 1
          FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'wx_order_status'
    ) THEN
        IF NOT EXISTS (
            SELECT 1
              FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'wx_order_status'
               AND COLUMN_NAME = 'v_douyin_submit_state'
        ) THEN
            ALTER TABLE `wx_order_status`
                ADD COLUMN `v_douyin_submit_state` VARCHAR(10) DEFAULT '' COMMENT '头条收录提交状态' AFTER `v_baidu_seo_state`;
        END IF;

        IF NOT EXISTS (
            SELECT 1
              FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'wx_order_status'
               AND COLUMN_NAME = 'v_douyin_seo_state'
        ) THEN
            ALTER TABLE `wx_order_status`
                ADD COLUMN `v_douyin_seo_state` VARCHAR(10) DEFAULT '' COMMENT '头条SEO状态' AFTER `v_douyin_submit_state`;
        END IF;

        IF EXISTS (
            SELECT 1
              FROM `wx_order_status`
             GROUP BY `order_number`
            HAVING COUNT(*) > 1
             LIMIT 1
        ) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'wx_order_status.order_number duplicates must be resolved before adding uk_order_number';
        END IF;

        IF NOT EXISTS (
            SELECT 1
              FROM information_schema.STATISTICS s
             WHERE s.TABLE_SCHEMA = DATABASE()
               AND s.TABLE_NAME = 'wx_order_status'
               AND s.COLUMN_NAME = 'order_number'
               AND s.NON_UNIQUE = 0
               AND s.SEQ_IN_INDEX = 1
               AND (
                   SELECT COUNT(*)
                     FROM information_schema.STATISTICS s2
                    WHERE s2.TABLE_SCHEMA = s.TABLE_SCHEMA
                      AND s2.TABLE_NAME = s.TABLE_NAME
                      AND s2.INDEX_NAME = s.INDEX_NAME
               ) = 1
        ) THEN
            ALTER TABLE `wx_order_status` ADD UNIQUE KEY `uk_order_number` (`order_number`);
        END IF;
    END IF;

    IF EXISTS (
        SELECT 1
          FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'wx_voucher'
           AND COLUMN_NAME = 'wx_transaction_id'
    ) THEN
        IF EXISTS (
            SELECT 1
              FROM `wx_voucher`
             WHERE `wx_transaction_id` IS NOT NULL
             GROUP BY `wx_transaction_id`
            HAVING COUNT(*) > 1
             LIMIT 1
        ) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'duplicate wx_voucher.wx_transaction_id prevents unique index';
        END IF;

        IF NOT EXISTS (
            SELECT 1
              FROM information_schema.STATISTICS s
             WHERE s.TABLE_SCHEMA = DATABASE()
               AND s.TABLE_NAME = 'wx_voucher'
               AND s.COLUMN_NAME = 'wx_transaction_id'
               AND s.NON_UNIQUE = 0
               AND s.SEQ_IN_INDEX = 1
               AND (
                   SELECT COUNT(*)
                     FROM information_schema.STATISTICS s2
                    WHERE s2.TABLE_SCHEMA = s.TABLE_SCHEMA
                      AND s2.TABLE_NAME = s.TABLE_NAME
                      AND s2.INDEX_NAME = s.INDEX_NAME
               ) = 1
        ) THEN
            ALTER TABLE `wx_voucher` ADD UNIQUE INDEX `uk_wx_transaction_id` (`wx_transaction_id`);
        END IF;
    END IF;
END//

DELIMITER ;

CALL patch_schema_verifier_contract_20260528();
DROP PROCEDURE IF EXISTS patch_schema_verifier_contract_20260528;