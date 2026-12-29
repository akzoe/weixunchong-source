<?php
/**
 * 售后配置
 *
 * issue_types：前端展示 + 用户勾选的问题类型（最多 max_issue_selection 项）
 * request_types：售后诉求枚举（Controller 用作 $valid_requests 白名单）
 */

return [
    'issue_types' => [
        '信息填写错误',
        '素材生成过慢',
        '效果不符合预期',
        '重复下单',
        '其他问题',
    ],
    'request_types' => [
        '全额退款',
        '部分退款',
        '尽快与我联系',
    ],
    'max_issue_selection' => 10,
];
