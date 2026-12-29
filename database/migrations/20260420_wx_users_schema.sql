-- 20260420_wx_users_schema.sql
-- 补写 wx_users 表的规范化 schema（历史遗留：生产库早已存在，但未纳入迁移目录）
-- 对生产库：CREATE TABLE IF NOT EXISTS 为 no-op，不会破坏现有数据
-- 对测试库：让集成测试（AccountControllerTest 等）能正常运行

CREATE TABLE IF NOT EXISTS `wx_users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `openid` VARCHAR(64) NOT NULL COMMENT '微信 openid',
  `username` VARCHAR(64) DEFAULT NULL COMMENT '昵称',
  `avatar_url` VARCHAR(255) DEFAULT NULL COMMENT '头像 URL',
  `registration_time` DATETIME DEFAULT CURRENT_TIMESTAMP COMMENT '注册时间',
  `last_visit_time` DATETIME DEFAULT CURRENT_TIMESTAMP COMMENT '最近访问时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_openid` (`openid`),
  KEY `idx_last_visit` (`last_visit_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='微信用户基础档案';
