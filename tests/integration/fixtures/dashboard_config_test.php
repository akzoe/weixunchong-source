<?php
// Only the isolated local HTTP test runtime can opt in using dedicated fixture values.
return [
    'snapshot_password_login' => [
        'enabled' => PHP_SAPI === 'cli-server' && getenv('ENV') === 'testing',
        'username' => getenv('SNAPSHOT_TEST_USERNAME'),
        'password_hash' => getenv('SNAPSHOT_TEST_PASSWORD_HASH'),
    ],
    // 本地 dev server 下 dashboard 根路径是 /dashboard（无 /app 前缀）
    'base_path' => '/dashboard',
    'auth' => [
        // bcrypt of "test_sec_pass"（二级密码，供 RefundController 等敏感操作使用）
        'secondary_password_hash' => '$2y$12$rTKfoI/XILaFJUDfDLOV0Oj57yzDJlXadp8Ao7IEVOATmkhci2Pi.',
    ],
];
