-- ============================================================
-- wx_submitted_info 表迁移脚本
-- 创建日期: 2026-02-09
-- 用途: 订单信息表（寻宠素材订单）
-- ============================================================

CREATE TABLE IF NOT EXISTS `wx_submitted_info` (
    -- 主键
    `id` INT(11) NOT NULL AUTO_INCREMENT COMMENT '订单ID',

    -- 订单基本信息
    `order_number` VARCHAR(32) NOT NULL COMMENT '订单号（当前格式：YYYYMMDDHHMMSS + 8位十六进制；兼容历史18位数字）',
    `openid` VARCHAR(64) NOT NULL COMMENT '用户微信OpenID',

    -- 联系信息
    `pay_name` VARCHAR(50) DEFAULT '' COMMENT '联系人姓名',
    `pay_number` VARCHAR(20) NOT NULL COMMENT '联系电话',

    -- 宠物信息
    `pay_species` VARCHAR(10) NOT NULL COMMENT '宠物种类（cat/dog）',
    `pay_petname` VARCHAR(50) DEFAULT '' COMMENT '宠物名称',

    -- 走失信息
    `pay_losttime` VARCHAR(50) DEFAULT '' COMMENT '走失时间',
    `pay_lostarea` VARCHAR(100) DEFAULT '' COMMENT '走失区域',
    `pay_lostlocation` VARCHAR(200) DEFAULT '' COMMENT '走失地点详细描述',

    -- 宠物特征和照片
    `pay_content` TEXT COMMENT '宠物特征描述',
    `pay_photos` TEXT COMMENT '宠物照片（JSON数组）',

    -- 套餐信息
    `pay_plan` DECIMAL(10,2) NOT NULL COMMENT '支付金额',
    `vip_days` INT(11) DEFAULT 3 COMMENT '素材有效天数（3天/7天）',

    -- 订单状态
    `order_state` VARCHAR(20) DEFAULT '进行中' COMMENT '订单状态（进行中/已完成/已取消）',
    `submit_time` DATETIME NOT NULL COMMENT '提交时间',

    -- 支付信息（用于追溯）
    `trade_state` VARCHAR(20) DEFAULT 'SUCCESS' COMMENT '支付状态',
    `trade_code` INT(11) DEFAULT 0 COMMENT '交易代码',
    `trade_msg` VARCHAR(100) DEFAULT '' COMMENT '交易信息',

    -- 时间戳
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',

    -- 主键和索引
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_order_number` (`order_number`),
    KEY `idx_openid` (`openid`),
    KEY `idx_submit_time` (`submit_time`),
    KEY `idx_order_state` (`order_state`)

) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='订单信息表';

-- ============================================================
-- 索引说明
-- ============================================================
-- uk_order_number: 订单号唯一索引，防止重复订单
-- idx_openid: 用户查询自己的订单列表
-- idx_submit_time: 按时间排序查询订单
-- idx_order_state: 按状态筛选订单（管理后台）

-- ============================================================
-- 字段说明
-- ============================================================
-- order_number: 订单号，当前格式 YYYYMMDDHHMMSS + 8位十六进制；兼容历史18位数字
-- pay_species: cat（猫）或 dog（狗）
-- pay_photos: JSON格式存储照片URL数组
-- vip_days: 素材有效期，标准版3天，超值版7天
-- order_state: 进行中（素材生成中）、已完成（素材已生成）、已取消（退款）
