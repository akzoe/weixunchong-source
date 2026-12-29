<?php
// Only the isolated local HTTP test runtime can opt in using dedicated fixture values.
return [
    'snapshot_password_login' => [
        'enabled' => PHP_SAPI === 'cli-server' && getenv('ENV') === 'testing',
        'username' => getenv('SNAPSHOT_TEST_USERNAME'),
        'password_hash' => getenv('SNAPSHOT_TEST_PASSWORD_HASH'),
    ],
    'auth' => [
        'secondary_password_hash' => '$2y$12$rTKfoI/XILaFJUDfDLOV0Oj57yzDJlXadp8Ao7IEVOATmkhci2Pi.',
    ],
];
