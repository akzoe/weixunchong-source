-- wx_voucher.wx_transaction_id 幂等索引补齐
-- 创建日期: 2026-05-24
-- 说明: admin 系统页检查 idx_wx_transaction_id；VoucherService 幂等补发依赖按交易号快速定位。

DELIMITER //

DROP PROCEDURE IF EXISTS patch_wx_voucher_transaction_index_20260524//

CREATE PROCEDURE patch_wx_voucher_transaction_index_20260524()
BEGIN
    IF EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND COLUMN_NAME = 'wx_transaction_id'
    ) AND NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND INDEX_NAME = 'idx_wx_transaction_id'
    ) THEN
        ALTER TABLE `wx_voucher` ADD INDEX `idx_wx_transaction_id` (`wx_transaction_id`);
    END IF;
END//

DELIMITER ;

CALL patch_wx_voucher_transaction_index_20260524();
DROP PROCEDURE IF EXISTS patch_wx_voucher_transaction_index_20260524;