<?php
/**
 * 短信模板配置 — 调用方仅能使用此处声明的模板
 *
 * 模板必须先在腾讯云控制台审核通过，并把审核通过的 template_id 填入此处。
 * 杜绝运行时拼装文案绕过监管。
 *
 * 命名约定：业务名_用途，如 'order_completed_notice'
 *
 * 变量顺序必须与腾讯云模板 {1}, {2}, {3} 一一对应
 */

return [
    // 微寻宠服务通知，腾讯云已审核。仅允许已核验业务事件通过队列发送，均无模板变量。
    'delivery_submitted' => ['id' => '2800092', 'desc' => '寻宠资料已收到', 'vars' => [], 'service_notice' => true],
    'delivery_new_clue' => ['id' => '2800093', 'desc' => '收到新线索', 'vars' => [], 'service_notice' => true],
    'refund_received' => ['id' => '2800094', 'desc' => '已收到退款申请，款项尚未退回', 'vars' => [], 'service_notice' => true],
    'aftersales_result' => ['id' => '2800096', 'desc' => '售后已有处理结果', 'vars' => [], 'service_notice' => true],
    'delivery_closed' => ['id' => '2800097', 'desc' => '寻宠信息已停止公开展示', 'vars' => [], 'service_notice' => true],
    'refund_succeeded' => ['id' => '2799934', 'desc' => '退款已处理成功，请在原支付渠道查看', 'vars' => [], 'service_notice' => true],

    // 示例：订单完成通知（待腾讯云审核）
    // 模板内容（待审核）：【微寻宠】您的订单 {1} 已完成素材生成，请前往订单详情查看。
    'order_completed_notice' => [
        'id'   => '',  // ← 审核通过后填入 template_id（如 1234567）
        'desc' => '订单完成通知',
        'vars' => ['order_number_short'],
    ],

    // 示例：客服回复通知（待腾讯云审核）
    // 模板内容（待审核）：【微寻宠】您有新的客服回复，请前往订单 {1} 查看。
    'after_sales_reply' => [
        'id'   => '',
        'desc' => '售后回复通知',
        'vars' => ['order_number_short'],
    ],

    // 示例：退款到账通知（待腾讯云审核）
    // 模板内容（待审核）：【微寻宠】您的退款 {1} 元已到账，请注意查收微信账单。
    'refund_completed' => [
        'id'   => '',
        'desc' => '退款到账通知',
        'vars' => ['amount'],
    ],

    // PR-5: H5 匿名付款成功后 Day 0 通知（仅向 user_openid IS NULL 的卡券发送）
    // 模板内容（待审核）：【微寻宠】您的订单 {1} 支付成功，关注公众号"微寻宠"领取找宠素材服务。
    'payment_success_notice' => [
        'id'   => '',  // ← 审核通过后填入腾讯云 template_id
        'desc' => '付款成功通知（H5 匿名用户）',
        'vars' => ['order_number_short'],
    ],

    // 认领验证码只证明当前微信身份对单个交付案的短时申请；不得含订单、付款或宠物资料。
    'delivery_claim_otp' => [
        'id'   => '',
        'desc' => '寻宠素材认领验证码',
        'vars' => ['otp', 'ttl_minutes'],
    ],

    // 公开链接将在 24 小时后关闭；只对当前 owner 的受控 delivery 发送。
    'delivery_public_expiry_reminder' => [
        'id'   => '',
        'desc' => '寻宠公开链接到期提醒',
        'vars' => ['hours_remaining'],
    ],

    // ⚠️ 边界规则：本项目不做"凭手机号 + 验证码完成身份认证"。
    //    用户身份始终由微信 OAuth 提供；2026 起匿名 H5 支付改用 claim_token 二维码
    //    引导用户在微信内扫码完成 OpenID 绑定，旧 phone_bind_verification 模板已下线。
];
