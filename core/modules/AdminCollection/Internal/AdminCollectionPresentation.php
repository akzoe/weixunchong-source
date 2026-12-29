<?php

require_once __DIR__ . '/../../../helper/ViewHelper.php';
require_once __DIR__ . '/../../../ConfigLoader.php';
require_once __DIR__ . '/../../PaymentOperations/RefundExecutionService.php';

/** Collection presentation module shared by desktop/mobile adapters. */
final class AdminCollectionPresentation
{
    public static function order(array $order): array
    {
        $statusMap = [
            'pending' => ['label' => '待核验', 'tone' => 'warning'],
            'used' => ['label' => '已核验', 'tone' => 'success'],
            'refunded' => ['label' => '已退款', 'tone' => 'neutral'],
            'refunding' => ['label' => '退款中', 'tone' => 'info'],
            'expired' => ['label' => '已过期', 'tone' => 'danger'],
        ];
        $status = (string) ($order['status'] ?? '');
        $user = !empty($order['user_phone'])
            ? ViewHelper::maskPhone((string) $order['user_phone'])
            : (!empty($order['user_openid']) ? ViewHelper::maskOpenid((string) $order['user_openid']) : '—');
        $binding = empty($order['user_openid']) ? '待绑定' : '已绑定';
        $channel = ['wechat' => '微信', 'alipay' => '支付宝'][(string) ($order['payment_channel'] ?? '')] ?? '—';
        $planType = (string) ($order['plan_type'] ?? '');
        $planLabel = $planType === ''
            ? '—'
            : (string) (ConfigLoader::getPlans($planType)['name_short'] ?? $planType);
        $actions = [];
        if ($status === 'pending') {
            $actions[] = ['key' => 'verify', 'label' => '核验', 'tone' => 'primary'];
        }
        if (in_array($status, ['pending', 'expired'], true)) {
            $actions[] = ['key' => 'refund', 'label' => '退款', 'tone' => 'danger-secondary'];
        }
        $statusPresentation = $statusMap[$status] ?? ['label' => $status, 'tone' => 'neutral'];
        $safePayload = [
            'id' => (int) ($order['id'] ?? 0),
            'code' => (string) ($order['voucher_code'] ?? ''),
            'amount' => '¥' . number_format(round((float) ($order['price'] ?? 0), 2), 2),
            'status' => $statusPresentation['label'],
            'user' => $user,
            'channel' => $channel,
        ];
        return [
            'source' => $order,
            'row' => [
                'id' => (int) ($order['id'] ?? 0),
                'status' => $status,
            ],
            'status' => $statusPresentation,
            'fields' => [
                'code' => (string) ($order['voucher_code'] ?? ''),
                'amount' => '¥' . number_format(round((float) ($order['price'] ?? 0), 2), 2),
                'user' => $user . ' · ' . $binding,
                'plan_channel' => $planLabel . ' · ' . $channel,
                'time' => (string) ($order['purchase_time'] ?? '—'),
            ],
            'actions' => $actions,
            'action_payload' => $safePayload,
            'decision' => [
                'evidence' => ['amount' => $safePayload['amount'], 'channel' => $channel, 'subject' => $user, 'binding' => $binding],
                'history' => [
                    ['label' => '购买', 'at' => (string) ($order['purchase_time'] ?? '—')],
                    ['label' => '当前状态', 'at' => $statusPresentation['label']],
                ],
                'risk' => in_array($status, ['pending', 'expired'], true) ? '直接退款会触发不可撤销的资金动作，需先核对支付渠道与主体。' : '当前记录没有可执行资金动作。',
                'recommended_action' => $status === 'pending' ? '先核验证据；仅在确认不应继续履约时退款。' : ($status === 'expired' ? '核对支付凭证后进入退款流程。' : '查看状态，无需操作。'),
                'safe_payload' => $safePayload,
            ],
        ];
    }

    public static function refund(array $request): array
    {
        $status = (string) ($request['status'] ?? '');
        $statusMap = self::getRefundStatusMap();
        $actions = self::buildRefundActions($status, $request);
        $payload = self::buildRefundPayload($request);
        $evidence = self::buildRefundEvidence($request);
        $history = self::buildRefundHistory($request);
        $auditSummary = self::buildAuditSummary($request);

        return [
            'source' => $request,
            'row' => [
                'id' => (int) ($request['id'] ?? 0),
                'status' => $status,
            ],
            'status' => $statusMap[$status] ?? ['label' => $status, 'tone' => 'neutral'],
            'fields' => [
                'code' => (string) ($request['voucher_code'] ?? ''),
                'amount' => $evidence['refund_amount'],
                'reason' => (string) (($request['refund_reason'] ?? '') ?: '—'),
                'created_at' => (!empty($request['created_at']) && ($timestamp = strtotime((string) $request['created_at'])) !== false) ? date('Y-m-d H:i', $timestamp) : '—',
            ],
            'actions' => $actions,
            'action_payload' => $payload,
            'decision' => [
                'evidence' => $evidence,
                'history' => $history,
                'risk' => self::buildRiskMessage($status),
                'recommended_action' => self::buildRecommendedAction($status),
                'audit_summary' => $auditSummary,
                'safe_payload' => $payload,
            ],
        ];
    }

    private static function getRefundStatusMap(): array
    {
        return [
            'pending' => ['label' => '待审核', 'tone' => 'warning'],
            'approved' => ['label' => '已批准', 'tone' => 'info'],
            'rejected' => ['label' => '已拒绝', 'tone' => 'neutral'],
            'completed' => ['label' => '已完成', 'tone' => 'success'],
            'failed' => ['label' => '失败', 'tone' => 'danger'],
            'refunding' => ['label' => '退款中', 'tone' => 'info'],
        ];
    }

    private static function buildRefundActions(string $status, array $request): array
    {
        if ($status === 'pending') {
            return [
                ['key' => 'reject', 'label' => '拒绝', 'tone' => 'default'],
                ['key' => 'approve', 'label' => '通过', 'tone' => 'primary'],
            ];
        }

        if ($status === 'failed') {
            return [['key' => 'retry', 'label' => '重试', 'tone' => 'warn']];
        }

        if (self::requiresManualRetry($request)) {
            return [['key' => 'retry', 'label' => '人工重试', 'tone' => 'warn']];
        }

        return [['key' => 'detail', 'label' => '详情', 'tone' => 'ghost']];
    }

    private static function buildRefundPayload(array $request): array
    {
        $payload = [];
        foreach (['id', 'voucher_code', 'refund_amount', 'refund_reason', 'status', 'admin_note', 'created_at', 'approved_at', 'refund_time', 'updated_at'] as $key) {
            $payload[$key] = $key === 'id' ? (int) ($request[$key] ?? 0) : ($request[$key] ?? '');
        }
        return $payload;
    }

    /**
     * 申请原因中的部分退款语义标记（子串匹配）。诚实最小集，不依赖种子数据；
     * 「按原路退回」「全额退款」等全额语义措辞不命中。
     * 该关键词嗅探只产出给审核人看的诉求提示（advisory），不进入金额/执行逻辑——
     * 这是有意放在呈现层的取舍：宁可提示过触发、由人核对，也不让措辞影响资金路径。
     */
    private const PARTIAL_CLAIM_MARKERS = [
        '部分退', '一半', '半价', '退半', '差价', '差额', '按比例',
    ];

    /**
     * 「退（最多两个汉字）部分」家族：退部分钱、退部分款、退一部分、退一小部分、
     * 退大部分。覆盖已下线的「退部分」子串；刻意不放宽到裸「部分」（「这部分用不上」
     * 之类中性措辞不应触发），也不匹配「退全部款项」（无相邻「部分」）。
     */
    private const PARTIAL_CLAIM_PORTION_PATTERN = '/退\p{Han}{0,2}部分/u';

    /** 「按 X 退」：X 为数字/比例（按50%退、按100元退、按5成退）。 */
    private const PARTIAL_CLAIM_ASK_PATTERN = '/按\s*[0-9０-９]+(?:\.[0-9０-９]+)?\s*(?:元|块|折|成|％|%)?\s*退/u';

    /**
     * 「退 X 元」：申请叙事中直接写出部分金额。已知过触发：写出的金额恰等于
     * 原支付（实为全额）时仍会提示——可接受，提示措辞本身只要求人工核对。
     */
    private const PARTIAL_CLAIM_AMOUNT_PATTERN = '/退\s*[0-9０-９]+(?:\.[0-9０-９]+)?\s*(?:元|块)/u';

    private static function buildRefundEvidence(array $request): array
    {
        $channel = ['wechat' => '微信', 'alipay' => '支付宝'][(string) ($request['payment_channel'] ?? '')] ?? '—';
        $originalAmountValue = $request['original_amount'] ?? $request['refund_amount'] ?? 0;
        $refundAmountValue = $request['refund_amount'] ?? 0;
        // 使用 round 确保浮点数精度，避免 1.005 变成 1.00 的问题
        $originalAmount = '¥' . number_format(round((float) $originalAmountValue, 2), 2);
        $refundAmount = '¥' . number_format(round((float) $refundAmountValue, 2), 2);
        $reason = (string) (($request['refund_reason'] ?? '') ?: '—');

        // refund_amount 即面板批准后发起的执行金额；与原支付同额 = 全额执行。
        // 售后「部分退款」申请可能写入低于原支付的金额，标注须如实区分。
        $fullExecution = (int) round((float) $originalAmountValue * 100)
            === (int) round((float) $refundAmountValue * 100);

        return [
            'original_amount' => $originalAmount,
            'refund_amount' => $refundAmount,
            'refund_label' => $fullExecution ? '退款（全额执行）' : '退款（按申请金额执行）',
            'execution_scope' => $fullExecution
                ? '按原支付金额全额退款，不支持部分退款'
                : '按申请单载明金额退款，低于原支付金额',
            'channel' => $channel,
            'reason' => $reason,
            'partial_claim_hint' => self::buildPartialClaimHint($reason, $fullExecution),
        ];
    }

    private static function buildPartialClaimHint(string $reason, bool $fullExecution): ?string
    {
        if (!self::mentionsPartialRefund($reason)) {
            return null;
        }
        $hint = '申请原因含部分退款表述；';
        if ($fullExecution) {
            return $hint . '本面板按原支付全额执行，超出执行口径的诉求需人工核对处理。';
        }
        return $hint . '面板按申请单载明金额执行（低于原支付），批准前请人工核对金额与诉求。';
    }

    private static function mentionsPartialRefund(string $reason): bool
    {
        foreach (self::PARTIAL_CLAIM_MARKERS as $marker) {
            if (mb_strpos($reason, $marker) !== false) {
                return true;
            }
        }
        return preg_match(self::PARTIAL_CLAIM_ASK_PATTERN, $reason) === 1
            || preg_match(self::PARTIAL_CLAIM_AMOUNT_PATTERN, $reason) === 1
            || preg_match(self::PARTIAL_CLAIM_PORTION_PATTERN, $reason) === 1;
    }

    private static function buildRefundHistory(array $request): array
    {
        $history = [];
        foreach (['created_at' => '申请', 'approved_at' => '审核', 'refund_time' => '退款完成', 'updated_at' => '最近更新'] as $key => $label) {
            if (!empty($request[$key])) {
                $history[] = ['label' => $label, 'at' => (string) $request[$key]];
            }
        }
        return $history;
    }

    private static function buildAuditSummary(array $request): string
    {
        if (!empty($request['approved_by'])) {
            return '最近审核人：' . (string) $request['approved_by'] . '；备注：' . (string) (($request['admin_note'] ?? '') ?: '无');
        }
        return '尚无人工审核记录';
    }

    private static function buildRiskMessage(string $status): string
    {
        if ($status === 'pending') {
            return '通过后将向原支付渠道发起退款；拒绝会终止本次申请。';
        }
        if ($status === 'failed') {
            return '重试必须复用原退款号，避免重复退款。';
        }
        return '当前记录为只读结果。';
    }

    private static function buildRecommendedAction(string $status): string
    {
        if ($status === 'pending') {
            return '核对金额、渠道、原因和历史后逐笔决定。';
        }
        if ($status === 'failed') {
            return '核对失败原因并沿用原退款单重试。';
        }
        return '查看处理结果与审计记录。';
    }

    private static function requiresManualRetry(array $request): bool
    {
        return ($request['status'] ?? '') === 'approved'
            && (int) ($request['retry_count'] ?? 0) >= RefundExecutionService::DEFAULT_MAX_RETRIES
            && trim((string) ($request['refund_no'] ?? '')) !== ''
            && strpos(
                (string) ($request['last_error'] ?? ''),
                RefundExecutionService::EXTERNAL_SUCCESS_MARKER
            ) === false;
    }
}
