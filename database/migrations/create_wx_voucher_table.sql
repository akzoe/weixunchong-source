-- ============================================================
-- 微寻宠卡券表 (wx_voucher)
-- 创建日期: 2024-12-23
-- 说明: 存储购卡-核销模式的卡券数据
-- ============================================================

CREATE TABLE IF NOT EXISTS `wx_voucher` (
    `id` INT PRIMARY KEY AUTO_INCREMENT COMMENT '主键ID',
    `voucher_code` VARCHAR(16) UNIQUE NOT NULL COMMENT '卡券码，格式：XCXXXXXXXX',
    `user_openid` VARCHAR(64) NOT NULL COMMENT '购买者微信OpenID',
    `plan_type` ENUM('standard', 'enhanced') NOT NULL COMMENT '套餐类型：standard标准工具包/enhanced加强工具包',
    `price` DECIMAL(10,2) NOT NULL COMMENT '购买价格',
    `status` ENUM('pending', 'used', 'refunding', 'refunded', 'expired') DEFAULT 'pending' COMMENT '状态：pending待核销/used已核销/refunding退款中/refunded已退款/expired已过期',
    `purchase_time` DATETIME NOT NULL COMMENT '购买时间',
    `expire_time` DATETIME NOT NULL COMMENT '过期时间（购买后30天）',
    `use_time` DATETIME DEFAULT NULL COMMENT '核销时间',
    `order_id` INT DEFAULT NULL COMMENT '关联的订单ID（核销后生成）',
    `refund_time` DATETIME DEFAULT NULL COMMENT '退款时间',
    `wx_transaction_id` VARCHAR(64) DEFAULT NULL COMMENT '微信支付交易号',
    `wx_refund_id` VARCHAR(64) DEFAULT NULL COMMENT '微信退款单号',
    `source` VARCHAR(32) DEFAULT 'buy' COMMENT '来源',
    `ip` VARCHAR(45) DEFAULT NULL COMMENT '购买IP',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='微寻宠卡券表';

-- 索引
-- 注意：voucher_code 已在建表时声明为 UNIQUE，无需额外索引
CREATE INDEX idx_user_status ON wx_voucher(user_openid, status);
CREATE INDEX idx_expire ON wx_voucher(expire_time, status);

-- ============================================================
-- 使用说明：
-- 1. 执行此脚本创建表：mysql -u用户名 -p 数据库名 < create_wx_voucher_table.sql
-- 2. 或在 phpMyAdmin 中运行此脚本
-- ============================================================
