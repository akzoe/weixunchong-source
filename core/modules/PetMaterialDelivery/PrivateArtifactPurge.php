<?php

declare(strict_types=1);

require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../Logging/Logger.php';
require_once __DIR__ . '/PetMaterialArtifactStore.php';

final class PrivateArtifactPurge
{
    private Database $db;

    /** @var callable|null */
    private $artifactDeleter;

    public function __construct(?Database $db = null, ?callable $artifactDeleter = null)
    {
        $this->db = $db ?? Database::getInstance();
        $this->artifactDeleter = $artifactDeleter;
    }

    public function enqueue(string $artifactRef, ?string $nextAttemptAt = null): void
    {
        $row = [
            'artifact_ref' => $artifactRef,
            'artifact_ref_hash' => hash('sha256', $artifactRef),
            'status' => 'queued',
            'attempt_count' => 0,
        ];
        if ($nextAttemptAt !== null) {
            $row['next_attempt_at'] = $nextAttemptAt;
        }
        $this->db->insertIgnore('wx_pet_delivery_artifact_purges', $row);
    }

    public function retractQueued(string $artifactRef): void
    {
        $this->db->delete('wx_pet_delivery_artifact_purges', 'artifact_ref_hash = ? AND status = ?', [hash('sha256', $artifactRef), 'queued']);
    }

    /**
     * Deletes private COS objects queued by account termination. The database
     * queue survives a transport failure, so a temporary COS outage cannot turn
     * into permanent untracked private material.
     *
     * @return array{claimed:int,succeeded:int,retried:int,failed:int}
     */
    public function purgeTerminatedArtifacts(int $batchSize = 10): array
    {
        $batchSize = max(1, min(50, $batchSize));
        $stats = ['claimed' => 0, 'succeeded' => 0, 'retried' => 0, 'failed' => 0];
        for ($i = 0; $i < $batchSize; $i++) {
            $lease = $this->claimArtifactPurge();
            if ($lease === null) {
                break;
            }
            $stats['claimed']++;
            try {
                if ($this->artifactDeleter !== null) {
                    call_user_func($this->artifactDeleter, $lease['artifact_ref']);
                } else {
                    (new PetMaterialArtifactStore())->delete($lease['artifact_ref']);
                }
                if ($this->completeArtifactPurge($lease)) {
                    $stats['succeeded']++;
                }
            } catch (Throwable $e) {
                Logger::channel('cli')->warning('[PetMaterialDelivery] artifact purge failed: ' . $e->getMessage());
                if ($this->releaseFailedArtifactPurge($lease)) {
                    $stats[(int) $lease['attempt_count'] >= 3 ? 'failed' : 'retried']++;
                }
            }
        }
        return $stats;
    }

    /** @return array{id:int,artifact_ref:string,attempt_count:int,lease_token:string}|null */
    private function claimArtifactPurge(): ?array
    {
        return $this->db->runInTransaction(function (): ?array {
            $row = $this->db->getRowStrict(
                "SELECT id, artifact_ref, attempt_count FROM wx_pet_delivery_artifact_purges "
                . "WHERE ((status = 'queued' OR status = 'failed') AND (next_attempt_at IS NULL OR next_attempt_at <= NOW()) "
                . "OR (status = 'running' AND lease_expires_at IS NOT NULL AND lease_expires_at <= NOW())) "
                . 'AND NOT EXISTS (SELECT 1 FROM wx_pet_delivery_jobs j '
                . 'INNER JOIN wx_pet_deliveries d ON d.id = j.delivery_id '
                . 'WHERE j.artifact_ref = wx_pet_delivery_artifact_purges.artifact_ref AND j.status = \'succeeded\' '
                . "AND (d.status <> 'refunded' OR d.private_access_revoked_at IS NULL)) "                . 'ORDER BY id ASC LIMIT 1 FOR UPDATE'
            );
            if (!is_array($row) || (int) ($row['id'] ?? 0) <= 0 || trim((string) ($row['artifact_ref'] ?? '')) === '') {
                return null;
            }
            $leaseToken = bin2hex(random_bytes(32));
            $updated = $this->db->update(
                'wx_pet_delivery_artifact_purges',
                [
                    'status' => 'running',
                    'lease_token_hash' => hash('sha256', $leaseToken),
                    'lease_expires_at' => date('Y-m-d H:i:s', time() + 300),
                    'attempt_count' => (int) $row['attempt_count'] + 1,
                ],
                "id = ? AND (status = 'queued' OR status = 'failed' OR (status = 'running' AND lease_expires_at IS NOT NULL AND lease_expires_at <= NOW()))",
                [(int) $row['id']]
            );
            if ($updated !== 1) {
                return null;
            }
            return [
                'id' => (int) $row['id'],
                'artifact_ref' => (string) $row['artifact_ref'],
                'attempt_count' => (int) $row['attempt_count'] + 1,
                'lease_token' => $leaseToken,
            ];
        });
    }

    /** @param array{id:int,artifact_ref:string,attempt_count:int,lease_token:string} $lease */
    private function completeArtifactPurge(array $lease): bool
    {
        return $this->db->update(
            'wx_pet_delivery_artifact_purges',
            [
                'status' => 'succeeded',
                'lease_token_hash' => null,
                'lease_expires_at' => null,
                'completed_at' => date('Y-m-d H:i:s'),
                'safe_error' => null,
            ],
            "id = ? AND status = 'running' AND lease_token_hash = ?",
            [(int) $lease['id'], hash('sha256', $lease['lease_token'])]
        ) === 1;
    }

    /** @param array{id:int,artifact_ref:string,attempt_count:int,lease_token:string} $lease */
    private function releaseFailedArtifactPurge(array $lease): bool
    {
        $failed = (int) $lease['attempt_count'] >= 3;
        return $this->db->update(
            'wx_pet_delivery_artifact_purges',
            [
                'status' => $failed ? 'failed' : 'queued',
                'lease_token_hash' => null,
                'lease_expires_at' => null,
                'next_attempt_at' => $failed
                    ? date('Y-m-d H:i:s', time() + 86400)
                    : date('Y-m-d H:i:s', time() + ((int) $lease['attempt_count'] >= 2 ? 300 : 60)),
                'safe_error' => '私有素材删除暂时不可用。',
            ],
            "id = ? AND status = 'running' AND lease_token_hash = ?",
            [(int) $lease['id'], hash('sha256', $lease['lease_token'])]
        ) === 1;
    }
}
