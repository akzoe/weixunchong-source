-- 竞态条件修复：添加关键 UNIQUE 索引
-- 日期: 2026-02-26
-- 说明: 这些索引是防止并发操作导致数据重复的最终防线

-- 1. wx_pending_vouchers.transaction_id UNIQUE 索引
--    防止支付回调并发重试导致补偿队列重复入队 (RACE-02, RACE-03)
DELIMITER //

DROP PROCEDURE IF EXISTS add_pending_vouchers_transaction_unique_guard//

CREATE PROCEDURE add_pending_vouchers_transaction_unique_guard()
BEGIN
    IF NOT EXISTS (
        SELECT 1
          FROM INFORMATION_SCHEMA.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'wx_pending_vouchers'
           AND NON_UNIQUE = 0
         GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) = 'transaction_id'
    ) THEN
        ALTER TABLE `wx_pending_vouchers` ADD UNIQUE INDEX `idx_pv_transaction_id` (`transaction_id`);
    END IF;
END//

DELIMITER ;

CALL add_pending_vouchers_transaction_unique_guard();

DROP PROCEDURE IF EXISTS add_pending_vouchers_transaction_unique_guard;

-- 2. wx_voucher.voucher_code UNIQUE 索引（如果不存在）
--    防止卡券码碰撞 (RACE-06)
-- ALTER TABLE wx_voucher ADD UNIQUE INDEX idx_voucher_code (voucher_code);

-- 3. wx_voucher.wx_transaction_id UNIQUE 索引（如果不存在）
--    VoucherService::createVoucher() 幂等性依赖此索引
-- ALTER TABLE wx_voucher ADD UNIQUE INDEX idx_wx_transaction_id (wx_transaction_id);

-- 4. wx_users.openid UNIQUE 索引（如果不存在）
--    防止用户注册竞态 (RACE-16)
-- ALTER TABLE wx_users ADD UNIQUE INDEX idx_users_openid (openid);

-- 5. wx_order_status.order_number UNIQUE 索引（如果不存在）
--    upsertOrderStatus() 的 ON DUPLICATE KEY UPDATE 依赖此索引 (RACE-11)
-- ALTER TABLE wx_order_status ADD UNIQUE INDEX idx_os_order_number (order_number);

-- 注意：被注释的索引可能已存在，请先用以下命令检查：
-- SHOW INDEX FROM wx_voucher;
-- SHOW INDEX FROM wx_users;
-- SHOW INDEX FROM wx_order_status;
-- 确认不存在后再取消注释执行
