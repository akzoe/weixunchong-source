<?php
/**
 * 积分兑换商品配置
 * Phase 11 Sprint 2
 *
 * 单位：points_cost 积分；face_fen 面值（分）
 * 1 积分 ≈ 1 分人民币（红包充值 1:1 转化）
 * 起兑门槛：MIN_POINTS_REDEEM = 1000（即 10 元起）
 */
if (!defined('APP_ROOT') && php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

return [
    'jd_10' => [
        'key'         => 'jd_10',
        'name'        => '京东 E 卡 10 元',
        'type'        => 'jd_card',
        'points_cost' => 1000,
        'face_fen'    => 1000,
        'stock'       => -1, // -1 表示不限库存
        'enabled'     => true,
        'desc'        => '兑换后 1-3 个工作日发放卡密',
    ],
    'jd_20' => [
        'key'         => 'jd_20',
        'name'        => '京东 E 卡 20 元',
        'type'        => 'jd_card',
        'points_cost' => 2000,
        'face_fen'    => 2000,
        'stock'       => -1,
        'enabled'     => true,
        'desc'        => '兑换后 1-3 个工作日发放卡密',
    ],
    'jd_50' => [
        'key'         => 'jd_50',
        'name'        => '京东 E 卡 50 元',
        'type'        => 'jd_card',
        'points_cost' => 5000,
        'face_fen'    => 5000,
        'stock'       => -1,
        'enabled'     => true,
        'desc'        => '兑换后 1-3 个工作日发放卡密',
    ],
    'jd_100' => [
        'key'         => 'jd_100',
        'name'        => '京东 E 卡 100 元',
        'type'        => 'jd_card',
        'points_cost' => 10000,
        'face_fen'    => 10000,
        'stock'       => -1,
        'enabled'     => true,
        'desc'        => '兑换后 1-3 个工作日发放卡密',
    ],
];
