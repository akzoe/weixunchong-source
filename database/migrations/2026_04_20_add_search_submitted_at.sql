-- 2026-04-20 添加搜索引擎提交时间戳列
-- 用于 tasks/submit_search.php 跟踪哪些订单已提交给百度/头条，避免重复提交

ALTER TABLE wx_submitted_info
    ADD COLUMN search_submitted_at INT UNSIGNED NOT NULL DEFAULT 0
    COMMENT '搜索引擎提交时间戳（0 表示未提交）'
    AFTER pay_time_stamp;

-- 索引用于 submit_search.php 的扫描查询
ALTER TABLE wx_submitted_info
    ADD INDEX idx_pay_time_search (pay_time_stamp, search_submitted_at);
