<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/RecordingFakeDatabase.php';

/**
 * POST /order/sync 契约（2026-07-03 订单详情页面组整改）。
 *
 * 三道门此前零单测（仅 integration 覆盖 401）：
 *   1. CSRF + JSON 鉴权 + 主体绑定（openid 绑定查询，防越权同步他人订单）；
 *   2. 幂等：权益状态只进不退（重复/乱序同步不得把 3of3 拉回 1of3）、
 *      同值重放等效、订单状态 upsert 用 insertIgnore 不重复插行；
 *   3. 非法列名拒写（列白名单）。
 */

final class OrderSyncStatusContractTest extends TestCase
{
    private const APP_ROOT = __DIR__ . '/../..';

    // ── 1. 三道门静态契约 ──

    public function testSyncStatusKeepsCsrfAuthAndSubjectBinding(): void
    {
        $src = (string) file_get_contents(self::APP_ROOT . '/controllers/OrderController.php');
        $method = $this->extractMethod($src, 'syncStatus');

        self::assertStringContainsString('CsrfProtection::verifyOrDie()', $method, 'POST /order/sync 须过 CSRF 门');
        self::assertStringContainsString('requireAuthJson()', $method, '须以 JSON 401 拒未登录（POST 接口不得 302）');
        self::assertStringContainsString('InputFilter::validateOrderNumber', $method, '订单号须过格式校验');
        self::assertStringContainsString('OrderBenefitService::syncOrderStatus($orderNumber, $openid)', $method);
    }

    public function testSyncBusinessFlowBelongsToOrderBenefitRoot(): void
    {
        $controller = (string) file_get_contents(self::APP_ROOT . '/controllers/OrderController.php');
        $root = (string) file_get_contents(self::APP_ROOT . '/core/modules/OrderBenefits/OrderBenefitService.php');

        self::assertStringNotContainsString('findSyncSnapshotByOrderNumberAndOpenid', $controller);
        self::assertStringNotContainsString('persistNormalizedOrder', $controller);
        self::assertStringContainsString('public static function syncOrderStatus(string $orderNumber, string $openid): array', $root);
        self::assertStringContainsString('findSyncSnapshotByOrderNumberAndOpenid($orderNumber, $openid)', $root);
        self::assertStringContainsString('self::normalizeSyncSnapshot($row)', $root);
        self::assertStringContainsString('updateNormalizedSnapshot($orderNumber, $openid, $updates)', $root);
        self::assertStringContainsString('persistStatesToDb($db, $orderNumber, $states)', $root);
    }

    // ── 2. 幂等：权益状态只进不退 ──

    public function testPersistStatesRefusesBackwardTransition(): void
    {
        require_once self::APP_ROOT . '/core/modules/OrderBenefits/OrderBenefitService.php';

        $db = new RecordingFakeDatabase(['order_number' => 'ORD1', 'v_page_state' => '3of3']);

        OrderBenefitService::persistStatesToDb($db, 'ORD1', ['v_page_state' => '1of3']);

        self::assertSame([], $db->updates, '3of3 → 1of3 属回退，必须拒写（乱序同步不得倒带进度）');
    }

    public function testPersistStatesSameValueReplayIsIdempotent(): void
    {
        require_once self::APP_ROOT . '/core/modules/OrderBenefits/OrderBenefitService.php';

        $db = new class (['order_number' => 'ORD1', 'v_page_state' => '1of3']) extends RecordingFakeDatabase {
            public string $persisted = '1of3';

            public function getRow($sql, $params = [])
            {
                return ['order_number' => 'ORD1', 'v_page_state' => $this->persisted];
            }

            public function update($table, $data, $where, $whereParams = [])
            {
                if ($table === 'wx_order_status' && $whereParams === ['ORD1'] && isset($data['v_page_state'])) {
                    $this->persisted = (string) $data['v_page_state'];
                }
                return parent::update($table, $data, $where, $whereParams);
            }
        };

        OrderBenefitService::persistStatesToDb($db, 'ORD1', ['v_page_state' => '2of3']);
        self::assertSame('2of3', $db->persisted);

        OrderBenefitService::persistStatesToDb($db, 'ORD1', ['v_page_state' => '2of3']);
        OrderBenefitService::persistStatesToDb($db, 'ORD1', ['v_page_state' => '1of3']);

        self::assertSame('2of3', $db->persisted, '两次同值重放后再尝试倒退不得改写已记录状态');
    }

    public function testPersistStatesSkipsColumnsOutsideWhitelist(): void
    {
        require_once self::APP_ROOT . '/core/modules/OrderBenefits/OrderBenefitService.php';

        $db = new RecordingFakeDatabase(null);

        OrderBenefitService::persistStatesToDb($db, 'ORD1', [
            'order_number' => 'HACKED',
            'v_page_state; DROP TABLE wx_users' => '2of3',
            'v_page_state' => '2of3',
        ]);

        self::assertCount(1, $db->updates);
        self::assertSame(['v_page_state' => '2of3'], $db->updates[0]['data'], '白名单外列名必须被剥除');
    }

    public function testUpsertOrderStatusUsesInsertIgnoreForIdempotency(): void
    {
        require_once self::APP_ROOT . '/core/modules/OrderBenefits/OrderBenefitService.php';

        $db = new RecordingFakeDatabase(null);

        OrderBenefitService::upsertOrderStatus($db, 'ORD1', 1700000000);
        OrderBenefitService::upsertOrderStatus($db, 'ORD1', 1700000000);

        self::assertCount(2, $db->insertIgnores, '重复同步走 insertIgnore（唯一索引兜底），不得裸 insert 撞键');
        self::assertCount(2, $db->updates);
        foreach ($db->insertIgnores as $ins) {
            self::assertSame('wx_order_status', $ins['table']);
            self::assertSame('ORD1', $ins['data']['order_number']);
        }
    }

    /** 从控制器源码抠出单个方法体（简单花括号配平，够用于静态契约） */
    private function extractMethod(string $src, string $name): string
    {
        $pos = strpos($src, 'function ' . $name . '(');
        self::assertNotFalse($pos, "找不到方法 {$name}");
        $brace = strpos($src, '{', $pos);
        $depth = 0;
        for ($i = $brace, $len = strlen($src); $i < $len; $i++) {
            if ($src[$i] === '{') $depth++;
            if ($src[$i] === '}' && --$depth === 0) {
                return substr($src, $pos, $i - $pos + 1);
            }
        }
        self::fail("方法 {$name} 花括号不配平");
    }
}
