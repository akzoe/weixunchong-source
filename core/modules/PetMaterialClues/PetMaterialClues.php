<?php

declare(strict_types=1);

require_once __DIR__ . '/../SmsDelivery/SmsDelivery.php';
require_once __DIR__ . '/../AccountSubject/AccountSubjectWriteGuard.php';
require_once __DIR__ . '/../AdminSecurity/AdminOpService.php';
require_once __DIR__ . '/../InputSafety/InputFilter.php';
require_once __DIR__ . '/../Logging/Logger.php';

/**
 * Owns visitor clues from a live public notice into the owner's private workspace.
 * These rows are not generation jobs.
 */
final class PetMaterialClues
{
    public const VISITOR_MESSAGE = '感谢您提供线索。';

    private const NEW = 'new';
    private const ARCHIVED = 'archived';
    private const USEFUL = 'useful';
    private const REPORTED = 'reported';
    private const OWNER_STATUSES = [self::NEW, self::ARCHIVED, self::USEFUL];

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    public static function visitorHash(string $publicId, string $ip, string $userAgent): string
    {
        return hash('sha256', $publicId . '|' . $ip . '|' . substr($userAgent, 0, 180));
    }

    /**
     * @return array{kind:string,message:string,stored:bool}
     */
    public function submitFromPublic(
        string $publicId,
        string $body,
        string $contactPhone,
        string $seenAt,
        string $visitorHash,
        string $honeypot,
        bool $challengeSatisfied
    ): array {
        $ack = ['kind' => 'accepted', 'message' => self::VISITOR_MESSAGE, 'stored' => false];
        $failure = ['kind' => 'unavailable', 'message' => '暂时无法确认提交结果，请稍后重试。', 'stored' => false];
        if (preg_match('/^[a-f0-9]{32}$/', $publicId) !== 1 || trim($honeypot) !== '' || !$challengeSatisfied) {
            return $ack;
        }
        $body = InputFilter::sanitizeString($body, 500);
        $contactPhone = InputFilter::sanitizeString($contactPhone, 11);
        $visitorHash = strtolower(trim($visitorHash));
        if ($body === '' || mb_strlen($body, 'UTF-8') < 2 || preg_match('/^[a-f0-9]{64}$/', $visitorHash) !== 1) {
            return $ack;
        }
        if ($contactPhone !== '' && !InputFilter::validatePhone($contactPhone)) {
            $contactPhone = '';
        }
        $seenAt = $this->normalizeSeenAt($seenAt);

        $ownsTransaction = !$this->db->inTransaction();
        try {
            if ($ownsTransaction) {
                $this->db->beginTransaction();
            }
            $delivery = $this->db->getRowStrict(
                "SELECT id FROM wx_pet_deliveries WHERE public_id = ? "
                . "AND status IN ('public', 'contact_hidden') "
                . "AND (expires_at IS NULL OR expires_at > NOW()) LIMIT 1 FOR UPDATE",
                [$publicId]
            );
            if (!is_array($delivery) || (int) ($delivery['id'] ?? 0) <= 0) {
                return $ownsTransaction ? $this->rollBack($ack) : $ack;
            }
            $deliveryId = (int) $delivery['id'];
            $hourly = $this->db->getRowStrict(
                'SELECT COUNT(*) AS n FROM wx_pet_delivery_clues '
                . 'WHERE public_id = ? AND visitor_hash = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)',
                [$publicId, $visitorHash]
            );
            if ((int) ($hourly['n'] ?? 0) >= 3) {
                return $ownsTransaction ? $this->rollBack($ack) : $ack;
            }
            $inserted = $this->db->insert('wx_pet_delivery_clues', [
                'delivery_id' => $deliveryId,
                'public_id' => $publicId,
                'visitor_hash' => $visitorHash,
                'body' => $body,
                'contact_phone' => $contactPhone === '' ? null : $contactPhone,
                'seen_at' => $seenAt,
                'status' => self::NEW,
            ]);
            if ((int) $inserted <= 0) {
                return $ownsTransaction ? $this->rollBack($failure) : $failure;
            }
            SmsDelivery::noticeAfterCommit($this->db, SmsDelivery::CLUE, (int) $inserted);
            if ($ownsTransaction) {
                $this->db->commit();
            }
            $ack['stored'] = true;
            return $ack;
        } catch (Throwable $error) {
            if ($ownsTransaction) {
                $this->rollbackQuietly();
            }
            Logger::channel('default')->warning('[PetMaterialClues::submitFromPublic] unavailable');
            return $failure;
        }
    }

    /**
     * @return array{kind:string,notice:?array{label:string,message:string,new_count:int},items:array<int,array<string,mixed>>}
     */
    public function listForOwner(int $deliveryId, int $versionNumber, string $openid): array
    {
        $empty = ['kind' => 'workspace', 'notice' => null, 'items' => []];
        if ($this->ownedDelivery($deliveryId, $versionNumber, $openid, false) === null) {
            return $empty;
        }
        $rows = $this->db->getAllStrict(
            'SELECT id, body, contact_phone, seen_at, status, created_at FROM wx_pet_delivery_clues '
            . "WHERE delivery_id = ? AND status IN ('new','archived','useful') ORDER BY id DESC",
            [$deliveryId]
        );
        $items = [];
        $newCount = 0;
        foreach ($rows as $row) {
            if (!is_array($row) || (int) ($row['id'] ?? 0) <= 0) {
                continue;
            }
            $status = (string) ($row['status'] ?? '');
            if ($status === self::NEW) {
                $newCount++;
            }
            $contact = trim((string) ($row['contact_phone'] ?? ''));
            $items[] = [
                'id' => (int) $row['id'],
                'body' => (string) ($row['body'] ?? ''),
                'contact' => $contact,
                'seen_at' => trim((string) ($row['seen_at'] ?? '')),
                'status' => $status,
                'status_label' => $this->ownerStatusLabel($status),
                'created_at' => (string) ($row['created_at'] ?? ''),
            ];
        }
        $notice = null;
        if ($newCount > 0) {
            $notice = [
                'label' => '新线索',
                'message' => '有人留下了寻宠线索，请在下方查看。',
                'new_count' => $newCount,
            ];
        }
        return ['kind' => 'workspace', 'notice' => $notice, 'items' => $items];
    }

    /**
     * @return array{kind:string,message:string}
     */
    public function actForOwner(int $deliveryId, int $versionNumber, string $openid, int $clueId, string $action): array
    {
        $next = $this->ownerActionStatus($action);
        if ($next === null || $clueId <= 0) {
            return ['kind' => 'invalid', 'message' => '暂时无法处理这条线索，请刷新后重试。'];
        }
        try {
            $this->db->beginTransaction();
            (new AccountSubjectWriteGuard($this->db))->lockActiveAccount($openid);
            if ($this->ownedDelivery($deliveryId, $versionNumber, $openid, true) === null) {
                return $this->rollBack(['kind' => 'unavailable', 'message' => '暂时无法处理这条线索，请刷新后重试。']);
            }
            $clue = $this->db->getRowStrict(
                'SELECT id, status FROM wx_pet_delivery_clues WHERE id = ? AND delivery_id = ? LIMIT 1 FOR UPDATE',
                [$clueId, $deliveryId]
            );
            if (!is_array($clue) || !in_array((string) ($clue['status'] ?? ''), self::OWNER_STATUSES, true)) {
                return $this->rollBack(['kind' => 'unavailable', 'message' => '暂时无法处理这条线索，请刷新后重试。']);
            }
            if ($clue['status'] !== $next) {
                $updated = $this->db->update(
                    'wx_pet_delivery_clues',
                    ['status' => $next],
                    "id = ? AND delivery_id = ? AND status IN ('new','archived','useful')",
                    [$clueId, $deliveryId]
                );
                if ($updated !== 1) {
                    return $this->rollBack(['kind' => 'unavailable', 'message' => '暂时无法处理这条线索，请刷新后重试。']);
                }
            }
            $this->db->commit();
            return ['kind' => 'accepted', 'message' => $this->ownerActionMessage($next)];
        } catch (Throwable $error) {
            $this->rollbackQuietly();
            Logger::channel('default')->warning('[PetMaterialClues::actForOwner] unavailable');
            return ['kind' => 'unavailable', 'message' => '暂时无法处理这条线索，请刷新后重试。'];
        }
    }

    /**
     * @return array{items:array<int,array{id:int,delivery_id:int,body:string,contact:string,created_at:string}>,page:int,total_pages:int}
     */
    public function listReportedForAdmin(int $page = 1): array
    {
        $pageSize = 50;
        $count = $this->db->getRowStrict("SELECT COUNT(*) AS total FROM wx_pet_delivery_clues WHERE status = 'reported'");
        $totalPages = max(1, (int) ceil((int) ($count['total'] ?? 0) / $pageSize));
        $page = min($totalPages, max(1, $page));
        $rows = $this->db->getAllStrict(
            'SELECT id, delivery_id, body, contact_phone, created_at FROM wx_pet_delivery_clues '
            . "WHERE status = 'reported' ORDER BY id ASC LIMIT ? OFFSET ?",
            [$pageSize, ($page - 1) * $pageSize]
        );
        $items = [];
        $ids = [];
        foreach ($rows as $row) {
            if (!is_array($row) || (int) ($row['id'] ?? 0) <= 0) {
                continue;
            }
            $id = (int) $row['id'];
            $ids[] = $id;
            $items[] = [
                'id' => $id,
                'delivery_id' => (int) ($row['delivery_id'] ?? 0),
                'body' => (string) ($row['body'] ?? ''),
                'contact' => trim((string) ($row['contact_phone'] ?? '')),
                'created_at' => (string) ($row['created_at'] ?? ''),
            ];
        }
        if ($ids !== []) {
            AdminOpService::log('managed_clues_review', 'ids=' . implode(',', $ids));
        }
        return ['items' => $items, 'page' => $page, 'total_pages' => $totalPages];
    }

    public function anonymizeFinderContactsAfterRecovery(): int
    {
        $rows = $this->db->getAllStrict(
            'SELECT c.id FROM wx_pet_delivery_clues c INNER JOIN wx_pet_deliveries d ON d.id = c.delivery_id '
            . "WHERE d.status = 'recovered' AND d.recovered_at IS NOT NULL "
            . 'AND d.recovered_at < DATE_SUB(NOW(), INTERVAL 30 DAY) '
            . "AND c.contact_phone IS NOT NULL AND c.contact_phone <> ''",
            []
        );
        $changed = 0;
        foreach ($rows as $row) {
            if (!is_array($row) || (int) ($row['id'] ?? 0) <= 0) {
                continue;
            }
            $changed += $this->db->update(
                'wx_pet_delivery_clues',
                ['contact_phone' => null],
                'id = ?',
                [(int) $row['id']]
            ) ? 1 : 0;
        }
        return $changed;
    }

    /** @return array<string,mixed>|null */
    private function ownedDelivery(int $deliveryId, int $versionNumber, string $openid, bool $forUpdate): ?array
    {
        if ($deliveryId <= 0 || $versionNumber <= 0 || trim($openid) === '') {
            return null;
        }
        $sql = 'SELECT id FROM wx_pet_deliveries WHERE id = ? AND owner_openid = ? AND current_version = ? LIMIT 1';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $row = $this->db->getRowStrict($sql, [$deliveryId, trim($openid), $versionNumber]);
        return is_array($row) ? $row : null;
    }

    private function ownerActionStatus(string $action): ?string
    {
        if ($action === 'archive') {
            return self::ARCHIVED;
        }
        if ($action === 'useful') {
            return self::USEFUL;
        }
        if ($action === 'report') {
            return self::REPORTED;
        }
        return null;
    }

    private function ownerActionMessage(string $status): string
    {
        if ($status === self::ARCHIVED) {
            return '已归档。';
        }
        if ($status === self::USEFUL) {
            return '已标记为有用。';
        }
        return '已举报，这条线索已从工作区隐藏。';
    }

    private function ownerStatusLabel(string $status): string
    {
        if ($status === self::ARCHIVED) {
            return '已归档';
        }
        if ($status === self::USEFUL) {
            return '有用';
        }
        return '新线索';
    }

    private function normalizeSeenAt(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $value .= ' 00:00:00';
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}$/', $value) === 1) {
            $value = str_replace('T', ' ', $value) . ':00';
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/', $value) === 1) {
            $value = str_replace('T', ' ', $value);
        } else {
            return null;
        }

        // Invalid or future sighting times are not evidence. Keep the useful
        // clue text, but never persist an impossible observation timestamp.
        $seen = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value);
        if ($seen === false || $seen->format('Y-m-d H:i:s') !== $value
            || $seen > new \DateTimeImmutable('now')) {
            return null;
        }
        return $value;
    }

    /** @param array{kind:string,message:string,stored?:bool} $result */
    private function rollBack(array $result): array
    {
        $this->db->rollback();
        return $result;
    }

    private function rollbackQuietly(): void
    {
        if ($this->db->inTransaction()) {
            $this->db->rollback();
        }
    }
}
