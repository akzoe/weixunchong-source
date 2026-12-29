<?php
/**
 * 历史凭证 E2E 夹具：在隔离测试库模拟已验签的旧回调产物。
 * 不证明现行托管物料的 provider handoff，也不允许对已存在的现行交付造凭证。
 *
 * 为什么不走 `tests/tools/mock-notify.php → POST /notify/wechat`？
 *   - 生产回调路径使用微信 V3（AES-GCM + 平台证书验签），本地测试难以稳定准备
 *     商户私钥 + 微信平台证书，完整走全路径价值低、脆弱性高。
 *   - 回调签名/AES-GCM 的正确性已由 `mock-notify.php` 自身的往返解密验证覆盖。
 *   - attach 解析 + VoucherService 创建已由 `tests/integration/VoucherServiceTest`、
 *     `PendingVouchersProcessorTest` 覆盖。
 *
 * 本脚本的职责仅仅是"在 E2E 链路中间，插入一次等效于回调成功的 DB 状态"。
 *
 * 用法：
 *   php tests/tools/simulate-callback.php \
 *       --order=<out_trade_no> --amount=<元> \
 *       [--checkout_id=<id> --session_id=<PHPSESSID>] \
 *       [--openid=<openid>] [--phone=13800000000] [--auto_use=1] [--species=CAT] [--source=wechat_pay]
 *
 *   openid 可选：H5 匿名场景 / 支付宝场景下传空字符串或省略
 *
 * 输出：JSON {success, voucher_code, ...}
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$appRoot = dirname(__DIR__, 2);
define('APP_ROOT', $appRoot);

if (is_file(APP_ROOT . '/vendor/autoload.php')) {
    require_once APP_ROOT . '/vendor/autoload.php';
}

// 加载 .env.php.test 优先；否则走 EnvConfig 默认 fallback。
$envTest = $appRoot . '/.env.php.test';
if (!is_file($envTest)) {
    fwrite(STDERR, "refuse payment fixture without the explicit test configuration\n");
    exit(3);
}
putenv('APP_CONFIG_PATH=' . $envTest);
require_once $appRoot . '/core/EnvConfig.php';
$fixtureConfig = EnvConfig::all();
if (($fixtureConfig['ENV'] ?? '') !== 'testing' || !preg_match('/_test$/', (string) ($fixtureConfig['DB_NAME'] ?? ''))) {
    fwrite(STDERR, "refuse payment fixture outside a testing *_test database\n");
    exit(3);
}

spl_autoload_register(function ($class) use ($appRoot) {
    $file = $appRoot . '/core/' . $class . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

require_once $appRoot . '/core/modules/VoucherLifecycle/VoucherService.php';
require_once $appRoot . '/core/modules/PaymentOperations/CheckoutGuard.php';
require_once $appRoot . '/tests/unit/support/checkout_window_lookup.php';

$opts = getopt('', [
    'order::', 'checkout_id::', 'session_id::', 'openid::', 'amount::', 'phone::', 'auto_use::', 'species::', 'source::',
]);

$order = (string) ($opts['order'] ?? '');
$amount = isset($opts['amount']) ? floatval($opts['amount']) : 0.0;
$phone = (string) ($opts['phone'] ?? '');

if ($order === '' && !empty($opts['checkout_id']) && !empty($opts['session_id'])) {
    session_id((string) $opts['session_id']);
    session_start();
    $rawCheckoutId = (string) $opts['checkout_id'];
    $entry = wxc_test_live_checkout_row($rawCheckoutId)
        ?? wxc_test_grace_checkout_row($rawCheckoutId);
    if (is_array($entry)) {
        $order = (string) ($entry['order_number'] ?? '');
        if ($amount <= 0 && is_numeric($entry['amount'] ?? null)) {
            $amount = (float) $entry['amount'];
        }
        if ($phone === '') {
            $phone = (string) ($entry['phone'] ?? '');
        }
    }
}

if ($order === '') {
    fwrite(STDERR, "错误：缺少 --order 或可解析的 --checkout_id/--session_id\n");
    exit(2);
}
if ($amount <= 0) {
    fwrite(STDERR, "错误：缺少 --amount\n");
    exit(2);
}

$openid  = (string) ($opts['openid'] ?? '');
$autoUse = (int)    ($opts['auto_use'] ?? 0);
$species = strtoupper((string) ($opts['species'] ?? ''));
$source  = (string) ($opts['source']  ?? 'wechat_pay');

$transactionId = '4200' . date('YmdHis') . bin2hex(random_bytes(4));

if (((new PetMaterialDelivery())->loadPaymentReturnProjection($order)['kind'] ?? '') === 'managed') {
    fwrite(STDERR, "refuse legacy voucher fixture for a managed delivery\n");
    exit(3);
}

$result = VoucherService::createVoucher(
    $openid,
    $amount,
    $transactionId,
    $source,
    $order,
    '127.0.0.1',
    $phone,
    ['auto_use' => $autoUse, 'species' => $species]
);

$result['order_number'] = $order;
echo json_encode($result, JSON_UNESCAPED_UNICODE) . "\n";
exit($result['success'] ? 0 : 1);
