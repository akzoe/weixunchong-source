<?php

declare(strict_types=1);

require_once __DIR__ . '/../../Config.php';
require_once __DIR__ . '/../../Database.php';
require_once __DIR__ . '/../../ConfigLoader.php';
require_once __DIR__ . '/../AccountSubject/AccountSubjectWriteGuard.php';
require_once __DIR__ . '/../DraftMaintenance/DraftGarbageCollector.php';
require_once __DIR__ . '/../DraftPreview/PreviewService.php';
require_once __DIR__ . '/../InputSafety/InputFilter.php';

/** Owns draft input policy and subject-bound active draft records. */
final class DraftRecords
{
    private const ALLOWED_PET_TYPES = ['cat', 'dog', 'other'];
    private const ALLOWED_TEMPLATE_IDS = ['default'];
    private const MAX_DATA_SIZE = 65536;
    private const MAX_PHOTOS = 9;
    private const DRAFT_TEXT_LIMITS = [
        'species' => 5,
        'pet_name' => 50,
        'breed' => 50,
        'gender' => 10,
        'color' => 50,
        'size' => 20,
        'lost_date' => 10,
        'lost_area' => 100,
        'lost_location' => 200,
        'contact_name' => 20,
        'contact_phone' => 11,
        'description' => 500,
        'plan_type' => 32,
    ];

    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    public function save(string $openid, string $petType, string $templateId, string $data): array
    {
        if (!in_array($petType, self::ALLOWED_PET_TYPES, true)) {
            return ['success' => false, 'message' => '无效的宠物类型'];
        }
        if (!in_array($templateId, self::ALLOWED_TEMPLATE_IDS, true)) {
            return ['success' => false, 'message' => '当前草稿模板暂不可用，请刷新页面后重试'];
        }
        if ($data === '') {
            return ['success' => false, 'message' => '请先填写内容再保存草稿'];
        }
        if (strlen($data) > self::MAX_DATA_SIZE) {
            return ['success' => false, 'message' => '数据过大，请减少内容后重试'];
        }
        $normalized = $this->normalize($data);
        if (!$normalized['success']) {
            return $normalized;
        }

        $this->db->beginTransaction();
        try {
            (new AccountSubjectWriteGuard($this->db))->lockActiveAccount($openid);
            $existing = $this->db->getRow(
                "SELECT id FROM wx_drafts WHERE user_openid = ? AND status = 'active' FOR UPDATE",
                [$openid]
            );
            $fields = ['pet_type' => $petType, 'template_id' => $templateId, 'data' => $normalized['data']];
            if ($existing) {
                $this->db->update('wx_drafts', $fields, 'id = ?', [$existing['id']]);
                $draftId = (int) $existing['id'];
            } else {
                $fields['user_openid'] = $openid;
                $fields['status'] = 'active';
                $draftId = (int) $this->db->insert('wx_drafts', $fields);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            Logger::channel('default')->error('[DraftRecords::save] 事务失败: ' . $e->getMessage());
            return ['success' => false, 'message' => '保存失败，请重试'];
        }

        DraftGarbageCollector::maybeTrigger(1);
        return ['success' => true, 'message' => '', 'draft_id' => $draftId];
    }

    public function get(string $openid, ?int $draftId = null): array
    {
        if ($draftId !== null) {
            $draft = $this->db->getRow(
                'SELECT id, user_openid, pet_type, template_id, data, preview_image, status, created_at, updated_at FROM wx_drafts WHERE id = ? AND user_openid = ?',
                [$draftId, $openid]
            );
        } else {
            $draft = $this->db->getRow(
                "SELECT id, user_openid, pet_type, template_id, data, preview_image, status, created_at, updated_at FROM wx_drafts WHERE user_openid = ? AND status = 'active' ORDER BY updated_at DESC LIMIT 1",
                [$openid]
            );
        }
        if (!$draft) {
            return ['success' => false, 'message' => '还没有保存的草稿'];
        }
        $draft['data'] = json_decode((string) ($draft['data'] ?? ''), true) ?? [];
        return ['success' => true, 'message' => '', 'draft' => $draft];
    }

    public function preview(string $openid, int $draftId): array
    {
        $this->db->beginTransaction();
        try {
            (new AccountSubjectWriteGuard($this->db))->lockActiveAccount($openid);
            $draft = $this->db->getRowStrict(
                "SELECT id, user_openid, pet_type, template_id, data, preview_image, status, created_at, updated_at FROM wx_drafts WHERE id = ? AND user_openid = ? AND status = 'active' FOR UPDATE",
                [$draftId, $openid]
            );
            if (!is_array($draft)) {
                $this->db->rollback();
                return ['success' => false, 'message' => '草稿不存在', 'status' => 404];
            }

            $data = json_decode((string) ($draft['data'] ?? ''), true) ?? [];
            $photos = array_key_exists('pay_photos', $data) ? $data['pay_photos'] : ($data['photos'] ?? null);
            $firstPhoto = is_array($photos)
                ? ($photos[0] ?? null)
                : (is_string($photos) ? explode(',', $photos, 2)[0] : null);
            if (!is_string($firstPhoto) || trim($firstPhoto) === '') {
                $this->db->rollback();
                return ['success' => false, 'message' => '请先上传宠物照片再预览', 'status' => 400];
            }

            $previewUrl = PreviewService::generate($draftId, $data);
            if (!$previewUrl) {
                $this->db->rollback();
                return ['success' => false, 'message' => '预览图生成失败', 'status' => 400];
            }

            $updated = (int) $this->db->update(
                'wx_drafts',
                ['preview_image' => $previewUrl],
                "id = ? AND user_openid = ? AND status = 'active'",
                [$draftId, $openid]
            );
            if ($updated !== 1) {
                throw new RuntimeException('preview draft update did not affect one active row');
            }
            $this->db->commit();

            return ['success' => true, 'message' => '', 'status' => 200, 'preview_url' => $previewUrl];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            Logger::channel('default')->error('[DraftRecords::preview] 生成失败: ' . $e->getMessage());
            return ['success' => false, 'message' => '预览图生成失败', 'status' => 400];
        }
    }

    private function normalize(string $data): array
    {
        $decoded = json_decode($data, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded) || $this->isListArray($decoded)) {
            return ['success' => false, 'message' => '草稿内容格式有误，请刷新页面后重试'];
        }
        if (($error = $this->assertOnlyAllowedDraftFields($decoded)) !== null) {
            return ['success' => false, 'message' => $error];
        }

        $normalized = [];
        if (($error = $this->normalizeDraftTextFields($decoded, $normalized)) !== null
            || ($error = $this->normalizeDraftPhotos($decoded, $normalized)) !== null
            || ($error = $this->normalizeDraftAgreement($decoded, $normalized)) !== null
        ) {
            return ['success' => false, 'message' => $error];
        }
        if ($normalized === []) {
            return ['success' => false, 'message' => '请先填写内容再保存草稿'];
        }
        $encoded = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false || strlen($encoded) > self::MAX_DATA_SIZE) {
            return ['success' => false, 'message' => '数据过大，请减少内容后重试'];
        }
        return ['success' => true, 'message' => '', 'data' => $encoded];
    }

    private function assertOnlyAllowedDraftFields(array $decoded): ?string
    {
        $allowedFields = array_merge(array_keys(self::DRAFT_TEXT_LIMITS), ['pay_photos', 'agreement_confirmed']);
        foreach (array_keys($decoded) as $field) {
            if (!in_array($field, $allowedFields, true)) {
                return '草稿内容包含不支持的字段，请刷新页面后重试';
            }
        }
        return null;
    }

    private function normalizeDraftTextFields(array $decoded, array &$normalized): ?string
    {
        foreach (self::DRAFT_TEXT_LIMITS as $field => $limit) {
            if (!array_key_exists($field, $decoded) || $decoded[$field] === null) {
                continue;
            }
            if (!is_scalar($decoded[$field])) {
                return '草稿字段类型有误，请刷新页面后重试';
            }
            $value = trim(str_replace(chr(0), '', (string) $decoded[$field]));
            if (mb_strlen($value, 'UTF-8') > $limit) {
                return '草稿字段内容过长，请精简后重试';
            }
            $value = InputFilter::sanitizeString($value, $limit);
            if (($error = $this->validateDraftTextField($field, $value)) !== null) {
                return $error;
            }
            if ($value !== '') {
                $normalized[$field] = $value;
            }
        }
        return null;
    }

    private function normalizeDraftPhotos(array $decoded, array &$normalized): ?string
    {
        if (!array_key_exists('pay_photos', $decoded)) {
            return null;
        }
        if (!is_array($decoded['pay_photos']) || count($decoded['pay_photos']) > self::MAX_PHOTOS) {
            return '草稿照片数据有误，请重新上传';
        }
        $photos = [];
        foreach ($decoded['pay_photos'] as $photoUrl) {
            if (!is_scalar($photoUrl)) {
                return '草稿照片数据有误，请重新上传';
            }
            $photoUrl = trim((string) $photoUrl);
            if ($photoUrl === '') {
                continue;
            }
            if (strlen($photoUrl) > 500 || !$this->isAllowedDraftPhotoUrl($photoUrl)) {
                return '草稿照片链接不被允许，请重新上传';
            }
            $photos[] = $photoUrl;
        }
        if ($photos !== []) {
            $normalized['pay_photos'] = $photos;
        }
        return null;
    }

    private function normalizeDraftAgreement(array $decoded, array &$normalized): ?string
    {
        if (!array_key_exists('agreement_confirmed', $decoded)) {
            return null;
        }
        $value = $decoded['agreement_confirmed'];
        if (is_bool($value)) {
            $normalized['agreement_confirmed'] = $value;
            return null;
        }
        if (is_scalar($value)) {
            $normalized['agreement_confirmed'] = in_array(strtolower((string) $value), ['1', 'true', 'on', 'yes'], true);
            return null;
        }
        return '草稿字段类型有误，请刷新页面后重试';
    }

    private function validateDraftTextField(string $field, string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        if ($field === 'species' && !in_array(strtolower($value), ['cat', 'dog'], true)) {
            return '宠物类型有误，请重新选择';
        }
        if ($field === 'gender' && !in_array($value, ['公', '母', '未知'], true)) {
            return '宠物性别有误，请重新选择';
        }
        if ($field === 'lost_date' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return '丢失时间格式有误';
        }
        if ($field === 'contact_phone' && !InputFilter::validatePhone($value)) {
            return '手机号格式不正确';
        }
        if ($field === 'plan_type' && !ConfigLoader::isValidPlan($value)) {
            return '工具包类型有误，请重新选择';
        }
        return null;
    }

    private function isAllowedDraftPhotoUrl(string $url): bool
    {
        $candidate = preg_match('#^https?://#i', $url) === 1
            ? $url
            : (strpos($url, '/') === 0 ? Config::toAbsoluteUrl($url) : '');
        return $candidate !== '' && InputFilter::isAllowedPhotoUrl($candidate);
    }

    private function isListArray(array $data): bool
    {
        return $data === [] || array_keys($data) === range(0, count($data) - 1);
    }
}
