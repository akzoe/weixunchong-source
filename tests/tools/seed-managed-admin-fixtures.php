<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}
putenv('APP_CONFIG_PATH=' . (string)(getenv('APP_CONFIG_PATH') ?: $root . '/.env.php.test'));
require_once $root . '/vendor/autoload.php';
require_once $root . '/core/EnvConfig.php';
require_once $root . '/core/Database.php';

$config = EnvConfig::all();
if (($config['ENV'] ?? '') !== 'testing'
    || !preg_match('/_test$/', (string)($config['DB_NAME'] ?? ''))
    || !in_array((string)($config['DB_HOST'] ?? ''), ['127.0.0.1', 'localhost', '::1', 'host.docker.internal'], true)
) {
    fwrite(STDERR, "Refusing to seed managed admin fixtures outside a test database\n");
    exit(3);
}

$db = Database::getInstance();
$now = date('Y-m-d H:i:s');
$openid = (string)($config['TEST_OPENID'] ?? 'oTestOpenid0123456789abcdef');
$orders = [
    'pending' => '20260604000000f00dba11',
    'processing' => '20260604000000f00dba12',
    'resolved' => '20260604000000f00dba13',
];

foreach ($orders as $state => $order) {
    $previous = $db->getRowStrict('SELECT id FROM wx_pet_deliveries WHERE out_trade_no = ?', [$order]);
    if (is_array($previous) && (int)($previous['id'] ?? 0) > 0) {
        $deliveryId = (int)$previous['id'];
        foreach (['wx_pet_delivery_refunds', 'wx_pet_delivery_aftersales', 'wx_pet_delivery_jobs',
            'wx_pet_delivery_versions'] as $table) {
            $db->delete($table, 'delivery_id = ?', [$deliveryId]);
        }
        $db->delete('wx_pet_deliveries', 'id = ?', [$deliveryId]);
    }
    $db->delete('wx_payment_intents', 'out_trade_no = ?', [$order]);
    if (in_array('--cleanup', $argv, true)) {
        continue;
    }

    $intentId = (int)$db->insert('wx_payment_intents', [
        'out_trade_no' => $order,
        'channel' => 'alipay',
        'amount' => 138.00,
        'plan_type' => 'standard',
        'phone' => '13800138008',
        'owner_openid' => $openid,
        'status' => 'matched',
        'provider_transaction_id' => 'E2E_ADMIN_' . strtoupper($state),
        'payment_confirmed_at' => $now,
    ]);
    $deliveryId = (int)$db->insert('wx_pet_deliveries', [
        'payment_intent_id' => $intentId,
        'out_trade_no' => $order,
        'owner_openid' => $openid,
        'contact_phone' => '13800138008',
        'plan_type' => 'standard',
        'auto_public_authorized' => 0,
        'status' => 'generation_failed',
        'current_version' => 1,
    ]);
    $db->insert('wx_pet_delivery_versions', [
        'delivery_id' => $deliveryId,
        'version_number' => 1,
        'snapshot_json' => json_encode([
            'pet_name' => '后台审核样例猫',
            'species' => 'CAT',
            'description' => '仅供 E2E 测试',
            'contact_name' => '测试用户',
            'contact_phone' => '13800138008',
            'photos' => ['/app/assets/img/logo.png'],
        ], JSON_UNESCAPED_UNICODE),
    ]);

    $aftersales = [
        'delivery_id' => $deliveryId,
        'version_number' => 1,
        'status' => $state,
        'request_message' => 'E2E 人工诉求测试，请核对交付状态',
        'requested_at' => $now,
    ];
    if ($state === 'processing') {
        $aftersales['handled_by'] = 'e2e-admin';
        $aftersales['handled_at'] = $now;
    }
    if ($state === 'resolved') {
        $aftersales['resolution_code'] = 'unable_to_deliver';
        $aftersales['decision_by'] = 'e2e-admin';
        $aftersales['decision_at'] = $now;
        $aftersales['decision_note'] = '测试环境：无法完成生成的依据';
        $aftersales['user_message'] = '测试环境：无法交付';
        $aftersales['resolved_at'] = $now;
    }
    $db->insert('wx_pet_delivery_aftersales', $aftersales);
}

echo json_encode(['orders' => $orders], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
