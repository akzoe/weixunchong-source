-- 索引优化迁移
-- 2026-04-15
-- 注意: wx_refund_requests.idx_voucher_id 和 wx_pending_vouchers.idx_status_retry 已存在

DELIMITER //

DROP PROCEDURE IF EXISTS index_optimization_20260415//

CREATE PROCEDURE index_optimization_20260415()
BEGIN
    -- 1. wx_voucher: 按状态+过期时间查询联合索引
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND INDEX_NAME = 'idx_status_expire'
    ) THEN
        ALTER TABLE `wx_voucher` ADD INDEX `idx_status_expire` (`status`, `expire_time`);
    END IF;

    -- 2. wx_pending_vouchers: 队列处理查询联合索引 (status + next_retry_at)
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_pending_vouchers'
          AND INDEX_NAME = 'idx_status_next_retry'
    ) THEN
        ALTER TABLE `wx_pending_vouchers` ADD INDEX `idx_status_next_retry` (`status`, `next_retry_at`);
    END IF;

    -- 3. wx_submitted_info: 按 openid 查询订单列表
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND INDEX_NAME = 'idx_openid'
    ) THEN
        ALTER TABLE `wx_submitted_info` ADD INDEX `idx_openid` (`openid`);
    END IF;
END//

DELIMITER ;

CALL index_optimization_20260415();
DROP PROCEDURE IF EXISTS index_optimization_20260415;
