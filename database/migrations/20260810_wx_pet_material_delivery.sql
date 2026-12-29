-- 付款后寻宠素材交付：只为新订单建立独立真实作业状态，不回填历史订单。
-- 回滚策略：迁移为纯新增；旧版本保留这些表但不读写，避免删除已付款交付记录。

CREATE TABLE IF NOT EXISTS `wx_pet_deliveries` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `payment_intent_id` INT UNSIGNED NOT NULL COMMENT '对应 wx_payment_intents，不以手机号认领',
    `out_trade_no` VARCHAR(64) NOT NULL COMMENT '支付商户订单号',
    `owner_openid` VARCHAR(64) DEFAULT NULL COMMENT 'checkout 时已证明的归属；可空，手机号不是归属证明',
    `contact_phone` VARCHAR(20) NOT NULL COMMENT '交付联系信息，不作为访问凭据',
    `plan_type` VARCHAR(32) NOT NULL,
    `auto_public_authorized` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '独立公开授权，付款后不可撤回',
    `status` ENUM('awaiting_payment','generating','ready_private','generation_failed','public','contact_hidden','expired') NOT NULL DEFAULT 'awaiting_payment',
    `current_version` INT UNSIGNED NOT NULL DEFAULT 1,
    `public_version` INT UNSIGNED DEFAULT NULL,
    `public_at` DATETIME DEFAULT NULL,
    `contact_hidden_at` DATETIME DEFAULT NULL,
    `expires_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_payment_intent_id` (`payment_intent_id`),
    UNIQUE KEY `uk_out_trade_no` (`out_trade_no`),
    KEY `idx_owner_openid` (`owner_openid`),
    KEY `idx_status_expires_at` (`status`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='寻宠素材交付订单；真实作业回执是状态真相';

CREATE TABLE IF NOT EXISTS `wx_pet_delivery_versions` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `delivery_id` INT UNSIGNED NOT NULL,
    `version_number` INT UNSIGNED NOT NULL,
    `snapshot_json` MEDIUMTEXT NOT NULL COMMENT '付款或获准修改时的不可变已校验资料快照',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_delivery_version` (`delivery_id`, `version_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='寻宠素材交付资料版本；不从可变草稿或历史订单回填';

CREATE TABLE IF NOT EXISTS `wx_pet_delivery_jobs` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `delivery_id` INT UNSIGNED NOT NULL,
    `version_number` INT UNSIGNED NOT NULL,
    `material` ENUM('page','phone','a4') NOT NULL,
    `status` ENUM('queued','running','succeeded','failed') NOT NULL DEFAULT 'queued',
    `idempotency_key` CHAR(64) NOT NULL,
    `attempt_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `started_at` DATETIME DEFAULT NULL,
    `completed_at` DATETIME DEFAULT NULL,
    `artifact_ref` VARCHAR(500) DEFAULT NULL COMMENT '成功素材或渲染快照引用',
    `receipt_json` MEDIUMTEXT DEFAULT NULL COMMENT '真实执行成功或失败回执',
    `safe_error` VARCHAR(500) DEFAULT NULL COMMENT '仅可安全展示的失败说明',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_delivery_version_material` (`delivery_id`, `version_number`, `material`),
    UNIQUE KEY `uk_idempotency_key` (`idempotency_key`),
    KEY `idx_status_created` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='三份寻宠素材的真实生成作业与回执';

CREATE TABLE IF NOT EXISTS `wx_pet_delivery_binding_candidates` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `delivery_id` INT UNSIGNED NOT NULL,
    `token_hash` CHAR(64) NOT NULL COMMENT '订单专属短时凭据哈希',
    `session_hash` CHAR(64) NOT NULL COMMENT '当前会话绑定哈希',
    `expires_at` DATETIME NOT NULL,
    `consumed_at` DATETIME DEFAULT NULL,
    `consumed_openid` VARCHAR(64) DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_token_hash` (`token_hash`),
    KEY `idx_delivery_active` (`delivery_id`, `consumed_at`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='匿名付款订单的短时会话绑定候选；手机号不是唯一凭据';

CREATE TABLE IF NOT EXISTS `wx_pet_delivery_escalations` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `delivery_id` INT UNSIGNED NOT NULL,
    `version_number` INT UNSIGNED NOT NULL,
    `status` ENUM('pending','processing','resolved') NOT NULL DEFAULT 'pending',
    `requested_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `requested_by_openid` VARCHAR(64) DEFAULT NULL,
    `admin_note` VARCHAR(500) DEFAULT NULL,
    `user_message` VARCHAR(500) DEFAULT NULL COMMENT '管理员调整的对用户回报字段',
    `resolved_at` DATETIME DEFAULT NULL,
    UNIQUE KEY `uk_delivery_version` (`delivery_id`, `version_number`),
    KEY `idx_status_requested` (`status`, `requested_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
COMMENT='素材失败后的可审计催促加急处理单';
