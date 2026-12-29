-- 回收 Day0 SMS 死 schema（2026-06-29）
-- 背景：Day0 SMS 触达功能已整体下线（路由 admin/config/routes.php、控制器
--       admin/controllers/OrderController.php 均移除 resendDay0Sms，
--       tests/unit/DashboardOrderPageContractTest::testResendDay0SmsIsRemoved 守护）。
--       但 20260504_voucher_day0_sms.sql 留下的 wx_voucher.day0_sms_sent_at 列
--       与 idx_day0_sms_pending 索引无任何代码读写，属热表死 schema（写放大）。
-- 动作：幂等删除 idx_day0_sms_pending 索引与 day0_sms_sent_at 列。
-- 幂等：先判存在性再删，重复执行无副作用。

DELIMITER //

DROP PROCEDURE IF EXISTS drop_dead_day0_sms_columns_20260629//

CREATE PROCEDURE drop_dead_day0_sms_columns_20260629()
BEGIN
    IF EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND INDEX_NAME = 'idx_day0_sms_pending'
    ) THEN
        ALTER TABLE `wx_voucher` DROP INDEX `idx_day0_sms_pending`;
    END IF;

    IF EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND COLUMN_NAME = 'day0_sms_sent_at'
    ) THEN
        ALTER TABLE `wx_voucher` DROP COLUMN `day0_sms_sent_at`;
    END IF;
END//

DELIMITER ;

CALL drop_dead_day0_sms_columns_20260629();
DROP PROCEDURE IF EXISTS drop_dead_day0_sms_columns_20260629;

-- 回滚（仅参考；功能已下线，通常无需回滚）：
--   ALTER TABLE wx_voucher ADD COLUMN day0_sms_sent_at DATETIME DEFAULT NULL AFTER phone_bound_at;
--   CREATE INDEX idx_day0_sms_pending ON wx_voucher(day0_sms_sent_at, user_openid);
