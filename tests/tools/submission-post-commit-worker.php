<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';
require_once APP_ROOT . '/core/modules/Submission/SubmissionService.php';
require_once APP_ROOT . '/core/Request.php';

$configPath = isset($argv[1]) ? (string) $argv[1] : '';
$config = $configPath !== '' ? json_decode((string) file_get_contents($configPath), true) : null;
if (!is_array($config)) {
    fwrite(STDERR, "invalid worker config\n");
    exit(2);
}

EnvConfig::override('ENV', 'testing');
Config::reload();
EnvConfig::override('AI_ENABLED', (bool) ($config['ai_enabled'] ?? true));
EnvConfig::override('AI_API_BASE', (string) ($config['ai_url'] ?? ''));
EnvConfig::override('AI_API_KEY', 'integration-key');
EnvConfig::override('AI_MODEL', 'integration-model');
EnvConfig::override('AI_TIMEOUT', 5);
EnvConfig::override('AI_POLISH_PENDING_STALE_SECONDS', 60);
EnvConfig::override('AI_POLISH_FAILED_RETRY_SECONDS', 60);
EnvConfig::override('SMS_PROVIDER', (string) ($config['sms_provider'] ?? ''));
putenv('NO_PROXY=127.0.0.1,localhost');
putenv('no_proxy=127.0.0.1,localhost');

if (!empty($config['barrier'])) {
    echo "READY\n";
    flush();
    fgets(STDIN);
}

$preState = (string) ($config['pre_state'] ?? '');
if ($preState !== '') {
    $voucherCode = (string) ($config['voucher_code'] ?? '');
    register_shutdown_function(static function () use ($preState, $voucherCode): void {
        $db = Database::getInstance();
        $voucher = $db->getRow('SELECT order_id FROM wx_voucher WHERE voucher_code = ?', [$voucherCode]);
        $orderId = (int) ($voucher['order_id'] ?? 0);
        if ($orderId <= 0) {
            return;
        }

        $status = strpos($preState, 'failed') !== false ? 'failed' : 'pending';
        $stale = strpos($preState, 'stale') === 0;
        $updatedAt = date('Y-m-d H:i:s', $stale ? time() - 120 : time());
        $db->update(
            'wx_submitted_info',
            ['ai_polish_status' => $status, 'updated_at' => $updatedAt],
            'id = ?',
            [$orderId]
        );
    });
}

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$phone = (string) ($config['phone'] ?? '13800138000');
$_POST = [
    'voucher_code' => (string) ($config['voucher_code'] ?? ''),
    'species' => 'cat',
    'phone' => $phone,
    'contact_phone' => $phone,
    'lost_area' => '上海市浦东新区',
    'lost_location' => '世纪公园南门',
    'lost_time' => date('Y-m-d'),
    'pet_name' => '小花',
    'breed' => '橘猫',
    'gender' => '母',
    'size' => '中型',
    'color' => '橘白',
    'contact_name' => '张三',
    'pet_feature' => '胆小亲人',
    'photos' => ['https://www.weixunchong.com/app/upload/pet.jpg'],
];

try {
    $result = SubmissionService::redeemVoucher((string) ($config['openid'] ?? ''), new Request());
    echo json_encode(['success' => true, 'result' => $result], JSON_UNESCAPED_UNICODE) . "\n";
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE) . "\n";
}
