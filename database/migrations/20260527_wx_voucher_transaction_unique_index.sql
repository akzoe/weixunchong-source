-- wx_voucher.wx_transaction_id 唯一幂等约束补齐
-- 创建日期: 2026-05-27
-- 说明: VoucherService 依赖 wx_transaction_id 作为支付回调发券幂等最终防线。

DELIMITER //

DROP PROCEDURE IF EXISTS patch_wx_voucher_transaction_unique_index_20260527//

CREATE PROCEDURE patch_wx_voucher_transaction_unique_index_20260527()
BEGIN
    IF EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND COLUMN_NAME = 'wx_transaction_id'
    ) THEN
        IF EXISTS (
            SELECT 1
            FROM wx_voucher
            WHERE wx_transaction_id IS NOT NULL
            GROUP BY wx_transaction_id
            HAVING COUNT(*) > 1
            LIMIT 1
        ) THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'duplicate wx_voucher.wx_transaction_id prevents unique index';
        END IF;

        IF NOT EXISTS (
            SELECT 1
            FROM INFORMATION_SCHEMA.STATISTICS s
            WHERE s.TABLE_SCHEMA = DATABASE()
              AND s.TABLE_NAME = 'wx_voucher'
              AND s.COLUMN_NAME = 'wx_transaction_id'
              AND s.NON_UNIQUE = 0
              AND s.SEQ_IN_INDEX = 1
              AND (
                  SELECT COUNT(*)
                  FROM INFORMATION_SCHEMA.STATISTICS s2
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

CALL patch_wx_voucher_transaction_unique_index_20260527();
DROP PROCEDURE IF EXISTS patch_wx_voucher_transaction_unique_index_20260527;