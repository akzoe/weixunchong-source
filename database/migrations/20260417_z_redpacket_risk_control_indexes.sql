-- ─────────────────────────────────────────────────────────────────
-- 红包领取风控索引（2026-04-17）
--
-- 目的：加速同 unionid / 同 device_id 的重复领取软校验 SELECT
-- 非 UNIQUE（因 unionid/device_id 可为 NULL，多个 NULL 合法）
-- 幂等：IF NOT EXISTS 等价判定（MySQL 5.7+ 不支持 CREATE INDEX IF NOT EXISTS，使用存在性检查）
-- ─────────────────────────────────────────────────────────────────

SET @dbname = DATABASE();

-- idx_pool_unionid
SET @has_idx = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA=@dbname AND TABLE_NAME='wx_redpacket_claim' AND INDEX_NAME='idx_pool_unionid');
SET @sql := IF(@has_idx=0,
  'CREATE INDEX idx_pool_unionid ON wx_redpacket_claim (pool_id, unionid)',
  'SELECT "idx_pool_unionid 已存在，跳过"');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- idx_pool_device
SET @has_idx = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA=@dbname AND TABLE_NAME='wx_redpacket_claim' AND INDEX_NAME='idx_pool_device');
SET @sql := IF(@has_idx=0,
  'CREATE INDEX idx_pool_device ON wx_redpacket_claim (pool_id, device_id)',
  'SELECT "idx_pool_device 已存在，跳过"');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
