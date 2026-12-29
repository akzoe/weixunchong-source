-- ═══════════════════════════════════════════════════════════════════
-- Schema Drift Fix · 2026-05-03
-- ═══════════════════════════════════════════════════════════════════
--
-- 数据库对齐审计（2026-05-03）发现 3 处 schema 与代码实际用法漂移：
--
--   1. wx_voucher.status ENUM 缺 'refunding' 中间态
--      代码侧 6 处写入（dashboard/RefundController + PaymentNotifyController
--      + VoucherHelper 等）可能被 MySQL 非严格 sql_mode 默默存为空串。
--      对比：wx_refund_requests.status 已于 20260417 扩展为 6 值（refunding
--      + failed），wx_voucher.status 被遗漏。
--
--   2. wx_submitted_info.aftersales_state DEFAULT '未申请'（中文）
--      W2-4 migration (20260503_aftersales_state_en.sql) 仅 UPDATE 现存
--      数据为 'NOT_APPLIED'；若不同步改 DEFAULT，SubmissionService insert
--      不显式 set 的新订单仍会写入中文 '未申请'，migration 永远不彻底。
--
--   3. wx_submitted_info.order_state DEFAULT '进行中'（中文）
--      代码使用 OrderState 5 值英文常量；历史 DEFAULT 中文为 insert
--      漏传场景兜底。所有活跃 insert 路径已显式 set，DEFAULT 改英文
--      不影响现有行为。
--
-- 幂等性：本脚本用 INFORMATION_SCHEMA 条件判断，可重复执行。
--
-- 回滚：
--   -- wx_voucher.status 恢复为 4 值（若有 refunding 行需先 UPDATE）
--   ALTER TABLE wx_voucher MODIFY COLUMN status
--     ENUM('pending','used','refunded','expired') NOT NULL DEFAULT 'pending';
--   -- DEFAULT 恢复中文
--   ALTER TABLE wx_submitted_info MODIFY COLUMN aftersales_state
--     VARCHAR(20) DEFAULT '未申请';
--   ALTER TABLE wx_submitted_info MODIFY COLUMN order_state
--     VARCHAR(20) DEFAULT '进行中';
--
-- 部署前置：
--   1. W2-4 migration 已跑（aftersales_state 数据已迁英文）
--   2. PHPUnit 全绿
--   3. 代码 PR-3 已上线（VoucherStatus::REFUNDING 常量就位）
--
-- 部署后验证：
--   SHOW CREATE TABLE wx_voucher \G
--     → status ENUM 应含 'refunding'
--   SHOW CREATE TABLE wx_submitted_info \G
--     → aftersales_state DEFAULT 'NOT_APPLIED'
--     → order_state DEFAULT 'PENDINGPAY'
--   SELECT DISTINCT aftersales_state FROM wx_submitted_info;
--     → 应无 '未申请'（若仍有，W2-4 migration 未跑完）
-- ═══════════════════════════════════════════════════════════════════

DELIMITER //

DROP PROCEDURE IF EXISTS patch_schema_drift_20260503//

CREATE PROCEDURE patch_schema_drift_20260503()
BEGIN
    DECLARE col_type TEXT;

    -- -------------------------------------------------------------
    -- 1. wx_voucher.status ENUM 扩 'refunding'
    -- -------------------------------------------------------------
    SELECT COLUMN_TYPE INTO col_type
      FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME   = 'wx_voucher'
       AND COLUMN_NAME  = 'status'
     LIMIT 1;

    IF col_type IS NOT NULL AND FIND_IN_SET(
        'refunding',
        REPLACE(REPLACE(REPLACE(col_type, 'enum(', ''), ')', ''), '''', '')
    ) = 0 THEN
        ALTER TABLE `wx_voucher`
        MODIFY COLUMN `status`
        ENUM('pending','used','refunded','refunding','expired')
        NOT NULL DEFAULT 'pending'
        COMMENT '状态：pending待核销 / used已核销 / refunded已退款 / refunding退款中 / expired已过期';
    END IF;

    -- -------------------------------------------------------------
    -- 2. wx_submitted_info.aftersales_state DEFAULT 中文 → 英文
    -- -------------------------------------------------------------
    IF EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'aftersales_state'
          AND COLUMN_DEFAULT = '未申请'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        MODIFY COLUMN `aftersales_state` VARCHAR(20) DEFAULT 'NOT_APPLIED'
        COMMENT '售后状态：NOT_APPLIED/APPLIED/IN_PROCESS/COMPLETED';
    END IF;

    -- -------------------------------------------------------------
    -- 3. wx_submitted_info.order_state DEFAULT 中文 → 英文
    -- -------------------------------------------------------------
    IF EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'wx_submitted_info'
          AND COLUMN_NAME = 'order_state'
          AND COLUMN_DEFAULT = '进行中'
    ) THEN
        ALTER TABLE `wx_submitted_info`
        MODIFY COLUMN `order_state` VARCHAR(20) DEFAULT 'PENDINGPAY'
        COMMENT '订单状态：PENDINGPAY/USING/FINISHED/CANCELED/PENDINGUSE';
    END IF;
END//

DELIMITER ;

CALL patch_schema_drift_20260503();
DROP PROCEDURE IF EXISTS patch_schema_drift_20260503;

-- ═══════════════════════════════════════════════════════════════════
-- 使用说明：
--   mysql -u用户名 -p 数据库名 < 20260503_schema_drift_fix.sql
--   此脚本幂等，可安全重复执行
-- ═══════════════════════════════════════════════════════════════════
