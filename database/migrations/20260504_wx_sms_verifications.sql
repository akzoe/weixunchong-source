-- ============================================================
-- H5 匿名下单支持 · wx_sms_verifications 验证码表
-- 创建日期: 2026-05-04
-- 说明: 存储"订单绑定"场景下发出的短信验证码（非登录验证码）。
--       用户在微信内静默 OAuth 后，若 openid 无订单记录，可输入手机号
--       收验证码验证，验证通过后把该手机号下所有未绑定订单绑到当前 openid。
--       严格前置：手机号必须在 wx_voucher.user_phone 或 wx_submitted_info.pay_number
--       存在（SmsService::isCustomer），天然防接码平台。
-- 幂等：重复执行无副作用
-- ============================================================

CREATE TABLE IF NOT EXISTS `wx_sms_verifications` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '主键',
    `phone` VARCHAR(20) NOT NULL COMMENT '手机号（11 位大陆号码）',
    `code_hash` CHAR(64) NOT NULL COMMENT '验证码 sha256 hash（绝不存明文）',
    `purpose` VARCHAR(32) NOT NULL COMMENT '用途：order_bind_verification',
    `attempts` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '已尝试次数（上限 3）',
    `expires_at` DATETIME NOT NULL COMMENT '过期时间（通常 +5 分钟）',
    `consumed_at` DATETIME DEFAULT NULL COMMENT '消费时间（验证成功后写入）',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
    `request_ip` VARCHAR(45) DEFAULT NULL COMMENT '请求 IP',
    `request_openid` VARCHAR(64) DEFAULT NULL COMMENT '请求绑定时的当前 openid',
    PRIMARY KEY (`id`),
    KEY `idx_phone_purpose_created` (`phone`, `purpose`, `created_at`),
    KEY `idx_openid_created` (`request_openid`, `created_at`),
    KEY `idx_expires_unconsumed` (`expires_at`, `consumed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='短信验证码记录（订单绑定用，非登录验证码）';

-- ============================================================
-- 回滚：
--   DROP TABLE wx_sms_verifications;
-- ============================================================
