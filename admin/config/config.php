<?php

require_once __DIR__ . '/../../core/EnvConfig.php';

// Dashboard 凭证与运行时配置统一复用根配置加载器：
// - 默认只接受项目树外的受管配置
// - 支持 APP_CONFIG_PATH / APP_CONFIG_DIR / 环境变量注入
$config = EnvConfig::all();

return [
    'auth' => [
        // Primary login uses DashboardConfig only.
        // 退款等敏感操作的 sudo 式二次确认（AdminOpService::verifySecondaryPassword）
        'secondary_password_hash' => (string) ($config['DASHBOARD_ADMIN_SECONDARY_PASSWORD_HASH'] ?? ''),
    ],
    'base_path' => '/app/admin',
];
