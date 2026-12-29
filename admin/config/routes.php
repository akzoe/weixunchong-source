<?php
/**
 * Admin 路由表（MVP 收敛 · 2026-05-11）
 *
 * MVP 范围：
 *   · 保留：订单查询/直接退款/手动核销、退款单审、系统页（统计+手工兜底退款+日志）
 *   · 删除：批量审核（refund_batch）、DB 索引优化按钮（optimizeDatabase）
 *   · 删除（上游下线）：補发 day0 SMS（resend_day0_sms）—— day0 SMS 整体下线，改走 claim_token 二维码
 *
 * URL 契约：?page=X[&action=Y] 或 ?controller=system&action=Z
 *   · ajax 路由匹配后直接 exit；layout 路由带 header/sidebar/footer
 *   · 所有写入路径 require_post=true，由 DashboardController::validateSecurePost
 *     统一覆盖 POST + CSRF + recheckAdminRoleLive + 二级密码
 *   · controller_type: 'request' / 'config' / 'none'
 */

require_once __DIR__ . '/../../core/modules/AdminPage/AdminPageDefinition.php';

return AdminPageDefinition::routerConfig();
