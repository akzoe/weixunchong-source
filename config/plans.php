<?php
/**
 * 套餐配置
 * config/plans.php
 *
 * 定义各套餐的价格、有效期、权益等
 */

// 防止直接 HTTP 访问
if (!defined('APP_ROOT') && php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

$standardFeatures = [
    ['icon' => 'link', 'name' => '专属网页', 'desc' => '生成 1 个展示寻宠启事的网页。公开后，您可以把链接发给亲友、邻居或同城群。'],
    ['icon' => 'image', 'name' => '手机海报', 'desc' => '竖版海报展示宠物照片、走失地区和联系电话。您可以发到朋友圈、微信群或抖音同城。'],
    ['icon' => 'file', 'name' => 'A4可打印海报', 'desc' => '打印 A4 寻宠海报，可张贴在小区出入口、电梯口、宠物医院或便利店。'],
    ['icon' => 'book', 'name' => '寻宠指南电子书', 'desc' => '根据走失地点，了解去哪里找、在哪里贴启事、向谁打听、怎样记录线索。'],
    ['icon' => 'robot', 'name' => 'AI润色', 'desc' => '如果订单详情中有 AI 润色后的寻宠启事，您可以点“复制文案”，再粘贴到聊天里发送。'],
    ['icon' => 'shield', 'name' => '隐私保护', 'desc' => '您可以选择是否公开寻宠信息。手动公开时，您还可以选择是否同时公开联系方式。'],
    ['icon' => 'bell', 'name' => '进度状态', 'desc' => '可在「我的」查看订单、素材与售后处理状态。'],
    ['icon' => 'star', 'name' => '优先处理', 'desc' => '加急处理您提交的资料，优先进入后续流程。通常在30分钟内完成前置审核，某些情况下可能耗时更长。'],
    ['icon' => 'search', 'name' => '百度收录提交', 'desc' => '我们向百度提交寻宠网页链接。百度根据内容质量和算法决定是否收录、如何排序和展示。'],
];

return [
    // 标准版
    'standard' => [
        'key' => 'standard',
        'name' => '标准工具包',
        'name_short' => '标准版',
        'price' => 138,
        'original_price' => null,
        'days' => 3,  // 服务有效期（天）
        'voucher_days' => 30,  // 卡券有效期（天）
        'recommended' => false,

        // 权益列表
        'features' => $standardFeatures,
    ],

    // 加强版
    'enhanced' => [
        'key' => 'enhanced',
        'name' => '高级工具包',
        'name_short' => '高级版',
        'price' => 198,
        'original_price' => null,
        'days' => 7,  // 服务有效期（天）
        'voucher_days' => 30,  // 卡券有效期（天）
        'recommended' => true,

        // 权益列表（包含标准版所有权益）
        'features' => array_merge($standardFeatures, [
            ['icon' => 'video', 'name' => '抖音收录提交', 'desc' => '我们向抖音（头条）提交寻宠网页链接。抖音根据内容质量和算法决定是否收录、如何排序和展示。'],
            ['icon' => 'ad', 'name' => '微信朋友圈广告体验', 'desc' => '赠送 1 次同城微信朋友圈广告体验，面向走失地点附近的人。投放满 48 小时或展示满 3,000 人次即结束，以先达到的条件为准。该功能仍在试验中。审核、展示、转化和人群定向均受第三方平台及实际传播情况影响。'],
            ['icon' => 'magic', 'name' => 'AI图片微调', 'desc' => '对照片亮度、清晰度和主体呈现做轻量优化，尽量提升辨认度；不会改变宠物真实外观，效果受原图质量影响。'],
        ]),
    ],
];
