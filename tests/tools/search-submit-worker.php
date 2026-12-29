<?php
declare(strict_types=1);

/**
 * SearchSubmitService 子进程 worker（测试专用）。
 *
 * 入参：$argv[1] = JSON 配置文件路径：
 *   {
 *     "mode": "due" | "toutiao",
 *     "orders": ["20260101000000abcdef01"],   // mode=due 时 fake getAll 返回的订单号
 *     "url": "https://www.weixunchong.com/page/x.html", // mode=toutiao 时提交 URL
 *     "env": {"BAIDU_SUBMIT_SITE": "...", "TOUTIAO_PUSH_TOKEN": "...", ...}
 *   }
 *
 * mode=due    → fake Database 单例（getAll → orders）后跑 submitDueOrders，
 *               stdout 输出 {stats, updates}
 * mode=toutiao→ 反射调用私有 submitToToutiao($url)，stdout 输出其结果数组。
 *
 * 网络：调用方以进程环境 http_proxy / https_proxy 指向 127.0.0.1 上的
 * canned/MITM fixture；worker 自身绝不允许触达真实外网。
 */

require_once dirname(__DIR__) . '/bootstrap.php';
require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';
require_once APP_ROOT . '/core/modules/SearchSubmission/SearchSubmitService.php';
require_once APP_ROOT . '/core/modules/OrderRecords/OrderRepository.php';

$configPath = isset($argv[1]) ? (string) $argv[1] : '';
$config = $configPath !== '' ? json_decode((string) file_get_contents($configPath), true) : null;
if (!is_array($config)) {
    fwrite(STDERR, "invalid worker config\n");
    exit(2);
}

EnvConfig::setForTesting(is_array($config['env'] ?? null) ? $config['env'] : []);

$mode = (string) ($config['mode'] ?? 'due');

if ($mode === 'due') {
    $orders = is_array($config['orders'] ?? null) ? $config['orders'] : [];
    $fake = new RecordingFakeDatabase(null, static function () use ($orders): array {
        return array_map(static function (string $n): array {
            return ['order_number' => $n];
        }, $orders);
    });
    $prop = new ReflectionProperty(Database::class, 'instance');
    $prop->setAccessible(true);
    $prop->setValue(null, $fake);

    $stats = SearchSubmitService::submitDueOrders((int) ($config['limit'] ?? 50));
    echo json_encode(['stats' => $stats, 'updates' => $fake->updates], JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

if ($mode === 'toutiao') {
    $fn = new ReflectionMethod(SearchSubmitService::class, 'submitToToutiao');
    $fn->setAccessible(true);
    $result = $fn->invoke(null, (string) ($config['url'] ?? ''));
    echo json_encode($result, JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

if ($mode === 'baidu') {
    $fn = new ReflectionMethod(SearchSubmitService::class, 'submitToBaidu');
    $fn->setAccessible(true);
    $result = $fn->invoke(null, (string) ($config['url'] ?? ''));
    echo json_encode($result, JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

fwrite(STDERR, "unknown mode\n");
exit(2);
