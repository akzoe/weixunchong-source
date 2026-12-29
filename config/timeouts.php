<?php
/**
 * 超时 & 持续时间集中配置
 * 所有硬编码的秒数 / 天数 / 毫秒数在此统一管理
 */

return [
    // ── Session & Auth ──
    'session.frontend_lifetime'    => 7200,   // 前台 Session (2h) — config/app.php
    'session.dashboard_timeout'    => 3600,   // 后台 Session (1h) — dashboard/index.php
    'auth.oauth_state_ttl'         => 300,    // OAuth state 有效期 (5min)
    'auth.user_check_interval'     => 3600,   // 用户信息刷新间隔 (1h)
    'csrf.max_age'                 => 7200,   // CSRF token 有效期 (2h)

    // ── Payment & Checkout ──
    'payment.checkout_guard_ttl'   => 1800,   // 收银台协议有效期 (30min)
    'payment.checkout_restart_grace' => 300,  // 倒计时结束后仍可点「重新支付」(5min)
    'payment.status_check_ttl'     => 1800,   // 过期 checkout 的只读付款确认窗口 (30min)
    'payment.managed_claim_ttl'    => 1800,   // managed 付款后的会话认领入口 (30min)
    'payment.managed_claim_recovery_ttl' => 3600, // 已付款匿名 managed 的同会话认领恢复入口 (1h)
    'payment.legacy_failure_recovery_ttl' => 7200, // legacy 凭证失败人工核验入口（同 Session 最长 2h）
    'payment.order_resume_window'  => 1800,   // 未完成订单可恢复窗口 (30min)
    'payment.auto_close_timeout'   => 300,    // 订单自动关闭 (5min) — .env 可覆盖

    // ── Voucher Processing ──
    'voucher.retry_backoff'        => [60, 300, 900, 3600, 86400], // 补偿队列指数退避
    'voucher.home_prefill_ttl'     => 86400,  // 首页预填缓存 (24h)

    // ── cURL Timeouts ──
    'curl.default_timeout'         => 30,     // 通用请求超时 (支付/退款/查单)
    'curl.default_connect'         => 10,     // 通用连接超时
    'curl.auth_timeout'            => 10,     // OAuth token 请求超时
    'curl.auth_connect'            => 5,      // OAuth 连接超时
    'curl.wxpay_base_timeout'      => 15,     // 微信支付基础请求超时
    'curl.wxpay_base_connect'      => 10,     // 微信支付基础连接超时
    'curl.wechat_refund_timeout'   => 15,     // 微信退款接口请求超时
    'curl.wechat_refund_connect'   => 10,     // 微信退款接口连接超时
    'curl.preview_timeout'         => 10,     // 预览生成请求超时
    'curl.upload_connect'          => 5,      // COS 上传连接超时

    // ── 超时级联保护（#T.08.5 伺服稳定化原理）──
    'curl.total_timeout'           => 45,     // 总超时 = 最大单次超时 * 1.5
    'payment.checkout_total_timeout' => 60,   // 收银台总超时（含重试）
    'payment.refund_total_timeout' => 90,     // 退款总超时（含重试）

    // ── Rate Limiting ──
    'rate_limit.admin_login'       => 900,    // 后台登录尝试窗口 (15min)
    'rate_limit.voucher_refund'    => 60,     // 退款申请限流窗口 (1min)
    'rate_limit.aftersales_apply'  => 3600,   // 售后申请限流窗口 (1h)
    'rate_limit.upload_tracking'   => 3600,   // 上传频次追踪窗口 (1h)

    // ── COS / Upload ──
    'upload.token_ttl'            => 3600,    // H5 上传签名页令牌有效期 (1h)
    'cos.signature_backdate'       => 60,     // 签名时间回退容差 (1min)
    'cos.signature_duration'       => 900,    // 签名有效期 (15min)

    // ── Cleanup / TTL ──
    'cleanup.draft_ttl_days'       => 7,      // 草稿保留天数
    'cleanup.dashboard_stats_cache'=> 300,    // 后台统计缓存 (5min)
];
