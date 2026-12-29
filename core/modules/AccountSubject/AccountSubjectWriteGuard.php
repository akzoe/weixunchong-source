<?php

declare(strict_types=1);

final class AccountSubjectWriteGuard
{
    public const SUBJECT_CHANGED = 'payment intent subject changed during callback';

    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /** @return array{openid:string,username:string} */
    public function lockActiveAccount(string $openid): array
    {
        if (!$this->db->inTransaction()) {
            throw new LogicException('AccountSubjectWriteGuard requires an active transaction');
        }

        $openid = trim($openid);
        if ($openid === '' || strlen($openid) > 64) {
            throw new RuntimeException('account subject is unavailable');
        }

        $account = $this->db->getRowStrict(
            'SELECT openid, username FROM wx_users WHERE openid = ? LIMIT 1 FOR UPDATE',
            [$openid]
        );
        if (!is_array($account) || (string) ($account['username'] ?? '') === '已注销') {
            throw new RuntimeException('account subject is unavailable');
        }

        return [
            'openid' => (string) ($account['openid'] ?? $openid),
            'username' => (string) ($account['username'] ?? ''),
        ];
    }

    /** @return array{openid:string,phone:string,draft_id:int,suppress_identity:bool} */
    public function lockVoucherCreationSubject(string $openid, string $phone, string $outTradeNo, int $draftId = 0): array
    {
        if (!$this->db->inTransaction()) {
            throw new LogicException('AccountSubjectWriteGuard requires an active transaction');
        }

        if ($draftId < 0) {
            throw new RuntimeException('draft_id cannot be negative');
        }

        $callbackOpenid = trim($openid);
        if ($callbackOpenid !== '' && strlen($callbackOpenid) > 64) {
            throw new RuntimeException('callback openid exceeds database limit');
        }

        [$intentOwner, $intentDraftId, $sawIntent] = $this->intentOwnerSnapshot($outTradeNo);
        $lockDraftId = $intentDraftId > 0 ? $intentDraftId : $draftId;
        $draftOwnerSnapshot = $this->draftOwnerSnapshot($lockDraftId, $intentOwner);
        $durableOwner = $intentOwner !== '' ? $intentOwner : $draftOwnerSnapshot;
        $account = $this->lockAccountIfPresent($durableOwner !== '' ? $durableOwner : $callbackOpenid);
        if ($durableOwner !== '' && !is_array($account)) {
            throw new RuntimeException('payment owner account is unavailable');
        }
        $accountDeleted = is_array($account) && (string) ($account['username'] ?? '') === '已注销';
        [$openid, $phone] = $this->callbackIdentity($accountDeleted, $durableOwner, $callbackOpenid, $phone);

        $draftDeleted = false;
        if ($lockDraftId > 0) {
            [$draftId, $phone, $draftDeleted] = $this->lockDraftForUpdate($lockDraftId, $draftOwnerSnapshot, $durableOwner, $phone);
        }

        if ($outTradeNo !== '') {
            [$openid, $phone, $draftId] = $this->lockIntentForUpdate(
                $outTradeNo,
                $sawIntent,
                $intentOwner,
                $intentDraftId,
                $openid,
                $phone,
                $draftId
            );
        }

        if ($accountDeleted || $draftDeleted) {
            $phone = '';
        }
        if ($accountDeleted) {
            $openid = '';
            $draftId = 0;
        }

        return [
            'openid' => $openid,
            'phone' => $phone,
            'draft_id' => $draftId,
            'suppress_identity' => $accountDeleted || $draftDeleted,
        ];
    }

    /** @return array{0:string,1:int,2:bool} */
    private function intentOwnerSnapshot(string $outTradeNo): array
    {
        if ($outTradeNo === '') {
            return ['', 0, false];
        }
        $intentSnapshot = $this->db->getRowStrict(
            'SELECT owner_openid, draft_id FROM wx_payment_intents WHERE out_trade_no = ? LIMIT 1',
            [$outTradeNo]
        );
        $sawIntent = is_array($intentSnapshot);
        $intentOwner = $sawIntent ? trim((string) ($intentSnapshot['owner_openid'] ?? '')) : '';
        $intentDraftId = $sawIntent ? max(0, (int) ($intentSnapshot['draft_id'] ?? 0)) : 0;
        if ($intentDraftId > 0 && $intentOwner === '') {
            throw new RuntimeException('payment intent draft has no durable owner');
        }
        if ($intentOwner !== '' && strlen($intentOwner) > 64) {
            throw new RuntimeException('payment intent owner exceeds database limit');
        }
        return [$intentOwner, $intentDraftId, $sawIntent];
    }

    private function draftOwnerSnapshot(int $lockDraftId, string $intentOwner): string
    {
        if ($lockDraftId <= 0) {
            return '';
        }
        $draftSnapshot = $this->db->getRowStrict(
            'SELECT status, user_openid FROM wx_drafts WHERE id = ? LIMIT 1',
            [$lockDraftId]
        );
        if (!is_array($draftSnapshot)) {
            throw new RuntimeException('payment draft is unavailable');
        }
        $draftOwnerSnapshot = trim((string) ($draftSnapshot['user_openid'] ?? ''));
        if ($draftOwnerSnapshot === '') {
            throw new RuntimeException('payment draft has no durable owner');
        }
        if (strlen($draftOwnerSnapshot) > 64) {
            throw new RuntimeException('payment draft owner exceeds database limit');
        }
        if ($intentOwner !== '' && $draftOwnerSnapshot !== $intentOwner) {
            throw new RuntimeException('payment intent owner and draft do not match');
        }
        return $draftOwnerSnapshot;
    }

    /** @return array{0:string,1:string} */
    private function callbackIdentity(bool $accountDeleted, string $durableOwner, string $callbackOpenid, string $phone): array
    {
        if ($accountDeleted) {
            return ['', ''];
        }
        return [$durableOwner !== '' ? $durableOwner : $callbackOpenid, $phone];
    }

    /** @return array{0:int,1:string,2:bool} */
    private function lockDraftForUpdate(int $lockDraftId, string $draftOwnerSnapshot, string $durableOwner, string $phone): array
    {
        $draft = $this->db->getRowStrict(
            'SELECT id, status, user_openid FROM wx_drafts WHERE id = ? LIMIT 1 FOR UPDATE',
            [$lockDraftId]
        );
        if (!is_array($draft)) {
            throw new RuntimeException('payment draft is unavailable');
        }
        $lockedDraftOwner = trim((string) ($draft['user_openid'] ?? ''));
        if ($draftOwnerSnapshot !== '' && $lockedDraftOwner !== $draftOwnerSnapshot) {
            throw new RuntimeException('payment draft owner changed during callback');
        }
        if ($durableOwner !== '' && $lockedDraftOwner !== $durableOwner) {
            throw new RuntimeException('payment intent owner and draft do not match');
        }
        $draftDeleted = (string) ($draft['status'] ?? '') === 'deleted';
        return [$draftDeleted ? 0 : $lockDraftId, $draftDeleted ? '' : $phone, $draftDeleted];
    }

    /** @return array{0:string,1:string,2:int} */
    private function lockIntentForUpdate(
        string $outTradeNo,
        bool $sawIntent,
        string $intentOwner,
        int $intentDraftId,
        string $openid,
        string $phone,
        int $draftId
    ): array {
        $intent = $this->db->getRowStrict(
            'SELECT phone, owner_openid, draft_id FROM wx_payment_intents WHERE out_trade_no = ? LIMIT 1 FOR UPDATE',
            [$outTradeNo]
        );
        if ($sawIntent && !is_array($intent)) {
            throw new RuntimeException('payment intent disappeared during callback');
        }
        if (!$sawIntent && is_array($intent)) {
            throw new RuntimeException('payment intent appeared during callback');
        }
        if (!is_array($intent)) {
            return [$openid, $phone, $draftId];
        }
        $phone = (string) ($intent['phone'] ?? '');
        $lockedOwner = trim((string) ($intent['owner_openid'] ?? ''));
        $lockedDraftId = max(0, (int) ($intent['draft_id'] ?? 0));
        if ($lockedDraftId > 0 && $lockedOwner === '') {
            throw new RuntimeException('payment intent draft has no durable owner');
        }
        if ($lockedOwner !== '' && strlen($lockedOwner) > 64) {
            throw new RuntimeException('payment intent owner exceeds database limit');
        }
        if ($lockedOwner !== $intentOwner || $lockedDraftId !== $intentDraftId) {
            throw new RuntimeException(self::SUBJECT_CHANGED);
        }
        if ($openid === '' && $lockedOwner !== '') {
            $openid = $lockedOwner;
        }
        if ($draftId <= 0 && $lockedDraftId > 0) {
            $draftId = $lockedDraftId;
        }
        return [$openid, $phone, $draftId];
    }

    /** @return array<string,mixed>|null */
    private function lockAccountIfPresent(string $openid): ?array
    {
        if ($openid === '') {
            return null;
        }

        $account = $this->db->getRowStrict(
            'SELECT openid, username FROM wx_users WHERE openid = ? LIMIT 1 FOR UPDATE',
            [$openid]
        );
        return is_array($account) ? $account : null;
    }
}
