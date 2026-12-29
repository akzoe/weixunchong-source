<?php

declare(strict_types=1);

/**
 * Pure owner-workspace projection. The root keeps ownership SQL, database
 * reads, status normalization entry and token issuance; this class only
 * formats rows and facts the root has already authorized and loaded.
 */
final class OwnerWorkspaceProjection
{
    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $snapshot
     * @param callable():array<string,string> $materialStatuses
     * @param callable(int,?int):bool $hasPendingSuccessor
     * @return array<string,mixed>
     */
    public static function base(
        array $row,
        array $snapshot,
        int $deliveryId,
        int $versionNumber,
        string $status,
        callable $materialStatuses,
        callable $hasPendingSuccessor
    ): array {
        $materials = $materialStatuses();
        $publicVersion = !isset($row['public_version']) || $row['public_version'] === null
            ? null
            : (int) $row['public_version'];
        $pendingUpdate = $hasPendingSuccessor($versionNumber, $publicVersion);

        return [
            'delivery_id' => $deliveryId,
            'version_number' => $versionNumber,
            'public_version' => $publicVersion,
            'pending_update' => $pendingUpdate,
            'pending_ready' => self::pendingReady($materials, $pendingUpdate),
            'reference' => self::reference((string) ($row['out_trade_no'] ?? '')),
            'plan_type' => (string) ($row['plan_type'] ?? ''),
            'paid_amount' => $row['paid_amount'] ?? null,
            'pet_name' => trim((string) ($snapshot['pet_name'] ?? '')),
            'species' => (string) ($snapshot['species'] ?? ''),
            'lost_date' => trim((string) ($snapshot['lost_date'] ?? '')),
            'lost_area' => trim((string) ($snapshot['lost_area'] ?? '')),
            'lost_location' => trim((string) ($snapshot['lost_location'] ?? '')),
            'description' => trim((string) ($snapshot['description'] ?? '')),
            'status' => $status,
            'status_label' => self::statusLabel($status),
            'materials' => $materials,
            'action' => self::action($status),
        ];
    }

    /**
     * @param array<string,string> $materials
     */
    public static function pendingReady(array $materials, bool $pendingUpdate): bool
    {
        if (!$pendingUpdate) {
            return false;
        }
        foreach (PetMaterialDelivery::MATERIALS as $material) {
            if (($materials[$material] ?? '') !== PetMaterialDelivery::JOB_SUCCEEDED) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $workspaceDelivery
     * @param array{state:string,label:string,message:string,can_request:bool}|null $recovery
     * @param array<string,string> $downloads
     */
    public static function decorate(
        array &$workspaceDelivery,
        array $row,
        string $status,
        ?array $recovery,
        string $actionToken,
        string $afterSalesToken,
        array $downloads
    ): void {
        if ($recovery !== null) {
            $workspaceDelivery['recovery'] = $recovery;
        }

        if ($actionToken !== '') {
            $workspaceDelivery['action_token'] = $actionToken;
        }

        $publicId = trim((string) ($row['public_id'] ?? ''));
        if (preg_match('/^[a-f0-9]{32}$/', $publicId) === 1
            && in_array($status, [
                PetMaterialDelivery::PUBLIC,
                PetMaterialDelivery::CONTACT_HIDDEN,
                PetMaterialDelivery::RECOVERED,
            ], true)) {
            $workspaceDelivery['public_url'] = '/p/' . $publicId;
        }

        $publicHref = self::visitorPublicHref($workspaceDelivery);
        if ($publicHref !== '') {
            $workspaceDelivery['public_href'] = $publicHref;
        }

        if (in_array($status, [PetMaterialDelivery::PUBLIC, PetMaterialDelivery::CONTACT_HIDDEN], true)) {
            $workspaceDelivery['public_contact_enabled'] = !empty($row['public_contact_enabled']);
            $workspaceDelivery['expires_at'] = trim((string) ($row['expires_at'] ?? ''));
        }

        if ($afterSalesToken !== '') {
            $workspaceDelivery['aftersales_token'] = $afterSalesToken;
        }

        if ($downloads !== []) {
            $workspaceDelivery['downloads'] = $downloads;
        }
    }

    public static function reference(string $outTradeNo): string
    {
        $suffix = substr(trim($outTradeNo), -6);
        return '订单尾号 ' . ($suffix !== '' ? $suffix : '******');
    }

    public static function publicLinkExpired(string $expiresAt): bool
    {
        $timestamp = strtotime($expiresAt);
        return $timestamp !== false && $timestamp <= time();
    }

    public static function statusLabel(string $status): string
    {
        if ($status === PetMaterialDelivery::REFUNDED) {
            return '退款已完成';
        }
        $labels = [
            PetMaterialDelivery::AWAITING_PAYMENT => '等待付款确认',
            PetMaterialDelivery::GENERATING => '正在生成',
            PetMaterialDelivery::READY_PRIVATE => '素材已就绪',
            PetMaterialDelivery::GENERATION_FAILED => '生成遇到问题',
            PetMaterialDelivery::PUBLIC => '公开中',
            PetMaterialDelivery::CONTACT_HIDDEN => '公开中（已隐藏电话）',
            PetMaterialDelivery::RECOVERED => '已找回',
            PetMaterialDelivery::CLOSED => '已关闭公开',
            PetMaterialDelivery::EXPIRED => '公开已到期',
        ];
        return $labels[$status] ?? '状态更新中';
    }

    public static function action(string $status): string
    {
        if ($status === PetMaterialDelivery::REFUNDED) {
            return 'refunded';
        }
        if ($status === PetMaterialDelivery::GENERATION_FAILED) {
            return 'expedite';
        }
        if (in_array($status, [
            PetMaterialDelivery::READY_PRIVATE,
            PetMaterialDelivery::PUBLIC,
            PetMaterialDelivery::CONTACT_HIDDEN,
            PetMaterialDelivery::RECOVERED,
            PetMaterialDelivery::CLOSED,
            PetMaterialDelivery::EXPIRED,
        ], true)) {
            return 'ready';
        }
        return 'wait';
    }

    /**
     * @param array<string,mixed> $delivery
     */
    public static function visitorPublicHref(array $delivery): string
    {
        $status = (string) ($delivery['status'] ?? '');
        if (!in_array($status, [PetMaterialDelivery::PUBLIC, PetMaterialDelivery::CONTACT_HIDDEN], true)) {
            return '';
        }
        $url = (string) ($delivery['public_url'] ?? '');
        return preg_match('#^/p/[A-Za-z0-9]+$#', $url) === 1 ? $url : '';
    }
}
