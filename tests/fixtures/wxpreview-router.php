<?php
declare(strict_types=1);

/**
 * `php -S` router fixture：把 controllers/wxpreview/index.php 薄入口
 * 跑在真实 HTTP SAPI 下，同时注入 RecordingFakeDatabase 单例与测试配置。
 *
 * 环境变量：
 *   WXPREVIEW_SCENARIO — ok | notfound | dbfail | inactive | noauth（兜底默认）
 *   WXPREVIEW_ENV_FILE — 测试用 .env.php 路径（经 APP_CONFIG_PATH 喂给 EnvConfig；
 *                        cli-server 下 setForTesting 被守卫拒绝，故走文件配置）
 *
 * 每个请求还可用 ?__scenario=<name> 覆盖场景；对应可选的
 *   <WXPREVIEW_ENV_FILE>.<scenario> 环境文件存在时优先于基础 env 文件
 *   （如 noauth 场景用无 DEBUG_AUTO_LOGIN 的配置文件）。
 */

if (isset($_GET['__ping'])) {
    header('Content-Type: text/plain; charset=utf-8');
    echo 'wxpreview-php-s';
    return true;
}

$scenario = (string) ($_GET['__scenario'] ?? '');
if ($scenario === '' || !preg_match('/^[a-z0-9]+$/', $scenario)) {
    $scenario = (string) getenv('WXPREVIEW_SCENARIO');
    if (!preg_match('/^[a-z0-9]*$/', $scenario) || $scenario === '') {
        $scenario = 'ok';
    }
}

$envFile = (string) getenv('WXPREVIEW_ENV_FILE');
$scopedEnv = $envFile !== '' ? $envFile . '.' . $scenario : '';
if ($scopedEnv !== '' && is_file($scopedEnv)) {
    putenv('APP_CONFIG_PATH=' . $scopedEnv);
} elseif ($envFile !== '' && is_file($envFile)) {
    putenv('APP_CONFIG_PATH=' . $envFile);
}

$root = dirname(__DIR__, 2);
require $root . '/tests/bootstrap.php';
require_once $root . '/tests/unit/support/RecordingFakeDatabase.php';

$openid = 'o_wxpreview_fixture_01';

$fake = new RecordingFakeDatabase(static function (string $sql) use ($scenario, $openid) {
    if (strpos($sql, 'wx_users') !== false) {
        return $scenario === 'inactive' ? null : ['openid' => $openid, 'username' => '测试用户'];
    }
    if (strpos($sql, 'wx_submitted_info') !== false) {
        if ($scenario === 'dbfail') {
            throw new RuntimeException('fixture: forced order lookup failure');
        }
        if ($scenario === 'ok') {
            return [
                'openid' => $openid,
                'pay_district' => '朝阳区',
                'pay_species' => 'DOG',
                'pay_losttime' => '2026-01-01 10:00:00',
                'pay_lostlocation' => '朝阳公园南门',
                'pay_photos' => '[]',
                'order_number' => '20260101000000abcdef01',
            ];
        }
        return null;
    }
    return null;
});
$prop = new ReflectionProperty(Database::class, 'instance');
$prop->setAccessible(true);
$prop->setValue(null, $fake);

// 入口自带 exit；router 内 require 即可（php -S 每请求独立上下文）。
require $root . '/controllers/wxpreview/index.php';
