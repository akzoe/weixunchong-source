-- 存量数据修复：audit:invariants 报 voucher_used_missing_use_time，
-- 早期核销路径曾把 status 置 'used' 却未写 use_time（现所有置 used 路径
-- 均已带 use_time：AdminVoucherVerification / SubmissionService）。
-- 回填值取 updated_at —— 该行最后一次状态变更时间，是最接近真实核销时刻的
-- 可用代理。MySQL 对 SET use_time = updated_at 读取的是更新前的旧值，
-- ON UPDATE CURRENT_TIMESTAMP 随后会把 updated_at 刷成本次执行时间。

UPDATE wx_voucher
SET use_time = updated_at
WHERE status = 'used'
  AND use_time IS NULL;
