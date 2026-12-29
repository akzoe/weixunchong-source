<?php
/**
 * Seed deterministic fixtures for the frontend interaction E2E
 * (tools/e2e-chrome/interaction-points.js).
 *
 * Covers every stateful front page: paid order (detail/aftersales/orders/poster),
 * pending voucher (voucher use/refund/pending list), pending-pay order
 * (checkout resume + buy/success processing + gateway panels), anonymous voucher
 * (buy/success anonymous), and a claim voucher + token (voucher/claim).
 *
 * Only writes the *_test database (refuses otherwise). Idempotent (delete+insert).
 * Times are written in the app timezone (Asia/Shanghai) so the checkout resume
 * window matches the dev server's reads.
 *
 * Usage:
 *   APP_CONFIG_PATH="$(pwd)/.env.php.test" php tests/tools/seed-interaction-fixtures.php
 */

declare(strict_types=1);

$root = dirname(__DIR__, 2);
if (!defined('APP_ROOT')) {
    define('APP_ROOT', $root);
}

$configPath = (string) (getenv('APP_CONFIG_PATH') ?: ($root . '/.env.php.test'));
putenv('APP_CONFIG_PATH=' . $configPath);

$autoload = $root . '/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}
require_once $root . '/core/EnvConfig.php';
require_once $root . '/core/modules/Logging/Logger.php';
require_once $root . '/core/Database.php';
require_once $root . '/core/modules/VoucherLifecycle/VoucherClaimService.php';
require_once $root . '/tests/support/IntegrationFixtureCatalog.php';

$config = EnvConfig::all();
$dbName = (string) ($config['DB_NAME'] ?? '');
if ($dbName === '' || !preg_match('/_test$/', $dbName)) {
    fwrite(STDERR, 'refuse to seed interaction fixtures in non-test database: ' . ($dbName !== '' ? $dbName : '<empty>') . PHP_EOL);
    exit(3);
}

date_default_timezone_set((string) ($config['TIMEZONE'] ?? 'Asia/Shanghai'));

$openid = (string) ($config['TEST_OPENID'] ?? 'oTestOpenid0123456789abcdef');
$db = Database::getInstance();
$fixtures = new IntegrationFixtureCatalog($db, 'XCE2E');
$now = date('Y-m-d H:i:s');
$paidTs = time() - 5400;

$db->executeTestSql(
    "INSERT INTO wx_users (openid, username, avatar_url, registration_time, last_visit_time)
     VALUES (?, 'E2E User', '', NOW(), NOW())
     ON DUPLICATE KEY UPDATE username = VALUES(username), last_visit_time = VALUES(last_visit_time)",
    [$openid]
);

$wipe = static function (Database $db, string $orderNumber, string $voucherCode): void {
    $db->delete('wx_refund_requests', 'voucher_code = ?', [$voucherCode]);
    $db->delete('wx_order_status', 'order_number = ?', [$orderNumber]);
    $db->delete('wx_voucher', 'voucher_code = ? OR out_trade_no = ?', [$voucherCode, $orderNumber]);
    $db->delete('wx_submitted_info', 'order_number = ?', [$orderNumber]);
    $db->delete('wx_pending_vouchers', 'out_trade_no = ?', [$orderNumber]);
    $db->delete('wx_payment_intents', 'out_trade_no = ?', [$orderNumber]);
};

$wipeDelivery = static function (Database $db, string $orderNumber): void {
    $delivery = $db->getRowStrict('SELECT id FROM wx_pet_deliveries WHERE out_trade_no = ? LIMIT 1', [$orderNumber]);
    if (is_array($delivery) && (int) ($delivery['id'] ?? 0) > 0) {
        $deliveryId = (int) $delivery['id'];
        foreach (['wx_pet_delivery_refunds', 'wx_pet_delivery_aftersales', 'wx_pet_delivery_version_actions',
            'wx_pet_delivery_clues', 'wx_pet_delivery_binding_candidates', 'wx_pet_delivery_escalations',
            'wx_pet_delivery_public_expiry_reminders'] as $table) {
            $db->delete($table, 'delivery_id = ?', [$deliveryId]);
        }
        $db->delete('wx_pet_delivery_jobs', 'delivery_id = ?', [$deliveryId]);
        $db->delete('wx_pet_delivery_versions', 'delivery_id = ?', [$deliveryId]);
        $db->delete('wx_pet_deliveries', 'id = ?', [$deliveryId]);
    }
};

$submittedInfo = static function (string $orderNumber, string $openid, string $now, int $payTs, array $over = []): array {
    return array_merge([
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
    ], $over);
};

// 1) Paid order — order detail / aftersales / orders list / poster page+a4+phone.
$paidOrder = '20260604000000abcdef01';
$paidVoucher = 'XCE2EORD01';
$fixtures->paidOrder([
    'suffix' => 'PAID',
    'order_number' => $paidOrder,
    'voucher_code' => $paidVoucher,
    'openid' => $openid,
    'order' => $submittedInfo($paidOrder, $openid, $now, $paidTs),
    'voucher' => [
        'plan_type' => 'enhanced',
        'price' => 198.00,
        'auto_use_species' => 'CAT',
        'wx_transaction_id' => 'WX_E2E_ORDER_001',
        'source' => 'e2e_fixture',
    ],
]);

// 2) Pending voucher — voucher use / refund / pending_use list.
$pendVoucherOrder = '20260604000000abcdef02';
$pendVoucher = 'XCE2EVCH01';
$fixtures->refundableVoucher([
    'suffix' => 'PENDING',
    'order_number' => $pendVoucherOrder,
    'voucher_code' => $pendVoucher,
    'openid' => $openid,
    'voucher' => [
        'user_phone' => '13800138001',
        'wx_transaction_id' => 'WX_E2E_VOUCHER_001',
        'source' => 'e2e_fixture',
    ],
]);

// 3) Pending-pay order — checkout resume + buy/success processing + gateway panels.
$pendingPayOrder = '20260604000000abcdef03';
$wipe($db, $pendingPayOrder, 'XCNOOP00003');
$db->insert('wx_submitted_info', $submittedInfo($pendingPayOrder, $openid, $now, 0, [
    'pay_petname' => '待付款的它', 'order_state' => 'PENDINGPAY', 'order_msg' => '待付款',
    'pay_time' => null, 'pay_time_stamp' => 0, 'trade_state' => 'PENDING', 'trade_msg' => 'E2E pending',
    'pay_plan' => 138.00, 'ai_polished_text' => '', 'ai_polish_status' => 'pending',
]));

// 4) Managed paid deliveries — payment result browser states must stay confirmed after closure/recovery.
$managedDelivery = static function (string $orderNumber, string $status) use ($db, $wipe, $wipeDelivery, $submittedInfo, $openid, $now): void {
    $wipeDelivery($db, $orderNumber);
    $wipe($db, $orderNumber, 'XCNOOP' . substr($orderNumber, -6));
    $db->insert('wx_submitted_info', $submittedInfo($orderNumber, $openid, $now, 0, [
        'pay_petname' => '交付状态测试', 'order_state' => 'PENDINGPAY', 'order_msg' => '待付款',
        'pay_time' => null, 'pay_time_stamp' => 0, 'trade_state' => 'PENDING',
    ]));
    $intentId = $db->insert('wx_payment_intents', [
        'out_trade_no' => $orderNumber, 'channel' => 'alipay', 'amount' => 138.00,
        'plan_type' => 'standard', 'phone' => '13800138008', 'owner_openid' => null,
        'status' => 'matched', 'provider_transaction_id' => 'E2E_MANAGED_' . strtoupper($status),
        'payment_confirmed_at' => $now,
    ]);
    $deliveryId = $db->insert('wx_pet_deliveries', [
        'payment_intent_id' => $intentId, 'out_trade_no' => $orderNumber, 'owner_openid' => null,
        'contact_phone' => '13800138008', 'plan_type' => 'standard', 'auto_public_authorized' => 0,
        'status' => $status, 'current_version' => 1,
        'public_version' => $status === 'recovered' ? 1 : null,
        'public_id' => $status === 'recovered' ? md5($orderNumber) : null,
        'recovered_at' => $status === 'recovered' ? $now : null,
    ]);
    $db->insert('wx_pet_delivery_versions', [
        'delivery_id' => $deliveryId, 'version_number' => 1,
        'immediate_public_authorized' => $status === 'recovered' ? 1 : 0,
        'snapshot_json' => json_encode(['species' => 'DOG', 'pet_name' => '已找回样例狗',
            'description' => '测试寻宠信息', 'contact_name' => '测试用户', 'contact_phone' => '13800138008',
            'photos' => ['/app/assets/img/logo.png']], JSON_UNESCAPED_UNICODE),
    ]);
    if ($status === 'recovered') {
        foreach (['page', 'phone', 'a4'] as $material) {
            $ref = 'private://e2e-recovered-' . $material;
            $db->insert('wx_pet_delivery_jobs', [
                'delivery_id' => $deliveryId, 'version_number' => 1, 'material' => $material,
                'status' => 'succeeded', 'idempotency_key' => hash('sha256', $orderNumber . $material),
                'artifact_ref' => $ref, 'artifact_checksum' => hash('sha256', $ref), 'artifact_bytes' => 128,
                'generated_at' => $now, 'generator_version' => 'e2e-fixture', 'receipt_json' => '{}',
            ]);
        }
    }
};
$managedClosedOrder = '20260604000000abcdef08';
$managedRecoveredOrder = '20260604000000abcdef09';
$managedDelivery($managedClosedOrder, 'closed');
$managedDelivery($managedRecoveredOrder, 'recovered');

// 4b) Public managed delivery — `/p/{public_id}` (32 hex). Three succeeded jobs are required.
$publicOrder = '20260604000000abcdef0a';
$publicId = 'cafef00d0000000000000000abcdef0a';
$wipeDelivery($db, $publicOrder);
$db->delete('wx_payment_intents', 'out_trade_no = ?', [$publicOrder]);
$publicIntentId = $db->insert('wx_payment_intents', [
    'out_trade_no' => $publicOrder,
    'channel' => 'alipay',
    'amount' => 138.00,
    'plan_type' => 'standard',
    'phone' => '13800138010',
    'owner_openid' => $openid,
    'status' => 'matched',
    'provider_transaction_id' => 'E2E_PUBLIC_001',
    'payment_confirmed_at' => $now,
]);
$publicDeliveryId = $db->insert('wx_pet_deliveries', [
    'payment_intent_id' => $publicIntentId,
    'out_trade_no' => $publicOrder,
    'owner_openid' => $openid,
    'contact_phone' => '13800138010',
    'plan_type' => 'standard',
    'auto_public_authorized' => 1,
    'status' => 'public',
    'current_version' => 1,
    'public_version' => 1,
    'public_id' => $publicId,
    'public_contact_enabled' => 1,
    'public_at' => $now,
    'expires_at' => date('Y-m-d H:i:s', strtotime('+30 days')),
]);
$db->insert('wx_pet_delivery_versions', [
    'delivery_id' => $publicDeliveryId,
    'version_number' => 1,
    'immediate_public_authorized' => 1,
    'snapshot_json' => json_encode([
        'species' => 'CAT',
        'pet_name' => '公开样例猫',
        'breed' => '中华田园猫',
        'gender' => '母',
        'color' => '橘色',
        'size' => '小型',
        'lost_date' => date('Y-m-d', strtotime('-1 day')),
        'lost_area' => '北京市 朝阳区',
        'lost_location' => '望京SOHO T1 北门花坛旁',
        'photos' => ['/app/assets/img/logo.png'],
        'description' => 'E2E 公开页样例。橘色猫咪，戴蓝色项圈。',
        'contact_name' => '张先生',
        'contact_phone' => '13800138010',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
]);
foreach (['page', 'phone', 'a4'] as $material) {
    $ref = 'private://e2e-public-' . $material;
    $db->insert('wx_pet_delivery_jobs', [
        'delivery_id' => $publicDeliveryId,
        'version_number' => 1,
        'material' => $material,
        'status' => 'succeeded',
        'idempotency_key' => hash('sha256', 'XCE2EPUB|' . $material),
        'attempt_count' => 1,
        'completed_at' => $now,
        'artifact_ref' => $ref,
        'artifact_checksum' => hash('sha256', $ref),
        'artifact_bytes' => 128,
        'generated_at' => $now,
        'generator_version' => 'e2e-fixture',
        'receipt_json' => '{}',
    ]);
}

// 5) Anonymous voucher (+ pending-pay order for the resume guard) — buy/success anonymous.
$anonOrder = '20260604000000abcdef04';
$anonVoucher = 'XCE2EANON1';
$wipe($db, $anonOrder, $anonVoucher);
$db->insert('wx_submitted_info', $submittedInfo($anonOrder, $openid, $now, 0, [
    'pay_petname' => '匿名领取', 'order_state' => 'PENDINGPAY', 'order_msg' => '待付款',
    'pay_time' => null, 'pay_time_stamp' => 0, 'trade_state' => 'PENDING', 'trade_msg' => 'E2E anon',
    'pay_plan' => 138.00, 'ai_polished_text' => '', 'ai_polish_status' => 'pending',
]));
$db->insert('wx_voucher', [
    'voucher_code' => $anonVoucher, 'user_openid' => null, 'user_phone' => '13800138004',
    'plan_type' => 'standard', 'price' => 138.00, 'status' => 'pending', 'auto_use' => 0,
    'purchase_time' => $now, 'expire_time' => date('Y-m-d H:i:s', strtotime('+30 days')),
    'wx_transaction_id' => 'WX_E2E_ANON_001', 'out_trade_no' => $anonOrder,
    'source' => 'e2e_fixture', 'payment_channel' => 'alipay', 'ip' => '127.0.0.1',
]);

// 5) Legacy voucher compensation terminal failure — anonymous processing recovery.
$legacyFailureOrder = '20260604000000abcdef07';
$wipe($db, $legacyFailureOrder, 'XCNOOP00007');
$db->insert('wx_submitted_info', $submittedInfo($legacyFailureOrder, $openid, $now, 0, [
    'pay_petname' => '补偿失败测试', 'order_state' => 'PENDINGPAY', 'order_msg' => '待付款',
    'pay_time' => null, 'pay_time_stamp' => 0, 'trade_state' => 'PENDING', 'trade_msg' => 'E2E legacy failure',
    'pay_plan' => 138.00, 'ai_polished_text' => '', 'ai_polish_status' => 'pending',
]));
$db->insert('wx_payment_intents', [
    'out_trade_no' => $legacyFailureOrder,
    'channel' => 'alipay',
    'amount' => 138.00,
    'plan_type' => 'standard',
    'phone' => '13800138007',
    'owner_openid' => null,
    'status' => 'matched',
]);
$db->insert('wx_pending_vouchers', [
    'transaction_id' => 'WX_E2E_LEGACY_FAILED_001',
    'out_trade_no' => $legacyFailureOrder,
    'openid' => null,
    'amount' => 138.00,
    'source' => 'alipay',
    'callback_data' => '{"fixture":"legacy_failure"}',
    'last_error' => 'E2E terminal failure',
    'status' => 'failed',
]);

// 6) Pending refund request — admin refund review page (detail dialog; review buttons rendered).
//    独立 voucher，避免污染 pendVoucher（前台退款页断言依赖其无既存申请）。
$refundOrder = '20260604000000abcdef06';
$refundVoucher = 'XCE2ERFD01';
$refund = $fixtures->pendingRefund([
    'suffix' => 'REFUND',
    'order_number' => $refundOrder,
    'voucher_code' => $refundVoucher,
    'openid' => $openid,
    'voucher' => [
        'user_phone' => '13800138006',
        'wx_transaction_id' => 'WX_E2E_REFUND_001',
        'source' => 'e2e_fixture',
    ],
    'refund' => [
        'user_phone' => '13800138006',
        'refund_reason' => 'E2E fixture：服务未达预期，申请全额退款。',
    ],
]);
$refundVoucherId = $refund['voucher_id'];
$refundReqId = $refund['request_id'];
// rejected 历史记录（不占 uk_active_refund_voucher 生成列唯一键）：让退款页渲染「详情」按钮，
// 覆盖 showModal 动态 dialog 只读路径。
$db->insert('wx_refund_requests', [
    'voucher_id' => $refundVoucherId, 'voucher_code' => $refundVoucher, 'user_openid' => $openid,
    'user_phone' => '13800138006', 'refund_reason' => 'E2E fixture：历史申请（已拒绝）。',
    'refund_amount' => 138.00, 'status' => 'rejected', 'admin_note' => 'E2E fixture reject',
    'approved_by' => 'e2e', 'approved_at' => $now,
]);

// 7) Claim voucher + token — voucher/claim confirm page.
$claimOrder = '20260604000000abcdef05';
$claimVoucher = 'XCE2ECLM01';
$wipe($db, $claimOrder, $claimVoucher);
$db->insert('wx_voucher', [
    'voucher_code' => $claimVoucher, 'user_openid' => null, 'user_phone' => '13800138005',
    'plan_type' => 'standard', 'price' => 138.00, 'status' => 'pending', 'auto_use' => 0,
    'purchase_time' => $now, 'expire_time' => date('Y-m-d H:i:s', strtotime('+30 days')),
    'wx_transaction_id' => 'WX_E2E_CLAIM_001', 'out_trade_no' => $claimOrder,
    'source' => 'e2e_fixture', 'payment_channel' => 'alipay', 'ip' => '127.0.0.1',
]);
$claimToken = VoucherClaimService::issueClaimToken($claimVoucher);

echo json_encode([
    'openid' => $openid,
    'paidOrder' => $paidOrder,
    'paidVoucher' => $paidVoucher,
    'pendVoucher' => $pendVoucher,
    'refundEligibleVoucher' => $pendVoucher,
    'pendVoucherOrder' => $pendVoucherOrder,
    'pendingPayOrder' => $pendingPayOrder,
    'publicOrder' => $publicOrder,
    'publicId' => $publicId,
    'publicPath' => '/p/' . $publicId,
    'managedClosedOrder' => $managedClosedOrder,
    'managedRecoveredOrder' => $managedRecoveredOrder,
    'managedRecoveredPublicId' => md5($managedRecoveredOrder),
    'anonOrder' => $anonOrder,
    'anonVoucher' => $anonVoucher,
    'legacyFailureOrder' => $legacyFailureOrder,
    'claimVoucher' => $claimVoucher,
    'claimToken' => (string) $claimToken,
    'refundVoucher' => $refundVoucher,
    'refundReqId' => (int) $refundReqId,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
