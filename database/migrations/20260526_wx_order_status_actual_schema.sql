-- wx_order_status actual schema alignment
-- 2026-05-26
--
-- Aligns migrations with the current production/Docker table shape:
--   1. Preserve existing v_douyin_* columns; search submission still supports Toutiao.
--   2. upsertOrderStatus() depends on order_number being unique.

DELIMITER //

DROP PROCEDURE IF EXISTS patch_wx_order_status_actual_schema_20260526//

CREATE PROCEDURE patch_wx_order_status_actual_schema_20260526()
BEGIN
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
          FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'wx_order_status'
           AND INDEX_NAME = 'uk_order_number'
    ) THEN
        ALTER TABLE `wx_order_status` ADD UNIQUE KEY `uk_order_number` (`order_number`);
    END IF;
END//

DELIMITER ;

CALL patch_wx_order_status_actual_schema_20260526();
DROP PROCEDURE IF EXISTS patch_wx_order_status_actual_schema_20260526;
