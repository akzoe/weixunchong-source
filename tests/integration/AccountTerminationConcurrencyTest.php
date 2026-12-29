<?php

declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/core/modules/AccountTermination/AccountTerminationLifecycle.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/CheckoutHandoff.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/WechatNotifyHandler.php';
require_once APP_ROOT . '/core/modules/PaymentOperations/AlipayNotifyHandler.php';
require_once APP_ROOT . '/core/modules/VoucherLifecycle/VoucherClaimService.php';
require_once APP_ROOT . '/core/modules/VoucherLifecycle/VoucherService.php';
require_once APP_ROOT . '/core/modules/Submission/SubmissionService.php';
require_once APP_ROOT . '/core/modules/VoucherRefundIntake/VoucherRefundIntake.php';
require_once APP_ROOT . '/controllers/AfterSalesController.php';
require_once APP_ROOT . '/controllers/DraftController.php';
require_once APP_ROOT . '/controllers/UploadController.php';
require_once APP_ROOT . '/core/modules/ImageUpload/ImageUpload.php';

final class AccountTerminationUploadController extends UploadController
{
    public int $uploadCalls = 0;
    private ImageUpload $testUpload;

    public function __construct(Request $request)
    {
        $this->testUpload = new ImageUpload(function (string $objectKey): array {
            $this->uploadCalls++;
            return ['error' => null, 'status' => 200, 'url' => 'https://upload.test/' . $objectKey];
        });
        parent::__construct($request, $this->testUpload);
    }

    /** @return array{error:?string,status:int,url:?string} */
    public function dispatchCapturedOpenid(string $openid): array
    {
        return $this->testUpload->upload(
            'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            'wechat',
            $openid
        );
    }
}

final class AccountTerminationConcurrencyTest extends IntegrationTestCase
{
    private string $suffix;
    private string $openid;
    private string $phone;
    private string $outTradeNo;
    private int $draftId;
    private ?mysqli $blockingConnection = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->suffix = strtoupper(bin2hex(random_bytes(5)));
        $this->openid = 'oTERM_' . $this->suffix;
        $this->phone = '139' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        $this->outTradeNo = 'TERM_' . $this->suffix;

        $appConfig = require APP_ROOT . '/config/app.php';
        View::init($appConfig['view']);

        $now = date('Y-m-d H:i:s');
        $this->db->insert('wx_users', [
            'openid' => $this->openid,
            'username' => '并发注销测试用户',
            'avatar_url' => '',
            'registration_time' => $now,
            'last_visit_time' => $now,
        ]);
        $this->draftId = (int) $this->db->insert('wx_drafts', [
            'user_openid' => $this->openid,
            'pet_type' => 'cat',
            'template_id' => 'default',
            'data' => json_encode(['contact_phone' => $this->phone], JSON_UNESCAPED_UNICODE),
            'preview_image' => null,
            'status' => 'active',
        ]);
        $this->db->insert('wx_payment_intents', [
            'out_trade_no' => $this->outTradeNo,
            'channel' => 'alipay',
            'amount' => 138.00,
            'plan_type' => 'standard',
            'phone' => $this->phone,
            'owner_openid' => $this->openid,
            'draft_id' => null,
            'status' => 'created',
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->blockingConnection instanceof mysqli) {
            @$this->blockingConnection->rollback();
            @$this->blockingConnection->close();
            $this->blockingConnection = null;
        }
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 50');
        $this->db->executeTestSql('DELETE FROM wx_refund_requests WHERE voucher_code LIKE ?', ['TERM' . $this->suffix . '%']);
        $this->db->executeTestSql('DELETE FROM wx_pending_vouchers WHERE out_trade_no = ?', [$this->outTradeNo]);
        $this->db->executeTestSql('DELETE FROM wx_voucher WHERE out_trade_no = ?', [$this->outTradeNo]);
        $this->db->executeTestSql('DELETE FROM wx_payment_intents WHERE out_trade_no = ?', [$this->outTradeNo]);
        $this->db->executeTestSql('DELETE FROM wx_payment_intents WHERE out_trade_no = ?', ['TERM_NEW_' . $this->suffix]);
        $this->db->executeTestSql('DELETE FROM wx_drafts WHERE id = ?', [$this->draftId]);
        $this->db->executeTestSql('DELETE FROM wx_users WHERE openid = ?', [$this->openid]);
        parent::tearDown();
    }

    public function testCallbackCommitBeforeTerminationForcesCommitTimeBlocker(): void
    {
        $created = $this->createAlipayVoucher('CALLBACK_FIRST_' . $this->suffix);
        self::assertTrue($created['success']);

        $termination = (new AccountTerminationLifecycle($this->db))->terminate($this->openid);

        self::assertSame('blocked', $termination->state());
        self::assertSame('/app/orders?status=pending_use', $termination->fixUrl());
        $user = $this->db->getRow('SELECT username FROM wx_users WHERE openid = ?', [$this->openid]);
        self::assertSame('并发注销测试用户', $user['username'] ?? null);
    }

    public function testResolvedIntentTerminationPreservesSanitizedAuditAndLateReplayAddsNoIdentity(): void
    {
        $created = $this->createAlipayVoucher('RESOLVED_BEFORE_TERM_' . $this->suffix);
        self::assertTrue($created['success']);
        $this->db->update('wx_voucher', ['status' => 'used'], 'out_trade_no = ?', [$this->outTradeNo]);
        $auditTransactionId = 'PROCESSED_AUDIT_' . $this->suffix;
        $this->db->insert('wx_pending_vouchers', [
            'transaction_id' => $auditTransactionId,
            'out_trade_no' => $this->outTradeNo,
            'openid' => $this->openid,
            'amount' => 138,
            'source' => 'alipay',
            'callback_data' => json_encode([
                'openid' => $this->openid,
                'buyer_id' => 'buyer-identity',
                'user_phone' => $this->phone,
            ], JSON_UNESCAPED_UNICODE),
            'status' => 'processed',
        ]);

        $termination = (new AccountTerminationLifecycle($this->db))->terminate($this->openid);
        self::assertTrue($termination->isTerminated());

        $intent = $this->db->getRow(
            'SELECT phone, owner_openid, draft_id FROM wx_payment_intents WHERE out_trade_no = ?',
            [$this->outTradeNo]
        );
        self::assertSame('', (string) ($intent['phone'] ?? null));
        self::assertSame($this->openid, (string) ($intent['owner_openid'] ?? ''));
        self::assertSame(0, (int) ($intent['draft_id'] ?? 0));
        $audit = $this->db->getRow(
            'SELECT openid, status, callback_data FROM wx_pending_vouchers WHERE transaction_id = ?',
            [$auditTransactionId]
        );
        self::assertIsArray($audit);
        self::assertSame('processed', (string) ($audit['status'] ?? ''));
        self::assertSame('', (string) ($audit['openid'] ?? ''));
        $auditCallback = json_decode((string) ($audit['callback_data'] ?? ''), true);
        self::assertSame('', (string) ($auditCallback['openid'] ?? ''));
        self::assertSame('', (string) ($auditCallback['buyer_id'] ?? ''));
        self::assertSame('', (string) ($auditCallback['user_phone'] ?? ''));

        $replayed = $this->createAlipayVoucher('REPLAY_AFTER_TERM_' . $this->suffix);
        self::assertTrue(!empty($replayed['success']) || !empty($replayed['is_reprint']));

        $voucher = $this->db->getRow(
            'SELECT user_openid, user_phone, draft_id FROM wx_voucher WHERE out_trade_no = ?',
            [$this->outTradeNo]
        );
        self::assertIsArray($voucher);
        self::assertSame($this->openid, (string) ($voucher['user_openid'] ?? ''));
        self::assertSame('', (string) ($voucher['user_phone'] ?? ''));
        self::assertSame(0, (int) ($voucher['draft_id'] ?? 0));
        $count = $this->db->getRow('SELECT COUNT(*) AS c FROM wx_voucher WHERE out_trade_no = ?', [$this->outTradeNo]);
        self::assertSame(1, (int) ($count['c'] ?? 0));
    }

    public function testCallbackFirstOpenTransactionMakesTerminationFailClosedThenCommittedQueueBlocks(): void
    {
        $conn = $this->blockingConnection();
        $conn->begin_transaction();
        $this->rawExecute(
            $conn,
            'SELECT openid FROM wx_users WHERE openid = ? FOR UPDATE',
            [$this->openid]
        );
        $this->rawExecute(
            $conn,
            "INSERT INTO wx_pending_vouchers (transaction_id, out_trade_no, openid, amount, source, callback_data, retry_count, last_error, status) VALUES (?, ?, ?, 138, 'wechat_pay', ?, 0, 'held callback', 'pending')",
            [
                'HELD_CALLBACK_' . $this->suffix,
                $this->outTradeNo,
                $this->openid,
                json_encode([
                    'openid' => $this->openid,
                    'attach' => 'p=' . $this->phone . '&d=' . $this->draftId,
                ], JSON_UNESCAPED_UNICODE),
            ]
        );
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 1');

        $started = microtime(true);
        $blockedAttempt = (new AccountTerminationLifecycle($this->db))->terminate($this->openid);
        $elapsed = microtime(true) - $started;

        self::assertSame('unavailable', $blockedAttempt->state());
        self::assertGreaterThanOrEqual(0.8, $elapsed, 'termination must actually wait on the callback-held account row');
        self::assertLessThan(5.0, $elapsed, 'lock wait must fail closed within the configured timeout');
        self::assertSame('并发注销测试用户', $this->db->getRow(
            'SELECT username FROM wx_users WHERE openid = ?',
            [$this->openid]
        )['username'] ?? null);

        $conn->commit();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 50');
        $final = (new AccountTerminationLifecycle($this->db))->terminate($this->openid);

        self::assertSame('blocked', $final->state());
        self::assertSame('/app/user#account-menu-support', $final->fixUrl());
        $retained = $this->db->getRow(
            'SELECT openid, status FROM wx_pending_vouchers WHERE transaction_id = ?',
            ['HELD_CALLBACK_' . $this->suffix]
        );
        self::assertIsArray($retained);
        self::assertSame($this->openid, (string) ($retained['openid'] ?? ''));
        self::assertSame('pending', (string) ($retained['status'] ?? ''));
    }

    public function testTerminationFirstLockMakesWechatAuditRollbackThenPersistOnlySanitizedEvidence(): void
    {
        $this->holdUncommittedTermination();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 1');
        $transactionId = 'HELD_TERM_WECHAT_' . $this->suffix;
        $rawBody = '<xml><transaction_id>' . $transactionId . '</transaction_id>'
            . '<out_trade_no>' . $this->outTradeNo . '</out_trade_no>'
            . '<openid>' . $this->openid . '</openid><refund_fee>13800</refund_fee>'
            . '<private_note>must-not-persist</private_note></xml>';

        $started = microtime(true);
        try {
            WechatNotifyHandler::recordStopRetryAudit(
                'wechat_pay',
                new RuntimeException('Lock wait timeout while settling callback'),
                $rawBody
            );
            self::fail('audit write must not bypass the uncommitted termination marker');
        } catch (Throwable $e) {
            self::assertStringContainsString('Lock wait timeout', $e->getMessage());
        }
        $elapsed = microtime(true) - $started;
        self::assertGreaterThanOrEqual(0.8, $elapsed);
        self::assertNull($this->db->getRow(
            'SELECT id FROM wx_pending_vouchers WHERE transaction_id = ?',
            [$transactionId]
        ));

        $this->blockingConnection->commit();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 50');
        WechatNotifyHandler::recordStopRetryAudit(
            'wechat_pay',
            new RuntimeException('callback settlement failed'),
            $rawBody
        );

        $row = $this->db->getRow(
            'SELECT openid, callback_data, status FROM wx_pending_vouchers WHERE transaction_id = ?',
            [$transactionId]
        );
        self::assertSame('', (string) ($row['openid'] ?? ''));
        self::assertSame('failed', (string) ($row['status'] ?? ''));
        $callback = json_decode((string) ($row['callback_data'] ?? ''), true);
        self::assertSame(hash('sha256', $rawBody), $callback['raw_body_sha256'] ?? null);
        self::assertStringNotContainsString('must-not-persist', (string) ($row['callback_data'] ?? ''));
    }

    public function testTerminationFirstLockMakesAlipayAuditRollbackThenPersistOnlySanitizedEvidence(): void
    {
        $this->holdUncommittedTermination();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 1');
        $transactionId = 'HELD_TERM_ALIPAY_' . $this->suffix;
        $payload = [
            'trade_no' => $transactionId,
            'out_trade_no' => $this->outTradeNo,
            'buyer_id' => '20881234',
            'buyer_logon_id' => $this->phone,
            'total_amount' => '138.00',
        ];

        $started = microtime(true);
        try {
            AlipayNotifyHandler::recordStopRetryAudit(
                'alipay_pay',
                new RuntimeException('Lock wait timeout while settling callback'),
                $payload
            );
            self::fail('Alipay audit write must wait for the termination lock');
        } catch (Throwable $e) {
            self::assertStringContainsString('Lock wait timeout', $e->getMessage());
        }
        self::assertGreaterThanOrEqual(0.8, microtime(true) - $started);
        self::assertNull($this->db->getRow(
            'SELECT id FROM wx_pending_vouchers WHERE transaction_id = ?',
            [$transactionId]
        ));

        $this->blockingConnection->commit();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 50');
        AlipayNotifyHandler::recordStopRetryAudit(
            'alipay_pay',
            new RuntimeException('callback settlement failed'),
            $payload
        );

        $row = $this->db->getRow(
            'SELECT openid, callback_data, status FROM wx_pending_vouchers WHERE transaction_id = ?',
            [$transactionId]
        );
        self::assertSame('', (string) ($row['openid'] ?? ''));
        self::assertSame('failed', (string) ($row['status'] ?? ''));
        $callback = json_decode((string) ($row['callback_data'] ?? ''), true);
        self::assertSame('', (string) ($callback['buyer_id'] ?? ''));
        self::assertSame('', (string) ($callback['buyer_logon_id'] ?? ''));
        self::assertSame($this->outTradeNo, (string) ($callback['out_trade_no'] ?? ''));
    }

    public function testTerminationLockPreventsNewOwnedPaymentIntentBeforeAndAfterCommit(): void
    {
        $newOutTradeNo = 'TERM_NEW_' . $this->suffix;
        $this->holdUncommittedTermination();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 1');

        $started = microtime(true);
        $beforeCommit = (new AccountTerminationCheckoutHandoff())->persistIntent(
            $newOutTradeNo,
            'alipay',
            138.00,
            'standard',
            $this->phone,
            $this->openid,
            null
        );
        self::assertFalse($beforeCommit, 'root must fail closed while termination owns the account lock');
        self::assertGreaterThanOrEqual(0.8, microtime(true) - $started);
        self::assertNull($this->db->getRow(
            'SELECT id FROM wx_payment_intents WHERE out_trade_no = ?',
            [$newOutTradeNo]
        ));

        $this->blockingConnection->commit();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 50');

        $afterCommit = (new AccountTerminationCheckoutHandoff())->persistIntent(
            $newOutTradeNo,
            'alipay',
            138.00,
            'standard',
            $this->phone,
            $this->openid,
            null
        );
        self::assertFalse($afterCommit, 'root must fail closed after the account is deleted');
        self::assertNull($this->db->getRow(
            'SELECT id FROM wx_payment_intents WHERE out_trade_no = ?',
            [$newOutTradeNo]
        ));
    }

    public function testCallbackRetriesWhenDurableIntentOwnerAppearsAfterSnapshot(): void
    {
        self::assertTrue(function_exists('proc_open'), 'integration runtime must provide proc_open');
        $outTradeNo = 'TERM_NEW_' . $this->suffix;
        $this->db->insert('wx_payment_intents', [
            'out_trade_no' => $outTradeNo,
            'channel' => 'alipay',
            'amount' => 138.00,
            'plan_type' => 'standard',
            'phone' => $this->phone,
            'owner_openid' => null,
            'draft_id' => null,
            'status' => 'created',
        ]);

        $control = $this->blockingConnection();
        $control->begin_transaction();
        $this->rawExecute($control, 'SELECT openid FROM wx_users WHERE openid = ? FOR UPDATE', [$this->openid]);
        $this->rawExecute(
            $control,
            'UPDATE wx_payment_intents SET owner_openid = ? WHERE out_trade_no = ?',
            [$this->openid, $outTradeNo]
        );

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = proc_open([
            PHP_BINARY,
            APP_ROOT . '/tests/tools/account-subject-guard-worker.php',
            $outTradeNo,
        ], $descriptors, $pipes, APP_ROOT);
        self::assertIsResource($process);

        $ready = trim((string) fgets($pipes[1]));
        try {
            @$control->commit();
        } finally {
            fwrite($pipes[0], "CONTINUE\n");
            fclose($pipes[0]);
        }
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        $firstAttempt = json_decode((string) $stdout, true);

        self::assertSame('READY', $ready, 'worker must establish the old intent snapshot before owner commit');
        self::assertSame(0, $exitCode, (string) $stderr);
        self::assertFalse((bool) ($firstAttempt['success'] ?? true));
        self::assertSame(AccountSubjectWriteGuard::SUBJECT_CHANGED, $firstAttempt['error'] ?? null);

        $this->db->beginTransaction();
        try {
            $retry = (new AccountSubjectWriteGuard($this->db))->lockVoucherCreationSubject(
                '',
                $this->phone,
                $outTradeNo
            );
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
        }
        self::assertSame($this->openid, $retry['openid']);
        self::assertFalse($retry['suppress_identity']);
    }

    public function testTerminationFirstPreventsStaleDraftSaveBeforeAndAfterCommit(): void
    {
        $this->holdUncommittedTermination();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 1');
        $this->bootDraftRequest('/app/api/draft/save', [
            'pet_type' => 'cat',
            'template_id' => 'default',
            'data' => json_encode([
                'pet_name' => '注销后不得保存',
                'contact_phone' => $this->phone,
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $started = microtime(true);
        $blocked = (new DraftController(new Request()))->save([]);
        $blockedPayload = $this->decodeJsonResponse($blocked);
        self::assertGreaterThanOrEqual(0.8, microtime(true) - $started, json_encode($blockedPayload));
        self::assertSame(0, (int) ($blockedPayload['success'] ?? -1));

        $this->blockingConnection->commit();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 50');
        $this->bootDraftRequest('/app/api/draft/save', [
            'pet_type' => 'cat',
            'template_id' => 'default',
            'data' => json_encode([
                'pet_name' => '注销后不得保存',
                'contact_phone' => $this->phone,
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $afterCommit = (new DraftController(new Request()))->save([]);
        $afterCommitPayload = $this->decodeJsonResponse($afterCommit);

        self::assertSame(0, (int) ($afterCommitPayload['success'] ?? -1), json_encode($afterCommitPayload));
        $rows = $this->db->getAll(
            'SELECT status, data FROM wx_drafts WHERE user_openid = ? ORDER BY id',
            [$this->openid]
        );
        self::assertCount(1, $rows);
        self::assertSame('deleted', (string) ($rows[0]['status'] ?? ''));
        self::assertSame('{}', (string) ($rows[0]['data'] ?? ''));
    }

    public function testTerminationFirstPreventsStalePreviewWriteAndFileGeneration(): void
    {
        $pattern = APP_ROOT . '/upload/previews/' . $this->draftId . '_*.jpg';
        $before = glob($pattern) ?: [];
        $this->holdUncommittedTermination();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 1');
        $this->bootDraftRequest('/app/api/draft/preview', ['draft_id' => $this->draftId]);

        $started = microtime(true);
        $blocked = (new DraftController(new Request()))->preview([]);
        $blockedPayload = $this->decodeJsonResponse($blocked);
        self::assertGreaterThanOrEqual(0.8, microtime(true) - $started, json_encode($blockedPayload));
        self::assertSame(0, (int) ($blockedPayload['success'] ?? -1));
        self::assertSame($before, glob($pattern) ?: []);

        $this->blockingConnection->commit();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 50');
        $this->bootDraftRequest('/app/api/draft/preview', ['draft_id' => $this->draftId]);
        $afterCommit = (new DraftController(new Request()))->preview([]);

        self::assertSame(0, (int) ($this->decodeJsonResponse($afterCommit)['success'] ?? -1));
        self::assertSame($before, glob($pattern) ?: []);
        $draft = $this->db->getRow(
            'SELECT status, preview_image FROM wx_drafts WHERE id = ?',
            [$this->draftId]
        );
        self::assertSame('deleted', (string) ($draft['status'] ?? ''));
        self::assertTrue(($draft['preview_image'] ?? null) === null || (string) $draft['preview_image'] === '');
    }

    public function testTerminationFirstPreventsStaleVoucherClaimBeforeAndAfterCommit(): void
    {
        $voucherCode = 'XC' . substr($this->suffix, 0, 8);
        $token = 'termination-claim-' . strtolower($this->suffix);
        $this->db->insert('wx_voucher', [
            'voucher_code' => $voucherCode,
            'user_openid' => null,
            'plan_type' => 'standard',
            'price' => 138.00,
            'status' => 'pending',
            'purchase_time' => date('Y-m-d H:i:s'),
            'expire_time' => date('Y-m-d H:i:s', time() + 86400),
            'wx_transaction_id' => 'TERM_CLAIM_' . $this->suffix,
            'out_trade_no' => $this->outTradeNo,
            'source' => 'alipay',
            'claim_token_hash' => hash('sha256', $token),
        ]);

        $this->holdUncommittedTermination();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 1');
        $started = microtime(true);
        $blocked = VoucherClaimService::claim($voucherCode, $token, $this->openid);

        self::assertGreaterThanOrEqual(0.8, microtime(true) - $started, json_encode($blocked));
        self::assertFalse($blocked['success']);
        self::assertSame(VoucherClaimService::REASON_DB_ERROR, $blocked['reason']);

        $this->blockingConnection->commit();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 50');
        $afterCommit = VoucherClaimService::claim($voucherCode, $token, $this->openid);

        self::assertFalse($afterCommit['success']);
        self::assertSame(VoucherClaimService::REASON_DB_ERROR, $afterCommit['reason']);
        $voucher = $this->db->getRow(
            'SELECT user_openid, claim_token_hash FROM wx_voucher WHERE voucher_code = ?',
            [$voucherCode]
        );
        self::assertTrue(($voucher['user_openid'] ?? null) === null || (string) $voucher['user_openid'] === '');
        self::assertSame(hash('sha256', $token), (string) ($voucher['claim_token_hash'] ?? ''));
    }

    public function testTerminationFirstPreventsStaleAftersalesPiiBeforeAndAfterCommit(): void
    {
        $orderNumber = date('YmdHis') . strtolower(substr($this->suffix, 0, 8));
        $this->db->insert('wx_submitted_info', [
            'order_number' => $orderNumber,
            'openid' => $this->openid,
            'pay_time_stamp' => time(),
            'trade_state' => 'SUCCESS',
            'pay_plan' => 138.00,
            'pay_petname' => '并发测试宠物',
            'pay_number' => $this->phone,
            'pay_species' => 'cat',
            'pay_photos' => '[]',
            'pay_content' => '',
            'order_state' => 'USING',
            'aftersales_state' => AftersalesState::NOT_APPLIED,
            'submit_time' => date('Y-m-d H:i:s'),
        ]);

        $this->holdUncommittedTermination();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 1');
        $this->bootAftersalesRequest($orderNumber);
        $started = microtime(true);
        (new AfterSalesController(new Request()))->apply();

        self::assertGreaterThanOrEqual(0.8, microtime(true) - $started);
        $blockedOrder = $this->db->getRow(
            'SELECT aftersales_state, aftersales_contact_phone, aftersales_description FROM wx_submitted_info WHERE order_number = ?',
            [$orderNumber]
        );
        self::assertSame(AftersalesState::NOT_APPLIED, (string) ($blockedOrder['aftersales_state'] ?? ''));
        self::assertSame('', (string) ($blockedOrder['aftersales_contact_phone'] ?? ''));
        self::assertSame('', (string) ($blockedOrder['aftersales_description'] ?? ''));

        $this->blockingConnection->commit();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 50');
        $this->bootAftersalesRequest($orderNumber);
        (new AfterSalesController(new Request()))->apply();

        $afterCommitOrder = $this->db->getRow(
            'SELECT aftersales_state, aftersales_contact_phone, aftersales_description FROM wx_submitted_info WHERE order_number = ?',
            [$orderNumber]
        );
        self::assertSame(AftersalesState::NOT_APPLIED, (string) ($afterCommitOrder['aftersales_state'] ?? ''));
        self::assertSame('', (string) ($afterCommitOrder['aftersales_contact_phone'] ?? ''));
        self::assertSame('', (string) ($afterCommitOrder['aftersales_description'] ?? ''));
    }

    public function testUncommittedTerminationBlocksPendingVoucherRefundIntake(): void
    {
        $created = VoucherService::createVoucher(
            $this->openid,
            138.00,
            'TERM_REF_' . $this->suffix,
            'alipay',
            $this->outTradeNo . '_REF',
            null,
            $this->phone,
            []
        );
        self::assertTrue($created['success'], '前置：待退款卡券应创建成功');
        $code = (string) $created['voucher_code'];

        $this->holdUncommittedAccountRowLock();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 1');
        $started = microtime(true);
        $blocked = (new VoucherRefundIntake($this->db))->submitFullRefund(
            $code,
            $this->openid,
            $this->phone,
            '并发退款测试原因足够长用于锁序验证'
        );
        self::assertGreaterThanOrEqual(
            0.8,
            microtime(true) - $started,
            json_encode(['accepted' => $blocked->isAccepted(), 'message' => $blocked->publicMessage()])
        );
        self::assertFalse($blocked->isAccepted());

        $pendingRow = $this->db->getRow('SELECT status FROM wx_voucher WHERE voucher_code = ?', [$code]);
        self::assertSame(VoucherStatus::PENDING, $pendingRow['status'] ?? null);

        $this->blockingConnection->commit();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 50');
        $accepted = (new VoucherRefundIntake($this->db))->submitFullRefund(
            $code,
            $this->openid,
            $this->phone,
            '并发退款测试原因足够长用于锁序验证'
        );
        self::assertTrue($accepted->isAccepted(), $accepted->publicMessage() ?? 'refund intake should succeed after lock release');
    }

    public function testUncommittedTerminationBlocksRedeemAccountLock(): void
    {
        $created = VoucherService::createVoucher(
            $this->openid,
            138.00,
            'TERM_RDM_' . $this->suffix,
            'alipay',
            $this->outTradeNo . '_RDM',
            null,
            $this->phone,
            []
        );
        self::assertTrue($created['success'], '前置：待核销卡券应创建成功');
        $code = (string) $created['voucher_code'];

        $this->holdUncommittedAccountRowLock();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 1');
        $this->bootRedeemRequest($code);
        $started = microtime(true);
        $failed = false;
        try {
            SubmissionService::redeemVoucher($this->openid, new Request());
        } catch (Exception $e) {
            $failed = true;
        }
        self::assertTrue($failed, 'redeem must fail closed while termination lock is held');
        self::assertGreaterThanOrEqual(0.8, microtime(true) - $started);

        $pendingRow = $this->db->getRow('SELECT status FROM wx_voucher WHERE voucher_code = ?', [$code]);
        self::assertSame(VoucherStatus::PENDING, $pendingRow['status'] ?? null);

        $this->blockingConnection->commit();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 50');
        $this->bootRedeemRequest($code);
        $result = SubmissionService::redeemVoucher($this->openid, new Request());
        self::assertTrue($result['success'], $result['message'] ?? 'redeem should succeed after lock release');
    }

    public function testTerminationFirstPreventsAuthenticatedUploadBeforeAndAfterCommit(): void
    {
        $this->holdUncommittedTermination();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 1');
        $this->bootUploadRequest();
        $controller = new AccountTerminationUploadController(new Request());

        $started = microtime(true);
        $blocked = $controller->image();
        $blockedPayload = $this->decodeJsonResponse($blocked);

        self::assertGreaterThanOrEqual(0.8, microtime(true) - $started, json_encode($blockedPayload));
        self::assertSame(0, $controller->uploadCalls);
        self::assertSame(0, (int) ($blockedPayload['success'] ?? -1));

        $this->blockingConnection->commit();
        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 50');
        $this->bootUploadRequest();
        $afterCommitController = new AccountTerminationUploadController(new Request());
        $afterCommit = $afterCommitController->image();

        self::assertSame(0, $afterCommitController->uploadCalls);
        self::assertSame(0, (int) ($this->decodeJsonResponse($afterCommit)['success'] ?? -1));
    }

    public function testTerminationBetweenIdentityCaptureAndUploadDispatchIsBlocked(): void
    {
        $this->bootUploadRequest();
        $capturedOpenid = Auth::getCurrentOpenId();
        self::assertSame($this->openid, $capturedOpenid);

        $this->holdUncommittedTermination();
        $this->blockingConnection->commit();

        $controller = new AccountTerminationUploadController(new Request());
        $result = $controller->dispatchCapturedOpenid((string) $capturedOpenid);

        self::assertSame(0, $controller->uploadCalls);
        self::assertSame(500, $result['status']);
        self::assertSame('图片上传失败，请稍后重试', $result['error']);
        self::assertNull($result['url']);
    }

    public function testRealLifecycleSerializesStaleDraftSaveAndCommitsBeforeRetry(): void
    {
        self::assertTrue(function_exists('proc_open'), 'integration runtime must provide proc_open');
        $this->db->executeTestSql('DELETE FROM wx_payment_intents WHERE out_trade_no = ?', [$this->outTradeNo]);

        $control = $this->blockingConnection();
        $control->begin_transaction();
        $this->rawExecute($control, 'SELECT id FROM wx_drafts WHERE id = ? FOR UPDATE', [$this->draftId]);

        $command = [
            PHP_BINARY,
            APP_ROOT . '/tests/tools/account-termination-worker.php',
            $this->openid,
        ];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = proc_open($command, $descriptors, $pipes, APP_ROOT);
        self::assertIsResource($process);
        fclose($pipes[0]);

        $accountLocked = false;
        $blockedPayload = [];
        $elapsed = 0.0;
        try {
            $accountLocked = $this->waitForLifecycleDraftWait($control);
            $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 1');
            $this->bootDraftRequest('/app/api/draft/save', [
                'pet_type' => 'cat',
                'template_id' => 'default',
                'data' => json_encode([
                    'pet_name' => '真实 lifecycle 后不得保存',
                    'contact_phone' => $this->phone,
                ], JSON_UNESCAPED_UNICODE),
            ]);
            $started = microtime(true);
            $blockedPayload = $this->decodeJsonResponse((new DraftController(new Request()))->save([]));
            $elapsed = microtime(true) - $started;
        } finally {
            @$control->commit();
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        $workerResult = json_decode((string) $stdout, true);

        self::assertTrue($accountLocked, 'real lifecycle worker must hold the account row before stale save');
        self::assertGreaterThanOrEqual(0.8, $elapsed, json_encode($blockedPayload));
        self::assertSame(0, (int) ($blockedPayload['success'] ?? -1));
        self::assertSame(0, $exitCode, (string) $stderr);
        self::assertSame('terminated', (string) ($workerResult['state'] ?? ''));

        $this->db->executeTestSql('SET SESSION innodb_lock_wait_timeout = 50');
        $this->bootDraftRequest('/app/api/draft/save', [
            'pet_type' => 'cat',
            'template_id' => 'default',
            'data' => json_encode([
                'pet_name' => '真实 lifecycle 提交后不得保存',
                'contact_phone' => $this->phone,
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $afterCommit = $this->decodeJsonResponse((new DraftController(new Request()))->save([]));
        self::assertSame(0, (int) ($afterCommit['success'] ?? -1), json_encode($afterCommit));

        $draft = $this->db->getRow('SELECT status, data FROM wx_drafts WHERE id = ?', [$this->draftId]);
        self::assertSame('deleted', (string) ($draft['status'] ?? ''));
        self::assertSame('{}', (string) ($draft['data'] ?? ''));
    }

    /** @return array<string,mixed> */
    private function createAlipayVoucher(string $transactionId): array
    {
        return VoucherService::createVoucher(
            '',
            138.00,
            $transactionId,
            'alipay',
            $this->outTradeNo,
            null,
            $this->phone,
            []
        );
    }

    private function holdUncommittedTermination(): void
    {
        $conn = $this->blockingConnection();
        $conn->begin_transaction();
        $this->rawExecute($conn, 'SELECT openid FROM wx_users WHERE openid = ? FOR UPDATE', [$this->openid]);
        $this->rawExecute($conn, 'SELECT id FROM wx_drafts WHERE user_openid = ? ORDER BY id FOR UPDATE', [$this->openid]);
        $this->rawExecute($conn, 'SELECT id FROM wx_payment_intents WHERE owner_openid = ? ORDER BY id FOR UPDATE', [$this->openid]);
        $this->rawExecute($conn, "UPDATE wx_users SET username = '已注销', avatar_url = '' WHERE openid = ?", [$this->openid]);
        $this->rawExecute($conn, "UPDATE wx_drafts SET status = 'deleted', data = '{}' WHERE id = ?", [$this->draftId]);
        $this->rawExecute(
            $conn,
            "UPDATE wx_payment_intents SET phone = '' WHERE out_trade_no = ?",
            [$this->outTradeNo]
        );
    }

    private function holdUncommittedAccountRowLock(): void
    {
        $conn = $this->blockingConnection();
        $conn->begin_transaction();
        $this->rawExecute($conn, 'SELECT openid FROM wx_users WHERE openid = ? FOR UPDATE', [$this->openid]);
    }

    /** @param array<string,mixed> $payload */
    private function bootDraftRequest(string $uri, array $payload): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_GET = [];
        $_SESSION = ['OPENID' => $this->openid];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['REMOTE_ADDR'] = '10.77.' . random_int(1, 254) . '.' . random_int(1, 254);
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger PHPUnit termination race';
        $_POST = array_merge($payload, ['csrf_token' => CsrfProtection::refreshToken()]);
    }

    private function bootAftersalesRequest(string $orderNumber): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_GET = ['order_number' => $orderNumber];
        $_SESSION = ['OPENID' => $this->openid];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/aftersales/apply?order_number=' . $orderNumber;
        $_SERVER['REMOTE_ADDR'] = '10.78.' . random_int(1, 254) . '.' . random_int(1, 254);
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger PHPUnit termination race';
        $_POST = [
            'aftersales_issue_type' => ['信息填写错误'],
            'aftersales_contact_phone' => '13800138000',
            'aftersales_description' => '注销旧请求不得写入的售后描述',
            'aftersales_request_type' => '尽快与我联系',
            'csrf_token' => CsrfProtection::refreshToken(),
        ];
    }

    private function bootUploadRequest(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_GET = [];
        $_SESSION = ['OPENID' => $this->openid];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/upload/image';
        $_SERVER['REMOTE_ADDR'] = '10.79.' . random_int(1, 254) . '.' . random_int(1, 254);
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger PHPUnit termination race';
        $_POST = [
            'imgbase64' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            'csrf_token' => CsrfProtection::refreshToken(),
        ];
    }

    private function bootRedeemRequest(string $voucherCode): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_GET = [];
        $_SESSION = ['OPENID' => $this->openid];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/app/orders';
        $_SERVER['REMOTE_ADDR'] = '10.80.' . random_int(1, 254) . '.' . random_int(1, 254);
        $_SERVER['HTTP_USER_AGENT'] = 'MicroMessenger PHPUnit termination race';
        $_POST = [
            'voucher_code' => $voucherCode,
            'species' => 'cat',
            'phone' => $this->phone,
            'contact_phone' => $this->phone,
            'pet_name' => '并发核销测试',
            'lost_area' => '广东省深圳市',
            'lost_location' => '南山区测试路1号',
            'lost_time' => date('Y-m-d H:i:s', strtotime('-2 days')),
            'pet_feature' => '左耳有标记',
            'photos' => ['https://www.weixunchong.com/app/upload/pet.jpg'],
            'csrf_token' => CsrfProtection::refreshToken(),
        ];
    }

    /** @return array<string,mixed> */
    private function decodeJsonResponse(Response $response): array
    {
        $property = wxc_test_accessible((new ReflectionClass($response))->getProperty('content'));
        $content = (string) $property->getValue($response);
        $decoded = json_decode($content, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function blockingConnection(): mysqli
    {
        if ($this->blockingConnection instanceof mysqli) {
            return $this->blockingConnection;
        }

        $this->blockingConnection = $this->newRawConnection();
        return $this->blockingConnection;
    }

    private function newRawConnection(): mysqli
    {
        $conn = mysqli_init();
        self::assertInstanceOf(mysqli::class, $conn);
        $conn->options(MYSQLI_OPT_CONNECT_TIMEOUT, 2);
        $conn->real_connect(
            (string) EnvConfig::get('DB_HOST', '127.0.0.1'),
            (string) (EnvConfig::get('DB_USERNAME') ?? EnvConfig::get('DB_USER', 'root')),
            (string) (EnvConfig::get('DB_PASSWORD') ?? EnvConfig::get('DB_PASS', '')),
            (string) EnvConfig::get('DB_NAME', ''),
            (int) EnvConfig::get('DB_PORT', 3306)
        );
        $conn->set_charset((string) EnvConfig::get('DB_CHARSET', 'utf8mb4'));
        return $conn;
    }

    private function waitForLifecycleDraftWait(mysqli $connection): bool
    {
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $result = $connection->query('SHOW PROCESSLIST');
            if ($result instanceof mysqli_result) {
                while ($row = $result->fetch_assoc()) {
                    $info = (string) ($row['Info'] ?? '');
                    if (strpos($info, 'FROM wx_drafts WHERE user_openid') !== false) {
                        $result->free();
                        return true;
                    }
                }
                $result->free();
            }
            usleep(20000);
        }

        return false;
    }


    /** @param array<int,mixed> $params */
    private function rawExecute(mysqli $conn, string $sql, array $params): void
    {
        $stmt = $conn->prepare($sql);
        self::assertInstanceOf(mysqli_stmt::class, $stmt);
        if ($params !== []) {
            $types = '';
            foreach ($params as $param) {
                $types .= is_int($param) ? 'i' : 's';
            }
            $stmt->bind_param($types, ...$params);
        }
        self::assertTrue($stmt->execute(), $stmt->error);
        if ($stmt->field_count > 0) {
            $stmt->store_result();
        }
        $stmt->close();
    }
}

final class AccountTerminationCheckoutHandoff extends CheckoutHandoff
{
    public function persistIntent(
        string $orderNumber,
        string $method,
        float $price,
        string $planType,
        string $phone,
        string $ownerOpenid,
        ?int $draftId
    ): bool {
        return $this->recordPaymentIntent(
            $orderNumber,
            $method,
            $price,
            $planType,
            $phone,
            $ownerOpenid,
            $draftId
        );
    }
}
