-- ============================================================
-- wx_order_status 表
-- 创建日期: 2026-04-13
-- 说明: 订单权益状态表，存储各项权益的进度状态
--       由 OrderBenefitService::upsertOrderStatus() 写入
-- ============================================================

CREATE TABLE IF NOT EXISTS `wx_order_status` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `order_number` VARCHAR(32) NOT NULL COMMENT '订单号（关联 wx_submitted_info）',

    -- 权益状态列（值为 NofM 格式，如 1of3, 2of3, 3of3）
    `v_page_state` VARCHAR(10) DEFAULT '' COMMENT '寻宠专页状态',
    `v_top_state` VARCHAR(10) DEFAULT '' COMMENT '同城置顶状态',
    `v_first_state` VARCHAR(10) DEFAULT '' COMMENT '快速/加急审核状态',
    `v_a4_poster_state` VARCHAR(10) DEFAULT '' COMMENT 'A4海报状态',
    `v_phone_poster_state` VARCHAR(10) DEFAULT '' COMMENT '手机海报状态',
    `v_sms_state` VARCHAR(10) DEFAULT '' COMMENT '短信通知状态',
    `v_baidu_submit_state` VARCHAR(10) DEFAULT '' COMMENT '百度收录提交状态',
    `v_baidu_seo_state` VARCHAR(10) DEFAULT '' COMMENT '百度SEO状态',
    `v_douyin_submit_state` VARCHAR(10) DEFAULT '' COMMENT '头条收录提交状态',
    `v_douyin_seo_state` VARCHAR(10) DEFAULT '' COMMENT '头条SEO状态',
    `v_ai_edit_state` VARCHAR(10) DEFAULT '' COMMENT 'AI润色状态',
    `v_PYQ_state` VARCHAR(10) DEFAULT '' COMMENT '朋友圈群发状态',
    `v_pdf_state` VARCHAR(10) DEFAULT '' COMMENT '电子书状态',

    `last_update_time` DATETIME DEFAULT NULL COMMENT '最后更新时间',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',

    UNIQUE KEY `uk_order_number` (`order_number`),
    KEY `idx_last_update` (`last_update_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='订单权益状态表';

-- ============================================================
-- 说明:
-- OrderBenefitService::upsertOrderStatus() 使用
--   INSERT ... ON DUPLICATE KEY UPDATE
-- 依赖 uk_order_number 唯一索引
-- ============================================================
