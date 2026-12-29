-- 清理 wx_voucher.out_trade_no 冗余非唯一索引（与 idx_wx_transaction_id 清理对称）
-- 背景：uk_out_trade_no（唯一,[out_trade_no]）已完全覆盖 idx_out_trade_no（非唯一,[out_trade_no]）。
--       admin SystemController::checkIndexStatus() 按“列集合+唯一性”判健康，留 uk_out_trade_no 即可，
--       非唯一 idx_out_trade_no 纯冗余（写放大）。
-- 命名：本文件用 add_ 前缀且排在 add_voucher_indexes.sql 之后执行
--       （add_voucher_indexes.sql 会 IF NOT EXISTS 重建 idx_out_trade_no），
--       从而在同一次全量迁移中最终落到“仅留唯一索引”。不改动既有 legacy 迁移以保 checksum 稳定。
-- 安全：仅当存在唯一单列 out_trade_no 索引时才删非唯一索引，避免裸删后无可用唯一约束。
-- 幂等：存在性判断，重复执行无副作用。

DELIMITER //

DROP PROCEDURE IF EXISTS drop_redundant_wx_voucher_out_trade_no_index//

CREATE PROCEDURE drop_redundant_wx_voucher_out_trade_no_index()
BEGIN
    IF EXISTS (
        SELECT 1
          FROM information_schema.STATISTICS s
         WHERE s.TABLE_SCHEMA = DATABASE()
           AND s.TABLE_NAME = 'wx_voucher'
           AND s.INDEX_NAME = 'idx_out_trade_no'
           AND s.COLUMN_NAME = 'out_trade_no'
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
           AND u.COLUMN_NAME = 'out_trade_no'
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
        ALTER TABLE `wx_voucher` DROP INDEX `idx_out_trade_no`;
    END IF;
END//

DELIMITER ;

CALL drop_redundant_wx_voucher_out_trade_no_index();
DROP PROCEDURE IF EXISTS drop_redundant_wx_voucher_out_trade_no_index;
