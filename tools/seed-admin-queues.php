#!/usr/bin/env php
<?php
/**
 * tools/seed-admin-queues.php — Admin 队列本地种子（GitHub #444 / #442 收口批）
 *
 * 用途：本地点测环境中 Admin 订单队列（wx_voucher）与退款队列
 *   （wx_refund_requests）全空，行级动作（核验/退款/批准/拒绝/查看证据）无
 *   真实对象可测。本脚本向两表注入显式标记、可幂等重放、可整批清除的
 *   代表性数据；退款种子同时充当 #438 三种执行口径标签
 *   （全额执行 / 按申请金额执行 / 诉求提示）的可视化验证夹具。
 *
 * 用法：
 *   php tools/seed-admin-queues.php            幂等播种（先删 SEED- 标记行再插入）
 *   php tools/seed-admin-queues.php --purge    只删 SEED- 标记行，不插入
 *   php tools/seed-admin-queues.php --help     本说明
 *
 * 安全不变量：
 *   - 只写 wx_voucher 与 wx_refund_requests 两表（AdminCollectionWorkbench
 *     仅有的两个队列源）；不写真实支付单号、不碰支付/交付表。
 *   - 三要素缺一即拒（对齐 tests/tools/seed-*.php 先例）：DB_HOST 为本地
 *     地址（127.0.0.1 / localhost / ::1）、DB_NAME 以 _test 结尾、
 *     ENV=testing；均经 EnvConfig 同键读取，与 Database::getInstance()
 *     同一配置源。仅在显式设置 WXC_SEED_ALLOW_REMOTE=1 时放行
 *     （如隧道/远程调试场景），且仅字面 '1' 视为放行。
 *   - 种子行主体字段（voucher_code / user_openid / user_phone / refund_reason
 *     等）统一 SEED- 前缀，与真实数据不可能混淆。approved 退款种子行写满
 *     retry_count=5：Admin 队列保持可见，但永不达 refund:process 的
 *     retry_count<5 拉取阈值，防种子行进真实退款通道。
 *
 * 覆盖矩阵：
 *   - wx_voucher：pending / used / refunding / refunded / expired 五态代表行。
 *   - wx_refund_requests：pending/approved/rejected × 金额=原支付/低于原支付
 *     × 原因含/不含部分退款诉求文本（3×2×2=12 行）+ completed 一行
 *     （供 refunded 券的完整生命周期），另含 rejected 行的 SEED- refund_no
 *     以避开 db:cleanup 对「rejected 且无 refund_no」行的 90 天清理。
 *   - rejected 种子的宿主券分别取 pending/used/expired，与独立种子券一起
 *     让订单队列每个状态筛选器都有可见行。
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden: CLI only.\n");
}

define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/vendor/autoload.php';
require_once APP_ROOT . '/core/EnvConfig.php';
require_once APP_ROOT . '/core/Database.php';

/** 守卫例外放行开关（契约测试钉住该名字）：仅字面 '1' 视为放行。 */
const SEED_REMOTE_OVERRIDE_ENV = 'WXC_SEED_ALLOW_REMOTE';

/** 本地地址白名单：仅这些 DB_HOST 允许播种/清除。 */
const SEED_LOCAL_DB_HOSTS = ['127.0.0.1', 'localhost', '::1'];

/** 标记 LIKE 模式：purge 与幂等重放共用的唯一删除口径。 */
const SEED_CODE_LIKE = 'SEED-%';

/** 退款申请金额与原支付价格（standard=138.00）；部分退款行取其一半。 */
const SEED_PLAN_PRICE = 138.00;
const SEED_PARTIAL_AMOUNT = 69.00;

/**
 * 退款原因两类文本（均带 SEED- 前缀）：
 *   plain —— 不含任何部分退款语义，AdminCollectionPresentation 的
 *            PARTIAL_CLAIM_* 词表/正则均不命中（「全额退款」「按原路退回」
 *            属全额语义，不触发诉求提示）；
 *   claim —— 含「部分退」「一半」标记，触发诉求提示。
 */
const SEED_REASON_PLAIN = 'SEED-计划有变用不上了，申请全额退款';
const SEED_REASON_CLAIM = 'SEED-素材只用了一半，申请部分退款';

/**
 * 退款种子矩阵：3 状态 × 2 金额口径 × 2 原因文本 = 12 行 + completed 1 行。
 * 每行一个独立宿主券（uk_active_refund_voucher 约束：一张券最多一条
 * pending/approved/refunding/completed 退款）。
 *   [券码后缀, 券状态, 退款状态, 金额口径(full=原支付/partial=低于原支付), 原因(plain/claim)]
 */
const SEED_REFUND_MATRIX = [
    ['V-R01', 'refunding', 'pending',   'full',    'plain'],
    ['V-R02', 'refunding', 'pending',   'partial', 'plain'],
    ['V-R03', 'refunding', 'pending',   'full',    'claim'],
    ['V-R04', 'refunding', 'pending',   'partial', 'claim'],
    ['V-R05', 'refunding', 'approved',  'full',    'plain'],
    ['V-R06', 'refunding', 'approved',  'partial', 'plain'],
    ['V-R07', 'refunding', 'approved',  'full',    'claim'],
    ['V-R08', 'refunding', 'approved',  'partial', 'claim'],
    ['V-R09', 'pending',   'rejected',  'full',    'plain'],
    ['V-R10', 'used',      'rejected',  'partial', 'plain'],
    ['V-R11', 'expired',   'rejected',  'full',    'claim'],
    ['V-R12', 'pending',   'rejected',  'partial', 'claim'],
    ['V-R13', 'refunded',  'completed', 'full',    'plain'],
];

/** 订单队列独立种子券：补齐 rejected 宿主券未覆盖的状态/套餐/渠道组合。 */
const SEED_VOUCHER_ROWS = [
    ['V-Q01', 'pending', 'standard', 'wechat'],
    ['V-Q02', 'used',    'enhanced', 'alipay'],
    ['V-Q03', 'expired', 'enhanced', 'wechat'],
];

/**
 * DB_HOST 是否本地地址。容忍 host:port / [v6]:port 写法；
 * 单冒号才按 host:port 拆（'::1' 裸 IPv6 保持整体比较）。
 */
function seedDbHostIsLocal(string $dbHost): bool
{
    $host = strtolower(trim($dbHost));
    if ($host === '') {
        return false;
    }
    if ($host[0] === '[') {
        $end = strpos($host, ']');
        $host = $end === false ? $host : substr($host, 1, $end - 1);
    } elseif (substr_count($host, ':') === 1) {
        $host = (string) strstr($host, ':', true);
    }
    return in_array($host, SEED_LOCAL_DB_HOSTS, true);
}

/** 显式放行开关：仅 WXC_SEED_ALLOW_REMOTE=1 字面真值放行（'2'/'enabled' 等一律不放行）。 */
function seedRemoteAllowed(): bool
{
    $value = getenv(SEED_REMOTE_OVERRIDE_ENV);
    return is_string($value) && trim($value) === '1';
}

/**
 * 按标记整批删除：先 refund_requests（悬挂 voucher_id 引用先清），
 * 后 voucher。只认 voucher_code 的 SEED- 前缀，不触碰其他任何行。
 *
 * @return array<string,int>
 */
function purgeSeedRows(Database $db): array
{
    $refunds = (int) $db->delete('wx_refund_requests', "voucher_code LIKE '" . SEED_CODE_LIKE . "'");
    $vouchers = (int) $db->delete('wx_voucher', "voucher_code LIKE '" . SEED_CODE_LIKE . "'");
    return ['wx_refund_requests' => $refunds, 'wx_voucher' => $vouchers];
}

/** 券码 / openid / 手机号统一从 SEED- 前缀派生，全表可一句 LIKE 定位。 */
function seedVoucherCode(string $suffix): string
{
    return 'SEED-' . $suffix;
}
function seedOpenid(string $suffix): string
{
    return 'SEED-OPENID-' . $suffix;
}
function seedPhone(string $suffix): string
{
    return 'SEED-TEL-' . $suffix;
}

/** 组装一行 wx_voucher 写入载荷；只写迁移后真实存在的列。 */
function seedVoucherPayload(
    string $suffix,
    string $status,
    string $planType,
    string $channel,
    int $now
): array {
    // 过期券把购买/过期时间整体移到 40 天前；其余近期购买、30 天有效期。
    $expired = $status === 'expired';
    $purchaseTs = $now - ($expired ? 40 : 7) * 86400;
    $expireTs = $purchaseTs + 30 * 86400;

    return [
        'voucher_code'    => seedVoucherCode($suffix),
        'user_openid'     => seedOpenid($suffix),
        'user_phone'      => seedPhone($suffix),
        'plan_type'       => $planType,
        'price'           => SEED_PLAN_PRICE,
        'status'          => $status,
        'purchase_time'   => date('Y-m-d H:i:s', $purchaseTs),
        'expire_time'     => date('Y-m-d H:i:s', $expireTs),
        'use_time'        => $status === 'used' ? date('Y-m-d H:i:s', $purchaseTs + 86400) : null,
        'refund_time'     => $status === 'refunded' ? date('Y-m-d H:i:s', $now - 86400) : null,
        'source'          => 'seed',
        'ip'              => '127.0.0.1',
        'payment_channel' => $channel,
    ];
}

/** 组装一行 wx_refund_requests 写入载荷。 */
function seedRefundPayload(
    int $voucherId,
    string $suffix,
    string $status,
    string $amountMode,
    string $reasonMode,
    int $now
): array {
    $createdTs = $now - 6 * 3600;
    $reviewed = in_array($status, ['approved', 'rejected', 'completed'], true);

    return [
        'voucher_id'    => $voucherId,
        'voucher_code'  => seedVoucherCode($suffix),
        'user_openid'   => seedOpenid($suffix),
        'user_phone'    => seedPhone($suffix),
        'refund_reason' => $reasonMode === 'claim' ? SEED_REASON_CLAIM : SEED_REASON_PLAIN,
        'refund_amount' => $amountMode === 'partial' ? SEED_PARTIAL_AMOUNT : SEED_PLAN_PRICE,
        'status'        => $status,
        'admin_note'    => $reviewed ? 'SEED-审核备注：已核对凭证与金额' : null,
        'approved_by'   => $reviewed ? 'SEED-ADMIN' : null,
        'approved_at'   => $reviewed ? date('Y-m-d H:i:s', $createdTs + 3600) : null,
        // rejected/completed 行写 SEED- 标记 refund_no：避开 db:cleanup
        // 「rejected 且无 refund_no」行的 90 天清理，让种子长期可见；
        // 同时提供 refund_no 列的展示样本。仍非真实支付单号。
        'refund_no'     => $status === 'rejected' ? 'SEED-RJ-' . $suffix
            : ($status === 'completed' ? 'SEED-RN-' . $suffix : null),
        'refund_time'   => $status === 'completed' ? date('Y-m-d H:i:s', $createdTs + 7200) : null,
        // approved 行显式写满 retry_count=5：refund:process 拉取口径为
        // status='approved' AND retry_count<5——种子行在 Admin 退款队列保持
        // approved 可见可点测，但永远不达自动拉取阈值，防误进真实退款通道。
        // pending/rejected/completed 行保持默认 0，不动其语义。
        'retry_count'   => $status === 'approved' ? 5 : 0,
        'created_at'    => date('Y-m-d H:i:s', $createdTs),
        'updated_at'    => date('Y-m-d H:i:s', $createdTs + ($reviewed ? 3600 : 0)),
    ];
}

/**
 * 幂等播种：事务内先 purge 标记行再整批插入。
 *
 * @return array{vouchers:int,refunds:int,purged:array<string,int>}
 */
function seedAdminQueues(Database $db, int $now): array
{
    $purged = ['wx_refund_requests' => 0, 'wx_voucher' => 0];
    $inserted = ['vouchers' => 0, 'refunds' => 0];

    $db->runInTransaction(function () use ($db, $now, &$purged, &$inserted): void {
        $purged = purgeSeedRows($db);

        foreach (SEED_REFUND_MATRIX as $row) {
            [$suffix, $voucherStatus, $refundStatus, $amountMode, $reasonMode] = $row;
            $voucherId = (int) $db->insert(
                'wx_voucher',
                seedVoucherPayload($suffix, $voucherStatus, 'standard', 'wechat', $now)
            );
            $inserted['vouchers']++;
            $db->insert(
                'wx_refund_requests',
                seedRefundPayload($voucherId, $suffix, $refundStatus, $amountMode, $reasonMode, $now)
            );
            $inserted['refunds']++;
        }

        foreach (SEED_VOUCHER_ROWS as [$suffix, $status, $planType, $channel]) {
            $db->insert('wx_voucher', seedVoucherPayload($suffix, $status, $planType, $channel, $now));
            $inserted['vouchers']++;
        }
    });

    return ['vouchers' => $inserted['vouchers'], 'refunds' => $inserted['refunds'], 'purged' => $purged];
}

if (in_array('--help', $argv, true) || in_array('-h', $argv, true)) {
    $doc = [];
    foreach (token_get_all((string) file_get_contents(__FILE__)) as $token) {
        if (is_array($token) && $token[0] === T_DOC_COMMENT) {
            $doc[] = $token[1];
            break;
        }
    }
    echo ($doc[0] ?? '见文件头注释') . PHP_EOL;
    exit(0);
}

$purgeOnly = in_array('--purge', $argv, true);

// 守卫先于任何连接尝试：DB_HOST/DB_NAME/ENV 与 Database::getInstance() 同源
// （EnvConfig 同键）。对齐 tests/tools/seed-*.php 先例，本地 host + *_test
// 库名 + ENV=testing 三要素缺一即拒；例外放行仅 WXC_SEED_ALLOW_REMOTE=1。
$guardFailures = [];

$dbHost = (string) EnvConfig::get('DB_HOST', '');
if (!seedDbHostIsLocal($dbHost)) {
    $guardFailures[] = sprintf(
        "DB_HOST='%s' 不是本地地址（仅允许 127.0.0.1/localhost/::1）",
        $dbHost === '' ? '(未配置)' : $dbHost
    );
}

$dbName = (string) EnvConfig::get('DB_NAME', '');
if (!preg_match('/_test$/', $dbName)) {
    $guardFailures[] = sprintf(
        "DB_NAME='%s' 不是 *_test 测试库",
        $dbName === '' ? '(未配置)' : $dbName
    );
}

$envName = (string) EnvConfig::get('ENV', '');
if ($envName !== 'testing') {
    $guardFailures[] = sprintf(
        "ENV='%s' 不是 testing",
        $envName === '' ? '(未配置)' : $envName
    );
}

if ($guardFailures !== [] && !seedRemoteAllowed()) {
    fwrite(STDERR, "[seed-admin-queues] 拒绝执行：本地测试库三要素须同时成立\n");
    foreach ($guardFailures as $failure) {
        fwrite(STDERR, '  - ' . $failure . "\n");
    }
    fwrite(STDERR, sprintf(
        "如确为本地隧道/远程调试场景，请显式设置 %s=1 后重试。\n",
        SEED_REMOTE_OVERRIDE_ENV
    ));
    exit(1);
}

try {
    $db = Database::getInstance();
    if ($purgeOnly) {
        $purged = purgeSeedRows($db);
        printf(
            "[seed-admin-queues] purge 完成：wx_refund_requests=%d, wx_voucher=%d\n",
            $purged['wx_refund_requests'],
            $purged['wx_voucher']
        );
        exit(0);
    }

    $result = seedAdminQueues($db, time());
    printf(
        "[seed-admin-queues] 播种完成：wx_voucher=%d, wx_refund_requests=%d（先行清除标记行 %d/%d）\n",
        $result['vouchers'],
        $result['refunds'],
        $result['purged']['wx_refund_requests'],
        $result['purged']['wx_voucher']
    );
    echo "[seed-admin-queues] 标记口径：voucher_code LIKE '" . SEED_CODE_LIKE . "'；复核：Admin → 订单/退款队列搜索 SEED-\n";
    exit(0);
} catch (Throwable $e) {
    Logger::channel('cli')->error('[seed-admin-queues] 失败: ' . $e->getMessage(), [
        'exception' => get_class($e),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);
    fwrite(STDERR, '[seed-admin-queues] 失败：' . $e->getMessage() . PHP_EOL);
    exit(1);
}
