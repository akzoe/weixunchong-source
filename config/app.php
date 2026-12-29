<?php
/**
 * 应用配置
 * config/app.php
 */

return [
    // 应用名称
    'name' => '微寻宠',

    // 应用版本
    'version' => '2.0.0',

    // 调试模式（生产环境设为 false）
    'debug' => filter_var(getenv('APP_DEBUG'), FILTER_VALIDATE_BOOLEAN),

    // 时区
    'timezone' => 'Asia/Shanghai',

    // 默认控制器
    'default_controller' => 'Home',

    // 默认动作
    'default_action' => 'index',

    // 视图配置
    'view' => [
        'path' => __DIR__ . '/../views',
        'layout' => 'layouts/base',
        'extension' => '.php',
    ],

    // 静态资源配置
    'assets' => [
        'path' => '/app/assets',
        'version' => '2.0.0',
    ],

    // Session 配置
    'session' => [
        'name' => 'WEIXUNCHONG_SESSION',
        'lifetime' => 7200, // 2小时
    ],

    // 临时放开：允许 /user 在非微信 UA 下复用已有 OPENID session。
    // 清空数组即可恢复“仅微信环境读取微信身份”的旧行为。
    'temporary_non_wechat_session_paths' => [
        '/user',
    ],
];
