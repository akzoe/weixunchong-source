-- wx_voucher.out_trade_no 唯一幂等约束补齐
-- 说明: 支付回调发券除 wx_transaction_id 外，还必须以商户订单号作为本地意图幂等键。

DELIMITER //

DROP PROCEDURE IF EXISTS patch_wx_voucher_out_trade_no_unique_index_20260528//

CREATE PROCEDURE patch_wx_voucher_out_trade_no_unique_index_20260528()
BEGIN
    IF EXISTS (
        SELECT 1
          FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'wx_voucher'
           AND COLUMN_NAME = 'out_trade_no'
    ) THEN
        UPDATE `wx_voucher` SET `out_trade_no` = NULL WHERE `out_trade_no` = '';

        IF EXISTS (
            SELECT 1
              FROM (
                    SELECT `out_trade_no`
                      FROM `wx_voucher`
                     WHERE `out_trade_no` IS NOT NULL
                     GROUP BY `out_trade_no`
                    HAVING COUNT(*) > 1
                   ) dup
        ) THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'duplicate wx_voucher.out_trade_no prevents unique index';
        END IF;

        IF NOT EXISTS (
            SELECT 1
              FROM information_schema.STATISTICS s
             WHERE s.TABLE_SCHEMA = DATABASE()
               AND s.TABLE_NAME = 'wx_voucher'
               AND s.COLUMN_NAME = 'out_trade_no'
               AND s.NON_UNIQUE = 0
               AND s.SEQ_IN_INDEX = 1
               AND NOT EXISTS (
                   SELECT 1
                     FROM information_schema.STATISTICS s2
                    WHERE s2.TABLE_SCHEMA = s.TABLE_SCHEMA
                      AND s2.TABLE_NAME = s.TABLE_NAME
                      AND s2.INDEX_NAME = s.INDEX_NAME
                      AND s2.SEQ_IN_INDEX > 1
               )
        ) THEN
            ALTER TABLE `wx_voucher` ADD UNIQUE INDEX `uk_out_trade_no` (`out_trade_no`);
        END IF;
    END IF;
END//

CALL patch_wx_voucher_out_trade_no_unique_index_20260528()//
DROP PROCEDURE IF EXISTS patch_wx_voucher_out_trade_no_unique_index_20260528//

DELIMITER ;