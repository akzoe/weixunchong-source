-- ============================================================
-- Day 0 SMS 触达 · wx_voucher 字段扩展
-- 创建日期: 2026-05-04
-- 说明:
--   付款成功后向 H5 匿名用户的手机号发送一次性"关注公众号 / 领取找宠素材"
--   引导短信。day0_sms_sent_at 作为幂等门：只在 NULL 时尝试发送，发送成功后写入 NOW()。
--   Wechat 重试回调 / 补偿队列重入都会被该门拦截，避免重复短信。
-- 幂等：重复执行无副作用
-- 依赖：20260504_h5_anonymous_voucher.sql（必须已就位 user_phone / payment_channel 列）
-- ============================================================

DELIMITER //

DROP PROCEDURE IF EXISTS upgrade_wx_voucher_for_day0_sms//

CREATE PROCEDURE upgrade_wx_voucher_for_day0_sms()
BEGIN
    -- 1. day0_sms_sent_at（首次 Day 0 短信发送成功时间戳；NULL = 尚未发送）
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND COLUMN_NAME = 'day0_sms_sent_at'
    ) THEN
        ALTER TABLE `wx_voucher`
        ADD COLUMN `day0_sms_sent_at` DATETIME DEFAULT NULL
        COMMENT 'Day 0 SMS 首次发送成功时间（NULL=未发送/失败，幂等门）'
        AFTER `phone_bound_at`;
    END IF;

    -- 2. idx_day0_sms_pending（cron 扫"应发未发"的覆盖索引）
    -- 查询模式: WHERE day0_sms_sent_at IS NULL AND user_phone <> '' AND user_openid IS NULL
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND INDEX_NAME = 'idx_day0_sms_pending'
    ) THEN
        CREATE INDEX `idx_day0_sms_pending`
        ON `wx_voucher`(`day0_sms_sent_at`, `user_openid`);
    END IF;
END//

DELIMITER ;

CALL upgrade_wx_voucher_for_day0_sms();

DROP PROCEDURE IF EXISTS upgrade_wx_voucher_for_day0_sms;

-- ============================================================
-- 回滚（仅参考）：
--   ALTER TABLE wx_voucher DROP INDEX idx_day0_sms_pending;
--   ALTER TABLE wx_voucher DROP COLUMN day0_sms_sent_at;
-- ============================================================
