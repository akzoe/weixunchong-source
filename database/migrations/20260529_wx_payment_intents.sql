-- 支付意图金额校验表：回调金额必须能对齐本地 checkout 意图

CREATE TABLE IF NOT EXISTS `wx_payment_intents` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `out_trade_no` VARCHAR(64) NOT NULL COMMENT '商户订单号',
    `channel` VARCHAR(32) NOT NULL COMMENT 'checkout 渠道',
    `amount` DECIMAL(10,2) NOT NULL COMMENT '本地意图金额',
    `plan_type` VARCHAR(32) NOT NULL DEFAULT '' COMMENT '套餐类型',
    `phone` VARCHAR(20) DEFAULT NULL COMMENT 'checkout 绑定手机号',
    `status` ENUM('created','matched','mismatched') NOT NULL DEFAULT 'created' COMMENT '回调金额核验状态',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_out_trade_no` (`out_trade_no`),
    KEY `idx_status_created` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='支付意图金额校验';