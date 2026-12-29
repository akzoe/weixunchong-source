'use strict';

const { spawnSync } = require('./php-runtime-helper');
const path = require('path');

const APP_ROOT = path.resolve(__dirname, '../..');
const TEST_OPENID = process.env.TEST_OPENID || 'oTestOpenid0123456789abcdef';

function runPhpFixture(kind) {
    const script = `
define('APP_ROOT', getenv('E2E_APP_ROOT'));
putenv('APP_CONFIG_PATH=' . APP_ROOT . '/.env.php.test');
require_once APP_ROOT . '/vendor/autoload.php';
require_once APP_ROOT . '/core/EnvConfig.php';
require_once APP_ROOT . '/core/modules/Logging/Logger.php';
require_once APP_ROOT . '/core/Database.php';

$config = EnvConfig::all();
$dbName = (string)($config['DB_NAME'] ?? '');
if (!preg_match('/_test$/', $dbName)) {
    fwrite(STDERR, 'refuse to seed E2E fixture in non-test database: ' . $dbName . "\\n");
    exit(3);
}

$db = Database::getInstance();
$openid = (string) getenv('E2E_TEST_OPENID');
$now = date('Y-m-d H:i:s');
$payTs = time() - 5400;

$db->executeTestSql(
    "INSERT INTO wx_users (openid, username, avatar_url, registration_time, last_visit_time) VALUES (?, 'E2E User', '', NOW(), NOW()) ON DUPLICATE KEY UPDATE username = VALUES(username), last_visit_time = VALUES(last_visit_time)",
    [$openid]
);

function e2e_delete_fixture(Database $db, string $orderNumber, string $voucherCode): void {
    $db->executeTestSql('DELETE FROM wx_refund_requests WHERE voucher_code = ?', [$voucherCode]);
    $db->executeTestSql('DELETE FROM wx_order_status WHERE order_number = ?', [$orderNumber]);
    $db->executeTestSql('DELETE FROM wx_voucher WHERE voucher_code = ? OR out_trade_no = ?', [$voucherCode, $orderNumber]);
    $db->executeTestSql('DELETE FROM wx_submitted_info WHERE order_number = ?', [$orderNumber]);
}

if ('${kind}' === 'order' || '${kind}' === 'legacy-order') {
    $orderNumber = '${kind}' === 'legacy-order' ? '1660000001' : '20260604000000abcdef01';
    $voucherCode = '${kind}' === 'legacy-order' ? 'XCE2EOLD01' : 'XCE2EORD01';
    e2e_delete_fixture($db, $orderNumber, $voucherCode);

    $orderId = $db->insert('wx_submitted_info', [
        'order_number' => $orderNumber,
        'openid' => $openid,
        'pay_name' => 'E2E Tester',
        'pay_number' => '13800138000',
        'pay_species' => 'CAT',
        'pay_petname' => '雪球',
        'pay_pettype' => '中华田园猫',
        'pay_petsex' => '母',
        'pay_petsize' => '小型',
        'pay_furcolor' => '白色',
        'pay_losttime' => date('Y-m-d', strtotime('-1 day')),
        'pay_lostarea' => '上海市 浦东新区',
        'pay_province' => '上海市',
        'pay_city' => '上海市',
        'pay_district' => '浦东新区',
        'pay_lostlocation' => '陆家嘴中心绿地',
        'pay_content' => 'E2E fixture order, white cat with blue collar.',
        'pay_photos' => json_encode(['/app/assets/img/logo.png'], JSON_UNESCAPED_SLASHES),
        'pay_plan' => 198.00,
        'vip_days' => 7,
        'order_state' => 'USING',
        'order_msg' => '生效中',
        'submit_time' => $now,
        'pay_time' => date('Y-m-d H:i:s', $payTs),
        'pay_time_stamp' => $payTs,
        'trade_state' => 'SUCCESS',
        'trade_code' => 0,
        'trade_msg' => 'E2E fixture paid',
        'aftersales_state' => 'NOT_APPLIED',
        'ai_polished_text' => '请帮忙留意在浦东新区走失的白色猫咪雪球。',
        'ai_polish_status' => 'done',
    ]);

    $db->insert('wx_voucher', [
        'voucher_code' => $voucherCode,
        'user_openid' => $openid,
        'user_phone' => '13800138000',
        'plan_type' => 'enhanced',
        'price' => 198.00,
        'status' => 'used',
        'auto_use' => 1,
        'auto_use_species' => 'CAT',
        'purchase_time' => date('Y-m-d H:i:s', $payTs),
        'expire_time' => date('Y-m-d H:i:s', strtotime('+30 days')),
        'use_time' => $now,
        'order_id' => $orderId,
        'wx_transaction_id' => '${kind}' === 'legacy-order' ? 'WX_E2E_LEGACY_001' : 'WX_E2E_ORDER_001',
        'out_trade_no' => $orderNumber,
        'source' => 'e2e_fixture',
        'payment_channel' => 'wechat',
        'ip' => '127.0.0.1',
    ]);

    echo json_encode(['order_number' => $orderNumber, 'voucher_code' => $voucherCode], JSON_UNESCAPED_UNICODE) . "\\n";
    exit(0);
}

if ('${kind}' === 'voucher') {
    $orderNumber = '20260604000000abcdef02';
    $voucherCode = 'XCE2EVCH01';
    e2e_delete_fixture($db, $orderNumber, $voucherCode);

    $db->insert('wx_voucher', [
        'voucher_code' => $voucherCode,
        'user_openid' => $openid,
        'user_phone' => '13800138001',
        'plan_type' => 'standard',
        'price' => 138.00,
        'status' => 'pending',
        'auto_use' => 0,
        'purchase_time' => $now,
        'expire_time' => date('Y-m-d H:i:s', strtotime('+30 days')),
        'wx_transaction_id' => 'WX_E2E_VOUCHER_001',
        'out_trade_no' => $orderNumber,
        'source' => 'e2e_fixture',
        'payment_channel' => 'wechat',
        'ip' => '127.0.0.1',
    ]);

    echo json_encode(['order_number' => $orderNumber, 'voucher_code' => $voucherCode], JSON_UNESCAPED_UNICODE) . "\\n";
    exit(0);
}

if ('${kind}' === 'claim') {
    $orderNumber = '20260604000000abcdef05';
    $voucherCode = 'XCE2ECLM02';
    e2e_delete_fixture($db, $orderNumber, $voucherCode);

    $token = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    $db->insert('wx_voucher', [
        'voucher_code' => $voucherCode,
        'user_openid' => null,
        'user_phone' => '13800138002',
        'plan_type' => 'standard',
        'price' => 138.00,
        'status' => 'pending',
        'auto_use' => 0,
        'purchase_time' => $now,
        'expire_time' => date('Y-m-d H:i:s', strtotime('+30 days')),
        'wx_transaction_id' => 'ALI_E2E_CLAIM_002',
        'out_trade_no' => $orderNumber,
        'source' => 'e2e_fixture',
        'payment_channel' => 'alipay',
        'ip' => '127.0.0.1',
        'claim_token_hash' => hash('sha256', $token),
    ]);

    echo json_encode(['order_number' => $orderNumber, 'voucher_code' => $voucherCode, 'claim_token' => $token], JSON_UNESCAPED_UNICODE) . "\\n";
    exit(0);
}

fwrite(STDERR, 'unknown fixture kind: ${kind}' . "\\n");
exit(2);
`;

    const result = spawnSync('php', ['-r', script], {
        cwd: APP_ROOT,
        encoding: 'utf8',
        env: {
            ...process.env,
            APP_CONFIG_PATH: path.join(APP_ROOT, '.env.php.test'),
            E2E_APP_ROOT: APP_ROOT,
            E2E_TEST_OPENID: TEST_OPENID,
        },
    });

    if (result.status !== 0) {
        throw new Error(`fixture ${kind} failed:\nSTDOUT: ${result.stdout}\nSTDERR: ${result.stderr}`);
    }

    const payload = JSON.parse(result.stdout.trim().split('\n').pop());
    return payload;
}

function ensureOrderFixture() {
    return runPhpFixture('order');
}

function ensureLegacyOrderFixture() {
    return runPhpFixture('legacy-order');
}

function ensureVoucherFixture() {
    return runPhpFixture('voucher');
}

/** 匿名（user_openid IS NULL）待领取券 + 明文 claim_token，供 /voucher/claim E2E */
function ensureClaimFixture() {
    return runPhpFixture('claim');
}

module.exports = {
    ensureOrderFixture,
    ensureLegacyOrderFixture,
    ensureVoucherFixture,
    ensureClaimFixture,
    TEST_OPENID,
};
