-- ============================================================
-- wx_submitted_info 表 — 补全缺失字段
-- 创建日期: 2026-04-13
-- 说明: 代码审计发现多个在用字段未在建表 migration 中定义
--       此脚本幂等，可重复执行
-- ============================================================

DELIMITER //

DROP PROCEDURE IF EXISTS patch_wx_submitted_info//

CREATE PROCEDURE patch_wx_submitted_info()
BEGIN
    -- -------------------------------------------------------
    -- 1. pay_time: 支付时间 (datetime)
    --    引用: VoucherController L206, AfterSalesController
    -- -------------------------------------------------------
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'pay_time'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `pay_time` DATETIME DEFAULT NULL COMMENT '支付时间' AFTER `submit_time`;
    END IF;

    -- -------------------------------------------------------
    -- 2. pay_time_stamp: 支付时间戳 (int)
    --    引用: VoucherController L207, OrderController, PaymentController
    -- -------------------------------------------------------
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'pay_time_stamp'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `pay_time_stamp` INT(11) DEFAULT 0 COMMENT '支付时间戳(Unix)' AFTER `pay_time`;
    END IF;

    -- -------------------------------------------------------
    -- 3. order_msg: 订单状态消息
    --    引用: OrderController (normalizeOrderSnapshot, list, detail)
    -- -------------------------------------------------------
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'order_msg'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `order_msg` VARCHAR(50) DEFAULT '' COMMENT '订单状态消息(待付款/生效中/已完成/已取消)' AFTER `order_state`;
    END IF;

    -- -------------------------------------------------------
    -- 4. pay_pettype: 宠物品种
    --    引用: VoucherController L199, OrderController, poster scripts
    -- -------------------------------------------------------
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'pay_pettype'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `pay_pettype` VARCHAR(50) DEFAULT '' COMMENT '宠物品种' AFTER `pay_petname`;
    END IF;

    -- -------------------------------------------------------
    -- 5. pay_petsex: 宠物性别
    --    引用: VoucherController L200, OrderController, poster scripts
    -- -------------------------------------------------------
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'pay_petsex'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `pay_petsex` VARCHAR(10) DEFAULT '' COMMENT '宠物性别(公/母/未知)' AFTER `pay_pettype`;
    END IF;

    -- -------------------------------------------------------
    -- 6. pay_petsize: 宠物体型
    --    引用: VoucherController L201, OrderController, poster scripts
    --    注意: 2026-05-24 从 pay_petage 重命名为 pay_petsize（语义对齐）
    -- -------------------------------------------------------
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'pay_petsize'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `pay_petsize` VARCHAR(10) DEFAULT '' COMMENT '宠物体型(小型/中型/大型)' AFTER `pay_petsex`;
    END IF;

    -- -------------------------------------------------------
    -- 7. pay_furcolor: 宠物毛色
    --    引用: VoucherController L202, OrderController, poster scripts
    -- -------------------------------------------------------
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'pay_furcolor'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `pay_furcolor` VARCHAR(50) DEFAULT '' COMMENT '宠物毛色' AFTER `pay_petsize`;
    END IF;

    -- -------------------------------------------------------
    -- 8. pay_district: 走失区域(简称, wxpreview用)
    --    引用: controllers/wxpreview/index.php
    -- -------------------------------------------------------
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'pay_district'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `pay_district` VARCHAR(100) DEFAULT '' COMMENT '走失行政区(wxpreview用)' AFTER `pay_lostarea`;
    END IF;

    -- -------------------------------------------------------
    -- 9-16. aftersales_* 售后字段组 (8个)
    --    引用: AfterSalesController
    -- -------------------------------------------------------
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'aftersales_state'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `aftersales_state` VARCHAR(20) DEFAULT '未申请' COMMENT '售后状态(未申请/APPLIED/IN_PROCESS/COMPLETED)' AFTER `trade_msg`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'aftersales_issue_type'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `aftersales_issue_type` VARCHAR(500) DEFAULT NULL COMMENT '售后问题类型(逗号分隔)' AFTER `aftersales_state`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'aftersales_contact_phone'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `aftersales_contact_phone` VARCHAR(20) DEFAULT NULL COMMENT '售后联系电话' AFTER `aftersales_issue_type`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'aftersales_description'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `aftersales_description` TEXT DEFAULT NULL COMMENT '售后问题描述' AFTER `aftersales_contact_phone`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'aftersales_request'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `aftersales_request` VARCHAR(50) DEFAULT NULL COMMENT '售后诉求(全额退款/部分退款/尽快联系)' AFTER `aftersales_description`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'aftersales_partial_amount'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `aftersales_partial_amount` DECIMAL(10,2) DEFAULT NULL COMMENT '部分退款金额' AFTER `aftersales_request`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'aftersales_apply_time'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `aftersales_apply_time` DATETIME DEFAULT NULL COMMENT '售后申请时间' AFTER `aftersales_partial_amount`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'aftersales_response'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `aftersales_response` TEXT DEFAULT NULL COMMENT '售后回复内容' AFTER `aftersales_apply_time`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'aftersales_response_time'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        ADD COLUMN `aftersales_response_time` DATETIME DEFAULT NULL COMMENT '售后回复时间' AFTER `aftersales_response`;
    END IF;

    -- -------------------------------------------------------
    -- 索引: aftersales_state（售后列表筛选）
    -- -------------------------------------------------------
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND INDEX_NAME = 'idx_aftersales_state'
    ) THEN
        CREATE INDEX `idx_aftersales_state` ON `wx_submitted_info`(`aftersales_state`);
    END IF;

    -- -------------------------------------------------------
    -- 索引: pay_time_stamp（订单状态计算）
    -- -------------------------------------------------------
    IF NOT EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND INDEX_NAME = 'idx_pay_time_stamp'
    ) THEN
        CREATE INDEX `idx_pay_time_stamp` ON `wx_submitted_info`(`pay_time_stamp`);
    END IF;

END//

DELIMITER ;

CALL patch_wx_submitted_info();

DROP PROCEDURE IF EXISTS patch_wx_submitted_info;

-- ============================================================
-- 使用说明：
-- mysql -u用户名 -p 数据库名 < alter_wx_submitted_info_add_missing_columns.sql
-- 此脚本幂等，可安全重复执行
-- ============================================================
