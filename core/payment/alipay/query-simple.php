<?php
/**
 * @deprecated 2026-05-27
 *
 * Historical direct Alipay query script. Payment queries must go through routed,
 * authenticated controller/service flows with audit and signature verification.
 */

http_response_code(410);
header('Content-Type: application/json; charset=UTF-8');
echo json_encode([
    'success' => false,
    'code' => 410,
    'message' => '该支付查询入口已下线，请在订单页面查看支付状态。',
], JSON_UNESCAPED_UNICODE);
exit;
