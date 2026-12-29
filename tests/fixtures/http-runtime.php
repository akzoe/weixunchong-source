<?php
declare(strict_types=1);
// Test stack bootstrap only: isolated sessions and rate buckets, including CLI fixtures.
$runtimeRoot = dirname(__DIR__, 2);
require_once $runtimeRoot . '/core/EnvConfig.php';
$runtimeConfig = EnvConfig::all();
$runtimeDirectory = (string) getenv('WXC_VERIFY_RUNTIME_DIR');
$runtimeResolved = realpath($runtimeDirectory);
if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true)
    || ($runtimeConfig['ENV'] ?? '') !== 'testing'
    || !preg_match('/_test$/', (string) ($runtimeConfig['DB_NAME'] ?? ''))
    || $runtimeResolved === false || strpos($runtimeResolved, $runtimeRoot . '/tmp/') !== 0
    || !preg_match('/^\d{8}_\d{6}_verify-runtime_\d+_\d+_[A-Za-z0-9]+$/', basename($runtimeResolved))) {
    throw new RuntimeException('Refusing HTTP fixture bootstrap outside the isolated test stack');
}
foreach (['sessions', 'rate_limit'] as $runtimePart) {
    $runtimePath = $runtimeResolved . '/' . $runtimePart;
    if (!is_dir($runtimePath) && !mkdir($runtimePath, 0700, true)) {
        throw new RuntimeException('Test runtime storage is unavailable');
    }
}
ini_set('session.save_path', $runtimeResolved . '/sessions');
require_once $runtimeRoot . '/core/modules/RateLimit/RateLimiter.php';
$runtimeProperty = new ReflectionProperty(RateLimiter::class, 'storageDir');
$runtimeProperty->setAccessible(true);
$runtimeProperty->setValue(null, $runtimeResolved . '/rate_limit/');
require_once $runtimeRoot . '/core/modules/AdminTicket/DashboardTicket.php';
$runtimeProperty = new ReflectionProperty(DashboardTicket::class, 'storageDirectory');
$runtimeProperty->setAccessible(true);
$runtimeProperty->setValue(null, $runtimeResolved . '/rate_limit/dashboard_ticket');
unset($runtimeConfig, $runtimeProperty, $runtimePath, $runtimePart, $runtimeDirectory, $runtimeResolved, $runtimeRoot);
