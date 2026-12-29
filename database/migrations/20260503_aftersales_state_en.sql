-- ═══════════════════════════════════════════════════════════════════
-- P3 W2-4 · aftersales_state 中文 "未申请" → 英文 "NOT_APPLIED"
-- ═══════════════════════════════════════════════════════════════════
--
-- 背景：
--   历史设计让 `wx_submitted_info.aftersales_state` 存中文 "未申请"，
--   其他状态存英文 'APPLIED'/'IN_PROCESS'/'COMPLETED'。混用导致：
--     1. i18n 困难（改界面必改 DB）
--     2. grep 代码需要匹配中英双份
--     3. 与 P3 W2-1 AftersalesState 常量类语义不一致
--
-- 策略：
--   幂等 UPDATE，仅改 "未申请" → "NOT_APPLIED"；其他三值不动
--   配套 AftersalesState::LEGACY_NOT_APPLIED_CN 常量保留双向兼容期
--
-- 回滚：
--   UPDATE wx_submitted_info SET aftersales_state = '未申请'
--    WHERE aftersales_state = 'NOT_APPLIED';
--
-- 部署前置检查：
--   1. 确认 controllers/AfterSalesController::apply SQL 乐观锁已兼容两值
--      （W2-2 已完成，line 113-116）
--   2. 确认 OrderController::list todo 分支 SQL 已兼容两值（W2-2 已完成）
--   3. PHPUnit 全绿
--   4. E2E buy-traditional.js 全绿（含 step 4 pending_use）
--
-- 部署后验证：
--   SELECT COUNT(*) FROM wx_submitted_info WHERE aftersales_state = '未申请';
--     → 应为 0
--   SELECT DISTINCT aftersales_state FROM wx_submitted_info;
--     → 应只含 NULL / 'NOT_APPLIED' / 'APPLIED' / 'IN_PROCESS' / 'COMPLETED'
--
-- 部署时机：
--   建议与一次正常发布同窗口。UPDATE 单语句，wx_submitted_info 是核心单表，
--   如百万级行数需评估锁表时长（InnoDB row lock，通常 < 1s）。
-- ═══════════════════════════════════════════════════════════════════

UPDATE wx_submitted_info
   SET aftersales_state = 'NOT_APPLIED'
 WHERE aftersales_state = '未申请';
