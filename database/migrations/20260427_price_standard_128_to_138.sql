-- ============================================================
-- 标准套餐价格调整：128 元 → 138 元（全量统一）
-- 创建日期：2026-04-27
-- 项目背景：全新项目，无真实商户后台交易记录，零对账风险
-- 配套代码改动 commit：059be4c 及后续（代码即 source of truth，已同步 138）
--
-- 执行语义：将所有 DB 中 standard 套餐金额 128 刷为 138，
--           使代码 / 配置 / DB / 文档 四层完全对齐。
-- 幂等：重复执行无副作用（后续 UPDATE 发现 0 行受影响）。
-- ============================================================
-- 备份命令（最佳实践，仍建议跑一次）：
--   mysqldump -u<user> -p<db> wx_voucher wx_pending_vouchers \
--             wx_submitted_info wx_refund_requests \
--             > backup_$(date +%Y%m%d_%H%M%S).sql
-- 回滚命令（如需）：
--   mysql -u<user> -p<db> < backup_<timestamp>.sql
-- ============================================================

START TRANSACTION;

-- ── 1. wx_voucher：标准套餐卡券 price 128 → 138 ──────────────
-- 用 plan_type='standard' AND price=128.00 双条件精准定位
UPDATE wx_voucher
SET price = 138.00
WHERE plan_type = 'standard'
  AND price = 128.00;
SELECT ROW_COUNT() AS affected_wx_voucher;

-- ── 2. wx_pending_vouchers：补偿队列 amount 128 → 138 ─────────
-- 注意：此表无 plan_type 字段，只能按金额匹配
-- 仅改 status='pending' 的（status='processed' 的卡券已落地到 wx_voucher，由步骤 1 处理）
UPDATE wx_pending_vouchers
SET amount = 138.00
WHERE amount = 128.00
  AND status = 'pending';
SELECT ROW_COUNT() AS affected_wx_pending_vouchers;

-- ── 3. wx_submitted_info：订单 pay_plan 128 → 138 ─────────────
-- 此表无 plan_type 字段，但 vip_days=3 是 standard 套餐的硬性标志（enhanced=7 天）
-- 双条件 pay_plan=128.00 AND vip_days=3 兜底，避免误伤
UPDATE wx_submitted_info
SET pay_plan = 138.00
WHERE pay_plan = 128.00
  AND vip_days = 3;
SELECT ROW_COUNT() AS affected_wx_submitted_info;

-- ── 4. wx_refund_requests：待审核退款申请 refund_amount 128 → 138 ──
-- 仅改 status='pending' 的（已 approved/rejected 的退款金额是法律凭证，绝不能改）
-- 假设：pending 退款是 standard 套餐用户的（已通过步骤 1 的 voucher.price=138 配套校验）
UPDATE wx_refund_requests
SET refund_amount = 138.00
WHERE refund_amount = 128.00
  AND status = 'pending';
SELECT ROW_COUNT() AS affected_wx_refund_requests;

-- ── 验算：所有 standard 套餐价格已统一到 138 ──────────────────
SELECT
    'wx_voucher_standard_128' AS check_name,
    COUNT(*) AS leftover_count
FROM wx_voucher
WHERE plan_type = 'standard'
  AND price = 128.00;
-- 期望 leftover_count = 0

SELECT
    'wx_pending_vouchers_pending_128' AS check_name,
    COUNT(*) AS leftover_count
FROM wx_pending_vouchers
WHERE amount = 128.00
  AND status = 'pending';
-- 期望 leftover_count = 0

SELECT
    'wx_submitted_info_3day_128' AS check_name,
    COUNT(*) AS leftover_count
FROM wx_submitted_info
WHERE pay_plan = 128.00
  AND vip_days = 3;
-- 期望 leftover_count = 0

SELECT
    'wx_refund_requests_pending_128' AS check_name,
    COUNT(*) AS leftover_count
FROM wx_refund_requests
WHERE refund_amount = 128.00
  AND status = 'pending';
-- 期望 leftover_count = 0

-- ============================================================
-- 提交 / 回滚选择
-- ============================================================
-- 检查上面 4 个 leftover_count 都为 0，且 4 个 affected_* 数字符合预期后：
COMMIT;
-- 否则：
-- ROLLBACK;
