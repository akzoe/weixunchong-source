<?php
require_once __DIR__ . '/../../AccountSubject/AccountSubjectWriteGuard.php';
require_once __DIR__ . '/../PaymentMetadataCodec.php';

/**
 * PendingVoucherRepository — `wx_pending_vouchers` 重试队列写入入口（W5 Phase 9，2026-05-20）。
 *
 * 设计目标：
 * - 收敛支付回调处理器中重复的 INSERT IGNORE 模板到单一方法 `enqueueRetry()`。
 * - 其余 wx_pending_vouchers 读/写路径（补偿队列处理器 / 积压监控 / 历史数据清理 /
 *   账户删除控制器 / 管理后台首页 / 健康检查端点）暂不迁移（动得最少；后续 ticket 再收）。
 *
 * 不做：
 * - 不接管 SELECT/UPDATE/DELETE（PendingVouchersProcessor 自己维护重试状态机）
 * - 不接管队列读取和状态推进；写入侧只为 account-subject lock 建立最窄事务
 */
final class PendingVoucherRepository
{
    private $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    /**
     * 把支付回调后的卡券创建失败入队重试。
     * `INSERT IGNORE` 保证幂等：同一 transaction_id 二次回调自动跳过。
     *
     * @param array  $ctx           上下文，必须含 transaction_id / out_trade_no / openid / amount / callback_data
     * @param string $source        渠道：'wechat_pay' / 'alipay'
     * @param string $errorMessage  捕获到的异常 message（写入 last_error）
     */
    public function enqueueRetry(array $ctx, string $source, string $errorMessage): void
    {
        $this->persist($ctx, $source, $errorMessage, 'pending');
    }

    public function recordPaymentException(array $ctx, string $source, string $errorMessage): void
    {
        $this->persist($ctx, $source, $errorMessage, 'failed');
    }

    private function persist(array $ctx, string $source, string $errorMessage, string $status): void
    {
        $idempotencyKey = $this->idempotencyKey($ctx, $source);
        $this->db->runInTransaction(function () use ($ctx, $source, $errorMessage, $status, $idempotencyKey): void {
            $normalized = $this->lockAndNormalizeSubject($ctx);
            $this->db->insertIgnore('wx_pending_vouchers', [
                'transaction_id' => $idempotencyKey,
                'out_trade_no' => $normalized['out_trade_no'],
                'openid' => $normalized['openid'],
                'amount' => $normalized['amount'],
                'source' => $source,
                'callback_data' => $normalized['callback_data'],
                'retry_count' => 0,
                'last_error' => $errorMessage,
                'status' => $status,
            ]);

        });
    }

    /** @return array{out_trade_no:string,openid:string,amount:float,callback_data:string} */
    private function lockAndNormalizeSubject(array $ctx): array
    {
        $callback = $this->decodeCallbackData($ctx['callback_data'] ?? $ctx);
        $outTradeNo = trim((string) ($ctx['out_trade_no'] ?? ($callback['out_trade_no'] ?? '')));
        $openid = $this->firstNonEmptyString([
            $ctx['openid'] ?? '',
            $callback['openid'] ?? '',
            is_array($callback['payer'] ?? null) ? ($callback['payer']['openid'] ?? '') : '',
        ]);
        $attach = $this->extractAttachData($ctx, $callback);
        $phone = $this->firstNonEmptyString([
            $ctx['user_phone'] ?? '',
            $ctx['phone'] ?? '',
            $callback['user_phone'] ?? '',
            $callback['phone'] ?? '',
            $attach['phone'],
        ]);
        $draftId = $this->firstPositiveInt([
            is_array($ctx['options'] ?? null) ? ($ctx['options']['draft_id'] ?? 0) : 0,
            $ctx['draft_id'] ?? 0,
            is_array($callback['options'] ?? null) ? ($callback['options']['draft_id'] ?? 0) : 0,
            $callback['draft_id'] ?? 0,
            $attach['draft_id'],
        ]);

        $subject = (new AccountSubjectWriteGuard($this->db))->lockVoucherCreationSubject(
            $openid,
            $phone,
            $outTradeNo,
            $draftId
        );
        $suppressIdentity = $subject['suppress_identity'];
        $stripOpenid = $suppressIdentity || ($openid !== '' && $subject['openid'] === '');
        $stripPhone = $suppressIdentity || ($phone !== '' && $subject['phone'] === '');
        $stripDraft = $suppressIdentity || ($draftId > 0 && $subject['draft_id'] === 0);
        if ($stripOpenid || $stripPhone || $stripDraft) {
            $callback = $this->sanitizeCallbackIdentity($callback, $stripOpenid, $stripPhone, $stripDraft);
        }

        return [
            'out_trade_no' => $outTradeNo,
            'openid' => $subject['openid'],
            'amount' => (float) ($ctx['amount'] ?? ($callback['amount'] ?? 0)),
            'callback_data' => $this->encodeCallbackData($callback),
        ];
    }

    /** @return array<string,mixed> */
    private function decodeCallbackData($callbackData): array
    {
        if (is_array($callbackData)) {
            return $callbackData;
        }
        if (!is_string($callbackData)) {
            throw new \InvalidArgumentException('Pending voucher callback_data must be an array or JSON object');
        }
        $decoded = json_decode($callbackData, true);
        if (!is_array($decoded)) {
            throw new \InvalidArgumentException('Pending voucher callback_data must be a JSON object');
        }
        return $decoded;
    }

    /** @param array<string,mixed> $ctx @param array<string,mixed> $callback @return array{phone:string,auto_use:int,species:string,draft_id:int|null} */
    private function extractAttachData(array $ctx, array $callback): array
    {
        if (is_array($callback['attach_data'] ?? null)) {
            return array_merge(PaymentMetadataCodec::decode(''), $callback['attach_data']);
        }
        if (isset($callback['passback_params']) && is_string($callback['passback_params'])) {
            return PaymentMetadataCodec::decode(urldecode($callback['passback_params']));
        }
        if (isset($callback['attach']) && is_string($callback['attach'])) {
            return PaymentMetadataCodec::decode($callback['attach']);
        }
        if (is_array($ctx['options'] ?? null)) {
            return [
                'phone' => (string) ($ctx['user_phone'] ?? ''),
                'auto_use' => !empty($ctx['options']['auto_use']) ? 1 : 0,
                'species' => (string) ($ctx['options']['species'] ?? ''),
                'draft_id' => !empty($ctx['options']['draft_id']) ? (int) $ctx['options']['draft_id'] : null,
            ];
        }
        return PaymentMetadataCodec::decode('');
    }

    /** @param array<string,mixed> $callback @return array<string,mixed> */
    private function sanitizeCallbackIdentity(array $callback, bool $stripOpenid, bool $stripPhone, bool $stripDraft): array
    {
        foreach ($callback as $key => $value) {
            $key = (string) $key;
            if ($stripOpenid && $key === 'openid') {
                $callback[$key] = '';
                continue;
            }
            if (($stripOpenid || $stripPhone || $stripDraft) && in_array($key, ['buyer_id', 'buyer_open_id', 'buyer_logon_id'], true)) {
                $callback[$key] = '';
                continue;
            }
            if ($stripPhone && in_array($key, ['phone', 'user_phone'], true)) {
                $callback[$key] = '';
                continue;
            }
            if ($stripDraft && $key === 'draft_id') {
                $callback[$key] = null;
                continue;
            }
            if (($stripPhone || $stripDraft) && $key === 'attach' && is_string($value)) {
                $callback[$key] = $this->sanitizedAttach($value, $stripPhone, $stripDraft);
                continue;
            }
            if (($stripPhone || $stripDraft) && $key === 'passback_params' && is_string($value)) {
                $callback[$key] = urlencode($this->sanitizedAttach(urldecode($value), $stripPhone, $stripDraft));
                continue;
            }
            if (is_array($value)) {
                $callback[$key] = $this->sanitizeCallbackIdentity($value, $stripOpenid, $stripPhone, $stripDraft);
            }
        }
        return $callback;
    }

    private function sanitizedAttach(string $raw, bool $stripPhone, bool $stripDraft): string
    {
        $attach = PaymentMetadataCodec::decode($raw);
        $params = [];
        if (!$stripPhone && (string) $attach['phone'] !== '') {
            $params['p'] = (string) $attach['phone'];
        }
        if (!empty($attach['auto_use'])) {
            $params['au'] = '1';
        }
        if ((string) $attach['species'] !== '') {
            $params['sp'] = (string) $attach['species'];
        }
        if (!$stripDraft && !empty($attach['draft_id'])) {
            $params['d'] = (int) $attach['draft_id'];
        }
        return $params === [] ? 'pay' : http_build_query($params);
    }

    private function firstNonEmptyString(array $values): string
    {
        foreach ($values as $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                return $value;
            }
        }
        return '';
    }

    private function firstPositiveInt(array $values): int
    {
        foreach ($values as $value) {
            $value = (int) $value;
            if ($value > 0) {
                return $value;
            }
        }
        return 0;
    }

    private function idempotencyKey(array $ctx, string $source): string
    {
        $transactionId = trim((string) ($ctx['transaction_id'] ?? ''));
        if ($transactionId !== '') {
            return $transactionId;
        }

        $outTradeNo = trim((string) ($ctx['out_trade_no'] ?? ''));
        if ($outTradeNo === '') {
            throw new \InvalidArgumentException('Pending voucher idempotency key requires transaction_id or out_trade_no');
        }

        return 'pvx_' . substr(hash('sha256', $source . "\n" . $outTradeNo), 0, 60);
    }

    /** @param array<string,mixed> $callbackData */
    private function encodeCallbackData(array $callbackData): string
    {
        $json = json_encode($callbackData, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new \InvalidArgumentException('Pending voucher callback_data JSON encode failed: ' . json_last_error_msg());
        }
        return $json;
    }
}
