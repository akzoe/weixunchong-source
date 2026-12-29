<?php
/**
 * 卡券路由（领取 + 退款 + 待用凭证页）
 * Loaded by config/routes.php; expects $router.
 *
 * 拆分历史：2026-05-20 Phase 3 — VoucherController 拆为 3 个：
 *   VoucherUseController  (use)
 *   VoucherClaimController (claim)
 *   VoucherRefundController (request)
 * 卡券发布与核销提交入口已删除。
 */

$router->any('/voucher/refund', 'VoucherRefund@request');
$router->get('/voucher/claim', 'VoucherClaim@claim');
$router->post('/voucher/claim', 'VoucherClaim@claim');
$router->get('/voucher', 'VoucherUse@use');
// {code} 仅匹配 voucher_code 真实格式 XC + 8 位大写字母数字（与 SubmissionService 生成器一致）
// 防止 /voucher/use /voucher/anything 等保留词被吞当作 code 处理
$router->get('/voucher/{code:XC[A-Z0-9][A-Z0-9][A-Z0-9][A-Z0-9][A-Z0-9][A-Z0-9][A-Z0-9][A-Z0-9]}', 'VoucherUse@use');
