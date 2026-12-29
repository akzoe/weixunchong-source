<?php

declare(strict_types=1);

require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../Logging/Logger.php';
require_once __DIR__ . '/../SmsDelivery/SmsDelivery.php';
require_once __DIR__ . '/PetMaterialDelivery.php';

final class PublicExpiryMaintenance
{
    private Database $db;

    /** @var callable|null */
    private $expiryReminderSender;

    public function __construct(?Database $db = null, ?callable $expiryReminderSender = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->expiryReminderSender = $expiryReminderSender;
    }

    /**
     * Queues reminders exactly once, 24 hours before a managed public link
     * closes. Queuing is durable and does not expose a phone outside this root.
     */
    public function queueDuePublicExpiryReminders(): int
    {
        return $this->db->runInTransaction(function (): int {
            $rows = $this->db->getAllStrict(
                "SELECT d.id FROM wx_pet_deliveries d WHERE d.status IN ('public', 'contact_hidden') "
                . 'AND d.expires_at IS NOT NULL AND d.expires_at > NOW() '
                . 'AND d.expires_at <= DATE_ADD(NOW(), INTERVAL 24 HOUR) '
                . 'AND NOT EXISTS (SELECT 1 FROM wx_pet_delivery_public_expiry_reminders r WHERE r.delivery_id = d.id) '
                . 'ORDER BY d.id ASC FOR UPDATE'
            );
            $queued = 0;
            foreach ($rows as $row) {
                $deliveryId = (int) ($row['id'] ?? 0);
                if ($deliveryId <= 0) {
                    continue;
                }
                if ($this->db->insertIgnore('wx_pet_delivery_public_expiry_reminders', [
                    'delivery_id' => $deliveryId,
                    'status' => 'queued',
                    'attempt_count' => 0,
                ]) > 0) {
                    $queued++;
                }
            }
            return $queued;
        });
    }

    /** @return array{claimed:int,sent:int,retried:int,failed:int} */
    public function processPublicExpiryReminders(int $batchSize = 10): array
    {
        $stats = ['claimed' => 0, 'sent' => 0, 'retried' => 0, 'failed' => 0];
        for ($i = 0; $i < max(1, min(50, $batchSize)); $i++) {
            $lease = $this->claimPublicExpiryReminder();
            if ($lease === null) {
                break;
            }
            $stats['claimed']++;
            $smsAccepted = false;
            try {
                $sent = $this->sendAndCompletePublicExpiryReminder($lease, $smsAccepted);
                if ($sent === null) {
                    continue;
                }
                if ($sent) {
                    $stats['sent']++;
                    continue;
                }
                throw new RuntimeException('public expiry reminder was not sent');
            } catch (Throwable $e) {
                Logger::channel('cli')->warning('[PetMaterialDelivery] public expiry reminder failed: ' . $e->getMessage());
                if ($smsAccepted) {
                    if ($this->settleSentPublicExpiryReminder($lease)) {
                        $stats['sent']++;
                    }
                    continue;
                }
                if ($this->releaseFailedPublicExpiryReminder($lease)) {
                    $stats[(int) $lease['attempt_count'] >= 3 ? 'failed' : 'retried']++;
                }
            }
        }
        return $stats;
    }

    /**
     * Closes every due public link. Reminder delivery is only best-effort:
     * missed cron windows and a stuck notification lease must never keep a
     * personal page or its random public ID online past its expiry.
     */
    public function expireDueDeliveries(): int
    {
        return (int) $this->db->update(
            'wx_pet_deliveries',
            ['status' => PetMaterialDelivery::EXPIRED, 'public_id' => null, 'public_contact_enabled' => 0],
            'status IN (?, ?) AND expires_at IS NOT NULL AND expires_at <= NOW()',
            [PetMaterialDelivery::PUBLIC, PetMaterialDelivery::CONTACT_HIDDEN]
        );
    }

    /** @return array{id:int,delivery_id:int,public_id:string,phone:string,attempt_count:int,lease_token:string}|null */
    private function claimPublicExpiryReminder(): ?array
    {
        return $this->db->runInTransaction(function (): ?array {
            $row = $this->db->getRowStrict(
                "SELECT r.id, r.delivery_id, r.attempt_count, d.public_id, d.contact_phone AS phone FROM wx_pet_delivery_public_expiry_reminders r "
                . 'INNER JOIN wx_pet_deliveries d ON d.id = r.delivery_id '
                . "WHERE ((r.status = 'queued' AND (r.next_attempt_at IS NULL OR r.next_attempt_at <= NOW())) "
                . "OR (r.status = 'running' AND r.lease_expires_at IS NOT NULL AND r.lease_expires_at <= NOW())) "
                . "AND d.status IN ('public', 'contact_hidden') AND d.expires_at > NOW() ORDER BY r.id ASC LIMIT 1 FOR UPDATE"
            );
            if (!is_array($row) || (int) ($row['id'] ?? 0) <= 0 || (int) ($row['delivery_id'] ?? 0) <= 0
                || trim((string) ($row['public_id'] ?? '')) === '' || trim((string) ($row['phone'] ?? '')) === '') {
                return null;
            }
            $token = bin2hex(random_bytes(32));
            if ($this->db->update('wx_pet_delivery_public_expiry_reminders', [
                'status' => 'running', 'lease_token_hash' => hash('sha256', $token),
                'lease_expires_at' => date('Y-m-d H:i:s', time() + 300),
                'attempt_count' => (int) $row['attempt_count'] + 1,
            ], "id = ? AND (status = 'queued' OR (status = 'running' AND lease_expires_at IS NOT NULL AND lease_expires_at <= NOW()))", [(int) $row['id']]) !== 1) {
                return null;
            }
            return [
                'id' => (int) $row['id'],
                'delivery_id' => (int) $row['delivery_id'],
                'public_id' => (string) $row['public_id'],
                'phone' => (string) $row['phone'],
                'attempt_count' => (int) $row['attempt_count'] + 1,
                'lease_token' => $token,
            ];
        });
    }

    /** @param array{id:int,delivery_id:int,public_id:string,phone:string,attempt_count:int,lease_token:string} $lease */
    private function sendAndCompletePublicExpiryReminder(array $lease, bool &$smsAccepted): ?bool
    {
        return $this->db->runInTransaction(function () use ($lease, &$smsAccepted): ?bool {
            $current = $this->db->getRowStrict(
                "SELECT r.id FROM wx_pet_delivery_public_expiry_reminders r INNER JOIN wx_pet_deliveries d ON d.id = r.delivery_id "
                . "WHERE r.id = ? AND r.status = 'running' AND r.lease_token_hash = ? AND d.id = ? AND d.public_id = ? "
                . "AND d.status IN ('public', 'contact_hidden') AND d.expires_at > NOW() LIMIT 1 FOR UPDATE",
                [(int) $lease['id'], hash('sha256', $lease['lease_token']), (int) $lease['delivery_id'], $lease['public_id']]
            );
            if (!is_array($current)) {
                return null;
            }
            $sent = $this->expiryReminderSender !== null
                ? call_user_func($this->expiryReminderSender, $lease['phone'])
                : SmsDelivery::sendForManagedDeliveryExpiryReminder($lease['phone']);
            $smsAccepted = !empty($sent['success']);
            return $smsAccepted && $this->completePublicExpiryReminder($lease);
        });
    }

    /** @param array{id:int,delivery_id:int,public_id:string,phone:string,attempt_count:int,lease_token:string} $lease */
    private function settleSentPublicExpiryReminder(array $lease): bool
    {
        try {
            return $this->db->runInTransaction(function () use ($lease): bool {
                return $this->db->update('wx_pet_delivery_public_expiry_reminders', [
                    'status' => 'sent', 'lease_token_hash' => null, 'lease_expires_at' => null,
                    'sent_at' => date('Y-m-d H:i:s'), 'safe_error' => null,
                ], "id = ? AND status = 'running' AND lease_token_hash = ?",
                    [(int) $lease['id'], hash('sha256', $lease['lease_token'])]) === 1;
            });
        } catch (Throwable $e) {
            Logger::channel('cli')->error('[PetMaterialDelivery] reminder send receipt unsettled: ' . $e->getMessage());
            return false;
        }
    }

    /** @param array{id:int,delivery_id:int,public_id:string,phone:string,attempt_count:int,lease_token:string} $lease */
    private function completePublicExpiryReminder(array $lease): bool
    {
        return $this->db->update('wx_pet_delivery_public_expiry_reminders', [
            'status' => 'sent', 'lease_token_hash' => null, 'lease_expires_at' => null,
            'sent_at' => date('Y-m-d H:i:s'), 'safe_error' => null,
        ], "id = ? AND status = 'running' AND lease_token_hash = ? "
            . 'AND EXISTS (SELECT 1 FROM wx_pet_deliveries d WHERE d.id = ? AND d.public_id = ? '
            . "AND d.status IN ('public', 'contact_hidden') AND d.expires_at > NOW())",
            [(int) $lease['id'], hash('sha256', $lease['lease_token']), (int) $lease['delivery_id'], $lease['public_id']]) === 1;
    }

    /** @param array{id:int,delivery_id:int,public_id:string,phone:string,attempt_count:int,lease_token:string} $lease */
    private function releaseFailedPublicExpiryReminder(array $lease): bool
    {
        $failed = (int) $lease['attempt_count'] >= 3;
        return $this->db->update('wx_pet_delivery_public_expiry_reminders', [
            'status' => $failed ? 'failed' : 'queued', 'lease_token_hash' => null, 'lease_expires_at' => null,
            'next_attempt_at' => $failed ? null : date('Y-m-d H:i:s', time() + ((int) $lease['attempt_count'] >= 2 ? 300 : 60)),
            'safe_error' => '公开到期提醒暂时不可用。',
        ], "id = ? AND status = 'running' AND lease_token_hash = ?", [(int) $lease['id'], hash('sha256', $lease['lease_token'])]) === 1;
    }
}
