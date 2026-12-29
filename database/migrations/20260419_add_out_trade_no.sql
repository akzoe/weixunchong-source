SET @dbname := DATABASE();

SET @col := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = 'wx_voucher'
      AND COLUMN_NAME = 'out_trade_no'
);
SET @sql := IF(
    @col = 0,
    "ALTER TABLE wx_voucher ADD COLUMN out_trade_no VARCHAR(64) NULL COMMENT '商户订单号' AFTER wx_transaction_id",
    "SELECT 'skip: wx_voucher.out_trade_no exists'"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = 'wx_voucher'
      AND INDEX_NAME = 'idx_out_trade_no'
);
SET @sql := IF(
    @idx = 0,
    "ALTER TABLE wx_voucher ADD INDEX idx_out_trade_no (out_trade_no)",
    "SELECT 'skip: idx_out_trade_no exists'"
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
