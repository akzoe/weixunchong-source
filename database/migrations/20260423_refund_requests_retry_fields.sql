-- 2026-04-23: 为 wx_refund_requests 增加异步退款执行的重试字段
-- 对应 Next.js 实现:
--   · src/lib/admin/refund-executor.ts       发起退款 API 调用
--   · src/app/api/cron/process-refunds/...   补偿 worker(指数退避 2/4/8/16/32 分钟)
--   · src/lib/admin/actions.ts               审批 approve 后同步调一次 executor,失败入队
--
-- 状态机:
--   pending   -(admin approve + 二级密码)->  approved  (refund_no 已生成)
--   approved  -(executor 成功发起)        ->  refunding (等微信/支付宝退款回调)
--   approved  -(executor 失败,未超限)     ->  approved  (retry_count++, next_retry_at)
--   approved  -(retry_count >= 5)         ->  failed    (人工介入)
--   refunding -(callback success)         ->  completed
--   refunding -(callback fail)            ->  failed
--
-- 向前兼容:
--   · 所有新字段都是可空或带默认值,存量行不会受影响
--   · ENUM 不变动,`approved` 已在原 schema 中
--   · refund-callback.ts 的行为保持不变

ALTER TABLE `wx_refund_requests`
  ADD COLUMN `retry_count` INT UNSIGNED NOT NULL DEFAULT 0
    COMMENT '退款 API 发起失败的重试次数,达 5 后置 failed' AFTER `refund_time`,
  ADD COLUMN `next_retry_at` DATETIME NULL
    COMMENT '下次重试时间,null 表示立即可拉取' AFTER `retry_count`,
  ADD COLUMN `last_error` VARCHAR(500) NULL
    COMMENT '上次 executor 失败原因(截断 500 字符)' AFTER `next_retry_at`;

-- cron worker 扫描用索引:WHERE status='approved' AND retry_count<5 AND (next_retry_at IS NULL OR next_retry_at<=NOW())
CREATE INDEX `idx_retry_scan` ON `wx_refund_requests` (`status`, `retry_count`, `next_retry_at`);
