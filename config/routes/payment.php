<?php
/**
 * 支付收银台 + 支付回调
 * Loaded by config/routes.php; expects $router.
 *
 * 注意：/notify/* 路径写死在微信/支付宝后台，不可改。
 */

// 支付回调
$router->post('/notify/wechat', 'PaymentNotify@notifyWechat');
$router->post('/notify/alipay', 'PaymentNotify@notifyAlipay');
$router->post('/notify/wechat/refund', 'PaymentNotify@notifyWechatRefund');
$router->post('/notify/alipay/refund', 'PaymentNotify@notifyAlipayRefund');

// 收银台
$router->any('/payment/checkout', 'PaymentCheckout@checkout');
$router->post('/payment/checkout/restart', 'PaymentCheckout@restart');
$router->post('/payment/checkout/abort-attempt', 'PaymentCheckout@abortAttempt');
$router->get('/payment/check-status', 'Payment@checkStatus');
