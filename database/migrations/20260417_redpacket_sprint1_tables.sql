-- ============================================================
-- Phase 11 · Sprint 1 · 转发领红包 · 5 表建表
-- 创建日期: 2026-04-17
-- 特性:
--   · 幂等（CREATE IF NOT EXISTS + ALTER IF NOT EXISTS 模式）
--   · 支付流水 out_trade_no UNIQUE 保障回调幂等
--   · 领取 (pool_id, claimer_openid) UNIQUE 保障每池每人仅一次
--   · ledger 作为真理来源, user_points 作缓存可周期性对账
-- ============================================================

-- ── 表 1: wx_redpacket_pool（红包池 · 一单一池） ─────────────
CREATE TABLE IF NOT EXISTS `wx_redpacket_pool` (
  `id`                INT AUTO_INCREMENT PRIMARY KEY,
  `order_number`      VARCHAR(32)  NOT NULL COMMENT '关联 wx_submitted_info.order_number',
  `user_openid`       VARCHAR(128) NOT NULL COMMENT '发红包者 openid（防自领基准）',
  `user_phone`        VARCHAR(20)  DEFAULT NULL,
  `pool_total`        INT          NOT NULL DEFAULT 0 COMMENT '累计充值金额（分），上限 20000',
  `pool_consumed`     INT          NOT NULL DEFAULT 0 COMMENT '已发放累计（分）',
  `pool_refunded`     INT          NOT NULL DEFAULT 0 COMMENT '已提现尾款累计（分）',
  `single_amount_min` INT          NOT NULL DEFAULT 100 COMMENT '单个红包下限（分）',
  `single_amount_max` INT          NOT NULL DEFAULT 888 COMMENT '单个红包上限（分）',
  `pickup_radius_m`   INT          NOT NULL DEFAULT 5000 COMMENT 'LBS 半径（米）',
  `origin_lat`        DECIMAL(10,7) DEFAULT NULL COMMENT '走失地点纬度（圆心）',
  `origin_lng`        DECIMAL(10,7) DEFAULT NULL COMMENT '走失地点经度',
  `status`            ENUM('active','frozen','depleted','closed') NOT NULL DEFAULT 'active'
                      COMMENT 'active 可领；frozen 暂停；depleted 已发完；closed 已结算',
  `created_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uk_order_number` (`order_number`),
  KEY `idx_user_openid` (`user_openid`),
  KEY `idx_status_created` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='红包池 · 转发领红包';

-- ── 表 2: wx_redpacket_recharge（充值流水 · 每笔独立 14 天锁定） ──
CREATE TABLE IF NOT EXISTS `wx_redpacket_recharge` (
  `id`              INT AUTO_INCREMENT PRIMARY KEY,
  `pool_id`         INT          DEFAULT NULL COMMENT '回调成功后回填，便于懒创建池',
  `order_number`    VARCHAR(32)  NOT NULL,
  `user_openid`     VARCHAR(128) NOT NULL,
  `amount`          INT          NOT NULL COMMENT '本次充值金额（分）',
  `pay_channel`     ENUM('wechat','alipay') NOT NULL,
  `out_trade_no`    VARCHAR(64)  NOT NULL COMMENT 'RP 前缀区分于卡券 out_trade_no',
  `transaction_id`  VARCHAR(64)  DEFAULT NULL COMMENT '第三方交易号（回调后填充）',
  `status`          ENUM('pending','paid','failed','refunding','refunded') NOT NULL DEFAULT 'pending',
  `lock_expire_at`  DATETIME     DEFAULT NULL COMMENT '支付成功 + 14 天，到期可提现尾款',
  `refunded_at`     DATETIME     DEFAULT NULL,
  `paid_at`         DATETIME     DEFAULT NULL,
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uk_out_trade_no` (`out_trade_no`),
  KEY `idx_order_number` (`order_number`),
  KEY `idx_user_openid` (`user_openid`),
  KEY `idx_status_lock` (`status`, `lock_expire_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='红包池充值流水';

-- ── 表 3: wx_redpacket_claim（领取记录） ──────────────────────
CREATE TABLE IF NOT EXISTS `wx_redpacket_claim` (
  `id`               BIGINT AUTO_INCREMENT PRIMARY KEY,
  `pool_id`          INT          NOT NULL,
  `order_number`     VARCHAR(32)  NOT NULL,
  `claimer_openid`   VARCHAR(128) NOT NULL,
  `claimer_phone`    VARCHAR(20)  DEFAULT NULL,
  `claimer_ip`       VARCHAR(64)  DEFAULT NULL,
  `claimer_lat`      DECIMAL(10,7) DEFAULT NULL,
  `claimer_lng`      DECIMAL(10,7) DEFAULT NULL,
  `distance_m`       INT          DEFAULT NULL COMMENT '与池原点距离（米）',
  `amount`           INT          NOT NULL COMMENT '领取金额（分）',
  `points_credited`  INT          NOT NULL COMMENT '入账积分（等于 amount 分）',
  `device_id`        VARCHAR(64)  DEFAULT NULL COMMENT '前端 localStorage 持久化设备标识',
  `unionid`          VARCHAR(128) DEFAULT NULL COMMENT '微信 unionid（跨应用去重，可选）',
  `ua_hash`          VARCHAR(64)  DEFAULT NULL,
  `status`           ENUM('claimed','rejected','revoked') NOT NULL DEFAULT 'claimed',
  `reject_reason`    VARCHAR(64)  DEFAULT NULL,
  `created_at`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uk_pool_claimer` (`pool_id`, `claimer_openid`),
  KEY `idx_order_number` (`order_number`),
  KEY `idx_claimer_openid` (`claimer_openid`),
  KEY `idx_device` (`device_id`),
  KEY `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='红包领取记录';

-- ── 表 4: wx_user_points（积分钱包 · ledger 的缓存） ──────────
CREATE TABLE IF NOT EXISTS `wx_user_points` (
  `id`              INT AUTO_INCREMENT PRIMARY KEY,
  `user_openid`     VARCHAR(128) NOT NULL,
  `balance`         INT          NOT NULL DEFAULT 0 COMMENT '可用积分（1元=100积分）',
  `frozen`          INT          NOT NULL DEFAULT 0 COMMENT '兑换待审期间冻结',
  `total_earned`    INT          NOT NULL DEFAULT 0,
  `total_redeemed`  INT          NOT NULL DEFAULT 0,
  `last_earn_at`    DATETIME     DEFAULT NULL,
  `last_redeem_at`  DATETIME     DEFAULT NULL,
  `updated_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uk_openid` (`user_openid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='积分钱包（缓存，真理来源为 wx_points_ledger）';

-- ── 表 5: wx_points_ledger（积分流水 · 复式账本 / 审计真源） ──
CREATE TABLE IF NOT EXISTS `wx_points_ledger` (
  `id`             BIGINT AUTO_INCREMENT PRIMARY KEY,
  `user_openid`    VARCHAR(128) NOT NULL,
  `delta`          INT          NOT NULL COMMENT '+入账 / -支出',
  `balance_after`  INT          NOT NULL COMMENT '变动后余额（对账用）',
  `reason`         ENUM('claim','redeem','revoke','admin_adjust') NOT NULL,
  `ref_table`      VARCHAR(32)  DEFAULT NULL,
  `ref_id`         BIGINT       DEFAULT NULL,
  `note`           VARCHAR(200) DEFAULT NULL,
  `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_openid_created` (`user_openid`, `created_at`),
  KEY `idx_reason` (`reason`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='积分流水 · 审计真源';
