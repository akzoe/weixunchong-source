-- ============================================================
-- 微寻宠草稿表 (wx_drafts)
-- 创建日期: 2026-01-28
-- 说明: 存储用户编辑但未支付的寻宠信息（Input -> Pay 模式支撑）
-- ============================================================

CREATE TABLE IF NOT EXISTS `wx_drafts` (
    `id` INT PRIMARY KEY AUTO_INCREMENT COMMENT '主键ID',
    `user_openid` VARCHAR(64) NOT NULL COMMENT '用户OpenID',
    `pet_type` VARCHAR(32) DEFAULT 'cat' COMMENT '宠物类型(cat/dog/other)',
    `template_id` VARCHAR(64) DEFAULT 'default' COMMENT '选择的模板ID',
    `data` JSON NOT NULL COMMENT '寻宠信息JSON数据(名字/特征/照片/联系方式等)',
    `preview_image` VARCHAR(255) DEFAULT NULL COMMENT '生成的预览图路径(带水印)',
    `status` ENUM('active', 'converted', 'archived', 'deleted') DEFAULT 'active' COMMENT '状态：active编辑中/converted已转化(已支付)/archived已归档/deleted已删除(账户注销后)',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='寻宠海报草稿表';

-- 索引
CREATE INDEX idx_user_status ON wx_drafts(user_openid, status);
CREATE INDEX idx_created_at ON wx_drafts(created_at);

-- ============================================================
-- 变更记录：
-- 1.0.0 初始化表结构
-- ============================================================
