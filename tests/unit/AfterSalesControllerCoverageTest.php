<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/controllers/AfterSalesController.php';
require_once __DIR__ . '/support/RecordingFakeDatabase.php';
require_once __DIR__ . '/support/subprocess.php';

/**
 * AfterSalesController::apply() 行为覆盖：
 * - requireAuthRedirect 未登录 → /app/login
 * - inspect 前置：订单号缺失/非法 → 400、订单不存在/越权 → 404、
 *   未支付 → 400、已申请 → 幂等重定向订单详情（HTML 与 JSON 两态）
 * - GET READY → 渲染申请表单（form_values.phone 回填 pay_number）
 * - POST：CSRF（die）→ 传输限流（HTML 429 / JSON 429）→ 主体限流
 *   （HTML 429 / JSON 429）→ submit：
 *   · ACCEPTED 重定向 /app/order?n=（尽快联系无退款单 / 全额退款写 wx_refund_requests /
 *     部分退款金额钳制）
 *   · INVALID_INPUT → 200 表单回填错误
 *   · DUPLICATE_REFUND → 200 提示已有退款单
 *   · 并发态变化：FOR UPDATE 读消失 → 404、已申请 → 幂等重定向、未支付 → 400
 *   · markAftersalesApplied affected=0 → 409 订单状态已变化
 *   · 存储异常 → FAILED → HTML 500 / JSON 500
 *
 * AfterSalesIntake 为 final 且由控制器直接 new（无工厂 seam），
 * 全部经 RecordingFakeDatabase 注入 Database::instance 驱动。
 */
final class AfterSalesControllerCoverageTest extends TestCase
{
    private const OPENID = 'oAsUser00000000000000001';
    private const ORDER_NO = '20260617120000abcdef12';

    protected function setUp(): void
    {
        parent::setUp();
        View::init(['path' => APP_ROOT . '/views', 'layout' => 'layouts/base']);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/app/aftersales/apply';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $_SERVER['HTTP_HOST'] = 'localhost';
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        unset($_SERVER['HTTP_X_REQUESTED_WITH'], $_SERVER['HTTP_ACCEPT']);
        $this->resetEnvDetector();
        $this->injectDb($this->authedFake());
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_SESSION = [];
        $_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';
        unset($_SERVER['HTTP_X_REQUESTED_WITH'], $_SERVER['HTTP_ACCEPT']);
        $this->resetEnvDetector();
        // 清掉主体限流键文件，避免用例间相互污染
        @unlink(wxc_test_rate_limit_dir() . md5('aftersales_apply_' . md5(self::OPENID)) . '.txt');
        parent::tearDown();
    }

    // ---------- 未登录 ----------

    public function testApplyRedirectsAnonymousToLogin(): void
    {
        $_GET['order_number'] = self::ORDER_NO;
        $_SERVER['REQUEST_URI'] = '/app/aftersales/apply?order_number=' . self::ORDER_NO;

        $response = (new AfterSalesController(new Request()))->apply();

        self::assertSame(302, $this->statusOf($response));
        $location = (string) ($this->headersOf($response)['Location'] ?? '');
        self::assertStringStartsWith('/app/login?return=', $location);
        self::assertStringContainsString(rawurlencode('/app/aftersales/apply'), $location);
    }

    // ---------- inspect 前置分支 ----------

    public function testApplyRejectsMissingOrderNumber(): void
    {
        $this->loginAs(self::OPENID);

        $response = (new AfterSalesController(new Request()))->apply();

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('缺少订单信息', $this->bodyOf($response));
    }

    public function testApplyRejectsMalformedOrderNumber(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['order_number'] = 'bad!!';

        $response = (new AfterSalesController(new Request()))->apply();

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('缺少订单信息', $this->bodyOf($response));
    }

    public function testApplyReturns404WhenOrderNotFoundOrNotOwned(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['order_number'] = self::ORDER_NO;
        // wx_submitted_info 查无此行（不存在或属于他人）
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            return strpos($sql, 'wx_users') !== false
                ? ['openid' => self::OPENID, 'username' => '管']
                : null;
        }));

        $response = (new AfterSalesController(new Request()))->apply();

        self::assertSame(404, $this->statusOf($response));
        self::assertStringContainsString('没找到这个订单', $this->bodyOf($response));
    }

    public function testApplyRejectsUnpaidOrder(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['order_number'] = self::ORDER_NO;
        $row = $this->orderRow();
        $row['pay_time_stamp'] = 0;
        $row['trade_state'] = '';
        $this->injectDb($this->fakeWithOrder($row));

        $response = (new AfterSalesController(new Request()))->apply();

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('订单尚未支付', $this->bodyOf($response));
    }

    public function testApplyRejectsPaidManagedDeliveryWithoutWriting(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['order_number'] = self::ORDER_NO;
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_submitted_info') !== false) {
                return [
                    'id' => 9,
                    'order_number' => self::ORDER_NO,
                    'aftersales_state' => 'NOT_APPLIED',
                    'pay_plan' => '138.00',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => 1,
                    'pay_number' => '13800138000',
                ];
            }
            if (strpos($sql, 'wx_pet_deliveries') !== false) {
                return ['status' => PetMaterialDelivery::GENERATING];
            }
            return null;
        }));

        $response = (new AfterSalesController(new Request()))->apply();

        self::assertSame(409, $this->statusOf($response));
        self::assertStringContainsString('请使用本单人工处理', $this->bodyOf($response));
        self::assertStringContainsString('/app/order?n=' . self::ORDER_NO, $this->bodyOf($response));
    }

    public function testApplyRedirectsToOrderWhenAlreadyApplied(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['order_number'] = self::ORDER_NO;
        $row = $this->orderRow();
        $row['aftersales_state'] = 'APPLIED';
        $this->injectDb($this->fakeWithOrder($row));

        $response = (new AfterSalesController(new Request()))->apply();

        // ALREADY_APPLIED + message=null → 幂等重定向订单详情
        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/app/order?n=' . self::ORDER_NO, $this->headersOf($response)['Location'] ?? '');
    }

    public function testApplyGetRendersFormWithPrefilledPhone(): void
    {
        $this->loginAs(self::OPENID);
        $_GET['order_number'] = self::ORDER_NO;
        $this->injectDb($this->fakeWithOrder($this->orderRow()));

        $response = (new AfterSalesController(new Request()))->apply();
        $html = $this->bodyOf($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertStringContainsString('csrf_token', $html);
        self::assertStringContainsString('13800138000', $html); // form_values.phone ← pay_number
        self::assertStringContainsString('信息填写错误', $html); // issueTypes 注入
    }

    // ---------- inspect 前置分支（JSON） ----------

    public function testApplyInvalidOrderReturnsJsonForAjax(): void
    {
        $this->loginAs(self::OPENID);
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';

        $response = (new AfterSalesController(new Request()))->apply();

        self::assertSame(400, $this->statusOf($response));
        self::assertSame('订单号格式无效', $this->jsonOf($response)['message']);
    }

    public function testApplyNotFoundReturnsJsonForAjax(): void
    {
        $this->loginAs(self::OPENID);
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        $_GET['order_number'] = self::ORDER_NO;

        $response = (new AfterSalesController(new Request()))->apply();

        self::assertSame(404, $this->statusOf($response));
        self::assertSame('订单不存在或不属于您', $this->jsonOf($response)['message']);
    }

    public function testApplyUnpaidReturnsJsonForAjax(): void
    {
        $this->loginAs(self::OPENID);
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        $_GET['order_number'] = self::ORDER_NO;
        $row = $this->orderRow();
        $row['pay_time_stamp'] = 0;
        $row['trade_state'] = '';
        $this->injectDb($this->fakeWithOrder($row));

        $response = (new AfterSalesController(new Request()))->apply();

        self::assertSame(400, $this->statusOf($response));
        self::assertSame('订单尚未支付，无法申请售后', $this->jsonOf($response)['message']);
    }

    // ---------- POST：CSRF ----------

    public function testApplyPostRejectsInvalidCsrfInSubprocess(): void
    {
        $orderNo = self::ORDER_NO;
        $result = wxc_test_controller_subprocess(
            'controllers/AfterSalesController.php',
            '(new AfterSalesController(new Request()))->apply()',
            'if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }'
            . '$_SESSION["OPENID"] = "oAsSubproc0000000000001";'
            . '$_SESSION["_last_user_check"] = time();'
            . '$_SERVER["HTTP_USER_AGENT"] = "MicroMessenger/8.0";'
            . '$_GET["order_number"] = ' . var_export($orderNo, true) . ';'
            . '$wxcFake->setRowProvider(static function (string $sql) {'
            . '  if (strpos($sql, "wx_users") !== false) { return ["openid" => "oAsSubproc0000000000001", "username" => "管"]; }'
            . '  if (strpos($sql, "wx_submitted_info") !== false) { return ["id" => 5, "aftersales_state" => "NOT_APPLIED", "pay_plan" => 138.0, "pay_number" => "13800138000", "trade_state" => "SUCCESS", "pay_time_stamp" => 1700000000]; }'
            . '  return null;'
            . '});'
        );

        // 默认 jsonResponse=true → JSON 失败体 + exit
        self::assertStringContainsString('CSRF_INVALID', $result['stdout']);
        self::assertStringNotContainsString('NO-DIE', $result['stdout']);
    }

    // ---------- POST：限流 ----------

    public function testApplyPostTransportRateLimitRenders429Html(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        $controller = new AfterSalesControllerDouble(new Request());
        $controller->rateLimitHit = true;

        $response = $controller->apply();

        self::assertSame(429, $this->statusOf($response));
        self::assertStringContainsString('请求过于频繁，请稍后再试', $this->bodyOf($response));
        self::assertSame([['aftersales_apply', 5, 3600]], $controller->rateLimitCalls);
    }

    public function testApplyPostTransportRateLimitReturnsJsonForAjax(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        $controller = new AfterSalesControllerDouble(new Request());
        $controller->rateLimitHit = true;

        $response = $controller->apply();

        // JSON 路径直接返回限流 Response（不重渲表单）
        self::assertSame(429, $this->statusOf($response));
        self::assertSame('请求过于频繁，请稍后再试', $this->jsonOf($response)['message']);
    }

    public function testApplyPostSubjectRateLimitRenders429Html(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        // 真实 RateLimiter 预耗尽主体维度配额（5/3600）
        for ($i = 0; $i < 5; $i++) {
            RateLimiter::check('aftersales_apply_' . md5(self::OPENID), 5, 3600);
        }

        $response = (new AfterSalesControllerDouble(new Request()))->apply();

        self::assertSame(429, $this->statusOf($response));
        self::assertStringContainsString('申请过于频繁，请稍后再试', $this->bodyOf($response));
    }

    public function testApplyPostSubjectRateLimitReturnsJsonForAjax(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        for ($i = 0; $i < 5; $i++) {
            RateLimiter::check('aftersales_apply_' . md5(self::OPENID), 5, 3600);
        }

        $response = (new AfterSalesControllerDouble(new Request()))->apply();

        self::assertSame(429, $this->statusOf($response));
        self::assertSame('申请过于频繁，请稍后再试', $this->jsonOf($response)['message']);
    }

    // ---------- POST：submit 结果映射 ----------

    public function testApplyPostAcceptedRedirectsToOrder(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        $fake = $this->fakeWithOrder($this->orderRow());
        $this->injectDb($fake);
        // 「尽快与我联系」→ 不创建退款单
        $_POST['aftersales_issue_type'] = ['其他问题'];
        $_POST['aftersales_contact_phone'] = '13912345678';
        $_POST['aftersales_description'] = '海报文案想改一下';
        $_POST['aftersales_request_type'] = '尽快与我联系';

        $response = (new AfterSalesControllerDouble(new Request()))->apply();

        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/app/order?n=' . self::ORDER_NO, $this->headersOf($response)['Location'] ?? '');
        self::assertContains('commit', $fake->calls);
        self::assertSame(1, count($fake->updates));
        self::assertSame('APPLIED', $fake->updates[0]['data']['aftersales_state']);
        self::assertSame(0, count($fake->inserts)); // 无退款单
    }

    public function testApplyPostFullRefundInsertsRefundRequest(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        $fake = $this->fakeWithOrderAndVoucher($this->orderRow(), $this->voucherRow());
        $this->injectDb($fake);
        $_POST['aftersales_issue_type'] = ['重复下单'];
        $_POST['aftersales_contact_phone'] = '13912345678';
        $_POST['aftersales_description'] = '不小心重复购买了';
        $_POST['aftersales_request_type'] = '全额退款';

        $response = (new AfterSalesControllerDouble(new Request()))->apply();

        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/app/order?n=' . self::ORDER_NO, $this->headersOf($response)['Location'] ?? '');
        self::assertContains('commit', $fake->calls);
        self::assertSame(1, count($fake->inserts));
        self::assertSame('wx_refund_requests', $fake->inserts[0]['table']);
        self::assertSame(7, $fake->inserts[0]['data']['voucher_id']);
        self::assertSame(138.0, $fake->inserts[0]['data']['refund_amount']);
        self::assertSame('pending', $fake->inserts[0]['data']['status']);
    }

    public function testApplyPostPartialRefundClampsToVoucherPrice(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        $fake = $this->fakeWithOrderAndVoucher($this->orderRow(), $this->voucherRow());
        $this->injectDb($fake);
        $_POST['aftersales_issue_type'] = ['效果不符合预期'];
        $_POST['aftersales_contact_phone'] = '13912345678';
        $_POST['aftersales_description'] = '只想退一部分';
        $_POST['aftersales_request_type'] = '部分退款';
        $_POST['aftersales_request_amount'] = '50';

        $response = (new AfterSalesControllerDouble(new Request()))->apply();

        self::assertSame(302, $this->statusOf($response));
        self::assertSame(1, count($fake->inserts));
        // min(refund 50.00, voucher 138.00) → 50.00
        self::assertSame(50.0, $fake->inserts[0]['data']['refund_amount']);
        self::assertSame('50', (string) $fake->updates[0]['data']['aftersales_partial_amount']);
    }

    public function testApplyPostInvalidInputRendersFormWithErrors(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        $this->injectDb($this->fakeWithOrder($this->orderRow()));
        // 缺 issue_types / phone / description / request_type → 首个字段错误

        $response = (new AfterSalesControllerDouble(new Request()))->apply();
        $html = $this->bodyOf($response);

        self::assertSame(200, $this->statusOf($response));
        self::assertStringContainsString('请选择问题类型', $html);
        $fake = Database::getInstance();
        self::assertSame(0, count($fake->updates)); // 校验失败 → 不写
    }

    public function testApplyPostPartialRefundAbovePaidAmountRejected(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        $this->injectDb($this->fakeWithOrder($this->orderRow()));
        $_POST['aftersales_issue_type'] = ['其他问题'];
        $_POST['aftersales_contact_phone'] = '13912345678';
        $_POST['aftersales_description'] = '退一部分';
        $_POST['aftersales_request_type'] = '部分退款';
        $_POST['aftersales_request_amount'] = '9999';

        $response = (new AfterSalesControllerDouble(new Request()))->apply();

        self::assertSame(200, $this->statusOf($response));
        self::assertStringContainsString('部分退款金额不能超过支付金额', $this->bodyOf($response));
    }

    public function testApplyPostDuplicateRefundRendersNotice(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        // 已有 blocking 退款单 → DUPLICATE_REFUND → inspectionResponse null → 200 表单提示
        $fake = $this->fakeWithOrderAndVoucher($this->orderRow(), $this->voucherRow(), ['id' => 11, 'status' => 'pending']);
        $this->injectDb($fake);
        $_POST['aftersales_issue_type'] = ['其他问题'];
        $_POST['aftersales_contact_phone'] = '13912345678';
        $_POST['aftersales_description'] = '再次申请';
        $_POST['aftersales_request_type'] = '全额退款';

        $response = (new AfterSalesControllerDouble(new Request()))->apply();

        self::assertSame(200, $this->statusOf($response));
        self::assertStringContainsString('已有退款单，请勿重复申请', $this->bodyOf($response));
        self::assertSame(0, count($fake->inserts));
    }

    public function testApplyPostOrderVanishesInSubmitReturns404(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        // 非锁读有订单，FOR UPDATE 读消失 → NOT_FOUND
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_submitted_info') !== false) {
                return strpos($sql, 'FOR UPDATE') !== false ? null : [
                    'id' => 5,
                    'aftersales_state' => 'NOT_APPLIED',
                    'pay_plan' => 138.0,
                    'pay_number' => '13800138000',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => time() - 3600,
                ];
            }
            return null;
        }));
        $_POST['aftersales_issue_type'] = ['其他问题'];
        $_POST['aftersales_contact_phone'] = '13912345678';
        $_POST['aftersales_description'] = 'x';
        $_POST['aftersales_request_type'] = '尽快与我联系';

        $response = (new AfterSalesControllerDouble(new Request()))->apply();

        self::assertSame(404, $this->statusOf($response));
        self::assertStringContainsString('没找到这个订单', $this->bodyOf($response));
    }

    public function testApplyPostAlreadyAppliedInSubmitRedirectsIdempotent(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        // FOR UPDATE 读时已申请 → ALREADY_APPLIED + null → 幂等重定向
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_submitted_info') !== false) {
                $row = [
                    'id' => 5,
                    'aftersales_state' => 'NOT_APPLIED',
                    'pay_plan' => 138.0,
                    'pay_number' => '13800138000',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => time() - 3600,
                ];
                if (strpos($sql, 'FOR UPDATE') !== false) {
                    $row['aftersales_state'] = 'APPLIED';
                }
                return $row;
            }
            return null;
        }));
        $_POST['aftersales_issue_type'] = ['其他问题'];
        $_POST['aftersales_contact_phone'] = '13912345678';
        $_POST['aftersales_description'] = 'x';
        $_POST['aftersales_request_type'] = '尽快与我联系';

        $response = (new AfterSalesControllerDouble(new Request()))->apply();

        self::assertSame(302, $this->statusOf($response));
        self::assertSame('/app/order?n=' . self::ORDER_NO, $this->headersOf($response)['Location'] ?? '');
    }

    public function testApplyPostUnpaidInSubmitReturns400(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        // FOR UPDATE 读时变为未支付 → UNPAID → 400
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_submitted_info') !== false) {
                $row = [
                    'id' => 5,
                    'aftersales_state' => 'NOT_APPLIED',
                    'pay_plan' => 138.0,
                    'pay_number' => '13800138000',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => time() - 3600,
                ];
                if (strpos($sql, 'FOR UPDATE') !== false) {
                    $row['pay_time_stamp'] = 0;
                    $row['trade_state'] = 'REFUND';
                }
                return $row;
            }
            return null;
        }));
        $_POST['aftersales_issue_type'] = ['其他问题'];
        $_POST['aftersales_contact_phone'] = '13912345678';
        $_POST['aftersales_description'] = 'x';
        $_POST['aftersales_request_type'] = '尽快与我联系';

        $response = (new AfterSalesControllerDouble(new Request()))->apply();

        self::assertSame(400, $this->statusOf($response));
        self::assertStringContainsString('订单尚未支付', $this->bodyOf($response));
    }

    public function testApplyPostZeroAffectedRowsReturns409(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        // 乐观锁更新 0 行 → ALREADY_APPLIED + message → 409 订单状态已变化
        $this->injectDb(new AfterSalesZeroUpdateFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_submitted_info') !== false) {
                return [
                    'id' => 5,
                    'aftersales_state' => 'NOT_APPLIED',
                    'pay_plan' => 138.0,
                    'pay_number' => '13800138000',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => time() - 3600,
                ];
            }
            return null;
        }));
        $_POST['aftersales_issue_type'] = ['其他问题'];
        $_POST['aftersales_contact_phone'] = '13912345678';
        $_POST['aftersales_description'] = 'x';
        $_POST['aftersales_request_type'] = '尽快与我联系';

        $response = (new AfterSalesControllerDouble(new Request()))->apply();

        self::assertSame(409, $this->statusOf($response));
        self::assertStringContainsString('订单状态已变化', $this->bodyOf($response));
    }

    public function testApplyPostStorageFailureRenders500Html(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        // FOR UPDATE 读抛异常 → FAILED → 500 页
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_submitted_info') !== false) {
                if (strpos($sql, 'FOR UPDATE') !== false) {
                    throw new RuntimeException('simulated storage failure');
                }
                return [
                    'id' => 5,
                    'aftersales_state' => 'NOT_APPLIED',
                    'pay_plan' => 138.0,
                    'pay_number' => '13800138000',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => time() - 3600,
                ];
            }
            return null;
        }));
        $_POST['aftersales_issue_type'] = ['其他问题'];
        $_POST['aftersales_contact_phone'] = '13912345678';
        $_POST['aftersales_description'] = 'x';
        $_POST['aftersales_request_type'] = '尽快与我联系';

        $response = (new AfterSalesControllerDouble(new Request()))->apply();

        self::assertSame(500, $this->statusOf($response));
        self::assertStringContainsString('售后申请暂未提交', $this->bodyOf($response));
    }

    public function testApplyPostStorageFailureReturnsJson500(): void
    {
        $this->loginAs(self::OPENID);
        $this->readyPost();
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        $this->injectDb(new RecordingFakeDatabase(static function (string $sql) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_submitted_info') !== false) {
                if (strpos($sql, 'FOR UPDATE') !== false) {
                    throw new RuntimeException('simulated storage failure');
                }
                return [
                    'id' => 5,
                    'aftersales_state' => 'NOT_APPLIED',
                    'pay_plan' => 138.0,
                    'pay_number' => '13800138000',
                    'trade_state' => 'SUCCESS',
                    'pay_time_stamp' => time() - 3600,
                ];
            }
            return null;
        }));
        $_POST['aftersales_issue_type'] = ['其他问题'];
        $_POST['aftersales_contact_phone'] = '13912345678';
        $_POST['aftersales_description'] = 'x';
        $_POST['aftersales_request_type'] = '尽快与我联系';

        $response = (new AfterSalesControllerDouble(new Request()))->apply();

        self::assertSame(500, $this->statusOf($response));
        self::assertSame('申请失败，请稍后重试', $this->jsonOf($response)['message']);
    }

    // ---------- helpers ----------

    /** 登录后 POST + 合法 CSRF + order_number + READY 订单的公共前置。 */
    private function readyPost(): void
    {
        $_GET['order_number'] = self::ORDER_NO;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['csrf_token'] = CsrfProtection::refreshToken();
        $this->injectDb($this->fakeWithOrder($this->orderRow()));
    }

    private function loginAs(string $openid): void
    {
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger/8.0.49(0x18003037) iPhone';
        $this->resetEnvDetector();
        $_SESSION['OPENID'] = $openid;
        $_SESSION['_last_user_check'] = time();
    }

    private function resetEnvDetector(): void
    {
        wxc_test_accessible(new ReflectionProperty(EnvDetector::class, 'cached'))->setValue(null, null);
    }

    private function injectDb(RecordingFakeDatabase $fake): void
    {
        wxc_test_accessible(new ReflectionProperty(Database::class, 'instance'))->setValue(null, $fake);
        wxc_test_accessible(new ReflectionProperty(Auth::class, 'db'))->setValue(null, $fake);
    }

    private function authedFake(): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) {
            return strpos($sql, 'wx_users') !== false
                ? ['openid' => self::OPENID, 'username' => '管']
                : null;
        });
    }

    /** 已支付未申请售后的订单快照（inspect/submit 两读同形）。 */
    private function orderRow(): array
    {
        return [
            'id' => 5,
            'aftersales_state' => 'NOT_APPLIED',
            'pay_plan' => 138.0,
            'pay_number' => '13800138000',
            'trade_state' => 'SUCCESS',
            'pay_time_stamp' => time() - 3600,
        ];
    }

    /** @return array<string,mixed> */
    private function voucherRow(): array
    {
        return [
            'id' => 7,
            'voucher_code' => 'VC-AFTER-0001',
            'user_phone' => '',
            'price' => 138.0,
        ];
    }

    private function fakeWithOrder(array $order): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) use ($order) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            return strpos($sql, 'wx_submitted_info') !== false ? $order : null;
        });
    }

    private function fakeWithOrderAndVoucher(array $order, array $voucher, ?array $blocking = null): RecordingFakeDatabase
    {
        return new RecordingFakeDatabase(static function (string $sql) use ($order, $voucher, $blocking) {
            if (strpos($sql, 'wx_users') !== false) {
                return ['openid' => self::OPENID, 'username' => '管'];
            }
            if (strpos($sql, 'wx_submitted_info') !== false) {
                return $order;
            }
            if (strpos($sql, 'wx_refund_requests') !== false) {
                return $blocking;
            }
            if (strpos($sql, 'wx_voucher') !== false) {
                return $voucher;
            }
            return null;
        });
    }

    use ReadsTestResponse;

    /** @return array<string,mixed> */
    private function jsonOf(Response $response): array
    {
        return (array) json_decode($this->bodyOf($response), true);
    }
}

/** rateLimit seam：可控传输维度限流；主体维度仍走真实 RateLimiter。 */
final class AfterSalesControllerDouble extends AfterSalesController
{
    /** @var list<array{0:string,1:int,2:int}> */
    public array $rateLimitCalls = [];
    public bool $rateLimitHit = false;

    protected function rateLimit(string $key, int $limit = 10, int $window = 60): ?Response
    {
        $this->rateLimitCalls[] = [$key, $limit, $window];
        return $this->rateLimitHit ? $this->error('请求过于频繁，请稍后再试', 429) : null;
    }
}

/** markAftersalesApplied affected=0 分支：update 恒返 0 的领域化 fake。 */
final class AfterSalesZeroUpdateFakeDatabase extends RecordingFakeDatabase
{
    public function update($table, $data, $where, $whereParams = [])
    {
        $this->updates[] = ['table' => (string) $table, 'data' => $data, 'where' => (string) $where, 'params' => $whereParams];
        $this->calls[] = 'update:' . (string) $table;
        return 0;
    }
}
