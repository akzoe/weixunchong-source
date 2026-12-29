-- Refund/refund-notify final-defense indexes (2026-06-06)
-- - unique refund_no for callback/reconciliation lookup
-- - generated-column unique guard against duplicate active refund rows per voucher
-- - supporting indexes for phone/order based lookup paths

DELIMITER //

DROP PROCEDURE IF EXISTS add_refund_request_final_defense_indexes//

CREATE PROCEDURE add_refund_request_final_defense_indexes()
BEGIN
    UPDATE `wx_refund_requests`
       SET `refund_no` = NULL
     WHERE `refund_no` = '';

    IF EXISTS (
        SELECT 1 FROM (
            SELECT `refund_no`
              FROM `wx_refund_requests`
             WHERE `refund_no` IS NOT NULL AND `refund_no` <> ''
             GROUP BY `refund_no`
            HAVING COUNT(*) > 1
        ) dup_refund_no
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Duplicate wx_refund_requests.refund_no values exist';
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'wx_refund_requests'
           AND COLUMN_NAME = 'active_refund_voucher_id'
    ) THEN
        ALTER TABLE `wx_refund_requests`
            ADD COLUMN `active_refund_voucher_id` INT GENERATED ALWAYS AS (
                CASE WHEN `status` IN ('pending','approved','refunding','completed') THEN `voucher_id` ELSE NULL END
            ) STORED COMMENT 'DB final guard for one active refund per voucher' AFTER `status`;
    END IF;

    IF EXISTS (
        SELECT 1 FROM (
            SELECT `active_refund_voucher_id`
              FROM `wx_refund_requests`
             WHERE `active_refund_voucher_id` IS NOT NULL
             GROUP BY `active_refund_voucher_id`
            HAVING COUNT(*) > 1
        ) dup_active_refund
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Duplicate active wx_refund_requests rows exist';
    END IF;

    IF NOT EXISTS (
        SELECT 1
          FROM INFORMATION_SCHEMA.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'wx_refund_requests'
           AND NON_UNIQUE = 0
         GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) = 'refund_no'
    ) THEN
        ALTER TABLE `wx_refund_requests` ADD UNIQUE INDEX `uk_refund_no` (`refund_no`);
    END IF;

    IF NOT EXISTS (
        SELECT 1
          FROM INFORMATION_SCHEMA.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'wx_refund_requests'
           AND NON_UNIQUE = 0
         GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) = 'active_refund_voucher_id'
    ) THEN
        ALTER TABLE `wx_refund_requests` ADD UNIQUE INDEX `uk_active_refund_voucher` (`active_refund_voucher_id`);
    END IF;

    IF NOT EXISTS (
        SELECT 1
          FROM INFORMATION_SCHEMA.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'wx_refund_requests'
         GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) = 'user_phone,created_at'
    ) THEN
        ALTER TABLE `wx_refund_requests` ADD INDEX `idx_user_phone_created` (`user_phone`, `created_at`);
    END IF;

    IF NOT EXISTS (
        SELECT 1
          FROM INFORMATION_SCHEMA.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'wx_voucher'
         GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) = 'order_id'
    ) THEN
        ALTER TABLE `wx_voucher` ADD INDEX `idx_order_id` (`order_id`);
    END IF;
END//

DELIMITER ;

CALL add_refund_request_final_defense_indexes();

DROP PROCEDURE IF EXISTS add_refund_request_final_defense_indexes;
