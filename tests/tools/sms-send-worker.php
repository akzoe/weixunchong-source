<?php
declare(strict_types=1);

/**
 * SmsService 子进程 worker（测试专用）。
 *
 * 入参：$argv[1] = JSON 配置文件路径：
 *   {
 *     "phone": "13800138000",
 *     "template": "delivery_claim_otp",
 *     "vars": ["123456", "10"],
 *     "options": {"skip_user_check": true},
 *     "env": {"SMS_PROVIDER": "tencent", ...},
 *     "config_dir": "/tmp/xxx"   // 可选：ConfigLoader::init 指向的自定义配置目录
 *   }
 *
 * 输出：stdout 最后一行 JSON = SmsService::send 的返回数组。
 *
 * 网络：调用方通过进程环境 https_proxy 指向 127.0.0.1 上的
 * tests/fixtures/https-connect-proxy.php MITM 代理，并以
 * `-d openssl.cafile=<测试 CA>` 完成证书信任；绝不触达真实外网。
 */

require_once dirname(__DIR__) . '/bootstrap.php';
require_once APP_ROOT . '/core/modules/SmsDelivery/Internal/SmsService.php';

$configPath = isset($argv[1]) ? (string) $argv[1] : '';
$config = $configPath !== '' ? json_decode((string) file_get_contents($configPath), true) : null;
if (!is_array($config)) {
    fwrite(STDERR, "invalid worker config\n");
    exit(2);
}

$env = is_array($config['env'] ?? null) ? $config['env'] : [];
// 不合并宿主机 .env.php：worker 只消费测试显式传入的 fake 配置，杜绝误用真实凭证。
EnvConfig::setForTesting($env);

if (is_string($config['config_dir'] ?? null) && $config['config_dir'] !== '') {
    ConfigLoader::init((string) $config['config_dir']);
    ConfigLoader::clear('sms_templates');
}

$result = SmsService::send(
    (string) ($config['phone'] ?? ''),
    (string) ($config['template'] ?? ''),
    is_array($config['vars'] ?? null) ? $config['vars'] : [],
    is_array($config['options'] ?? null) ? $config['options'] : []
);

echo json_encode($result, JSON_UNESCAPED_UNICODE), "\n";
