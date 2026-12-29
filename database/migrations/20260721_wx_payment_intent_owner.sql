-- Payment intent durable ownership for account-termination serialization.
-- Historical rows intentionally remain unowned; phone equality is not ownership proof.

DELIMITER //

DROP PROCEDURE IF EXISTS patch_wx_payment_intent_owner_20260721//

CREATE PROCEDURE patch_wx_payment_intent_owner_20260721()
BEGIN
    IF EXISTS (
        SELECT 1 FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_payment_intents'
    ) THEN
        IF NOT EXISTS (
            SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'wx_payment_intents'
              AND COLUMN_NAME = 'owner_openid'
        ) THEN
            ALTER TABLE `wx_payment_intents`
                ADD COLUMN `owner_openid` VARCHAR(64) DEFAULT NULL
                COMMENT 'checkout 时可证明的账号所有者；不得按手机号回填'
                AFTER `phone`;
        END IF;

        IF NOT EXISTS (
            SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'wx_payment_intents'
              AND COLUMN_NAME = 'draft_id'
        ) THEN
            ALTER TABLE `wx_payment_intents`
                ADD COLUMN `draft_id` INT UNSIGNED DEFAULT NULL
                COMMENT 'checkout 时可证明的草稿所有者'
                AFTER `owner_openid`;
        END IF;

        IF NOT EXISTS (
            SELECT 1 FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'wx_payment_intents'
              AND INDEX_NAME = 'idx_owner_openid'
        ) THEN
            ALTER TABLE `wx_payment_intents`
                ADD INDEX `idx_owner_openid` (`owner_openid`);
        END IF;

        IF NOT EXISTS (
            SELECT 1 FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'wx_payment_intents'
              AND INDEX_NAME = 'idx_draft_id'
        ) THEN
            ALTER TABLE `wx_payment_intents`
                ADD INDEX `idx_draft_id` (`draft_id`);
        END IF;
    END IF;
END//

DELIMITER ;

CALL patch_wx_payment_intent_owner_20260721();
DROP PROCEDURE IF EXISTS patch_wx_payment_intent_owner_20260721;
