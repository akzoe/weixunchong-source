-- ============================================================
-- Phase 11 · Sprint 2 + 3 一次性迁移
-- 2026-04-17
--
-- 变更：
--   1. wx_redpacket_pool    + origin_adcode/origin_city/origin_district/match_scope (同城改造)
--   2. wx_redpacket_claim   + claimer_adcode/claimer_city/claimer_district           (审计)
--   3. wx_redpacket_recharge + consumed_share/refunded_share                         (FIFO 摊销 + 提现)
--   4. CREATE wx_redemption_order                                                    (Sprint 2)
--   5. CREATE wx_redpacket_withdraw                                                  (Sprint 3)
--
-- 幂等：所有 ALTER/CREATE 均可安全重复执行
-- ============================================================

-- ── 1. wx_redpacket_pool 扩展：同城 ────────────────────────────
-- MySQL 8.0 支持 ALTER TABLE ADD COLUMN IF NOT EXISTS (8.0.29+)
-- 为保兼容，使用 INFORMATION_SCHEMA 显式判断 + 动态 SQL

SET @dbname := DATABASE();

-- helper 宏：column_exists
-- （MySQL 无原生宏，此处展开为 4 个 SET/IF 语句块）

-- pool.origin_adcode
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=@dbname AND TABLE_NAME='wx_redpacket_pool' AND COLUMN_NAME='origin_adcode');
SET @sql := IF(@col=0,
    "ALTER TABLE wx_redpacket_pool ADD COLUMN origin_adcode VARCHAR(8) DEFAULT NULL COMMENT '走失地点 6 位行政区码'",
    "SELECT 'skip: wx_redpacket_pool.origin_adcode exists'");
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- pool.origin_city
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=@dbname AND TABLE_NAME='wx_redpacket_pool' AND COLUMN_NAME='origin_city');
SET @sql := IF(@col=0,
    "ALTER TABLE wx_redpacket_pool ADD COLUMN origin_city VARCHAR(32) DEFAULT NULL COMMENT '地级市名'",
    "SELECT 'skip'");
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- pool.origin_district
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=@dbname AND TABLE_NAME='wx_redpacket_pool' AND COLUMN_NAME='origin_district');
SET @sql := IF(@col=0,
    "ALTER TABLE wx_redpacket_pool ADD COLUMN origin_district VARCHAR(32) DEFAULT NULL COMMENT '县区名'",
    "SELECT 'skip'");
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- pool.match_scope
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=@dbname AND TABLE_NAME='wx_redpacket_pool' AND COLUMN_NAME='match_scope');
SET @sql := IF(@col=0,
    "ALTER TABLE wx_redpacket_pool ADD COLUMN match_scope ENUM('city','district') NOT NULL DEFAULT 'city' COMMENT 'city 同地级市/district 同县区'",
    "SELECT 'skip'");
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ── 2. wx_redpacket_claim 扩展：审计 ──────────────────────────
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=@dbname AND TABLE_NAME='wx_redpacket_claim' AND COLUMN_NAME='claimer_adcode');
SET @sql := IF(@col=0,
    "ALTER TABLE wx_redpacket_claim ADD COLUMN claimer_adcode VARCHAR(8) DEFAULT NULL COMMENT '领取人 6 位行政区码'",
    "SELECT 'skip'");
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=@dbname AND TABLE_NAME='wx_redpacket_claim' AND COLUMN_NAME='claimer_city');
SET @sql := IF(@col=0,
    "ALTER TABLE wx_redpacket_claim ADD COLUMN claimer_city VARCHAR(32) DEFAULT NULL",
    "SELECT 'skip'");
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=@dbname AND TABLE_NAME='wx_redpacket_claim' AND COLUMN_NAME='claimer_district');
SET @sql := IF(@col=0,
    "ALTER TABLE wx_redpacket_claim ADD COLUMN claimer_district VARCHAR(32) DEFAULT NULL",
    "SELECT 'skip'");
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ── 3. wx_redpacket_recharge 扩展：FIFO 摊销 ──────────────────
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=@dbname AND TABLE_NAME='wx_redpacket_recharge' AND COLUMN_NAME='consumed_share');
SET @sql := IF(@col=0,
    "ALTER TABLE wx_redpacket_recharge ADD COLUMN consumed_share INT NOT NULL DEFAULT 0 COMMENT '已被领取消耗（FIFO 分摊，分）'",
    "SELECT 'skip'");
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=@dbname AND TABLE_NAME='wx_redpacket_recharge' AND COLUMN_NAME='refunded_share');
SET @sql := IF(@col=0,
    "ALTER TABLE wx_redpacket_recharge ADD COLUMN refunded_share INT NOT NULL DEFAULT 0 COMMENT '已退款（分）'",
    "SELECT 'skip'");
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ── 3.5. wx_points_ledger.reason 扩展枚举（Sprint 2 积分退回 / Sprint 3 尾款提现）
ALTER TABLE wx_points_ledger
    MODIFY COLUMN reason ENUM('claim','redeem','revoke','admin_adjust','redeem_refund','withdraw','withdraw_refund')
    NOT NULL COMMENT '积分变动原因';

-- ── 4. CREATE wx_redemption_order（Sprint 2 · 积分兑换）────────
CREATE TABLE IF NOT EXISTS `wx_redemption_order` (
  `id`              INT AUTO_INCREMENT PRIMARY KEY,
  `order_no`        VARCHAR(32)  NOT NULL COMMENT '兑换单号 RD+YmdHis+8hex',
  `user_openid`     VARCHAR(128) NOT NULL,
  `item_key`        VARCHAR(32)  NOT NULL COMMENT 'config key, e.g. jd_100',
  `item_name`       VARCHAR(64)  NOT NULL,
  `item_type`       VARCHAR(32)  NOT NULL COMMENT 'jd_card / mobile_recharge',
  `points_cost`     INT          NOT NULL COMMENT '扣减积分',
  `face_fen`        INT          NOT NULL COMMENT '面值（分）',
  `status`          ENUM('pending','delivered','rejected','refunded') NOT NULL DEFAULT 'pending',
  `deliver_payload` TEXT         DEFAULT NULL COMMENT '卡密/流水号（可 JSON 加密）',
  `reject_reason`   VARCHAR(255) DEFAULT NULL,
  `admin_operator`  VARCHAR(64)  DEFAULT NULL,
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `delivered_at`    DATETIME     DEFAULT NULL,
  UNIQUE KEY `uk_order_no` (`order_no`),
  KEY `idx_user_status` (`user_openid`, `status`),
  KEY `idx_status_created` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='积分兑换订单';

-- ── 5. CREATE wx_redpacket_withdraw（Sprint 3 · 尾款提现）─────
CREATE TABLE IF NOT EXISTS `wx_redpacket_withdraw` (
  `id`                 INT AUTO_INCREMENT PRIMARY KEY,
  `order_no`           VARCHAR(32)  NOT NULL COMMENT 'WD+YmdHis+8hex',
  `pool_id`            INT          NOT NULL,
  `pool_order_number`  VARCHAR(32)  NOT NULL,
  `recharge_id`        INT          NOT NULL,
  `user_openid`        VARCHAR(128) NOT NULL,
  `amount`             INT          NOT NULL COMMENT '申请金额（分）',
  `status`             ENUM('pending','processing','succeeded','rejected','failed') NOT NULL DEFAULT 'pending',
  `wechat_refund_no`   VARCHAR(64)  DEFAULT NULL COMMENT '商户退款单号',
  `wechat_refund_id`   VARCHAR(64)  DEFAULT NULL COMMENT '微信退款单号',
  `reject_reason`      VARCHAR(255) DEFAULT NULL,
  `fail_reason`        VARCHAR(255) DEFAULT NULL,
  `admin_operator`     VARCHAR(64)  DEFAULT NULL,
  `created_at`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `approved_at`        DATETIME     DEFAULT NULL,
  `succeeded_at`       DATETIME     DEFAULT NULL,
  UNIQUE KEY `uk_order_no` (`order_no`),
  KEY `idx_pool_status` (`pool_id`, `status`),
  KEY `idx_user_created` (`user_openid`, `created_at`),
  KEY `idx_recharge` (`recharge_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='红包尾款提现申请';
