-- wx_pending_vouchers 表
-- 用于存储支付回调失败的待处理卡券
-- V1: 支付回调补偿机制

CREATE TABLE IF NOT EXISTS `wx_pending_vouchers` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `transaction_id` VARCHAR(64) NOT NULL COMMENT '微信/支付宝交易号',
    `out_trade_no` VARCHAR(64) DEFAULT NULL COMMENT '商户订单号',
    `openid` VARCHAR(128) DEFAULT NULL COMMENT '用户标识',
    `amount` DECIMAL(10,2) DEFAULT 0 COMMENT '支付金额',
    `source` VARCHAR(32) DEFAULT 'wechat_pay' COMMENT '支付来源',
    `callback_data` TEXT COMMENT '原始回调数据JSON',
    `retry_count` INT UNSIGNED DEFAULT 0 COMMENT '重试次数',
    `last_error` VARCHAR(512) DEFAULT NULL COMMENT '最后错误信息',
    `status` ENUM('pending', 'processed', 'failed') DEFAULT 'pending' COMMENT '处理状态',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `processed_at` TIMESTAMP NULL DEFAULT NULL COMMENT '处理完成时间',
    UNIQUE KEY `uk_transaction_id` (`transaction_id`),
    KEY `idx_status_retry` (`status`, `retry_count`),
    KEY `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='待处理卡券队列 - 支付回调失败补偿';
