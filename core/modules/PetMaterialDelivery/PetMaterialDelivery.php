<?php

declare(strict_types=1);

require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../../OpaqueTokenCodec.php';
require_once __DIR__ . '/PetMaterialArtifactStore.php';
require_once __DIR__ . '/PetMaterialRenderer.php';
require_once __DIR__ . '/Internal/OwnerWorkspaceProjection.php';
require_once __DIR__ . '/PrivateArtifactPurge.php';
require_once __DIR__ . '/../PetMaterialAfterSales/PetMaterialAfterSales.php';
require_once __DIR__ . '/../OrderRecords/OrderRepository.php';
require_once __DIR__ . '/../SmsDelivery/SmsDelivery.php';

/**
 * Owns the durable lifecycle of paid pet-search material delivery.
 *
 * Callers create an immutable v1 snapshot after PaymentIntent persistence, then
 * only a verified payment callback may start the three material jobs. Fact
 * changes and admin substitutes enqueue a successor version; they never overlay
 * a historical snapshot. Future binding, preview, publication and expiry flows
 * must enter through this root.
 */
final class PetMaterialDelivery
{
    public const AWAITING_PAYMENT = 'awaiting_payment';
    public const GENERATING = 'generating';
    public const READY_PRIVATE = 'ready_private';
    public const GENERATION_FAILED = 'generation_failed';
    public const PUBLIC = 'public';
    public const CONTACT_HIDDEN = 'contact_hidden';
    public const RECOVERED = 'recovered';
    public const CLOSED = 'closed';
    public const EXPIRED = 'expired';
    public const REFUNDED = 'refunded';

    public const DELIVERY_STATUSES = [
        self::AWAITING_PAYMENT,
        self::GENERATING,
        self::READY_PRIVATE,
        self::GENERATION_FAILED,
        self::PUBLIC,
        self::CONTACT_HIDDEN,
        self::RECOVERED,
        self::CLOSED,
        self::EXPIRED,
        self::REFUNDED,
    ];

    public const JOB_QUEUED = 'queued';
    public const JOB_RUNNING = 'running';
    public const JOB_SUCCEEDED = 'succeeded';
    public const JOB_FAILED = 'failed';
    public const JOB_CANCELLED = 'cancelled';

    public const JOB_STATUSES = [
        self::JOB_QUEUED,
        self::JOB_RUNNING,
        self::JOB_SUCCEEDED,
        self::JOB_FAILED,
        self::JOB_CANCELLED,
    ];

    public const PUBLIC_DAYS = 30;
    public const MATERIAL_PAGE = 'page';
    public const MATERIAL_PHONE = 'phone';
    public const MATERIAL_A4 = 'a4';

    public const MATERIALS = [
        self::MATERIAL_PAGE,
        self::MATERIAL_PHONE,
        self::MATERIAL_A4,
    ];

    /**
     * User-facing purpose names for material kinds (#472). Keys stay internal
     * identifiers; unknown kinds fall back to their raw key so the owner still
     * sees a distinguishable entry name.
     */
    public static function materialLabel(string $material): string
    {
        $labels = [
            self::MATERIAL_PAGE => '专属网页',
            self::MATERIAL_PHONE => '手机海报',
            self::MATERIAL_A4 => 'A4可打印海报',
        ];
        return $labels[$material] ?? $material;
    }

    /** Necessary checkout configuration, not proof of storage/SMS/rendering success.
     * @return array{ready:bool,missing:string[]} */
    public static function checkoutConfiguration(bool $anonymous = false): array
    {
        $missing = [];
        foreach (['PET_MATERIAL_COS_SECRET_ID', 'PET_MATERIAL_COS_SECRET_KEY', 'PET_MATERIAL_COS_REGION',
            'PET_MATERIAL_COS_BUCKET', 'PET_MATERIAL_DOWNLOAD_SECRET', 'PET_MATERIAL_CLAIM_SECRET'] as $key) {
            if (trim((string) EnvConfig::get($key, '')) === '') {
                $missing[] = $key;
            }
        }
        $renderer = trim((string) EnvConfig::get('PET_MATERIAL_RENDERER_BIN', ''));
        if ($renderer === '' || !is_file($renderer) || !is_executable($renderer)) {
            $missing[] = 'PET_MATERIAL_RENDERER_BIN';
        }
        if ($anonymous && !SmsDelivery::claimConfigurationReady()) {
            $missing[] = 'delivery_claim_sms';
        }
        return ['ready' => $missing === [], 'missing' => $missing];
    }

    private const RECOVERY_FIRST_FAILURE_MESSAGE = '生成遇到问题，已转人工处理。';
    private const RECOVERY_REPEATED_FAILURE_MESSAGE = '生成再次遇到问题，可重新催促处理。';

    private const SNAPSHOT_FIELDS = [
        'species', 'pet_name', 'breed', 'gender', 'color', 'size',
        'lost_date', 'lost_area', 'lost_location', 'photos',
        'description', 'contact_name', 'contact_phone',
    ];

    private Database $db;

    /** @var callable|null */
    private $artifactWriter;

    /** @var callable|null */
    private $artifactUrlSigner;

    /** @var callable|null */
    private $materialRenderer;

    /** @var callable|null */
    private $publicPhotoReader;

    private string $downloadSecret;

    private string $publicActionSecret;

    public function __construct(
        ?Database $db = null,
        ?callable $artifactWriter = null,
        ?callable $artifactUrlSigner = null,
        ?callable $materialRenderer = null,
        ?string $downloadSecret = null,
        ?string $publicActionSecret = null,
        ?callable $publicPhotoReader = null
    )
    {
        $this->db = $db ?? Database::getInstance();
        $this->publicPhotoReader = $publicPhotoReader;
        $this->artifactWriter = $artifactWriter;
        $this->artifactUrlSigner = $artifactUrlSigner;
        $this->materialRenderer = $materialRenderer;
        $this->downloadSecret = trim((string) ($downloadSecret ?? EnvConfig::get('PET_MATERIAL_DOWNLOAD_SECRET', '')));
        $configuredActionSecret = trim((string) EnvConfig::get('PET_MATERIAL_PUBLIC_ACTION_SECRET', ''));
        $this->publicActionSecret = trim((string) (
            $publicActionSecret !== null
                ? $publicActionSecret
                : ($configuredActionSecret !== '' ? $configuredActionSecret : $this->downloadSecret)
        ));
    }

    /**
     * Closes every version of a paid delivery after a trusted refund success fact.
     * The caller must already have locked and verified the managed refund row.
     */
    public function closeForCompletedRefund(int $deliveryId): bool
    {
        if ($deliveryId <= 0) {
            return false;
        }
        return $this->db->runInTransaction(function () use ($deliveryId): bool {
            $delivery = $this->db->getRowStrict(
                'SELECT id, current_version, status FROM wx_pet_deliveries WHERE id = ? LIMIT 1 FOR UPDATE',
                [$deliveryId]
            );
            if (!is_array($delivery) || (int) ($delivery['current_version'] ?? 0) <= 0) {
                return false;
            }
            if ((string) ($delivery['status'] ?? '') === self::REFUNDED) {
                return true;
            }
            $now = date('Y-m-d H:i:s');
            $updated = $this->db->update(
                'wx_pet_deliveries',
                [
                    'status' => self::REFUNDED,
                    'public_id' => null,
                    'public_contact_enabled' => 0,
                    'private_access_revoked_at' => $now,
                    'refund_completed_at' => $now,
                ],
                'id = ? AND current_version = ? AND status <> ?',
                [$deliveryId, (int) $delivery['current_version'], self::REFUNDED]
            );
            if ($updated !== 1) {
                return false;
            }
            $this->db->update(
                'wx_pet_delivery_jobs',
                ['status' => self::JOB_CANCELLED, 'cancelled_at' => $now, 'cancel_reason' => 'refund_completed',
                    'lease_token_hash' => null, 'lease_expires_at' => null, 'next_attempt_at' => null],
                "delivery_id = ? AND status IN ('queued', 'running')",
                [$deliveryId]
            );
            $this->db->update(
                'wx_pet_delivery_escalations',
                ['status' => 'resolved', 'resolved_at' => $now, 'user_message' => '交付已关闭。'],
                "delivery_id = ? AND status IN ('pending', 'processing')",
                [$deliveryId]
            );
            $artifacts = $this->db->getAllStrict(
                "SELECT artifact_ref FROM wx_pet_delivery_jobs WHERE delivery_id = ? "
                . "AND artifact_ref IS NOT NULL AND artifact_ref <> ''",
                [$deliveryId]
            );
            foreach ($artifacts as $artifact) {
                if (!is_array($artifact)) {
                    continue;
                }
                $artifactRef = trim((string) ($artifact['artifact_ref'] ?? ''));
                if ($artifactRef === '') {
                    continue;
                }
                (new PrivateArtifactPurge($this->db))->enqueue($artifactRef, $now);
            }
            return true;
        });
    }

    /** Validates readable, decodable and bounded source material before any provider intent is recorded. */
    public static function assertCheckoutPrerequisites(array $snapshot, string $phone, bool $anonymous, ?PetMaterialSourceImage $images = null): void
    {
        if (self::encodeSnapshot($snapshot, $phone) === null) {
            throw new InvalidArgumentException('寻宠资料不完整，请返回首页检查照片和联系方式。');
        }
        $testing = EnvConfig::get('ENV', 'production') === 'testing';
        if (!$testing && !self::checkoutConfiguration($anonymous)['ready']) {
            throw new RuntimeException('当前物料服务暂不可用，请稍后重试。');
        }
        if ($testing && $images === null) { return; }
        $images = $images ?? new PetMaterialSourceImage();
        if (!$images->canDecodePixels()) { throw new RuntimeException('当前图片处理暂不可用，请稍后重试。'); }
        $bytes = 0; $pixels = 0; $deadline = microtime(true) + 15;
        foreach ($snapshot['photos'] as $index => $url) {
            try { $image = $images->read($url); }
            catch (RuntimeException $error) { throw new RuntimeException('第 ' . ($index + 1) . ' 张照片暂时无法读取，请重新上传或稍后重试。'); }
            $bytes += strlen($image['content']); $pixels += $image['width'] * $image['height'];
            if ($bytes > PetMaterialRenderer::MAX_SOURCE_BYTES || $pixels > PetMaterialRenderer::MAX_SOURCE_PIXELS) {
                throw new InvalidArgumentException('照片合计过大，请减少照片或缩小尺寸后重新上传。');
            }
            if (!$images->pixelsDecode($image['content'])) {
                throw new InvalidArgumentException('第 ' . ($index + 1) . ' 张照片无法处理，请转换为 JPG 或 PNG 后重新上传。');
            }
            if (microtime(true) > $deadline) { throw new RuntimeException('照片检查暂时超时，请稍后重试。'); }
        }
    }

    /**
     * Persists the order snapshot before provider handoff. Phone is delivery
     * contact data only; it never grants account ownership.
     *
     * @param array<string,mixed> $snapshot already validated checkout facts
     * @return array{delivery_id:int,created:bool,status:string}
     */
    public function createAwaitingPayment(
        string $outTradeNo,
        string $planType,
        string $contactPhone,
        array $snapshot,
        bool $autoPublicAuthorized,
        string $ownerOpenid = ''
    ): array {
        $outTradeNo = trim($outTradeNo);
        $planType = trim($planType);
        $contactPhone = trim($contactPhone);
        $ownerOpenid = trim($ownerOpenid);
        $snapshotJson = self::encodeSnapshot($snapshot, $contactPhone);
        if ($outTradeNo === '' || $planType === '' || $snapshotJson === null) {
            throw new InvalidArgumentException('pet material delivery checkout facts are invalid');
        }
        // Test stacks replace external I/O. Production must never charge when the
        // configured delivery/anonymous recovery path is already known unavailable.
        if (EnvConfig::get('ENV', 'production') !== 'testing'
            && !self::checkoutConfiguration($ownerOpenid === '')['ready']) {
            throw new RuntimeException('pet material delivery configuration is unavailable');
        }

        return $this->db->runInTransaction(function () use (
            $outTradeNo,
            $planType,
            $contactPhone,
            $snapshotJson,
            $autoPublicAuthorized,
            $ownerOpenid
        ): array {
            $paymentIntent = $this->db->getRowStrict(
                'SELECT id, out_trade_no, phone, plan_type, owner_openid FROM wx_payment_intents WHERE out_trade_no = ? LIMIT 1 FOR UPDATE',
                [$outTradeNo]
            );
            if (!is_array($paymentIntent) || (int) ($paymentIntent['id'] ?? 0) <= 0) {
                throw new RuntimeException('payment intent is unavailable for pet material delivery');
            }

            $existing = $this->findByOutTradeNoForUpdate($outTradeNo);
            if ($existing !== null) {
                return [
                    'delivery_id' => (int) $existing['id'],
                    'created' => false,
                    'status' => (string) $existing['status'],
                ];
            }
            if ($this->newAdmissionIsClosed()) {
                throw new RuntimeException('pet material delivery admission is closed');
            }
            if ((string) ($paymentIntent['phone'] ?? '') !== $contactPhone
                || (string) ($paymentIntent['plan_type'] ?? '') !== $planType) {
                throw new RuntimeException('payment intent conflicts with pet material delivery');
            }

            $intentOwner = trim((string) ($paymentIntent['owner_openid'] ?? ''));
            if ($intentOwner !== '' && $ownerOpenid !== '' && $intentOwner !== $ownerOpenid) {
                throw new RuntimeException('payment intent owner conflicts with pet material delivery');
            }
            $ownerOpenid = $intentOwner !== '' ? $intentOwner : $ownerOpenid;

            $deliveryId = $this->createDelivery([
                'payment_intent_id' => (int) $paymentIntent['id'],
                'out_trade_no' => $outTradeNo,
                'owner_openid' => $ownerOpenid !== '' ? $ownerOpenid : null,
                'contact_phone' => $contactPhone,
                'plan_type' => $planType,
                'auto_public_authorized' => 0,
                'status' => self::AWAITING_PAYMENT,
                'current_version' => 1,
            ]);
            if ($deliveryId <= 0) {
                throw new RuntimeException('pet material delivery insert failed');
            }

            $versionId = $this->createVersion([
                'delivery_id' => $deliveryId,
                'version_number' => 1,
                'snapshot_json' => $snapshotJson,
                'immediate_public_authorized' => $autoPublicAuthorized ? 1 : 0,
            ]);
            if ($versionId <= 0) {
                throw new RuntimeException('pet material delivery version insert failed');
            }

            return [
                'delivery_id' => $deliveryId,
                'created' => true,
                'status' => self::AWAITING_PAYMENT,
            ];
        });
    }

    /**
     * Lets a verified payment callback explicitly separate a new delivery from a
     * historical voucher order. Only an existing delivery is managed; callers
     * must never infer this from an order number or a PaymentIntent alone.
     *
     * @return array{kind:string,delivery_id?:int,started?:bool,status?:string}
     */
    public function confirmVerifiedPaymentIfManaged(string $outTradeNo): array
    {
        $outTradeNo = trim($outTradeNo);
        if ($outTradeNo === '') {
            throw new InvalidArgumentException('pet material delivery order number is required');
        }

        return $this->db->runInTransaction(function () use ($outTradeNo): array {
            $delivery = $this->findByOutTradeNoForUpdate($outTradeNo);
            if ($delivery === null) {
                return ['kind' => 'unmanaged'];
            }

            $started = $this->startVerifiedPaymentForLockedDelivery($delivery);
            // #410 提交即立单：与交付确认同一事务，把表单提交时立的待支付
            // 订单行翻转为已付，「我的订单」/详情/续付立即收敛到「已支付」。
            // 仅在首次真实转换时写——重放确认（started=false）必须零写入。
            // 翻转幂等：WHERE 守卫只作用仍未付的行。
            if (!empty($started['started'])) {
                SmsDelivery::noticeAfterCommit($this->db, SmsDelivery::SUBMITTED, (int) $started['delivery_id']);
                (new OrderRepository($this->db))->markPendingPayOrderPaid(
                    $outTradeNo,
                    time(),
                    'provider_pay'
                );
            }

            return ['kind' => 'managed'] + $started;
        });
    }

    /**
     * Runs a bounded, CLI-only batch. A job is never renderable until its lease
     * belongs to this worker and its version is still the delivery's current one.
     *
     * @return array{claimed:int,succeeded:int,retried:int,failed:int,escalated:int}
     */
    public function runGenerationWorker(int $batchSize = 10): array
    {
        $batchSize = max(1, min(50, $batchSize));
        $stats = ['claimed' => 0, 'succeeded' => 0, 'retried' => 0, 'failed' => 0, 'escalated' => 0];
        for ($index = 0; $index < $batchSize; $index++) {
            if ($this->failExpiredGenerationLeaseAtRetryBudget()) {
                $stats['failed']++;
                $stats['escalated']++;
                continue;
            }
            $lease = $this->claimNextGenerationJob();
            if ($lease === null) {
                break;
            }
            $stats['claimed']++;
            try {
                $artifact = $this->renderAndStoreArtifact($lease);
                if ($this->completeLeasedJob($lease, $artifact)) {
                    $stats['succeeded']++;
                }
            } catch (Throwable $e) {
                $outcome = $this->releaseFailedLease($lease, $this->safeGenerationFailure($e));
                $stats[$outcome]++;
                if ($outcome === 'failed') {
                    $stats['escalated']++;
                }
            }
        }
        return $stats;
    }

    /**
     * Signs an opaque, short-lived private-download locator. It contains no order,
     * artifact or contact fact; redemption still enforces the current owner.
     */
    public function issueWorkspaceDownloadToken(int $deliveryId, int $versionNumber, string $material): string
    {
        if ($deliveryId <= 0 || $versionNumber <= 0 || !in_array($material, self::MATERIALS, true)
            || $this->downloadSecret === '') {
            return '';
        }
        $payload = $deliveryId . '.' . $versionNumber . '.' . $material . '.' . (time() + 300);
        $token = OpaqueTokenCodec::seal($payload, $this->downloadSecret);
        if ($token === '') {
            throw new RuntimeException('pet material download is unavailable');
        }
        return $token;
    }

    public function redeemPrivateArtifactToken(string $token, string $openid): string
    {
        $openid = trim($openid);
        $payload = $this->decryptWorkspaceDownloadToken($token);
        if ($payload === null || $openid === '' || $payload['expires_at'] < time()) {
            throw new RuntimeException('pet material download is unavailable');
        }
        return $this->issuePrivateArtifactUrlForVersion($payload['delivery_id'], $payload['version_number'], $payload['material'], $openid);
    }

    /**
     * Returns the owner-bound order number an intact download token points at,
     * so a failed download can land back on that order's workspace (#477). An
     * invalid signature, malformed payload, or a delivery the subject does not
     * own all resolve to '' — the caller then keeps the conservative public
     * recovery page. The order number never comes from user input.
     */
    public function ownedOutTradeNoForDownloadToken(string $token, string $openid): string
    {
        $openid = trim($openid);
        $payload = $this->decryptWorkspaceDownloadToken($token);
        if ($payload === null || $openid === '') {
            return '';
        }
        $row = $this->db->getRowStrict(
            'SELECT out_trade_no FROM wx_pet_deliveries WHERE id = ? AND owner_openid = ? LIMIT 1',
            [$payload['delivery_id'], $openid]
        );
        return is_array($row) ? trim((string) ($row['out_trade_no'] ?? '')) : '';
    }

    /**
     * Verifies the download token signature without redeeming it. Expiry is a
     * caller decision: failure-context resolution may still trust an expired
     * but authentic token, redemption may not.
     *
     * @return array{delivery_id:int,version_number:int,material:string,expires_at:int}|null
     */
    private function decryptWorkspaceDownloadToken(string $token): ?array
    {
        $payload = OpaqueTokenCodec::open($token, $this->downloadSecret);
        $parts = $payload !== null ? explode('.', $payload) : [];
        if (count($parts) !== 4) {
            return null;
        }
        [$deliveryId, $versionNumber, $material, $expiresAt] = $parts;
        if (!ctype_digit($deliveryId) || !ctype_digit($versionNumber) || !ctype_digit($expiresAt)
            || !in_array($material, self::MATERIALS, true)) {
            return null;
        }
        return [
            'delivery_id' => (int) $deliveryId,
            'version_number' => (int) $versionNumber,
            'material' => $material,
            'expires_at' => (int) $expiresAt,
        ];
    }

    private function issuePrivateArtifactUrlForVersion(int $deliveryId, ?int $versionNumber, string $material, string $openid): string
    {
        $material = trim($material);
        $openid = trim($openid);
        if ($deliveryId <= 0 || ($versionNumber !== null && $versionNumber <= 0)
            || $openid === '' || !in_array($material, self::MATERIALS, true)) {
            throw new InvalidArgumentException('pet material download facts are invalid');
        }
        $versionSql = $versionNumber === null
            ? 'j.version_number = d.current_version'
            : 'j.version_number = d.current_version AND j.version_number = ?';
        $params = $versionNumber === null
            ? [$deliveryId, $openid, $material]
            : [$versionNumber, $deliveryId, $openid, $material];
        $row = $this->db->getRowStrict(
            "SELECT j.artifact_ref, j.artifact_checksum, j.artifact_bytes FROM wx_pet_deliveries d "
            . "INNER JOIN wx_pet_delivery_jobs j ON j.delivery_id = d.id AND {$versionSql} "
            . "WHERE d.id = ? AND d.owner_openid = ? AND d.status <> 'refunded' "
            . "AND d.private_access_revoked_at IS NULL AND j.material = ? AND j.status = 'succeeded' "
            . "AND j.artifact_ref IS NOT NULL AND j.artifact_checksum IS NOT NULL AND j.artifact_bytes > 0 LIMIT 1",
            $params
        );
        return $this->issuePrivateArtifactFromRow($row);
    }

    /** @param array<string,mixed>|null $row */
    private function issuePrivateArtifactFromRow(?array $row): string
    {
        if (!is_array($row) || trim((string) ($row['artifact_ref'] ?? '')) === '') {
            throw new RuntimeException('pet material artifact is unavailable');
        }
        $ref = (string) $row['artifact_ref'];
        if ($this->artifactUrlSigner !== null) {
            return (string) call_user_func($this->artifactUrlSigner, $ref, 300);
        }
        $store = new PetMaterialArtifactStore();
        if (!$store->verify($ref, (int) $row['artifact_bytes'], (string) $row['artifact_checksum'])) {
            throw new RuntimeException('pet material artifact verification failed');
        }
        return $store->issueDownloadUrl($ref, 300);
    }

    /** Marks one expired lease at its retry budget failed and escalated. */
    private function failExpiredGenerationLeaseAtRetryBudget(): bool
    {
        return $this->db->runInTransaction(function (): bool {
            $job = $this->db->getRowStrict(
                "SELECT j.id, j.delivery_id, j.version_number FROM wx_pet_delivery_jobs j "
                . 'INNER JOIN wx_pet_deliveries d ON d.id = j.delivery_id '
                . "WHERE j.status = 'running' AND j.attempt_count >= 3 "
                . 'AND j.lease_expires_at IS NOT NULL AND j.lease_expires_at <= NOW() '
                . 'AND ' . $this->generationEligiblePredicate() . ' '
                . 'ORDER BY j.id ASC LIMIT 1 FOR UPDATE'
            );
            if (!is_array($job)) {
                return false;
            }
            $jobId = (int) ($job['id'] ?? 0);
            $deliveryId = (int) ($job['delivery_id'] ?? 0);
            $versionNumber = (int) ($job['version_number'] ?? 0);
            if ($jobId <= 0 || $deliveryId <= 0 || $versionNumber <= 0) {
                return false;
            }
            $updated = $this->db->update(
                'wx_pet_delivery_jobs',
                [
                    'status' => self::JOB_FAILED,
                    'completed_at' => date('Y-m-d H:i:s'),
                    'lease_token_hash' => null,
                    'lease_expires_at' => null,
                    'next_attempt_at' => null,
                    'safe_error' => '素材生成暂时不可用，请稍后重试。',
                ],
                "id = ? AND status = 'running' AND attempt_count >= 3 AND lease_expires_at IS NOT NULL AND lease_expires_at <= NOW()",
                [$jobId]
            );
            if ($updated !== 1) {
                return false;
            }
            $this->reopenEscalationAfterTerminalFailure($deliveryId, $versionNumber, 'generation retry budget exhausted after lease recovery');
            $this->db->update(
                'wx_pet_deliveries',
                ['status' => self::GENERATION_FAILED],
                "id = ? AND current_version = ? AND status IN ('generating', 'generation_failed')",
                [$deliveryId, $versionNumber]
            );
            return true;
        });
    }

    /** @return array<string,mixed>|null */
    private function claimNextGenerationJob(): ?array
    {
        return $this->db->runInTransaction(function (): ?array {
            $row = $this->db->getRowStrict(
                "SELECT j.id, j.delivery_id, j.version_number, j.material, j.idempotency_key, j.attempt_count, v.snapshot_json "
                . "FROM wx_pet_delivery_jobs j INNER JOIN wx_pet_deliveries d ON d.id = j.delivery_id "
                . "INNER JOIN wx_pet_delivery_versions v ON v.delivery_id = j.delivery_id AND v.version_number = j.version_number "
                . "WHERE ((j.status = 'queued' AND (j.next_attempt_at IS NULL OR j.next_attempt_at <= NOW())) "
                . "OR (j.status = 'running' AND j.lease_expires_at IS NOT NULL AND j.lease_expires_at <= NOW())) "
                . 'AND j.attempt_count < 3 '
                . 'AND ' . $this->generationEligiblePredicate() . ' '
                . "ORDER BY j.id ASC LIMIT 1 FOR UPDATE"
            );
            if (!is_array($row)) {
                return null;
            }
            $jobId = (int) ($row['id'] ?? 0);
            $deliveryId = (int) ($row['delivery_id'] ?? 0);
            $version = (int) ($row['version_number'] ?? 0);
            $material = (string) ($row['material'] ?? '');
            $snapshot = $this->decodeSnapshot((string) ($row['snapshot_json'] ?? ''));
            if ($jobId <= 0 || $deliveryId <= 0 || $version <= 0 || !in_array($material, self::MATERIALS, true) || $snapshot === null) {
                return null;
            }
            $leaseToken = bin2hex(random_bytes(32));
            $leaseExpiresAt = date('Y-m-d H:i:s', time() + 300);
            $updated = $this->db->update(
                'wx_pet_delivery_jobs',
                [
                    'status' => self::JOB_RUNNING,
                    'started_at' => date('Y-m-d H:i:s'),
                    'lease_token_hash' => hash('sha256', $leaseToken),
                    'lease_expires_at' => $leaseExpiresAt,
                    'attempt_count' => (int) ($row['attempt_count'] ?? 0) + 1,
                ],
                "id = ? AND (status = 'queued' OR (status = 'running' AND lease_expires_at IS NOT NULL AND lease_expires_at <= NOW()))",
                [$jobId]
            );
            if ($updated !== 1) {
                return null;
            }
            return [
                'job_id' => $jobId,
                'delivery_id' => $deliveryId,
                'version_number' => $version,
                'material' => $material,
                'idempotency_key' => (string) ($row['idempotency_key'] ?? ''),
                'attempt_count' => (int) ($row['attempt_count'] ?? 0) + 1,
                'lease_token' => $leaseToken,
                'lease_expires_at' => $leaseExpiresAt,
                'snapshot' => $snapshot,
            ];
        });
    }

    /** @param array<string,mixed> $lease
     * @return array{ref:string,checksum:string,bytes:int,content_type:string,generated_at:string,generator_version:string} */
    private function renderAndStoreArtifact(array $lease): array
    {
        if (strtotime((string) ($lease['lease_expires_at'] ?? '')) <= time()) {
            throw new RuntimeException('pet material generation lease expired');
        }
        $rendered = $this->materialRenderer !== null
            ? call_user_func($this->materialRenderer, (string) $lease['material'], (array) $lease['snapshot'])
            : (new PetMaterialRenderer())->render((string) $lease['material'], (array) $lease['snapshot']);
        if (!is_array($rendered) || !isset($rendered['content'], $rendered['extension'], $rendered['content_type'], $rendered['renderer_version'])) {
            throw new RuntimeException('pet material renderer result is invalid');
        }
        if (strtotime((string) ($lease['lease_expires_at'] ?? '')) <= time()) {
            throw new RuntimeException('pet material generation lease expired');
        }
        $content = (string) $rendered['content'];
        $checksum = hash('sha256', $content);
        $key = sprintf(
            'pet-materials/%d/v%d/%s-%s-%s.%s',
            (int) $lease['delivery_id'],
            (int) $lease['version_number'],
            (string) $lease['material'],
            substr((string) $lease['idempotency_key'], 0, 16),
            substr(hash('sha256', (string) $lease['lease_token']), 0, 16),
            (string) $rendered['extension']
        );
        $ref = 'private://' . $key;
        (new PrivateArtifactPurge($this->db))->enqueue($ref, date('Y-m-d H:i:s', time() + 600));
        $stored = $this->artifactWriter !== null
            ? call_user_func($this->artifactWriter, $key, $content, $checksum, (int) strtotime((string) $lease['lease_expires_at']))
            : (new PetMaterialArtifactStore())->write(
                $key,
                $content,
                $checksum,
                (string) $rendered['content_type'],
                (int) strtotime((string) $lease['lease_expires_at'])
            );
        if (!is_array($stored) || empty($stored['accessible']) || trim((string) ($stored['ref'] ?? '')) === ''
            || (int) ($stored['bytes'] ?? 0) !== strlen($content)) {
            throw new RuntimeException('pet material artifact is not accessible');
        }
        $generatedAt = date('Y-m-d H:i:s');
        return [
            'ref' => (string) $stored['ref'],
            'checksum' => $checksum,
            'bytes' => strlen($content),
            'content_type' => (string) $rendered['content_type'],
            'generated_at' => $generatedAt,
            'generator_version' => (string) $rendered['renderer_version'],
        ];
    }

    /** @param array<string,mixed> $lease
     * @param array{ref:string,checksum:string,bytes:int,content_type:string,generated_at:string,generator_version:string} $artifact */
    private function completeLeasedJob(array $lease, array $artifact): bool
    {
        return $this->db->runInTransaction(function () use ($lease, $artifact): bool {
            $receipt = [
                'receipt_version' => 1,
                'job_id' => (int) $lease['job_id'],
                'delivery_id' => (int) $lease['delivery_id'],
                'version_number' => (int) $lease['version_number'],
                'material' => (string) $lease['material'],
                'idempotency_key' => (string) $lease['idempotency_key'],
                'artifact_ref' => $artifact['ref'],
                'artifact_checksum' => $artifact['checksum'],
                'artifact_bytes' => $artifact['bytes'],
                'artifact_content_type' => $artifact['content_type'],
                'generated_at' => $artifact['generated_at'],
                'generator_version' => $artifact['generator_version'],
            ];
            $updated = $this->db->update(
                'wx_pet_delivery_jobs',
                [
                    'status' => self::JOB_SUCCEEDED,
                    'completed_at' => $artifact['generated_at'],
                    'lease_token_hash' => null,
                    'lease_expires_at' => null,
                    'artifact_ref' => $artifact['ref'],
                    'artifact_checksum' => $artifact['checksum'],
                    'artifact_bytes' => $artifact['bytes'],
                    'artifact_content_type' => (string) ($artifact['content_type'] ?? ''),
                    'generated_at' => $artifact['generated_at'],
                    'generator_version' => $artifact['generator_version'],
                    'receipt_json' => json_encode($receipt, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'safe_error' => null,
                ],
                "id = ? AND status = 'running' AND lease_token_hash = ? AND version_number = ? "
                . 'AND lease_expires_at IS NOT NULL AND lease_expires_at > NOW()',
                [(int) $lease['job_id'], hash('sha256', (string) $lease['lease_token']), (int) $lease['version_number']]
            );
            if ($updated !== 1) {
                return false;
            }
            (new PrivateArtifactPurge($this->db))->retractQueued((string) $artifact['ref']);
            $status = $this->aggregateDeliveryStatus(
                (int) $lease['delivery_id'],
                (int) $lease['version_number'],
                true
            );
            if ($status === self::READY_PRIVATE) {
                if ($this->currentVersionAllowsImmediatePublic((int) $lease['delivery_id'], (int) $lease['version_number'])) {
                    $this->publishReadyVersionWithImmediateConsent((int) $lease['delivery_id'], (int) $lease['version_number']);
                } else {
                    $this->db->update(
                        'wx_pet_deliveries',
                        ['status' => self::READY_PRIVATE],
                        "id = ? AND current_version = ? AND status IN ('generating', 'generation_failed')",
                        [(int) $lease['delivery_id'], (int) $lease['version_number']]
                    );
                }
                $this->resolveSuccessfulExpedite(
                    (int) $lease['delivery_id'],
                    (int) $lease['version_number']
                );
            }
            return true;
        });
    }

    /** @param array<string,mixed> $lease */
    private function releaseFailedLease(array $lease, string $safeError): string
    {
        return $this->db->runInTransaction(function () use ($lease, $safeError): string {
            $exhausted = (int) $lease['attempt_count'] >= 3;
            $updated = $this->db->update(
                'wx_pet_delivery_jobs',
                [
                    'status' => $exhausted ? self::JOB_FAILED : self::JOB_QUEUED,
                    'completed_at' => $exhausted ? date('Y-m-d H:i:s') : null,
                    'lease_token_hash' => null,
                    'lease_expires_at' => null,
                    'next_attempt_at' => $exhausted ? null : date('Y-m-d H:i:s', time() + ($lease['attempt_count'] >= 2 ? 300 : 60)),
                    'safe_error' => $safeError,
                ],
                "id = ? AND status = 'running' AND lease_token_hash = ? AND version_number = ?",
                [(int) $lease['job_id'], hash('sha256', (string) $lease['lease_token']), (int) $lease['version_number']]
            );
            if ($updated !== 1) {
                return 'retried';
            }
            if (!$exhausted) {
                return 'retried';
            }
            $this->reopenEscalationAfterTerminalFailure(
                (int) $lease['delivery_id'],
                (int) $lease['version_number'],
                'generation retry budget exhausted'
            );
            $this->db->update(
                'wx_pet_deliveries',
                ['status' => self::GENERATION_FAILED],
                "id = ? AND current_version = ? AND status IN ('generating', 'generation_failed')",
                [(int) $lease['delivery_id'], (int) $lease['version_number']]
            );
            return 'failed';
        });
    }

    private function resolveSuccessfulExpedite(int $deliveryId, int $versionNumber): void
    {
        $this->db->update(
            'wx_pet_delivery_escalations',
            ['status' => 'resolved', 'resolved_at' => date('Y-m-d H:i:s'), 'user_message' => '素材已重新生成。'],
            "delivery_id = ? AND version_number = ? AND status = 'processing'",
            [$deliveryId, $versionNumber]
        );
    }

    private function reopenEscalationAfterTerminalFailure(int $deliveryId, int $versionNumber, string $note): void
    {
        $existing = $this->db->getRowStrict(
            'SELECT id FROM wx_pet_delivery_escalations WHERE delivery_id = ? AND version_number = ? LIMIT 1 FOR UPDATE',
            [$deliveryId, $versionNumber]
        );
        if (is_array($existing) && (int) ($existing['id'] ?? 0) > 0) {
            $this->db->update(
                'wx_pet_delivery_escalations',
                [
                    'status' => 'pending',
                    'resolved_at' => null,
                    'admin_note' => $note,
                    'user_message' => self::RECOVERY_REPEATED_FAILURE_MESSAGE,
                ],
                'id = ?',
                [(int) $existing['id']]
            );
            return;
        }
        $this->db->insertIgnore('wx_pet_delivery_escalations', [
            'delivery_id' => $deliveryId,
            'version_number' => $versionNumber,
            'status' => 'pending',
            'admin_note' => $note,
            'user_message' => self::RECOVERY_FIRST_FAILURE_MESSAGE,
        ]);
    }

    private function safeGenerationFailure(Throwable $e): string
    {
        Logger::channel('cli')->warning('[PetMaterialDelivery] generation job failed: ' . $e->getMessage());
        return '素材生成暂时不可用，请稍后重试。';
    }

    /**
     * Explicitly opens the current ready version under an unguessable public ID.
     * The caller has already proved current WeChat ownership; the update repeats
     * that proof and version check so an old workspace token cannot publish it.
     *
     * @return array{status:string,published:bool,public_id:string}
     */
    public function publishForOwner(int $deliveryId, int $versionNumber, string $openid, bool $shareContact): array
    {
        return $this->db->runInTransaction(function () use ($deliveryId, $versionNumber, $openid, $shareContact): array {
            if ($deliveryId <= 0 || $versionNumber <= 0 || trim($openid) === '') {
                throw new InvalidArgumentException('pet material public action facts are invalid');
            }
            $delivery = $this->lockOwnedDelivery($deliveryId, trim($openid));
            if ((int) $delivery['current_version'] !== $versionNumber) {
                throw new RuntimeException('pet material delivery is not ready for publication');
            }
            $status = (string) $delivery['status'];
            $jobGuard = 'AND (SELECT COUNT(*) FROM wx_pet_delivery_jobs j WHERE j.delivery_id = ? '
                . "AND j.version_number = ? AND j.status = 'succeeded' AND j.artifact_ref IS NOT NULL "
                . "AND j.artifact_checksum IS NOT NULL AND j.artifact_bytes > 0) = 3";
            if ($status === self::READY_PRIVATE) {
                $publicId = bin2hex(random_bytes(16));
                $updated = $this->db->update(
                    'wx_pet_deliveries',
                    [
                        'status' => self::PUBLIC,
                        'public_version' => $versionNumber,
                        'public_id' => $publicId,
                        'public_contact_enabled' => $shareContact ? 1 : 0,
                        'public_at' => date('Y-m-d H:i:s'),
                        'expires_at' => date('Y-m-d H:i:s', time() + self::PUBLIC_DAYS * 86400),
                    ],
                    'id = ? AND owner_openid = ? AND current_version = ? AND status = ? ' . $jobGuard,
                    [$deliveryId, trim($openid), $versionNumber, self::READY_PRIVATE, $deliveryId, $versionNumber]
                );
                if ($updated !== 1) {
                    throw new RuntimeException('pet material delivery is not ready for publication');
                }
                $this->recordVersionAction($deliveryId, $versionNumber, 'publish', 'owner', trim($openid), 'owner_openid', 'owner published this version');
                return ['status' => self::PUBLIC, 'published' => true, 'public_id' => $publicId];
            }
            $publicVersion = $delivery['public_version'] === null ? null : (int) $delivery['public_version'];
            if (!in_array($status, [self::PUBLIC, self::CONTACT_HIDDEN], true)
                || $publicVersion === null || $publicVersion === $versionNumber) {
                throw new RuntimeException('pet material delivery is not ready for publication');
            }
            $updated = $this->db->update(
                'wx_pet_deliveries',
                [
                    'public_version' => $versionNumber,
                    'public_contact_enabled' => $shareContact ? 1 : 0,
                ],
                'id = ? AND owner_openid = ? AND current_version = ? AND status IN (?, ?) '
                . 'AND (expires_at IS NULL OR expires_at > NOW()) '
                . 'AND public_version IS NOT NULL AND public_version <> ? ' . $jobGuard,
                [
                    $deliveryId, trim($openid), $versionNumber, self::PUBLIC, self::CONTACT_HIDDEN,
                    $versionNumber, $deliveryId, $versionNumber,
                ]
            );
            if ($updated !== 1) {
                throw new RuntimeException('pet material delivery is not ready for publication');
            }
            $this->recordVersionAction($deliveryId, $versionNumber, 'publish', 'owner', trim($openid), 'owner_openid', 'owner published this version');
            $publicId = trim((string) ($delivery['public_id'] ?? ''));
            return ['status' => $status, 'published' => true, 'public_id' => $publicId];
        });
    }

    /**
     * Owner fact changes create a successor version and regenerate the three
     * materials. The live public_version stays until this version is ready and
     * the owner publishes it.
     *
     * @param array<string,mixed> $snapshot
     * @return array{delivery_id:int,version_number:int,status:string}
     */
    public function requestOwnerUpdate(int $deliveryId, string $openid, array $snapshot, string $reason): array
    {
        $openid = trim($openid);
        $reason = trim($reason);
        if ($deliveryId <= 0 || $openid === '' || $reason === '') {
            throw new InvalidArgumentException('pet material version update facts are invalid');
        }
        return $this->db->runInTransaction(function () use ($deliveryId, $openid, $snapshot, $reason): array {
            $delivery = $this->lockOwnedDelivery($deliveryId, $openid);
            return $this->enqueueSuccessorVersion(
                $delivery,
                $this->overlaySnapshot($delivery, $snapshot),
                false,
                [
                    'action' => 'owner_update',
                    'actor_kind' => 'owner',
                    'actor' => $openid,
                    'authorization_source' => 'owner_openid',
                    'reason' => $reason,
                ]
            );
        });
    }

    /**
     * Admin replacement may only enqueue a candidate. Publication still requires
     * this version's immediate-public flag or a later owner publish.
     *
     * @param array<string,mixed> $snapshot
     * @return array{delivery_id:int,version_number:int,status:string}
     */
    public function createAdminCandidateVersion(
        int $deliveryId,
        array $snapshot,
        string $actor,
        string $authorizationSource,
        string $reason,
        bool $immediatePublicAuthorized
    ): array {
        $actor = trim($actor);
        $authorizationSource = trim($authorizationSource);
        $reason = trim($reason);
        if ($deliveryId <= 0 || $actor === '' || $authorizationSource === '' || $reason === '') {
            throw new InvalidArgumentException('pet material version update facts are invalid');
        }
        if ($immediatePublicAuthorized && !in_array($authorizationSource, ['owner_ticket', 'owner_immediate_public'], true)) {
            throw new InvalidArgumentException('pet material version update facts are invalid');
        }
        return $this->db->runInTransaction(function () use (
            $deliveryId,
            $snapshot,
            $actor,
            $authorizationSource,
            $reason,
            $immediatePublicAuthorized
        ): array {
            $delivery = $this->lockDelivery($deliveryId);
            return $this->enqueueSuccessorVersion(
                $delivery,
                $this->overlaySnapshot($delivery, $snapshot),
                $immediatePublicAuthorized,
                [
                    'action' => 'admin_candidate',
                    'actor_kind' => 'admin',
                    'actor' => $actor,
                    'authorization_source' => $authorizationSource,
                    'reason' => $reason,
                ]
            );
        });
    }

    /**
     * @return array{delivery_id:int,version_number:int,withdrawn:bool}
     */
    public function withdrawPendingUpdateForOwner(int $deliveryId, int $versionNumber, string $openid): array
    {
        $openid = trim($openid);
        if ($deliveryId <= 0 || $versionNumber <= 0 || $openid === '') {
            throw new InvalidArgumentException('pet material public action facts are invalid');
        }
        return $this->db->runInTransaction(function () use ($deliveryId, $versionNumber, $openid): array {
            $delivery = $this->lockOwnedDelivery($deliveryId, $openid);
            $current = (int) $delivery['current_version'];
            $publicVersion = $delivery['public_version'] === null ? null : (int) $delivery['public_version'];
            if ($current !== $versionNumber || (string) $delivery['status'] === self::REFUNDED
                || !$this->hasPendingSuccessor($current, $publicVersion)) {
                throw new RuntimeException('pet material pending update is unavailable');
            }
            $revertTo = $publicVersion !== null ? $publicVersion : 1;
            $this->db->update(
                'wx_pet_delivery_jobs',
                [
                    'status' => self::JOB_CANCELLED,
                    'cancelled_at' => date('Y-m-d H:i:s'),
                    'cancel_reason' => 'owner_withdraw',
                    'lease_token_hash' => null,
                    'lease_expires_at' => null,
                    'next_attempt_at' => null,
                ],
                "delivery_id = ? AND version_number = ? AND status IN ('queued', 'running', 'failed')",
                [$deliveryId, $current]
            );
            $deliveryUpdate = ['current_version' => $revertTo];
            if (in_array((string) $delivery['status'], [self::GENERATING, self::GENERATION_FAILED, self::READY_PRIVATE], true)) {
                $deliveryUpdate['status'] = $this->aggregateDeliveryStatus($deliveryId, $revertTo, true);
            }
            $updated = $this->db->update(
                'wx_pet_deliveries',
                $deliveryUpdate,
                'id = ? AND owner_openid = ? AND current_version = ?',
                [$deliveryId, $openid, $current]
            );
            if ($updated !== 1) {
                throw new RuntimeException('pet material pending update is unavailable');
            }
            $this->db->update(
                'wx_pet_delivery_escalations',
                ['status' => 'resolved', 'resolved_at' => date('Y-m-d H:i:s'), 'requested_by_openid' => null, 'user_message' => '新版已撤回。'],
                "delivery_id = ? AND version_number = ? AND status IN ('pending', 'processing')",
                [$deliveryId, $current]
            );
            $this->recordVersionAction($deliveryId, $current, 'withdraw', 'owner', $openid, 'owner_openid', 'owner withdrew unpublished update');
            return ['delivery_id' => $deliveryId, 'version_number' => $revertTo, 'withdrawn' => true];
        });
    }

    /** @return array{status:string,published:bool,public_id:string} */
    public function reopenForOwner(int $deliveryId, int $versionNumber, string $openid, bool $shareContact): array
    {
        if ($deliveryId <= 0 || $versionNumber <= 0 || trim($openid) === '') {
            throw new InvalidArgumentException('pet material public action facts are invalid');
        }
        return $this->db->runInTransaction(function () use ($deliveryId, $versionNumber, $openid, $shareContact): array {
            $publicId = bin2hex(random_bytes(16));
            $updated = $this->db->update(
                'wx_pet_deliveries',
                [
                    'status' => self::PUBLIC,
                    'public_version' => $versionNumber,
                    'public_id' => $publicId,
                    'public_contact_enabled' => $shareContact ? 1 : 0,
                    'public_at' => date('Y-m-d H:i:s'),
                    'expires_at' => date('Y-m-d H:i:s', time() + self::PUBLIC_DAYS * 86400),
                ],
                "id = ? AND owner_openid = ? AND current_version = ? AND (status IN ('closed', 'recovered', 'expired') "
                . "OR (status IN ('public', 'contact_hidden') AND expires_at IS NOT NULL AND expires_at <= NOW())) "
                . "AND (SELECT COUNT(*) FROM wx_pet_delivery_jobs j WHERE j.delivery_id = ? "
                . "AND j.version_number = ? AND j.status = 'succeeded' AND j.artifact_ref IS NOT NULL "
                . "AND j.artifact_checksum IS NOT NULL AND j.artifact_bytes > 0) = 3",
                [$deliveryId, trim($openid), $versionNumber, $deliveryId, $versionNumber]
            );
            if ($updated !== 1) {
                throw new RuntimeException('pet material delivery cannot be republished');
            }
            $this->recordVersionAction($deliveryId, $versionNumber, 'publish', 'owner', trim($openid), 'owner_openid', 'owner reopened this version');
            $this->db->delete(
                'wx_pet_delivery_public_expiry_reminders',
                'delivery_id = ?',
                [$deliveryId]
            );
            return ['status' => self::PUBLIC, 'published' => true, 'public_id' => $publicId];
        });
    }

    /** @return array{status:string,changed:bool} */
    public function hidePublicContactForOwner(int $deliveryId, int $versionNumber, string $openid): array
    {
        return $this->transitionPublicForOwner($deliveryId, $versionNumber, $openid, self::CONTACT_HIDDEN, [
            'public_contact_enabled' => 0,
            'contact_hidden_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return array{status:string,changed:bool} */
    public function closePublicForOwner(int $deliveryId, int $versionNumber, string $openid): array
    {
        return $this->transitionPublicForOwner($deliveryId, $versionNumber, $openid, self::CLOSED, [
            'public_id' => null,
            'public_contact_enabled' => 0,
            'closed_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return array{status:string,changed:bool} */
    public function markRecoveredForOwner(int $deliveryId, int $versionNumber, string $openid): array
    {
        return $this->transitionPublicForOwner($deliveryId, $versionNumber, $openid, self::RECOVERED, [
            'public_contact_enabled' => 0,
            'recovered_at' => date('Y-m-d H:i:s'),
            'expires_at' => null,
        ]);
    }

    /** @return array{status:string,changed:bool} */
    private function transitionPublicForOwner(int $deliveryId, int $versionNumber, string $openid, string $target, array $facts): array
    {
        if ($deliveryId <= 0 || $versionNumber <= 0 || trim($openid) === '') {
            throw new InvalidArgumentException('pet material public action facts are invalid');
        }
        return $this->db->runInTransaction(function () use ($deliveryId, $versionNumber, $openid, $target, $facts): array {
            $updated = $this->db->update(
                'wx_pet_deliveries',
                ['status' => $target] + $facts,
                'id = ? AND owner_openid = ? AND current_version = ? AND status IN (?, ?) '
                . 'AND (expires_at IS NULL OR expires_at > NOW())',
                [$deliveryId, trim($openid), $versionNumber, self::PUBLIC, self::CONTACT_HIDDEN]
            );
            if ($updated !== 1) {
                throw new RuntimeException('pet material public transition lost');
            }
            if ($target === self::CLOSED) {
                SmsDelivery::noticeAfterCommit($this->db, SmsDelivery::CLOSED, $deliveryId, (string) $facts['closed_at']);
            }
            return ['status' => $target, 'changed' => true];
        });
    }

    public function issueWorkspacePublicActionToken(int $deliveryId, int $versionNumber): string
    {
        if ($deliveryId <= 0 || $versionNumber <= 0 || $this->publicActionSecret === '') {
            return '';
        }
        $payload = $deliveryId . '.' . $versionNumber . '.' . (time() + 300);
        $token = OpaqueTokenCodec::seal($payload, $this->publicActionSecret);
        if ($token === '') {
            throw new RuntimeException('pet material public action is unavailable');
        }
        return $token;
    }

    /** @return array{delivery_id:int,version_number:int} */
    public function redeemWorkspacePublicActionToken(string $token, string $openid): array
    {
        if (trim($openid) === '') {
            throw new RuntimeException('pet material public action is unavailable');
        }
        $payload = OpaqueTokenCodec::open($token, $this->publicActionSecret);
        $parts = $payload !== null ? explode('.', $payload) : [];
        if (count($parts) !== 3 || !ctype_digit($parts[0]) || !ctype_digit($parts[1]) || !ctype_digit($parts[2]) || (int) $parts[2] < time()) {
            throw new RuntimeException('pet material public action is unavailable');
        }
        return ['delivery_id' => (int) $parts[0], 'version_number' => (int) $parts[1]];
    }

    /** @return array<string,mixed>|null */
    private function loadAuthorizedPublicSnapshot(string $publicId): ?array
    {
        if (preg_match('/^[a-f0-9]{32}$/', $publicId) !== 1) {
            return null;
        }
        $row = $this->db->getRowStrict(
            "SELECT d.status, d.public_contact_enabled, v.snapshot_json, d.public_version FROM wx_pet_deliveries d "
            . "INNER JOIN wx_pet_delivery_versions v ON v.delivery_id = d.id AND v.version_number = d.public_version "
            . "WHERE d.public_id = ? AND d.status IN ('public', 'contact_hidden', 'recovered') "
            . "AND (d.expires_at IS NULL OR d.expires_at > NOW()) "
            . "AND (v.immediate_public_authorized = 1 OR EXISTS (SELECT 1 FROM wx_pet_delivery_version_actions a "
            . "WHERE a.delivery_id = d.id AND a.target_version = d.public_version AND a.action = 'publish' "
            . "AND a.actor_kind = 'owner' AND a.authorization_source = 'owner_openid')) "
            . "AND EXISTS (SELECT 1 FROM wx_payment_intents i WHERE i.id = d.payment_intent_id "
            . "AND i.out_trade_no = d.out_trade_no AND i.status = 'matched' "
            . "AND i.provider_transaction_id IS NOT NULL AND i.provider_transaction_id <> '' AND i.payment_confirmed_at IS NOT NULL) "
            . "AND (SELECT COUNT(*) FROM wx_pet_delivery_jobs j WHERE j.delivery_id = d.id "
            . "AND j.version_number = d.public_version AND j.status = 'succeeded' "
            . "AND j.artifact_ref IS NOT NULL AND j.artifact_ref <> '' AND j.artifact_checksum REGEXP '^[a-f0-9]{64}$' AND j.artifact_bytes > 0) = 3 LIMIT 1",
            [$publicId]
        );
        if (!is_array($row)) {
            return null;
        }
        $snapshot = $this->decodeSnapshot((string) ($row['snapshot_json'] ?? ''));
        if ($snapshot === null) {
            return null;
        }
        if ((int) ($row['public_version'] ?? 0) < 1 || count($snapshot['photos']) > 9) {
            return null;
        }
        foreach ($snapshot['photos'] as $photo) {
            if (!is_string($photo) || trim($photo) === '') { return null; }
        }
        $row['snapshot'] = $snapshot;
        return $row;
    }

    /**
     * Photographs share the current public-ID/version authorization. Recheck after
     * bounded storage I/O so a concurrent close, refund or version switch cannot
     * release late bytes. Source URLs and storage owner identifiers stay private.
     * @return array{kind:string,content?:string,content_type?:string}
     */
    public function loadPublicPhotoById(string $publicId, int $index, int $version): array
    {
        if ($index < 0 || $index > 8 || $version < 1) { return ['kind'=>'not_found']; }
        $row = $this->loadAuthorizedPublicSnapshot($publicId);
        if ($row === null || $row['status'] === self::RECOVERED || (int) $row['public_version'] !== $version) {
            return ['kind'=>'not_found'];
        }
        $url = array_values($row['snapshot']['photos'])[$index] ?? null;
        if (!is_string($url)) { return ['kind'=>'not_found']; }
        try {
            $image = $this->publicPhotoReader !== null ? call_user_func($this->publicPhotoReader, $url)
                : (new PetMaterialSourceImage())->read($url);
        } catch (RuntimeException $e) {
            return ['kind'=>'unavailable'];
        }
        if (!is_array($image) || !is_string($image['content'] ?? null) || $image['content'] === ''
            || strlen($image['content']) > 10485760
            || !in_array($image['content_type'] ?? '', ['image/jpeg','image/png','image/webp','image/gif','image/bmp'], true)) {
            return ['kind'=>'unavailable'];
        }
        $current = $this->loadAuthorizedPublicSnapshot($publicId);
        if ($current === null || $current['status'] === self::RECOVERED || (int) $current['public_version'] !== $version
            || (array_values($current['snapshot']['photos'])[$index] ?? null) !== $url) {
            return ['kind'=>'not_found'];
        }
        return ['kind'=>'photo', 'content'=>$image['content'], 'content_type'=>$image['content_type']];
    }

    /** @return array<string,mixed> */
    public function loadPublicProjectionById(string $publicId): array
    {
        $row = $this->loadAuthorizedPublicSnapshot($publicId);
        if ($row === null) { return ['kind' => 'not_found']; }
        $snapshot = $row['snapshot'];
        $status = (string) $row['status'];
        if ($status === self::RECOVERED) {
            return [
                'kind' => 'recovered',
                'status' => self::RECOVERED,
                'pet_name' => $snapshot['pet_name'] ?? '',
                'noindex' => true,
            ];
        }
        $showContact = $status === self::PUBLIC && !empty($row['public_contact_enabled']);
        $photos = [];
        foreach (array_values($snapshot['photos']) as $index => $unused) {
            $photos[] = '/p/' . $publicId . '?photo=' . $index . '&v=' . (int) $row['public_version'];
        }
        $projection = [
            'kind' => 'public',
            'status' => $status,
            'species' => $snapshot['species'],
            'pet_name' => $snapshot['pet_name'] ?? '',
            'breed' => $snapshot['breed'] ?? '',
            'gender' => $snapshot['gender'] ?? '',
            'color' => $snapshot['color'] ?? '',
            'size' => $snapshot['size'] ?? '',
            'lost_date' => $snapshot['lost_date'] ?? '',
            'region' => $snapshot['lost_area'] ?? '',
            'photos' => $photos,
            'description' => $snapshot['description'],
            'contact_hidden' => !$showContact,
            'noindex' => true,
        ];
        if ($showContact) {
            $projection['contact_name'] = $snapshot['contact_name'];
            $projection['contact_phone'] = $snapshot['contact_phone'];
        }
        return $projection;
    }

    /**
     * Returns the limited state a browser payment return may display after it has
     * separately proved the current checkout session. It contains no customer,
     * account, payment or snapshot data, and never starts payment confirmation.
     *
     * @return array{kind:string,status?:string}
     */
    public function loadPaymentReturnProjection(string $outTradeNo): array
    {
        $outTradeNo = trim($outTradeNo);
        if ($outTradeNo === '') {
            return ['kind' => 'unmanaged'];
        }
        $row = $this->db->getRowStrict(
            'SELECT status, expires_at FROM wx_pet_deliveries WHERE out_trade_no = ? LIMIT 1',
            [$outTradeNo]
        );
        if (!is_array($row) || !in_array((string) ($row['status'] ?? ''), self::DELIVERY_STATUSES, true)) {
            return ['kind' => 'unmanaged'];
        }
        return ['kind' => 'managed', 'status' => $this->normalizeDeliveryStatus($row)];
    }

    /**
     * @return array{success:bool,payment_confirmed:bool,status:string,msg:string}|null
     */
    public function pollPaymentStatus(string $outTradeNo): ?array
    {
        $projection = $this->loadPaymentReturnProjection($outTradeNo);
        if (($projection['kind'] ?? '') !== 'managed') {
            return null;
        }
        return $this->paymentStatusProjection((string) ($projection['status'] ?? ''));
    }

    /**
     * Returns the payment fact for a managed delivery after its caller has proved
     * a checkout session. No delivery detail is exposed here.
     *
     * @return array{success:bool,payment_confirmed:bool,status:string,msg:string}
     */
    public function paymentStatusProjection(string $status): array
    {
        if ($status === self::AWAITING_PAYMENT) {
            return [
                'success' => true,
                'payment_confirmed' => false,
                'status' => 'pending',
                'msg' => '等待支付确认',
            ];
        }
        $confirmedMessages = [
            self::GENERATING => '付款已确认，正在生成寻宠素材',
            self::READY_PRIVATE => '付款已确认，寻宠素材已生成',
            self::GENERATION_FAILED => '付款已确认，素材生成暂时失败',
            self::PUBLIC => '付款已确认，寻宠素材正在公开',
            self::CONTACT_HIDDEN => '付款已确认，寻宠素材仍可在私有区查看',
            self::RECOVERED => '付款已确认，寻宠已找回',
            self::CLOSED => '付款已确认，素材交付已关闭',
            self::EXPIRED => '付款已确认，公开已到期，素材仍可在私有区查看',
            self::REFUNDED => '付款已确认，退款已完成',
        ];
        if (isset($confirmedMessages[$status])) {
            return [
                'success' => true,
                'payment_confirmed' => true,
                'status' => $status,
                'msg' => $confirmedMessages[$status],
            ];
        }

        Logger::channel('payment')->error('[PetMaterialDelivery::paymentStatusProjection] Unknown delivery status: ' . $status);
        return [
            'success' => false,
            'payment_confirmed' => false,
            'status' => 'pending',
            'msg' => '暂时无法确认素材状态',
        ];
    }

    /**
     * Returns the current WeChat owner's safe material workspace. This is the
     * only private listing seam: it never returns a full snapshot, artifact,
     * receipt, contact, payment, or owner fact.
     *
     * @return array{kind:string,deliveries:array<int,array<string,mixed>>}
     */
    public function loadOwnerWorkspace(string $openid, ?string $outTradeNo = null): array
    {
        $openid = trim($openid);
        $outTradeNo = trim((string) $outTradeNo);
        if ($openid === '') {
            return ['kind' => 'workspace', 'deliveries' => []];
        }

        $rows = $this->loadOwnerWorkspaceRows($openid, $outTradeNo);
        $deliveries = [];
        foreach ($rows as $row) {
            $workspaceDelivery = $this->buildWorkspaceDelivery($row);
            if ($workspaceDelivery !== null) {
                $deliveries[] = $workspaceDelivery;
            }
        }

        return ['kind' => 'workspace', 'deliveries' => $deliveries];
    }

    /**
     * Maps owner-bound delivery rows to workspace status labels so the order
     * list can show a secondary material status next to the service-period
     * badge (#476). Nothing here reveals snapshot, contact, artifact or
     * payment facts; rows the subject does not own are simply absent.
     *
     * @param array<int,string> $outTradeNos
     * @return array<string,string> out_trade_no => label
     */
    public function ownedDeliveryStatusLabels(string $openid, array $outTradeNos): array
    {
        $openid = trim($openid);
        if ($openid === '') {
            return [];
        }
        $safe = [];
        foreach ($outTradeNos as $outTradeNo) {
            $outTradeNo = trim((string) $outTradeNo);
            if ($outTradeNo !== '' && strlen($outTradeNo) <= 64) {
                $safe[$outTradeNo] = true;
            }
        }
        if ($safe === []) {
            return [];
        }
        $rows = $this->db->getAllStrict(
            'SELECT out_trade_no, status, expires_at FROM wx_pet_deliveries '
            . 'WHERE owner_openid = ? AND out_trade_no IN ('
            . implode(',', array_fill(0, count($safe), '?')) . ')',
            array_merge([$openid], array_keys($safe))
        );
        $labels = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $outTradeNo = trim((string) ($row['out_trade_no'] ?? ''));
            $status = $this->normalizeDeliveryStatus($row);
            if ($outTradeNo === '' || !in_array($status, self::DELIVERY_STATUSES, true)) {
                continue;
            }
            $labels[$outTradeNo] = OwnerWorkspaceProjection::statusLabel($status);
        }
        return $labels;
    }

    /**
     * Owned, non-refunded out_trade_no values for the materials entry redirect.
     * Does not belong on the workspace listing seam (that projection strips order ids).
     *
     * @return list<string>
     */
    public function ownerActiveOutTradeNos(string $openid): array
    {
        $openid = trim($openid);
        if ($openid === '') {
            return [];
        }

        $rows = $this->db->getAllStrict(
            'SELECT out_trade_no FROM wx_pet_deliveries WHERE owner_openid = ? AND status <> ? ORDER BY id DESC',
            [$openid, self::REFUNDED]
        );
        $orders = [];
        foreach ($rows as $row) {
            $outTradeNo = trim((string) ($row['out_trade_no'] ?? ''));
            if ($outTradeNo !== '') {
                $orders[$outTradeNo] = true;
            }
        }

        return array_keys($orders);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function loadOwnerWorkspaceRows(string $openid, string $outTradeNo): array
    {
        $sql = 'SELECT d.id, d.out_trade_no, d.status, d.current_version, d.public_version, d.public_id, d.public_contact_enabled, d.expires_at, v.snapshot_json, '
            . 'd.plan_type, i.amount AS paid_amount '
            . 'FROM wx_pet_deliveries d INNER JOIN wx_pet_delivery_versions v '
            . 'ON v.delivery_id = d.id AND v.version_number = d.current_version '
            . 'LEFT JOIN wx_payment_intents i ON i.id = d.payment_intent_id AND i.out_trade_no = d.out_trade_no '
            . "AND i.status = 'matched' AND i.payment_confirmed_at IS NOT NULL AND i.provider_transaction_id <> '' "
            . 'WHERE d.owner_openid = ?';
        $params = [$openid];
        if ($outTradeNo !== '') {
            $sql .= ' AND d.out_trade_no = ?';
            $params[] = $outTradeNo;
        }
        $sql .= ' ORDER BY d.id DESC';

        return $this->db->getAllStrict($sql, $params);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    private function buildWorkspaceDelivery(array $row): ?array
    {
        if (!is_array($row)) {
            return null;
        }

        $deliveryId = (int) ($row['id'] ?? 0);
        $versionNumber = (int) ($row['current_version'] ?? 0);
        $status = $this->normalizeDeliveryStatus($row);
        $snapshot = $this->decodeSnapshot((string) ($row['snapshot_json'] ?? ''));

        if ($deliveryId <= 0 || $versionNumber <= 0
            || !in_array($status, self::DELIVERY_STATUSES, true) || $snapshot === null) {
            return null;
        }

        $workspaceDelivery = OwnerWorkspaceProjection::base(
            $row,
            $snapshot,
            $deliveryId,
            $versionNumber,
            $status,
            function () use ($deliveryId, $versionNumber): array {
                return $this->workspaceMaterialStatuses($deliveryId, $versionNumber);
            },
            function (int $currentVersion, ?int $publicVersion): bool {
                return $this->hasPendingSuccessor($currentVersion, $publicVersion);
            }
        );
        $this->enrichWorkspaceDelivery($workspaceDelivery, $row, $deliveryId, $versionNumber, $status);

        return $workspaceDelivery;
    }

    /**
     * @param array<string,mixed> $row
     */
    private function normalizeDeliveryStatus(array $row): string
    {
        $status = (string) ($row['status'] ?? '');
        if (in_array($status, [self::PUBLIC, self::CONTACT_HIDDEN], true)
            && OwnerWorkspaceProjection::publicLinkExpired((string) ($row['expires_at'] ?? ''))) {
            return self::EXPIRED;
        }
        return $status;
    }

    /**
     * @param array<string,mixed> $workspaceDelivery
     * @param array<string,mixed> $row
     */
    private function enrichWorkspaceDelivery(array &$workspaceDelivery, array $row, int $deliveryId, int $versionNumber, string $status): void
    {
        $materials = $workspaceDelivery['materials'];
        $recoveryStatus = $status;
        if ($this->hasPublicPredecessor($row) && $status !== self::REFUNDED) {
            $workspaceDelivery['pending_status'] = in_array(self::JOB_FAILED, $materials, true)
                ? self::GENERATION_FAILED
                : ($workspaceDelivery['pending_ready'] ? self::READY_PRIVATE : self::GENERATING);
            if (in_array($status, [self::PUBLIC, self::CONTACT_HIDDEN], true)) {
                $recoveryStatus = $workspaceDelivery['pending_status'];
            }
        }
        $recovery = $this->workspaceRecoveryProjection($deliveryId, $versionNumber, $recoveryStatus);

        $actionToken = '';
        if (in_array($status, [self::READY_PRIVATE, self::GENERATION_FAILED, self::PUBLIC, self::CONTACT_HIDDEN, self::RECOVERED, self::CLOSED, self::EXPIRED], true)) {
            $actionToken = $this->issueWorkspacePublicActionToken($deliveryId, $versionNumber);
        }

        $afterSalesToken = '';
        $downloads = [];
        if ($status !== self::REFUNDED) {
            $afterSalesToken = (new PetMaterialAfterSales($this->db))->issueWorkspaceToken($deliveryId, $versionNumber);
            $downloads = $this->workspaceDownloadTokens($deliveryId, $versionNumber, $materials);
        }

        OwnerWorkspaceProjection::decorate(
            $workspaceDelivery,
            $row,
            $status,
            $recovery,
            $actionToken,
            $afterSalesToken,
            $downloads
        );
    }

    /** @param array<string,mixed> $delivery */
    private function hasPublicPredecessor(array $delivery): bool
    {
        $publicVersion = (int) ($delivery['public_version'] ?? 0);
        return $publicVersion > 0 && $publicVersion < (int) ($delivery['current_version'] ?? 0);
    }

    private function expediteEligiblePredicate(string $prefix = ''): string
    {
        return "({$prefix}status = 'generation_failed' OR ({$prefix}status IN ('public', 'contact_hidden') "
            . "AND {$prefix}public_version > 0 AND {$prefix}public_version < {$prefix}current_version "
            . "AND ({$prefix}expires_at IS NULL OR {$prefix}expires_at > NOW())))";
    }

    /**
     * Requeues a bounded set of user-requested failed versions. The caller does
     * not inspect jobs or escalation rows; this root preserves their lock order.
     *
     * @return array{claimed:int,recovered:int}
     */
    public function recoverPendingExpedites(int $batchSize = 10): array
    {
        $stats = ['claimed' => 0, 'recovered' => 0];
        for ($index = 0; $index < max(1, min(50, $batchSize)); $index++) {
            $candidate = $this->db->getRowStrict(
                "SELECT e.delivery_id, e.version_number FROM wx_pet_delivery_escalations e "
                . "INNER JOIN wx_pet_deliveries d ON d.id = e.delivery_id AND d.current_version = e.version_number "
                . "WHERE e.status = 'pending' AND e.requested_by_openid IS NOT NULL "
                . 'AND e.requested_by_openid = d.owner_openid AND ' . $this->expediteEligiblePredicate('d.') . ' '
                . "AND EXISTS (SELECT 1 FROM wx_pet_delivery_jobs j WHERE j.delivery_id = e.delivery_id "
                . "AND j.version_number = e.version_number AND j.status = 'failed') "
                . 'ORDER BY e.requested_at ASC, e.id ASC LIMIT 1'
            );
            if (!is_array($candidate)) {
                break;
            }
            $deliveryId = (int) ($candidate['delivery_id'] ?? 0);
            $versionNumber = (int) ($candidate['version_number'] ?? 0);
            if ($deliveryId <= 0 || $versionNumber <= 0) {
                break;
            }
            $stats['claimed']++;
            $result = $this->recoverExpeditedDelivery($deliveryId, $versionNumber);
            if (!empty($result['recovered'])) {
                $stats['recovered']++;
            }
        }
        return $stats;
    }

    /**
     * Claims one failed delivery version for an operator-facing recovery pass.
     * The generation worker owns the retry: it returns every failed job for the
     * current version to its durable queue and records the manual request.
     *
     * @return array{delivery_id:int,version_number:int,recovered:bool}
     */
    public function recoverExpeditedDelivery(int $deliveryId, int $versionNumber): array
    {
        if ($deliveryId <= 0 || $versionNumber <= 0) {
            throw new InvalidArgumentException('pet material delivery recovery facts are invalid');
        }
        return $this->db->runInTransaction(function () use ($deliveryId, $versionNumber): array {
            $escalation = $this->db->getRowStrict(
                "SELECT id FROM wx_pet_delivery_escalations WHERE delivery_id = ? AND version_number = ? "
                . "AND status = 'pending' AND requested_by_openid IS NOT NULL LIMIT 1 FOR UPDATE",
                [$deliveryId, $versionNumber]
            );
            if (!is_array($escalation) || (int) ($escalation['id'] ?? 0) <= 0) {
                return ['delivery_id' => $deliveryId, 'version_number' => $versionNumber, 'recovered' => false];
            }
            $delivery = $this->db->getRowStrict(
                'SELECT id, status FROM wx_pet_deliveries WHERE id = ? AND current_version = ? '
                . 'AND ' . $this->expediteEligiblePredicate() . ' '
                . 'AND owner_openid = (SELECT requested_by_openid FROM wx_pet_delivery_escalations WHERE id = ?) LIMIT 1 FOR UPDATE',
                [$deliveryId, $versionNumber, (int) $escalation['id']]
            );
            if (!is_array($delivery)) {
                return ['delivery_id' => $deliveryId, 'version_number' => $versionNumber, 'recovered' => false];
            }
            $jobs = $this->db->update(
                'wx_pet_delivery_jobs',
                [
                    'status' => self::JOB_QUEUED,
                    'attempt_count' => 0,
                    'lease_token_hash' => null,
                    'lease_expires_at' => null,
                    'next_attempt_at' => null,
                    'completed_at' => null,
                    'safe_error' => null,
                ],
                'delivery_id = ? AND version_number = ? AND status = ?',
                [$deliveryId, $versionNumber, self::JOB_FAILED]
            );
            if ($jobs <= 0) {
                return ['delivery_id' => $deliveryId, 'version_number' => $versionNumber, 'recovered' => false];
            }
            $keepPublic = in_array($delivery['status'] ?? '', [self::PUBLIC, self::CONTACT_HIDDEN], true);
            if (!$keepPublic && $this->db->update(
                'wx_pet_deliveries',
                ['status' => self::GENERATING],
                'id = ? AND current_version = ? AND status = ?',
                [$deliveryId, $versionNumber, self::GENERATION_FAILED]
            ) !== 1) {
                throw new RuntimeException('pet material delivery recovery lost');
            }
            if ($this->db->update(
                'wx_pet_delivery_escalations',
                [
                    'status' => 'processing',
                    'requested_by_openid' => null,
                    'user_message' => '已重新安排生成。',
                ],
                "id = ? AND status = 'pending' AND requested_by_openid IS NOT NULL",
                [(int) $escalation['id']]
            ) !== 1) {
                throw new RuntimeException('pet material delivery escalation recovery lost');
            }
            return ['delivery_id' => $deliveryId, 'version_number' => $versionNumber, 'recovered' => true];
        });
    }

    /**
     * Creates or records one owner-confirmed expedite request without exposing
     * the payment order to a browser workspace.
     *
     * @return array{delivery_id:int,version_number:int,requested:bool,status:string}
     */
    public function requestExpediteForOwner(int $deliveryId, int $versionNumber, string $openid): array
    {
        if ($deliveryId <= 0 || $versionNumber <= 0 || trim($openid) === '') {
            throw new InvalidArgumentException('pet material delivery expedite facts are invalid');
        }
        return $this->db->runInTransaction(function () use ($deliveryId, $versionNumber, $openid): array {
            $delivery = $this->db->getRowStrict(
                'SELECT id, current_version, status, public_version, expires_at FROM wx_pet_deliveries '
                . 'WHERE id = ? AND owner_openid = ? AND current_version = ? LIMIT 1 FOR UPDATE',
                [$deliveryId, trim($openid), $versionNumber]
            );
            $failedSuccessor = is_array($delivery) && $this->hasPublicPredecessor($delivery)
                && in_array($this->normalizeDeliveryStatus($delivery), [self::PUBLIC, self::CONTACT_HIDDEN], true)
                && in_array(self::JOB_FAILED, $this->workspaceMaterialStatuses($deliveryId, $versionNumber), true);
            if (!$failedSuccessor && ($delivery['status'] ?? '') !== self::GENERATION_FAILED) {
                throw new RuntimeException('pet material delivery does not need expedite');
            }
            $existing = $this->db->getRowStrict(
                'SELECT id, status, requested_by_openid FROM wx_pet_delivery_escalations '
                . 'WHERE delivery_id = ? AND version_number = ? LIMIT 1 FOR UPDATE',
                [$deliveryId, $versionNumber]
            );
            if (is_array($existing)) {
                $status = (string) ($existing['status'] ?? 'pending');
                if (trim((string) ($existing['requested_by_openid'] ?? '')) !== '') {
                    return [
                        'delivery_id' => $deliveryId,
                        'version_number' => $versionNumber,
                        'requested' => false,
                        'status' => $status,
                    ];
                }
                $data = ['requested_by_openid' => trim($openid)];
                if ($status === 'resolved') {
                    $data['status'] = 'pending';
                    $data['resolved_at'] = null;
                    $data['user_message'] = '生成再次遇到问题，已重新安排处理。';
                }
                $updated = $this->db->update(
                    'wx_pet_delivery_escalations',
                    $data,
                    'id = ? AND (requested_by_openid IS NULL OR requested_by_openid = ?)',
                    [(int) $existing['id'], '']
                );
                if ($updated !== 1) {
                    throw new RuntimeException('pet material delivery expedite request lost');
                }
                return [
                    'delivery_id' => $deliveryId,
                    'version_number' => $versionNumber,
                    'requested' => true,
                    'status' => (string) ($data['status'] ?? $existing['status'] ?? 'pending'),
                ];
            }
            $id = $this->db->insert('wx_pet_delivery_escalations', [
                'delivery_id' => $deliveryId,
                'version_number' => $versionNumber,
                'status' => 'pending',
                'requested_by_openid' => trim($openid),
            ]);
            if ((int) $id <= 0) {
                throw new RuntimeException('pet material delivery expedite insert failed');
            }
            return [
                'delivery_id' => $deliveryId,
                'version_number' => $versionNumber,
                'requested' => true,
                'status' => 'pending',
            ];
        });
    }



    /** @param array<string,mixed> $delivery
     * @return array{delivery_id:int,started:bool,status:string}
     */
    private function startVerifiedPaymentForLockedDelivery(array $delivery): array
    {
        $deliveryId = (int) ($delivery['id'] ?? 0);
        $status = (string) ($delivery['status'] ?? '');
        if ($deliveryId <= 0 || !in_array($status, self::DELIVERY_STATUSES, true)) {
            throw new RuntimeException('pet material delivery state is invalid');
        }
        if ($status !== self::AWAITING_PAYMENT) {
            return ['delivery_id' => $deliveryId, 'started' => false, 'status' => $status];
        }

        $updated = $this->moveToGenerating($deliveryId);
        if ($updated !== 1) {
            throw new RuntimeException('pet material delivery payment transition lost');
        }
        $versionNumber = (int) ($delivery['current_version'] ?? 0);
        if ($versionNumber <= 0) {
            throw new RuntimeException('pet material delivery version is invalid');
        }
        $this->enqueueMaterialJobs($deliveryId, $versionNumber);

        return [
            'delivery_id' => $deliveryId,
            'started' => true,
            'status' => self::GENERATING,
        ];
    }

    /** @return array<string,string> */
    private function workspaceMaterialStatuses(int $deliveryId, int $versionNumber): array
    {
        $rows = $this->db->getAllStrict(
            'SELECT material, status FROM wx_pet_delivery_jobs WHERE delivery_id = ? AND version_number = ?',
            [$deliveryId, $versionNumber]
        );
        $statuses = array_fill_keys(self::MATERIALS, self::JOB_QUEUED);
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $material = (string) ($row['material'] ?? '');
            $status = (string) ($row['status'] ?? '');
            if (in_array($material, self::MATERIALS, true)
                && in_array($status, self::JOB_STATUSES, true)) {
                $statuses[$material] = $status;
            }
        }
        return $statuses;
    }

    /** @return array<string,string> */
    private function workspaceDownloadTokens(int $deliveryId, int $versionNumber, array $statuses): array
    {
        $tokens = [];
        foreach (self::MATERIALS as $material) {
            if (($statuses[$material] ?? '') === self::JOB_SUCCEEDED) {
                $token = $this->issueWorkspaceDownloadToken($deliveryId, $versionNumber, $material);
                if ($token !== '') {
                    $tokens[$material] = $token;
                }
            }
        }
        return $tokens;
    }

    /** @return array{state:string,label:string,message:string,can_request:bool}|null */
    private function workspaceRecoveryProjection(int $deliveryId, int $versionNumber, string $status): ?array
    {
        if ($deliveryId <= 0 || $versionNumber <= 0) {
            return null;
        }
        $escalation = $this->db->getRowStrict(
            'SELECT status, requested_by_openid, user_message FROM wx_pet_delivery_escalations '
            . 'WHERE delivery_id = ? AND version_number = ? LIMIT 1',
            [$deliveryId, $versionNumber]
        );
        $escalationStatus = is_array($escalation) ? (string) ($escalation['status'] ?? '') : '';
        $requested = is_array($escalation) && trim((string) ($escalation['requested_by_openid'] ?? '')) !== '';
        $repeatedFailure = is_array($escalation)
            && hash_equals(self::RECOVERY_REPEATED_FAILURE_MESSAGE, (string) ($escalation['user_message'] ?? ''));

        if ($status === self::GENERATION_FAILED) {
            if ($requested && $escalationStatus === 'pending') {
                return [
                    'state' => 'queued',
                    'label' => '已排队',
                    'message' => '已收到催促，正在安排重新生成。',
                    'can_request' => false,
                ];
            }
            if ($repeatedFailure && $escalationStatus === 'pending') {
                return [
                    'state' => 'failed_again',
                    'label' => '再次失败',
                    'message' => '重新生成仍未完成。可再次催促加急处理。',
                    'can_request' => true,
                ];
            }
            return [
                'state' => 'not_requested',
                'label' => '未催促',
                'message' => '素材生成暂时失败。可催促加急处理。',
                'can_request' => true,
            ];
        }
        if ($escalationStatus === 'processing') {
            return [
                'state' => 'processing',
                'label' => '处理中',
                'message' => '正在重新生成素材，请稍后刷新查看。',
                'can_request' => false,
            ];
        }
        if ($escalationStatus === 'resolved' && in_array($status, [self::READY_PRIVATE, self::PUBLIC, self::CONTACT_HIDDEN], true)) {
            return [
                'state' => 'completed',
                'label' => '完成',
                'message' => '加急处理已完成，素材可以下载。',
                'can_request' => false,
            ];
        }
        return null;
    }

    private function aggregateDeliveryStatus(int $deliveryId, int $versionNumber, bool $receiptSucceeded): string
    {
        if (!$receiptSucceeded) {
            return self::GENERATION_FAILED;
        }
        $jobs = $this->db->getAllStrict(
            'SELECT material, status, artifact_ref, artifact_checksum, artifact_bytes, generated_at, generator_version, receipt_json '
            . 'FROM wx_pet_delivery_jobs WHERE delivery_id = ? AND version_number = ?',
            [$deliveryId, $versionNumber]
        );
        $receipts = [];
        foreach ($jobs as $job) {
            if (!is_array($job) || !in_array((string) ($job['material'] ?? ''), self::MATERIALS, true)) {
                continue;
            }
            $material = (string) $job['material'];
            $receipts[$material] = $job;
            if ((string) ($job['status'] ?? '') === self::JOB_FAILED) {
                return self::GENERATION_FAILED;
            }
        }
        foreach (self::MATERIALS as $material) {
            $job = $receipts[$material] ?? null;
            if (!is_array($job) || (string) ($job['status'] ?? '') !== self::JOB_SUCCEEDED) {
                return self::GENERATING;
            }
            if (trim((string) ($job['artifact_ref'] ?? '')) === ''
                || !preg_match('/^[a-f0-9]{64}$/', (string) ($job['artifact_checksum'] ?? ''))
                || (int) ($job['artifact_bytes'] ?? 0) <= 0
                || trim((string) ($job['generated_at'] ?? '')) === ''
                || trim((string) ($job['generator_version'] ?? '')) === ''
                || trim((string) ($job['receipt_json'] ?? '')) === '') {
                return self::GENERATING;
            }
        }
        return self::READY_PRIVATE;
    }

    private function currentVersionAllowsImmediatePublic(int $deliveryId, int $versionNumber): bool
    {
        $row = $this->db->getRowStrict(
            'SELECT immediate_public_authorized FROM wx_pet_delivery_versions '
            . 'WHERE delivery_id = ? AND version_number = ? '
            . 'AND EXISTS (SELECT 1 FROM wx_pet_deliveries d WHERE d.id = delivery_id '
            . "AND d.current_version = version_number AND (d.status IN ('generating', 'generation_failed') "
            . "OR (d.status IN ('public', 'contact_hidden') AND (d.expires_at IS NULL OR d.expires_at > NOW())))) LIMIT 1",
            [$deliveryId, $versionNumber]
        );

        return is_array($row) && !empty($row['immediate_public_authorized']);
    }

    private function publishReadyVersionWithImmediateConsent(int $deliveryId, int $versionNumber): void
    {
        $updated = $this->db->update(
            'wx_pet_deliveries',
            [
                'status' => self::PUBLIC,
                'public_version' => $versionNumber,
                'public_id' => bin2hex(random_bytes(16)),
                'public_contact_enabled' => 1,
                'public_at' => date('Y-m-d H:i:s'),
                'expires_at' => date('Y-m-d H:i:s', time() + self::PUBLIC_DAYS * 86400),
            ],
            "id = ? AND current_version = ? AND status IN ('generating', 'generation_failed')",
            [$deliveryId, $versionNumber]
        );
        if ($updated === 1) {
            $this->recordVersionAction(
                $deliveryId,
                $versionNumber,
                'publish',
                'system',
                'system',
                'version_immediate_public',
                'version immediate public authorized'
            );
            return;
        }
        $updated = $this->db->update(
            'wx_pet_deliveries',
            ['public_version' => $versionNumber],
            "id = ? AND current_version = ? AND status IN ('public', 'contact_hidden') "
            . 'AND public_version IS NOT NULL AND public_version <> ? AND (expires_at IS NULL OR expires_at > NOW())',
            [$deliveryId, $versionNumber, $versionNumber]
        );
        if ($updated !== 1) {
            throw new RuntimeException('pet material delivery automatic publication transition lost');
        }
        $this->recordVersionAction(
            $deliveryId,
            $versionNumber,
            'publish',
            'system',
            'system',
            'version_immediate_public',
            'version immediate public authorized'
        );
    }

    private function generationEligiblePredicate(): string
    {
        return "d.current_version = j.version_number AND ("
            . "d.status IN ('generating', 'generation_failed') OR ("
            . "d.status IN ('public', 'contact_hidden', 'closed', 'recovered', 'expired') AND d.public_version IS NOT NULL "
            . 'AND d.public_version <> j.version_number))';
    }

    private function hasPendingSuccessor(int $currentVersion, ?int $publicVersion): bool
    {
        if ($publicVersion !== null) {
            return $currentVersion !== $publicVersion;
        }
        return $currentVersion > 1;
    }

    /**
     * HTTP adapters send changed facts. Photos and contact stay on the current version.
     * Keep the stored bytes for comparison while the transaction holds the delivery lock.
     *
     * @param array<string,mixed> $delivery
     * @param array<string,mixed> $overlay
     * @return array{originalJson:string,snapshot:array<string,mixed>}
     */
    private function overlaySnapshot(array $delivery, array $overlay): array
    {
        $existing = $this->db->getRowStrict(
            'SELECT snapshot_json FROM wx_pet_delivery_versions WHERE delivery_id = ? AND version_number = ? LIMIT 1',
            [(int) ($delivery['id'] ?? 0), (int) ($delivery['current_version'] ?? 0)]
        );
        $originalJson = is_array($existing) ? (string) ($existing['snapshot_json'] ?? '') : '';
        $base = $this->decodeSnapshot($originalJson);
        if ($base === null) {
            throw new RuntimeException('pet material delivery snapshot is invalid');
        }
        foreach (self::SNAPSHOT_FIELDS as $field) {
            if ($field === 'photos') {
                if (isset($overlay['photos']) && is_array($overlay['photos']) && $overlay['photos'] !== []) {
                    $base['photos'] = $overlay['photos'];
                }
                continue;
            }
            if (!array_key_exists($field, $overlay) || !is_string($overlay[$field])) {
                continue;
            }
            $value = trim($overlay[$field]);
            if ($value === '') {
                continue;
            }
            $base[$field] = $value;
        }
        return ['originalJson' => $originalJson, 'snapshot' => $base];
    }

    /**
     * @param array<string,mixed> $delivery
     * @param array{originalJson:string,snapshot:array<string,mixed>} $candidate
     * @param array{action:string,actor_kind:string,actor:string,authorization_source:string,reason:string} $action
     * @return array{delivery_id:int,version_number:int,status:string}
     */
    private function enqueueSuccessorVersion(array $delivery, array $candidate, bool $immediatePublic, array $action): array
    {
        $deliveryId = (int) ($delivery['id'] ?? 0);
        $status = (string) ($delivery['status'] ?? '');
        $current = (int) ($delivery['current_version'] ?? 0);
        $publicVersion = !isset($delivery['public_version']) || $delivery['public_version'] === null
            ? null
            : (int) $delivery['public_version'];
        $linkDue = in_array($status, [self::PUBLIC, self::CONTACT_HIDDEN], true)
            && OwnerWorkspaceProjection::publicLinkExpired((string) ($delivery['expires_at'] ?? ''));
        if ($deliveryId <= 0 || $current <= 0 || $linkDue
            || !in_array($status, [self::PUBLIC, self::CONTACT_HIDDEN, self::READY_PRIVATE, self::GENERATION_FAILED], true)) {
            throw new RuntimeException('pet material delivery cannot accept a successor version');
        }
        if ($this->hasPendingSuccessor($current, $publicVersion)) {
            throw new RuntimeException('pet material delivery already has a pending version');
        }
        $snapshot = $candidate['snapshot'];
        $contactPhone = trim((string) ($snapshot['contact_phone'] ?? ''));
        $snapshotJson = self::encodeSnapshot($snapshot, $contactPhone);
        if ($snapshotJson === null) {
            throw new InvalidArgumentException('pet material version update facts are invalid');
        }
        if ($candidate['originalJson'] === $snapshotJson) {
            throw new RuntimeException('pet material delivery facts are unchanged');
        }
        $maxRow = $this->db->getRowStrict(
            'SELECT MAX(version_number) AS version_number FROM wx_pet_delivery_versions WHERE delivery_id = ?',
            [$deliveryId]
        );
        $next = (int) ($maxRow['version_number'] ?? 0) + 1;
        if ($next <= $current) {
            throw new RuntimeException('pet material delivery version is invalid');
        }
        $versionId = $this->createVersion([
            'delivery_id' => $deliveryId,
            'version_number' => $next,
            'snapshot_json' => $snapshotJson,
            'immediate_public_authorized' => $immediatePublic ? 1 : 0,
        ]);
        if ($versionId <= 0) {
            throw new RuntimeException('pet material delivery version insert failed');
        }
        $this->enqueueMaterialJobs($deliveryId, $next);
        $deliveryUpdate = [
            'current_version' => $next,
            'contact_phone' => $contactPhone,
        ];
        $nextStatus = $status;
        if (!in_array($status, [self::PUBLIC, self::CONTACT_HIDDEN], true)) {
            $deliveryUpdate['status'] = self::GENERATING;
            $nextStatus = self::GENERATING;
        }
        $successorWhere = 'id = ? AND current_version = ?';
        if (in_array($status, [self::PUBLIC, self::CONTACT_HIDDEN], true)) {
            $successorWhere .= ' AND (expires_at IS NULL OR expires_at > NOW())';
        }
        $updated = $this->db->update(
            'wx_pet_deliveries',
            $deliveryUpdate,
            $successorWhere,
            [$deliveryId, $current]
        );
        if ($updated !== 1) {
            throw new RuntimeException('pet material delivery successor transition lost');
        }
        $this->recordVersionAction(
            $deliveryId,
            $next,
            $action['action'],
            $action['actor_kind'],
            $action['actor'],
            $action['authorization_source'],
            $action['reason']
        );
        return [
            'delivery_id' => $deliveryId,
            'version_number' => $next,
            'status' => $nextStatus,
        ];
    }

    private function enqueueMaterialJobs(int $deliveryId, int $versionNumber): void
    {
        foreach (self::MATERIALS as $material) {
            $jobId = $this->createJob([
                'delivery_id' => $deliveryId,
                'version_number' => $versionNumber,
                'material' => $material,
                'status' => self::JOB_QUEUED,
                'idempotency_key' => hash('sha256', $deliveryId . ':' . $versionNumber . ':' . $material),
                'attempt_count' => 0,
            ]);
            if ($jobId <= 0) {
                throw new RuntimeException('pet material delivery job insert failed');
            }
        }
    }

    private function recordVersionAction(
        int $deliveryId,
        int $targetVersion,
        string $action,
        string $actorKind,
        string $actor,
        string $authorizationSource,
        string $reason
    ): void {
        $this->db->insert('wx_pet_delivery_version_actions', [
            'delivery_id' => $deliveryId,
            'target_version' => $targetVersion,
            'action' => $action,
            'actor_kind' => $actorKind,
            'actor' => $actor,
            'authorization_source' => $authorizationSource,
            'reason' => $reason,
        ]);
    }

    /** @return array<string,mixed> */
    private function lockOwnedDelivery(int $deliveryId, string $openid): array
    {
        $row = $this->db->getRowStrict(
            'SELECT id, status, current_version, public_version, public_id, contact_phone, expires_at '
            . 'FROM wx_pet_deliveries WHERE id = ? AND owner_openid = ? LIMIT 1 FOR UPDATE',
            [$deliveryId, $openid]
        );
        if (!is_array($row) || (int) ($row['id'] ?? 0) !== $deliveryId) {
            throw new RuntimeException('pet material delivery is unavailable to this account');
        }
        return $row;
    }

    /** @return array<string,mixed> */
    private function lockDelivery(int $deliveryId): array
    {
        $row = $this->db->getRowStrict(
            'SELECT id, status, current_version, public_version, public_id, contact_phone, expires_at '
            . 'FROM wx_pet_deliveries WHERE id = ? LIMIT 1 FOR UPDATE',
            [$deliveryId]
        );
        if (!is_array($row) || (int) ($row['id'] ?? 0) !== $deliveryId) {
            throw new RuntimeException('pet material delivery cannot accept a successor version');
        }
        return $row;
    }

    /** @return array<string,mixed>|null */
    private function findByOutTradeNoForUpdate(string $outTradeNo): ?array
    {
        $row = $this->db->getRowStrict(
            'SELECT id, out_trade_no, status, auto_public_authorized, current_version, public_version '
            . 'FROM wx_pet_deliveries WHERE out_trade_no = ? LIMIT 1 FOR UPDATE',
            [$outTradeNo]
        );

        return is_array($row) ? $row : null;
    }

    /** @param array<string,mixed> $delivery */
    private function createDelivery(array $delivery): int
    {
        return (int) $this->db->insert('wx_pet_deliveries', $delivery);
    }

    /** @param array<string,mixed> $version */
    private function createVersion(array $version): int
    {
        return (int) $this->db->insert('wx_pet_delivery_versions', $version);
    }

    /** @param array<string,mixed> $job */
    private function createJob(array $job): int
    {
        return (int) $this->db->insert('wx_pet_delivery_jobs', $job);
    }

    private function moveToGenerating(int $deliveryId): int
    {
        return (int) $this->db->update(
            'wx_pet_deliveries',
            ['status' => self::GENERATING],
            'id = ? AND status = ?',
            [$deliveryId, self::AWAITING_PAYMENT]
        );
    }

    /** @return array<string,mixed>|null */
    private function decodeSnapshot(string $snapshotJson): ?array
    {
        $snapshot = json_decode($snapshotJson, true);
        if (!is_array($snapshot) || !isset($snapshot['species'], $snapshot['description'], $snapshot['contact_name'], $snapshot['contact_phone'])
            || !isset($snapshot['photos']) || !is_array($snapshot['photos'])) {
            return null;
        }
        return $snapshot;
    }

    private function newAdmissionIsClosed(): bool
    {
        $value = EnvConfig::get('PET_MATERIAL_ADMISSION_CLOSED', false);
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    /** @param array<string,mixed> $snapshot */
    private static function encodeSnapshot(array $snapshot, string $contactPhone): ?string
    {
        if ($contactPhone === '' || ($snapshot['contact_phone'] ?? null) !== $contactPhone) {
            return null;
        }

        $normalized = [];
        foreach (self::SNAPSHOT_FIELDS as $field) {
            if (!array_key_exists($field, $snapshot)) {
                continue;
            }
            $value = $snapshot[$field];
            if ($field === 'photos') {
                if (!is_array($value) || $value === [] || count($value) > PetMaterialRenderer::MAX_PHOTOS) {
                    return null;
                }
                $photos = [];
                foreach ($value as $photo) {
                    if (!is_string($photo) || trim($photo) === '') {
                        return null;
                    }
                    $photos[] = trim($photo);
                }
                $normalized[$field] = $photos;
                continue;
            }
            if (!is_string($value)) {
                return null;
            }
            $normalized[$field] = trim($value);
        }

        foreach (['species', 'description', 'contact_name', 'contact_phone', 'photos'] as $required) {
            if (empty($normalized[$required])) {
                return null;
            }
        }

        $encoded = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($encoded) && strlen($encoded) <= 65536 ? $encoded : null;
    }
}
