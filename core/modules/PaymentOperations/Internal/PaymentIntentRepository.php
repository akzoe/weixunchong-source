<?php

require_once __DIR__ . '/../../AccountSubject/AccountSubjectWriteGuard.php';

final class PaymentIntentRepository
{
    private $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    public function recordIntent(
        string $outTradeNo,
        string $channel,
        float $amount,
        string $planType,
        string $phone,
        string $ownerOpenid = '',
        ?int $draftId = null
    ): void
    {
        if ($outTradeNo === '' || $amount <= 0) {
            return;
        }

        $ownerOpenid = trim($ownerOpenid);
        $draftId = $draftId !== null && $draftId > 0 ? $draftId : null;

        $this->db->runInTransaction(function () use (
            $outTradeNo,
            $channel,
            $amount,
            $planType,
            $phone,
            $ownerOpenid,
            $draftId
        ): void {
            $ownerOpenid = $this->resolveOwnerFromDraft($ownerOpenid, $draftId);
            $this->lockOwnerAccount($ownerOpenid);
            $this->validateDraftOwnership($draftId, $ownerOpenid);
            $this->recordIntentInDatabase($outTradeNo, $channel, $amount, $planType, $phone, $ownerOpenid, $draftId);
        });
    }

    private function resolveOwnerFromDraft(string $ownerOpenid, ?int $draftId): string
    {
        if ($draftId === null || $ownerOpenid !== '') {
            return $ownerOpenid;
        }

        $draftSnapshot = $this->db->getRowStrict(
            'SELECT status, user_openid FROM wx_drafts WHERE id = ? LIMIT 1',
            [$draftId]
        );
        $ownerOpenid = is_array($draftSnapshot)
            ? trim((string) ($draftSnapshot['user_openid'] ?? ''))
            : '';
        
        if ($ownerOpenid === '' || (string) ($draftSnapshot['status'] ?? '') === 'deleted') {
            throw new RuntimeException('payment intent draft owner is unavailable');
        }

        return $ownerOpenid;
    }

    private function lockOwnerAccount(string $ownerOpenid): void
    {
        if ($ownerOpenid === '') {
            return;
        }

        try {
            (new AccountSubjectWriteGuard($this->db))->lockActiveAccount($ownerOpenid);
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'account subject is unavailable') {
                throw $e;
            }
            throw new RuntimeException('payment intent owner is unavailable');
        }
    }

    private function validateDraftOwnership(?int $draftId, string $ownerOpenid): void
    {
        if ($draftId === null) {
            return;
        }

        $draft = $this->db->getRowStrict(
            'SELECT id, status, user_openid FROM wx_drafts WHERE id = ? LIMIT 1 FOR UPDATE',
            [$draftId]
        );
        $draftOwner = is_array($draft) ? (string) ($draft['user_openid'] ?? '') : '';
        
        if (
            !is_array($draft)
            || (string) ($draft['status'] ?? '') === 'deleted'
            || $draftOwner === ''
            || $draftOwner !== $ownerOpenid
        ) {
            throw new RuntimeException('payment intent draft owner is unavailable');
        }
    }

    private function recordIntentInDatabase(
        string $outTradeNo,
        string $channel,
        float $amount,
        string $planType,
        string $phone,
        string $ownerOpenid,
        ?int $draftId
    ): void {
        $existing = $this->db->getRowStrict(
            'SELECT id, channel, amount, plan_type, phone, owner_openid, draft_id FROM wx_payment_intents WHERE out_trade_no = ? LIMIT 1 FOR UPDATE',
            [$outTradeNo]
        );
        
        if (is_array($existing)) {
            $this->assertExistingIntentMatches($existing, $channel, $amount, $planType, $phone);
            $this->completeExistingOwnership($existing, $ownerOpenid, $draftId);
            return;
        }

        $insertedId = (int) $this->db->insertIgnore('wx_payment_intents', [
            'out_trade_no' => $outTradeNo,
            'channel' => $channel,
            'amount' => $amount,
            'plan_type' => $planType,
            'phone' => $phone,
            'owner_openid' => $ownerOpenid !== '' ? $ownerOpenid : null,
            'draft_id' => $draftId,
            'status' => 'created',
        ]);
        
        if ($insertedId <= 0) {
            $this->handleInsertRaceCondition($outTradeNo, $channel, $amount, $planType, $phone, $ownerOpenid, $draftId);
        }
    }

    private function handleInsertRaceCondition(
        string $outTradeNo,
        string $channel,
        float $amount,
        string $planType,
        string $phone,
        string $ownerOpenid,
        ?int $draftId
    ): void {
        $winner = $this->db->getRowStrict(
            'SELECT id, channel, amount, plan_type, phone, owner_openid, draft_id FROM wx_payment_intents WHERE out_trade_no = ? LIMIT 1 FOR UPDATE',
            [$outTradeNo]
        );
        
        if (!is_array($winner)) {
            throw new RuntimeException('payment intent insert race winner is unavailable');
        }
        
        $this->assertExistingIntentMatches($winner, $channel, $amount, $planType, $phone);
        $this->completeExistingOwnership($winner, $ownerOpenid, $draftId);
    }

    /** @param array<string,mixed> $existing */
    private function assertExistingIntentMatches(array $existing, string $channel, float $amount, string $planType, string $phone): void
    {
        $existingFen = (int) round(((float) ($existing['amount'] ?? 0)) * 100);
        $requestedFen = (int) round($amount * 100);
        if (!$this->sameChannelFamily((string) ($existing['channel'] ?? ''), $channel)
            || $existingFen !== $requestedFen
            || (string) ($existing['plan_type'] ?? '') !== $planType
            || (string) ($existing['phone'] ?? '') !== $phone
        ) {
            throw new RuntimeException('payment intent parameters conflict with existing intent');
        }
    }

    private function sameChannelFamily(string $existing, string $requested): bool
    {
        if ($existing === 'alipay' || $requested === 'alipay') {
            return $existing === $requested;
        }
        return strpos($existing, 'wechat_') === 0 && strpos($requested, 'wechat_') === 0;
    }

    /** @param array<string,mixed> $existing */
    private function completeExistingOwnership(array $existing, string $ownerOpenid, ?int $draftId): void
    {
        $id = (int) ($existing['id'] ?? 0);
        if ($id <= 0) {
            throw new RuntimeException('payment intent ownership row is unavailable');
        }

        $existingOwner = trim((string) ($existing['owner_openid'] ?? ''));
        $existingDraftId = max(0, (int) ($existing['draft_id'] ?? 0));
        if ($ownerOpenid !== '' && $existingOwner !== '' && $existingOwner !== $ownerOpenid) {
            throw new RuntimeException('payment intent owner conflicts with existing intent');
        }
        if ($draftId !== null && $existingDraftId > 0 && $existingDraftId !== $draftId) {
            throw new RuntimeException('payment intent draft conflicts with existing intent');
        }

        $updates = [];
        if ($existingOwner === '' && $ownerOpenid !== '') {
            $updates['owner_openid'] = $ownerOpenid;
        }
        if ($existingDraftId <= 0 && $draftId !== null) {
            $updates['draft_id'] = $draftId;
        }
        if ($updates !== []) {
            $updated = (int) $this->db->update('wx_payment_intents', $updates, 'id = ?', [$id]);
            if ($updated !== 1) {
                throw new RuntimeException('payment intent ownership update did not affect one row');
            }
        }
    }

    public function findByOutTradeNo(string $outTradeNo): ?array
    {
        if ($outTradeNo === '') {
            return null;
        }
        $row = $this->db->getRowStrict(
            'SELECT id, out_trade_no, channel, amount, plan_type, phone, owner_openid, draft_id, status FROM wx_payment_intents WHERE out_trade_no = ? LIMIT 1',
            [$outTradeNo]
        );
        return $row ?: null;
    }

    /**
     * Persists provider payment evidence only after signature, channel and amount
     * verification. Replays must carry the same provider transaction identifier.
     */
    public function recordVerifiedCallback(string $outTradeNo, string $transactionId): bool
    {
        $outTradeNo = trim($outTradeNo);
        $transactionId = trim($transactionId);
        if ($outTradeNo === '' || $transactionId === '') {
            return false;
        }

        return $this->db->runInTransaction(function () use ($outTradeNo, $transactionId): bool {
            $row = $this->db->getRowStrict(
                'SELECT id, provider_transaction_id FROM wx_payment_intents WHERE out_trade_no = ? LIMIT 1 FOR UPDATE',
                [$outTradeNo]
            );
            if (!is_array($row) || (int) ($row['id'] ?? 0) <= 0) {
                return false;
            }
            $existing = trim((string) ($row['provider_transaction_id'] ?? ''));
            if ($existing !== '' && !hash_equals($existing, $transactionId)) {
                throw new RuntimeException('payment intent provider transaction conflicts with verified callback');
            }
            if ($existing !== '') {
                return true;
            }
            return (int) $this->db->update('wx_payment_intents', [
                'provider_transaction_id' => $transactionId,
                'payment_confirmed_at' => date('Y-m-d H:i:s'),
            ], 'id = ? AND provider_transaction_id IS NULL', [(int) $row['id']]) === 1;
        });
    }

    public function markStatus(string $outTradeNo, string $status): int
    {
        if ($outTradeNo === '') {
            return 0;
        }
        return (int) $this->db->update('wx_payment_intents', ['status' => $status], 'out_trade_no = ?', [$outTradeNo]);
    }

    /**
     * 金额或渠道异常只允许降级「尚未核验通过」的意图：一旦任一已验签回调
     * 金额对齐（matched）或渠道证据已持久化，支付事实不可被迟到异常改写；
     * 异常只能留在 wx_pending_vouchers 审计中。
     */
    public function markMismatched(string $outTradeNo): int
    {
        if ($outTradeNo === '') {
            return 0;
        }
        return (int) $this->db->update(
            'wx_payment_intents',
            ['status' => 'mismatched'],
            "out_trade_no = ? AND status <> 'matched' AND provider_transaction_id IS NULL",
            [$outTradeNo]
        );
    }
}
