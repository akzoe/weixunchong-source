-- ============================================================
-- H5 匿名下单支持 · wx_voucher 字段扩展
-- 创建日期: 2026-05-04
-- 说明:
--   1. user_openid NOT NULL → NULL：H5 用户付款时可能没有微信 openid
--      （外部浏览器 / 支付宝付款），openid 在用户进入微信公众号后再补绑
--   2. 新增 claim_token_hash：支付成功页 claim token 的 sha256 hash
--   3. 新增 phone_bound_openid / phone_bound_at：记录用户后来通过手机号
--      验证码绑定到当前 openid 的时间戳
--   4. 新增 idx_phone_unbound 索引：加速"按手机号查未绑定订单"
--   5. 新增 payment_channel：替代 user_openid LIKE 'alipay_%' 启发式
-- 幂等：重复执行无副作用
-- ============================================================

DELIMITER //

DROP PROCEDURE IF EXISTS upgrade_wx_voucher_for_h5_anonymous//

CREATE PROCEDURE upgrade_wx_voucher_for_h5_anonymous()
BEGIN
    -- 1. user_openid NOT NULL → NULL
    IF EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND COLUMN_NAME = 'user_openid'
          AND IS_NULLABLE = 'NO'
    ) THEN
        ALTER TABLE `wx_voucher`
        MODIFY COLUMN `user_openid` VARCHAR(64) NULL
        COMMENT '购买者微信OpenID（H5 匿名付款时为 NULL，绑定手机号后补填）';
    END IF;

    -- 2. claim_token_hash（支付成功页 token 的 sha256）
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND COLUMN_NAME = 'claim_token_hash'
    ) THEN
        ALTER TABLE `wx_voucher`
        ADD COLUMN `claim_token_hash` CHAR(64) DEFAULT NULL
        COMMENT '支付成功页 claim token 的 sha256 hash'
        AFTER `out_trade_no`;
    END IF;

    -- 3. phone_bound_openid（手机号验证绑定后写入的 openid）
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND COLUMN_NAME = 'phone_bound_openid'
    ) THEN
        ALTER TABLE `wx_voucher`
        ADD COLUMN `phone_bound_openid` VARCHAR(64) DEFAULT NULL
        COMMENT '手机号验证码绑定后写入的 openid（微信内后绑的）'
        AFTER `claim_token_hash`;
    END IF;

    -- 4. phone_bound_at
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND COLUMN_NAME = 'phone_bound_at'
    ) THEN
        ALTER TABLE `wx_voucher`
        ADD COLUMN `phone_bound_at` DATETIME DEFAULT NULL
        COMMENT '手机号验证绑定时间'
        AFTER `phone_bound_openid`;
    END IF;

    -- 5. payment_channel（替代 user_openid LIKE 'alipay_%' 启发式）
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND COLUMN_NAME = 'payment_channel'
    ) THEN
        ALTER TABLE `wx_voucher`
        ADD COLUMN `payment_channel` VARCHAR(16) DEFAULT NULL
        COMMENT '支付渠道: wechat / alipay（替代 user_openid LIKE 启发式）'
        AFTER `source`;

        -- 数据回填：根据 source 推断 payment_channel
        UPDATE `wx_voucher`
        SET `payment_channel` = CASE
            WHEN `source` = 'alipay' THEN 'alipay'
            WHEN `source` LIKE 'wechat%' THEN 'wechat'
            ELSE NULL
        END
        WHERE `payment_channel` IS NULL;
    END IF;

    -- 6. idx_phone_unbound（加速按手机号查未绑定订单）
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND INDEX_NAME = 'idx_phone_unbound'
    ) THEN
        CREATE INDEX `idx_phone_unbound` ON `wx_voucher`(`user_phone`, `phone_bound_openid`);
    END IF;

    -- 7. idx_payment_channel（加速首页按渠道聚合）
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_voucher'
          AND INDEX_NAME = 'idx_payment_channel'
    ) THEN
        CREATE INDEX `idx_payment_channel` ON `wx_voucher`(`payment_channel`);
    END IF;
END//

DELIMITER ;

CALL upgrade_wx_voucher_for_h5_anonymous();

DROP PROCEDURE IF EXISTS upgrade_wx_voucher_for_h5_anonymous;

-- ============================================================
-- 回滚（仅参考，生产回滚需要先清理新字段）：
--   ALTER TABLE wx_voucher DROP INDEX idx_payment_channel;
--   ALTER TABLE wx_voucher DROP INDEX idx_phone_unbound;
--   ALTER TABLE wx_voucher DROP COLUMN payment_channel;
--   ALTER TABLE wx_voucher DROP COLUMN phone_bound_at;
--   ALTER TABLE wx_voucher DROP COLUMN phone_bound_openid;
--   ALTER TABLE wx_voucher DROP COLUMN claim_token_hash;
--   ALTER TABLE wx_voucher MODIFY COLUMN user_openid VARCHAR(64) NOT NULL;
-- ============================================================
