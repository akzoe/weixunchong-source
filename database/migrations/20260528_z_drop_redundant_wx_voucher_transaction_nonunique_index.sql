-- 清理 wx_voucher.wx_transaction_id 冗余非唯一索引
-- 2026-05-28
-- 说明: 保留唯一单列索引作为幂等最终防线，仅删除历史非唯一 idx_wx_transaction_id。

DELIMITER //

DROP PROCEDURE IF EXISTS patch_drop_redundant_wx_voucher_tx_index_20260528//

CREATE PROCEDURE patch_drop_redundant_wx_voucher_tx_index_20260528()
BEGIN
    IF EXISTS (
        SELECT 1
          FROM information_schema.STATISTICS s
         WHERE s.TABLE_SCHEMA = DATABASE()
           AND s.TABLE_NAME = 'wx_voucher'
           AND s.INDEX_NAME = 'idx_wx_transaction_id'
           AND s.COLUMN_NAME = 'wx_transaction_id'
           AND s.NON_UNIQUE = 1
           AND s.SEQ_IN_INDEX = 1
           AND (
               SELECT COUNT(*)
                 FROM information_schema.STATISTICS s2
                WHERE s2.TABLE_SCHEMA = s.TABLE_SCHEMA
                  AND s2.TABLE_NAME = s.TABLE_NAME
                  AND s2.INDEX_NAME = s.INDEX_NAME
           ) = 1
    ) AND EXISTS (
        SELECT 1
          FROM information_schema.STATISTICS u
         WHERE u.TABLE_SCHEMA = DATABASE()
           AND u.TABLE_NAME = 'wx_voucher'
           AND u.COLUMN_NAME = 'wx_transaction_id'
           AND u.NON_UNIQUE = 0
           AND u.SEQ_IN_INDEX = 1
           AND (
               SELECT COUNT(*)
                 FROM information_schema.STATISTICS u2
                WHERE u2.TABLE_SCHEMA = u.TABLE_SCHEMA
                  AND u2.TABLE_NAME = u.TABLE_NAME
                  AND u2.INDEX_NAME = u.INDEX_NAME
           ) = 1
    ) THEN
        ALTER TABLE `wx_voucher` DROP INDEX `idx_wx_transaction_id`;
    END IF;
END//

DELIMITER ;

CALL patch_drop_redundant_wx_voucher_tx_index_20260528();
DROP PROCEDURE IF EXISTS patch_drop_redundant_wx_voucher_tx_index_20260528;