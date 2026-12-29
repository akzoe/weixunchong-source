<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/core/modules/AdminCollection/AdminCollectionWorkbench.php';
require_once APP_ROOT . '/tests/unit/support/AdminCollectionWorkbenchFakeDatabase.php';

final class AdminCollectionPresentationContractTest extends TestCase
{
    public function testOrderPresentationDefinesFieldsStatusActionsAndSafePayloadOnce(): void
    {
        $base = [
            'id' => 7,
            'voucher_code' => 'VX-7',
            'price' => '12.50',
            'user_phone' => '13812345678',
            'user_openid' => 'secret-openid',
            'plan_type' => 'standard',
            'payment_channel' => 'wechat',
            'purchase_time' => '2026-07-11 10:00:00',
        ];
        $records = [];
        foreach (['pending', 'used', 'expired', 'refunding', 'refunded'] as $index => $status) {
            $records[] = array_merge($base, ['id' => $index + 1, 'status' => $status]);
        }
        $rows = $this->rowsByStatus($this->workbenchRows('orders', $records));
        $pending = $rows['pending'];

        self::assertSame('待核验', $pending['status']['label']);
        self::assertSame(['verify', 'refund'], array_column($pending['actions'], 'key'));
        self::assertSame('138****5678 · 已绑定', $pending['fields']['user']);
        self::assertArrayNotHasKey('user_openid', $pending['action_payload']);
        self::assertArrayNotHasKey('user_phone', $pending['action_payload']);
        foreach (['evidence', 'history', 'risk', 'recommended_action', 'safe_payload'] as $field) {
            self::assertArrayHasKey($field, $pending['decision']);
        }
        self::assertSame('danger-secondary', $pending['actions'][1]['tone']);
        self::assertSame($pending['action_payload'], $pending['decision']['safe_payload']);

        self::assertSame([], $rows['used']['actions']);
        self::assertSame(['refund'], array_column($rows['expired']['actions'], 'key'));
        foreach (['refunding', 'refunded'] as $readonlyStatus) {
            self::assertSame([], $rows[$readonlyStatus]['actions'], $readonlyStatus);
        }
    }

    public function testRefundPresentationDefinesActionMatrixAndDecisionEvidenceOnce(): void
    {
        $base = [
            'voucher_code' => 'RF-9',
            'refund_amount' => '30.00',
            'refund_reason' => '用户申请',
            'created_at' => '2026-07-11 10:00:00',
            'admin_note' => 'private note',
            'original_amount' => '50.00',
            'payment_channel' => 'alipay',
            'approved_by' => 'admin-a',
        ];
        $records = [
            array_merge($base, ['id' => 1, 'status' => 'pending']),
            array_merge($base, ['id' => 2, 'status' => 'failed']),
            array_merge($base, ['id' => 3, 'status' => 'approved', 'refund_no' => 'RF-A', 'retry_count' => 4]),
            array_merge($base, [
                'id' => 4,
                'status' => 'approved',
                'refund_no' => 'RF-A',
                'retry_count' => RefundExecutionService::DEFAULT_MAX_RETRIES,
                'last_error' => RefundExecutionService::EXTERNAL_SUCCESS_MARKER . ' refund_no=RF-A channel=alipay completion=completed',
            ]),
            array_merge($base, ['id' => 5, 'status' => 'completed']),
        ];
        $rows = $this->rowsById($this->workbenchRows('refunds', $records));

        self::assertSame(['reject', 'approve'], array_column($rows[1]['actions'], 'key'));
        self::assertSame(['retry'], array_column($rows[2]['actions'], 'key'));
        self::assertSame(['detail'], array_column($rows[3]['actions'], 'key'));
        self::assertSame(['detail'], array_column($rows[4]['actions'], 'key'));
        self::assertSame(['detail'], array_column($rows[5]['actions'], 'key'));
        $decision = $rows[1];
        foreach (['evidence', 'history', 'risk', 'recommended_action', 'safe_payload'] as $field) {
            self::assertArrayHasKey($field, $decision['decision']);
        }
        self::assertSame('¥50.00', $decision['decision']['evidence']['original_amount']);
        self::assertSame('¥30.00', $decision['decision']['evidence']['refund_amount']);
        self::assertSame('支付宝', $decision['decision']['evidence']['channel']);
        self::assertStringContainsString('admin-a', $decision['decision']['audit_summary']);
        self::assertArrayNotHasKey('approved_by', $decision['action_payload']);
        self::assertArrayNotHasKey('user_openid', $decision['action_payload']);
        self::assertArrayNotHasKey('user_phone', $decision['action_payload']);
    }

    /**
     * #438：证据面板必须把「执行金额」标注为口径明确的执行值。
     * 退款单 refund_amount 即 AdminRefundReview 批准后将发起的金额；与原支付同额时
     * 标注全额执行口径。售后「部分退款」申请会把申请人金额写入 refund_amount
     * （≤原支付），标注须如实区分，不能把部分金额标成全额执行。
     */
    public function testRefundEvidenceLabelsExecutionScopeAndHonestAmountLabel(): void
    {
        $base = [
            'voucher_code' => 'RF-E',
            'refund_reason' => '[全额退款] 计划有变',
            'created_at' => '2026-07-11 10:00:00',
            'original_amount' => '50.00',
            'payment_channel' => 'alipay',
        ];
        $rows = $this->rowsById($this->workbenchRows('refunds', [
            array_merge($base, ['id' => 1, 'status' => 'pending', 'refund_amount' => '50.00']),
            array_merge($base, ['id' => 2, 'status' => 'pending', 'refund_amount' => '30.00']),
        ]));

        $full = $rows[1]['decision']['evidence'];
        self::assertSame('退款（全额执行）', $full['refund_label']);
        self::assertStringContainsString('全额', $full['execution_scope']);
        self::assertStringContainsString('不支持部分退款', $full['execution_scope']);
        self::assertNull($full['partial_claim_hint']);

        $partialAmount = $rows[2]['decision']['evidence'];
        self::assertSame('退款（按申请金额执行）', $partialAmount['refund_label']);
        self::assertStringNotContainsString('全额', $partialAmount['execution_scope']);
        self::assertNull($partialAmount['partial_claim_hint']);
    }

    /**
     * #438：申请原因带部分退款语义时给审核人显式提示。
     * 模式集可枚举、不依赖某一种子行；提示只陈述面板执行口径，不阻断操作。
     */
    public function testRefundEvidenceFlagsPartialClaimSemanticsForManualHandling(): void
    {
        $cases = [
            '[售后] 部分退款：重复下单，多扣了一次钱',
            '[全额退款] 重复下单，请退一半',
            '只需要退差价即可',
            '按 50% 退',
            '退 30 元就行',
            // 「退…部分」家族（PARTIAL_CLAIM_PORTION_PATTERN）：一/小/大等汉字填充。
            '买了两份，退一部分就行',
            '能退部分钱吗',
            '只想退部分款',
            '退一小部分也可以',
            '退大部分就行',
        ];
        $records = [];
        foreach ($cases as $index => $reason) {
            $records[] = [
                'id' => $index + 1,
                'status' => 'pending',
                'voucher_code' => 'RF-P' . $index,
                'refund_amount' => '50.00',
                'original_amount' => '50.00',
                'refund_reason' => $reason,
                'created_at' => '2026-07-11 10:00:00',
            ];
        }
        foreach ($this->workbenchRows('refunds', $records) as $row) {
            $hint = $row['decision']['evidence']['partial_claim_hint'];
            self::assertNotNull($hint, (string) $row['source']['refund_reason']);
            self::assertStringContainsString('人工', $hint);
            self::assertStringContainsString('部分退款', $hint);
        }

        // 申请金额已按部分诉求写入时，提示口径转为「按单载金额执行、先人工核对」。
        $partialRow = $this->workbenchRows('refunds', [[
            'id' => 20, 'status' => 'pending', 'voucher_code' => 'RF-PP',
            'refund_amount' => '30.00', 'original_amount' => '50.00',
            'refund_reason' => '[售后] 部分退款：退 30 元',
            'created_at' => '2026-07-11 10:00:00',
        ]])[0];
        $hint = $partialRow['decision']['evidence']['partial_claim_hint'];
        self::assertNotNull($hint);
        self::assertStringContainsString('人工', (string) $hint);
        self::assertStringNotContainsString('全额执行', (string) $hint);

        // 反例：全额语义与中性描述不触发提示；「这部分」「退全部款项」故意钉住
        // 不过度匹配——裸「部分」太宽，「退全部」无相邻「部分」不属于退…部分家族。
        foreach ([
            '[全额退款] 计划有变',
            '[售后] 全额退款：不养了',
            '用户申请',
            '按原路退回即可',
            '这部分功能用不上，申请全额退款',
            '退全部款项即可',
        ] as $reason) {
            $row = $this->workbenchRows('refunds', [[
                'id' => 99, 'status' => 'pending', 'voucher_code' => 'RF-N',
                'refund_amount' => '50.00', 'original_amount' => '50.00',
                'refund_reason' => $reason, 'created_at' => '2026-07-11 10:00:00',
            ]])[0];
            self::assertNull($row['decision']['evidence']['partial_claim_hint'], $reason);
        }
    }

    public function testCanonicalFilterStatePreservesTicketKeywordStatusAndPagination(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([], 41);
        $collection = (new AdminCollectionWorkbench($db))->orders([
            'status' => 'pending',
            'keyword' => '100%',
            'p' => '3',
            'dt_k' => 'k', 'dt_t' => 't', 'dt_s' => 's',
            'ignored' => 'drop-me',
        ], 20);

        $model = $collection['filter'];
        self::assertSame('pending', $model['status']);
        self::assertSame('100%', $model['keyword']);
        self::assertSame(3, $collection['pagination']['page']);
        self::assertSame(40, $collection['pagination']['offset']);
        self::assertSame('page=orders&status=pending&keyword=100%25&dt_k=k&dt_t=t&dt_s=s&p=', $model['links']['page_base']);
        self::assertStringNotContainsString('ignored', (string) json_encode($model));
        self::assertSame('待核验 · 关键词「100%」 · 41 条 · 第 3 / 3 页', $model['context_label']);
        self::assertSame('page=orders&dt_k=k&dt_t=t&dt_s=s', $model['links']['clear']);
    }

    public function testProgressiveFiltersAreCanonicalAndPreservedInQuery(): void
    {
        $db = new AdminCollectionWorkbenchFakeDatabase([], 4);
        $collection = (new AdminCollectionWorkbench($db))->orders([
            'status' => 'pending', 'keyword' => 'VX',
            'date_from' => '2026-07-01', 'date_to' => '2026-07-12',
            'amount_min' => '10.50', 'amount_max' => '200',
            'channel' => 'alipay', 'subject' => 'masked-subject',
        ], 20);
        $model = $collection['filter'];
        self::assertSame([
            'date_from' => '2026-07-01', 'date_to' => '2026-07-12',
            'amount_min' => '10.50', 'amount_max' => '200.00',
            'channel' => 'alipay', 'subject' => 'masked-subject',
        ], $model['advanced']);
        self::assertStringContainsString('date_from=2026-07-01', $model['links']['status']['pending']);
        self::assertStringContainsString('channel=alipay', $model['links']['status']['pending']);
        self::assertStringContainsString('更多筛选 6 项', $model['context_label']);
    }

    public function testOrderRowGoldenShape(): void
    {
        $order = [
            'id' => 7,
            'status' => 'pending',
            'voucher_code' => 'VX-7',
            'price' => '12.50',
            'user_phone' => '13812345678',
            'user_openid' => 'secret-openid',
            'plan_type' => 'standard',
            'payment_channel' => 'wechat',
            'purchase_time' => '2026-07-11 10:00:00',
        ];
        $row = $this->workbenchRows('orders', [$order])[0];

        $payload = [
            'id' => 7,
            'code' => 'VX-7',
            'amount' => '¥12.50',
            'status' => '待核验',
            'user' => '138****5678',
            'channel' => '微信',
        ];
        self::assertSame([
            'source' => $order,
            'row' => ['id' => 7, 'status' => 'pending'],
            'status' => ['label' => '待核验', 'tone' => 'warning'],
            'fields' => [
                'code' => 'VX-7',
                'amount' => '¥12.50',
                'user' => '138****5678 · 已绑定',
                'plan_channel' => '标准版 · 微信',
                'time' => '2026-07-11 10:00:00',
            ],
            'actions' => [
                ['key' => 'verify', 'label' => '核验', 'tone' => 'primary'],
                ['key' => 'refund', 'label' => '退款', 'tone' => 'danger-secondary'],
            ],
            'action_payload' => $payload,
            'decision' => [
                'evidence' => [
                    'amount' => '¥12.50',
                    'channel' => '微信',
                    'subject' => '138****5678',
                    'binding' => '已绑定',
                ],
                'history' => [
                    ['label' => '购买', 'at' => '2026-07-11 10:00:00'],
                    ['label' => '当前状态', 'at' => '待核验'],
                ],
                'risk' => '直接退款会触发不可撤销的资金动作，需先核对支付渠道与主体。',
                'recommended_action' => '先核验证据；仅在确认不应继续履约时退款。',
                'safe_payload' => $payload,
            ],
        ], $row);
    }

    public function testOrderRowEdgeDefaults(): void
    {
        // 未知状态 + 缺失字段 + 字符串 id → 默认值与类型归一
        $row = $this->workbenchRows('orders', [[
            'id' => '8',
            'status' => 'weird',
        ]])[0];

        self::assertSame(8, $row['row']['id']);
        self::assertSame('weird', $row['row']['status']);
        self::assertSame(['label' => 'weird', 'tone' => 'neutral'], $row['status']);
        self::assertSame(8, $row['action_payload']['id']);
        self::assertSame('', $row['action_payload']['code']);
        self::assertSame('¥0.00', $row['action_payload']['amount']);
        self::assertSame('—', $row['action_payload']['channel']);
        self::assertSame('—', $row['fields']['time']);
        self::assertSame('¥0.00', $row['fields']['amount']);
        self::assertSame('— · —', $row['fields']['plan_channel']);
        $unknownPlan = $this->workbenchRows('orders', [['id' => 10, 'status' => 'pending', 'plan_type' => 'legacy-plan']])[0];
        self::assertSame('legacy-plan · —', $unknownPlan['fields']['plan_channel'], '未知套餐保留原值回退');
        self::assertSame('待绑定', $row['decision']['evidence']['binding']);
        self::assertSame('当前记录没有可执行资金动作。', $row['decision']['risk']);
        self::assertSame('查看状态，无需操作。', $row['decision']['recommended_action']);

        // 完全缺失 id → 0
        $noId = $this->workbenchRows('orders', [['status' => 'pending']])[0];
        self::assertSame(0, $noId['row']['id']);
        self::assertSame(0, $noId['action_payload']['id']);
    }

    public function testExpiredOrderRecommendedAction(): void
    {
        $row = $this->workbenchRows('orders', [[
            'id' => 9, 'status' => 'expired', 'voucher_code' => 'VX-9',
        ]])[0];

        self::assertSame('核对支付凭证后进入退款流程。', $row['decision']['recommended_action']);
        self::assertSame('直接退款会触发不可撤销的资金动作，需先核对支付渠道与主体。', $row['decision']['risk']);
    }

    public function testRefundRowGoldenShape(): void
    {
        $request = [
            'id' => 9,
            'status' => 'pending',
            'voucher_code' => 'RF-9',
            'refund_amount' => '30.00',
            'refund_reason' => '用户申请',
            'created_at' => '2026-07-11 10:00:00',
            'admin_note' => 'note x',
            'original_amount' => '50.00',
            'payment_channel' => 'alipay',
            'approved_by' => 'admin-a',
        ];
        $row = $this->workbenchRows('refunds', [$request])[0];

        $payload = [
            'id' => 9,
            'voucher_code' => 'RF-9',
            'refund_amount' => '30.00',
            'refund_reason' => '用户申请',
            'status' => 'pending',
            'admin_note' => 'note x',
            'created_at' => '2026-07-11 10:00:00',
            'approved_at' => '',
            'refund_time' => '',
            'updated_at' => '',
        ];
        self::assertSame([
            'source' => $request,
            'row' => ['id' => 9, 'status' => 'pending'],
            'status' => ['label' => '待审核', 'tone' => 'warning'],
            'fields' => [
                'code' => 'RF-9',
                'amount' => '¥30.00',
                'reason' => '用户申请',
                'created_at' => '2026-07-11 10:00',
            ],
            'actions' => [
                ['key' => 'reject', 'label' => '拒绝', 'tone' => 'default'],
                ['key' => 'approve', 'label' => '通过', 'tone' => 'primary'],
            ],
            'action_payload' => $payload,
            'decision' => [
                'evidence' => [
                    'original_amount' => '¥50.00',
                    'refund_amount' => '¥30.00',
                    'refund_label' => '退款（按申请金额执行）',
                    'execution_scope' => '按申请单载明金额退款，低于原支付金额',
                    'channel' => '支付宝',
                    'reason' => '用户申请',
                    'partial_claim_hint' => null,
                ],
                'history' => [
                    ['label' => '申请', 'at' => '2026-07-11 10:00:00'],
                ],
                'risk' => '通过后将向原支付渠道发起退款；拒绝会终止本次申请。',
                'recommended_action' => '核对金额、渠道、原因和历史后逐笔决定。',
                'audit_summary' => '最近审核人：admin-a；备注：note x',
                'safe_payload' => $payload,
            ],
        ], $row);
    }

    public function testRefundRowEdgeDefaults(): void
    {
        $row = $this->workbenchRows('refunds', [[
            'id' => '11',
            'status' => 'mystery',
        ]])[0];

        self::assertSame(11, $row['row']['id']);
        self::assertSame(['label' => 'mystery', 'tone' => 'neutral'], $row['status']);
        self::assertSame(11, $row['action_payload']['id']);
        self::assertSame('—', $row['fields']['reason']);
        self::assertSame('—', $row['fields']['created_at']);
        self::assertSame('¥0.00', $row['decision']['evidence']['original_amount']);
        self::assertSame('¥0.00', $row['decision']['evidence']['refund_amount']);
        self::assertSame('—', $row['decision']['evidence']['channel']);
        self::assertSame([], $row['decision']['history']);
        self::assertSame('当前记录为只读结果。', $row['decision']['risk']);
        self::assertSame('查看处理结果与审计记录。', $row['decision']['recommended_action']);
        self::assertSame('尚无人工审核记录', $row['decision']['audit_summary']);
        self::assertSame([['key' => 'detail', 'label' => '详情', 'tone' => 'ghost']], $row['actions']);

        // 完全缺失 id → 0
        $noId = $this->workbenchRows('refunds', [['status' => 'pending']])[0];
        self::assertSame(0, $noId['row']['id']);
        self::assertSame(0, $noId['action_payload']['id']);
    }

    /** @param array<int,array<string,mixed>> $records */
    private function workbenchRows(string $method, array $records): array
    {
        $db = new AdminCollectionWorkbenchFakeDatabase($records, count($records));
        return (new AdminCollectionWorkbench($db))->{$method}([], 20)['rows'];
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function rowsByStatus(array $rows): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            $indexed[(string) $row['source']['status']] = $row;
        }
        return $indexed;
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function rowsById(array $rows): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            $indexed[(int) $row['source']['id']] = $row;
        }
        return $indexed;
    }

    public function testProgressiveFilterMarkupAndTaskResultBarAreSharedByCollections(): void
    {
        foreach (['orders', 'refund'] as $page) {
            $view = (string) file_get_contents(APP_ROOT . '/admin/views/' . $page . '/index.php');
            self::assertStringContainsString('<details class="admin-more-filters"', $view);
            self::assertStringContainsString('更多筛选', $view);
            self::assertStringContainsString('admin-task-bar', $view);
            self::assertStringContainsString('<?= htmlspecialchars($currentTask) ?>', $view);
            self::assertStringContainsString("\$filter['context_label']", $view);
        }
    }

    public function testViewsConsumePresentationRowsWithoutBusinessActionConditions(): void
    {
        foreach (['admin/views/orders/index.php', 'admin/views/refund/index.php'] as $relative) {
            $source = (string) file_get_contents(APP_ROOT . '/' . $relative);
            self::assertStringContainsString("\$collection['rows']", $source, $relative);
            self::assertStringNotContainsString('in_array(' . chr(36) . 'order[' . chr(39) . 'status' . chr(39) . ']', $source, $relative);
            self::assertStringNotContainsString(chr(36) . "requestStatus === 'pending'", $source, $relative);
            self::assertStringNotContainsString(chr(36) . "requestStatus === 'failed'", $source, $relative);
        }
    }

    public function testDesktopAndMobileAdaptersExposeTheSameDecisionInspector(): void
    {
        foreach (['orders', 'refund'] as $page) {
            $source = (string) file_get_contents(APP_ROOT . '/admin/views/' . $page . '/index.php');
            self::assertSame(1, substr_count($source, 'data-decision='), $page . ' 单份卡片应消费 decision payload');
            self::assertStringContainsString('decision-inspector', $source);
        }
    }

    public function testRefundFocusedReviewKeepsOneRecordAndExplicitPreviousNextControls(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/admin/views/refund/index.php');
        $js = (string) file_get_contents(APP_ROOT . '/admin/assets/js/pages/refund.js');
        self::assertStringContainsString('data-focused-review', $view);
        self::assertStringContainsString('data-action="focused-previous"', $view);
        self::assertStringContainsString('data-action="focused-next"', $view);
        self::assertStringContainsString('通过并下一条', $js);
        self::assertStringContainsString('拒绝并下一条', $js);
        self::assertStringContainsString("nextBtn.id = 'reviewNextBtn'", $js);
        self::assertStringNotContainsString('rejectNextBtn', $view . $js);
        self::assertStringNotContainsString('approveNextBtn', $view . $js);
        self::assertStringContainsString('history.replaceState', $js);
        self::assertStringContainsString('scrollY', $js);
        self::assertStringContainsString('focusFocusedRecord', $js);
        self::assertStringNotContainsString('batchReview', $view . $js);
        self::assertStringContainsString('请逐笔核对并审批。返回后可从当前位置继续。', $view);
    }

    public function testShowBatchDeadInterfaceCannotReturn(): void
    {
        foreach (['admin/controllers/RefundController.php', 'admin/views/refund/index.php'] as $relative) {
            self::assertStringNotContainsString('showBatch', (string) file_get_contents(APP_ROOT . '/' . $relative), $relative);
        }
    }

}
