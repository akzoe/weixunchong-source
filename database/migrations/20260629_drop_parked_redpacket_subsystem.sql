-- 退役“转发领红包/积分”停摆子系统（2026-06-29，已确认不上线）
-- 背景：20260417_redpacket_sprint1_tables.sql / 20260417_redpacket_sprint23.sql 建的
--       7 张红包/积分表从未接入路由与服务，零代码引用，且不在 Database::ALLOWED_TABLES。
--       经确认该功能不上线，按授权清退，避免 schema 长期膨胀与认知负担。
-- 动作：DROP TABLE IF EXISTS 7 表（无外键约束，删除顺序自由；按依赖语义先子后父）。
-- 幂等：IF EXISTS，重复执行无副作用；对已无该子系统的库为 no-op。
-- 不可逆：删除即丢数据。本迁移仅在确认子系统弃用后执行。
-- 注意：verify-db-schema.php 仍把这 7 表列于 $optionalLegacyTables，以容忍尚未执行本迁移的库。

DROP TABLE IF EXISTS `wx_redpacket_withdraw`;
DROP TABLE IF EXISTS `wx_redpacket_claim`;
DROP TABLE IF EXISTS `wx_redpacket_recharge`;
DROP TABLE IF EXISTS `wx_redemption_order`;
DROP TABLE IF EXISTS `wx_points_ledger`;
DROP TABLE IF EXISTS `wx_user_points`;
DROP TABLE IF EXISTS `wx_redpacket_pool`;
