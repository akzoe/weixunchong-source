<?php

/**
 * Single outcome table for the Admin refund review, direct-refund and batch
 * surfaces. Shared semantics live here; surface-specific wording is an
 * explicit column instead of a second copy of the state machine.
 */
final class RefundOutcomeGuidance
{
    public const SCOPE_REVIEW = 'review';
    public const SCOPE_DIRECT = 'direct';
    public const SCOPE_BATCH = 'batch';

    private const BATCH_DEFERRED_NEXT_STEP = '后台继续处理；请按退款号复核后再决定是否重试';

    private const ROWS = [
        'manual_review_required' => [
            'success' => true,
            'outcome' => 'manual-review',
            'next_state' => 'manual-review',
            'message' => '@exec',
            'funds_effect' => '未发起退款，资金未变化',
            'recommended_next_action' => '按人工审核流程核验后处理',
            'audit_event' => ['review' => 'refund_approve_manual_required', 'direct' => 'refund_manual_required'],
            'audit_reason' => '',
            'audit_outcome' => false,
            'audit_channel' => ['review' => true, 'direct' => true],
            'audit_amount' => false,
            'audit_ref' => ['review' => true, 'direct' => false],
            'refund_no' => ['review' => 'auto', 'direct' => 'always'],
            'amount_on_terminal' => false,
        ],
        'gateway_preflight_deferred' => [
            'success' => true,
            'outcome' => 'deferred',
            'next_state' => 'retry',
            'message' => '退款前置校验未通过，后台将自动重试',
            'funds_effect' => '未调用退款渠道，资金未变化',
            'recommended_next_action' => '后台将按退款号自动重试；请先核对当前记录，不要在支付平台手工退款',
            'audit_event' => ['review' => 'refund_approve_preflight_deferred', 'direct' => 'refund_preflight_deferred'],
            'audit_reason' => 'local_preflight',
            'audit_outcome' => false,
            'audit_channel' => false,
            'audit_amount' => false,
            'audit_ref' => ['review' => true, 'direct' => true],
            'refund_no' => ['review' => 'auto', 'direct' => 'always'],
            'amount_on_terminal' => false,
        ],
        'gateway_exception_deferred' => [
            'success' => true,
            'outcome' => 'deferred',
            'next_state' => 'retry',
            'message' => [
                'review' => '已记录批准，退款结果待后台核验',
                'direct' => '退款请求已记录，后台补偿任务将继续处理',
            ],
            'funds_effect' => '退款尚未完成，资金状态待后台重试确认',
            'recommended_next_action' => '等待后台自动重试，不要重复发起退款',
            'audit_event' => ['review' => 'refund_approve_deferred', 'direct' => 'refund_deferred'],
            'audit_reason' => 'gateway_unconfirmed',
            'audit_outcome' => false,
            'audit_channel' => false,
            'audit_amount' => false,
            'audit_ref' => ['review' => true, 'direct' => false],
            'refund_no' => ['review' => 'auto', 'direct' => 'always'],
            'amount_on_terminal' => false,
        ],
        'gateway_success_synced' => [
            'success' => true,
            'outcome' => '@terminal',
            'next_state' => [
                'terminal' => ['review' => 'completed', 'direct' => 'refunded'],
                'pending' => 'refunding',
            ],
            'message' => '@exec',
            'funds_effect' => [
                'terminal' => '退款已完成，资金状态已更新',
                'pending' => '退款已提交，资金结果处理中',
            ],
            'recommended_next_action' => [
                'terminal' => ['review' => '继续审核下一条', 'direct' => '继续处理当前筛选中的下一条订单'],
                'pending' => '等待支付平台回调确认，不要重复发起退款',
            ],
            'audit_event' => ['review' => 'refund_approve', 'direct' => 'refund'],
            'audit_reason' => '',
            'audit_outcome' => false,
            'audit_channel' => ['review' => true, 'direct' => false],
            'audit_amount' => true,
            'audit_ref' => ['review' => true, 'direct' => false],
            'refund_no' => ['review' => 'auto', 'direct' => 'always'],
            'amount_on_terminal' => true,
        ],
        'terminal_sync_deferred' => [
            'success' => true,
            'outcome' => 'deferred',
            'next_state' => 'reconcile',
            'message' => '退款外部状态待后台收尾，请勿重复发起退款',
            'funds_effect' => '退款外部处理结果待后台核对，本地状态待收尾',
            'recommended_next_action' => '等待后台收尾，不要重复发起退款',
            'audit_event' => ['review' => 'refund_approve_reconcile_deferred', 'direct' => 'refund_reconcile_deferred'],
            'audit_reason' => '',
            'audit_outcome' => false,
            'audit_channel' => false,
            'audit_amount' => false,
            'audit_ref' => ['review' => true, 'direct' => false],
            'refund_no' => ['review' => 'auto', 'direct' => 'always'],
            'amount_on_terminal' => false,
        ],
        'dispatch_outcome_unknown' => [
            'success' => false,
            'outcome' => '@raw',
            'next_state' => 'manual-review',
            'message' => '@exec',
            'funds_effect' => '退款渠道结果未知，资金状态待人工核对',
            'recommended_next_action' => '已停止渠道自动重派；后台仍会巡检并保持隔离，请按退款号人工核对支付平台结果',
            'audit_event' => ['review' => 'refund_approve_manual_reconciliation', 'direct' => 'refund_manual_reconciliation'],
            'audit_reason' => '',
            'audit_outcome' => true,
            'audit_channel' => false,
            'audit_amount' => false,
            'audit_ref' => ['review' => true, 'direct' => true],
            'refund_no' => ['review' => 'always', 'direct' => 'always'],
            'amount_on_terminal' => false,
        ],
        'external_success_evidence_locked' => [
            'success' => false,
            'outcome' => '@raw',
            'next_state' => 'manual-review',
            'message' => ['review' => '@external', 'direct' => '@exec'],
            'funds_effect' => ['review' => '@external', 'direct' => '退款已有外部成功证据，本地状态待后台同步'],
            'recommended_next_action' => [
                'review' => '@external',
                'direct' => '已停止渠道重派；后台将自动同步本地状态，仅持续失败或出现告警时人工介入',
            ],
            'audit_event' => ['review' => 'refund_approve_manual_reconciliation', 'direct' => 'refund_manual_reconciliation'],
            'audit_reason' => '',
            'audit_outcome' => true,
            'audit_channel' => false,
            'audit_amount' => false,
            'audit_ref' => ['review' => true, 'direct' => true],
            'refund_no' => ['review' => 'always', 'direct' => 'always'],
            'amount_on_terminal' => false,
        ],
        'invariant_precondition_mismatch' => [
            'success' => true,
            'outcome' => 'deferred',
            'next_state' => 'retry',
            'message' => '退款前置校验未通过，后台将自动重试',
            'funds_effect' => '未调用退款渠道，资金未变化',
            'recommended_next_action' => '后台将按退款号自动重试；请先核对当前记录，不要在支付平台手工退款',
            'audit_event' => ['review' => 'refund_approve_precondition_deferred', 'direct' => 'refund_precondition_deferred'],
            'audit_reason' => '',
            'audit_outcome' => true,
            'audit_channel' => false,
            'audit_amount' => false,
            'audit_ref' => ['review' => true, 'direct' => true],
            'refund_no' => ['review' => 'auto', 'direct' => 'always'],
            'amount_on_terminal' => false,
        ],
        'unsupported_refund_channel' => [
            'success' => false,
            'outcome' => 'manual-review',
            'next_state' => 'manual-review',
            'message' => '@exec',
            'funds_effect' => '未发起退款，资金未变化',
            'recommended_next_action' => '人工核对原支付渠道后再处理',
            'audit_event' => ['review' => '', 'direct' => ''],
            'audit_reason' => '',
            'audit_outcome' => false,
            'audit_channel' => false,
            'audit_amount' => false,
            'audit_ref' => ['review' => true, 'direct' => false],
            'refund_no' => ['review' => 'none', 'direct' => 'none'],
            'amount_on_terminal' => false,
            'scopes' => ['review' => true, 'direct' => false],
        ],
    ];


    /**
     * Batch execution words the same outcomes as per-record operator receipts.
     * Keys mirror ROWS; a missing row means the batch surface has no dedicated
     * treatment and the caller keeps its final error fallback.
     */
    private const BATCH_ROWS = [
        'manual_review_required' => [
            'stats' => 'skipped',
            'detail_status' => 'skipped',
            'message' => '@exec',
            'funds_effect' => null,
            'next_step' => '前往支付平台人工处理，并按退款号复核结果',
            'audit_event' => '',
            'audit_outcome' => false,
            'audit_channel' => false,
            'audit_amount' => false,
            'amount' => false,
        ],
        'gateway_preflight_deferred' => [
            'stats' => 'failed',
            'detail_status' => 'deferred',
            'message' => '@exec',
            'funds_effect' => null,
            'next_step' => self::BATCH_DEFERRED_NEXT_STEP,
            'audit_event' => '',
            'audit_outcome' => false,
            'audit_channel' => false,
            'audit_amount' => false,
            'amount' => false,
        ],
        'gateway_exception_deferred' => [
            'stats' => 'failed',
            'detail_status' => 'deferred',
            'message' => '支付平台调用异常',
            'funds_effect' => null,
            'next_step' => self::BATCH_DEFERRED_NEXT_STEP,
            'audit_event' => '',
            'audit_outcome' => false,
            'audit_channel' => false,
            'audit_amount' => false,
            'amount' => false,
        ],
        'gateway_success_synced' => [
            'stats' => 'success',
            'detail_status' => ['terminal' => 'success', 'pending' => 'processing'],
            'message' => '@exec',
            'funds_effect' => null,
            'next_step' => [
                'terminal' => '无需操作；可按退款号复核',
                'pending' => '后台继续处理；请按退款号复核最终状态',
            ],
            'audit_event' => 'batch_refund',
            'audit_outcome' => false,
            'audit_channel' => true,
            'audit_amount' => true,
            'amount' => true,
        ],
        'terminal_sync_deferred' => [
            'stats' => 'failed',
            'detail_status' => 'deferred',
            'message' => '@exec',
            'funds_effect' => null,
            'next_step' => self::BATCH_DEFERRED_NEXT_STEP,
            'audit_event' => '',
            'audit_outcome' => false,
            'audit_channel' => false,
            'audit_amount' => false,
            'amount' => false,
        ],
        'dispatch_outcome_unknown' => [
            'stats' => 'failed',
            'detail_status' => 'manual-review',
            'message' => '@exec',
            'funds_effect' => '退款渠道结果未知，资金状态待人工核对',
            'next_step' => '已停止渠道自动重派；后台仍会巡检并保持隔离，请按退款号人工核对支付平台结果',
            'audit_event' => 'batch_refund_manual_reconciliation',
            'audit_outcome' => true,
            'audit_channel' => false,
            'audit_amount' => false,
            'amount' => false,
        ],
        'external_success_evidence_locked' => [
            'stats' => 'failed',
            'detail_status' => 'manual-review',
            'message' => '@exec',
            'funds_effect' => '退款已有外部成功证据，本地状态待后台同步',
            'next_step' => '已停止渠道重派；后台将自动同步本地状态，仅持续失败或出现告警时人工介入',
            'audit_event' => 'batch_refund_manual_reconciliation',
            'audit_outcome' => true,
            'audit_channel' => false,
            'audit_amount' => false,
            'amount' => false,
        ],
        'invariant_precondition_mismatch' => [
            'stats' => 'failed',
            'detail_status' => 'deferred',
            'message' => '退款前置校验未通过，后台将自动重试',
            'funds_effect' => '未调用退款渠道，资金未变化',
            'next_step' => '后台将按退款号自动重试；请先核对当前记录，不要在支付平台手工退款',
            'audit_event' => 'batch_refund_precondition_deferred',
            'audit_outcome' => true,
            'audit_channel' => false,
            'audit_amount' => false,
            'amount' => false,
        ],
    ];

    private static function canonicalOutcome(string $outcome): string
    {
        if ($outcome === 'gateway_failure_deferred') {
            return 'gateway_exception_deferred';
        }
        if ($outcome === 'invariant_precondition_unavailable') {
            return 'invariant_precondition_mismatch';
        }
        return $outcome;
    }

    /**
     * @param array{message?:string,funds_effect?:string,recommended_next_action?:string} $externalSuccess
     * @return array<string,mixed>|null
     */
    public static function forOutcome(
        string $outcome,
        string $executionMessage,
        string $scope,
        bool $terminal,
        array $externalSuccess = []
    ): ?array {
        $canonical = self::canonicalOutcome($outcome);

        $row = self::ROWS[$canonical] ?? null;
        if ($row === null || (($row['scopes'][$scope] ?? true) !== true)) {
            return null;
        }

        $pick = static function ($value) use ($scope) {
            return is_array($value) && array_key_exists($scope, $value) ? $value[$scope] : $value;
        };

        $nextState = $row['next_state'];
        if (isset($nextState['terminal'])) {
            $nextState = $terminal ? $nextState['terminal'][$scope] : $nextState['pending'];
        }

        $fundsEffect = $row['funds_effect'];
        if (isset($fundsEffect['terminal'])) {
            $fundsEffect = $terminal ? $fundsEffect['terminal'] : $fundsEffect['pending'];
        } else {
            $fundsEffect = $pick($fundsEffect);
        }

        $recommended = $row['recommended_next_action'];
        if (isset($recommended['terminal'])) {
            $recommended = $terminal ? $recommended['terminal'][$scope] : $recommended['pending'];
        } else {
            $recommended = $pick($recommended);
        }

        $message = $pick($row['message']);
        if ($message === '@exec') {
            $message = $executionMessage;
        } elseif ($message === '@external') {
            $message = (string) ($externalSuccess['message'] ?? $executionMessage);
        }

        if ($fundsEffect === '@external') {
            $fundsEffect = (string) ($externalSuccess['funds_effect'] ?? '');
        }
        if ($recommended === '@external') {
            $recommended = (string) ($externalSuccess['recommended_next_action'] ?? '');
        }

        $resolvedOutcome = $row['outcome'];
        if ($resolvedOutcome === '@terminal') {
            $resolvedOutcome = $terminal ? 'completed' : 'processing';
        } elseif ($resolvedOutcome === '@raw') {
            $resolvedOutcome = $outcome;
        }

        return [
            'success' => (bool) $row['success'],
            'message' => (string) $message,
            'outcome' => (string) $resolvedOutcome,
            'next_state' => (string) $nextState,
            'funds_effect' => (string) $fundsEffect,
            'recommended_next_action' => (string) $recommended,
            'audit_event' => (string) $pick($row['audit_event']),
            'audit_reason' => (string) $row['audit_reason'],
            'audit_outcome' => (bool) $row['audit_outcome'],
            'audit_channel' => (bool) $pick($row['audit_channel']),
            'audit_amount' => (bool) $row['audit_amount'],
            'has_audit_ref' => (bool) $pick($row['audit_ref']),
            'refund_no_mode' => (string) $pick($row['refund_no']),
            'amount_on_terminal' => (bool) $row['amount_on_terminal'],
        ];
    }

    /**
     * @return array{stats:string,detail_status:string,message:string,funds_effect:?string,next_step:string,audit_event:string,audit_outcome:bool,audit_channel:bool,audit_amount:bool,amount:bool}|null
     */
    public static function forBatchOutcome(
        string $outcome,
        string $executionMessage,
        bool $terminal,
        bool $deferred
    ): ?array {
        $canonical = self::canonicalOutcome($outcome);
        $row = self::BATCH_ROWS[$canonical] ?? null;

        if ($row === null) {
            if (!$deferred) {
                return null;
            }
            return [
                'stats' => 'failed',
                'detail_status' => 'deferred',
                'message' => $executionMessage,
                'funds_effect' => null,
                'next_step' => self::BATCH_DEFERRED_NEXT_STEP,
                'audit_event' => '',
                'audit_outcome' => false,
                'audit_channel' => false,
                'audit_amount' => false,
                'amount' => false,
            ];
        }

        $deferredOnly = in_array($canonical, [
            'gateway_preflight_deferred',
            'gateway_exception_deferred',
            'terminal_sync_deferred',
        ], true);
        if ($deferredOnly && !$deferred) {
            return null;
        }

        $message = $row['message'];
        if ($message === '@exec' || $outcome === 'gateway_failure_deferred') {
            $message = $executionMessage;
        }

        $detailStatus = $row['detail_status'];
        if (is_array($detailStatus)) {
            $detailStatus = $terminal ? $detailStatus['terminal'] : $detailStatus['pending'];
        }

        $nextStep = $row['next_step'];
        if (is_array($nextStep)) {
            $nextStep = $terminal ? $nextStep['terminal'] : $nextStep['pending'];
        }

        return [
            'stats' => $row['stats'],
            'detail_status' => $detailStatus,
            'message' => $message,
            'funds_effect' => $row['funds_effect'],
            'next_step' => $nextStep,
            'audit_event' => $row['audit_event'],
            'audit_outcome' => $row['audit_outcome'],
            'audit_channel' => $row['audit_channel'],
            'audit_amount' => $row['audit_amount'],
            'amount' => $row['amount'],
        ];
    }
}
