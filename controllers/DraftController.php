<?php

require_once __DIR__ . '/../core/modules/DraftRecords/DraftRecords.php';

class DraftController extends Controller
{
    /** 保存草稿 POST /api/draft/save */
    public function save(array $params): Response
    {
        CsrfProtection::verifyOrDie();
        $openid = $this->requireAuthJson();
        if ($openid instanceof Response) { return $openid; }

        if ($r = $this->rateLimit('draft_save', 20)) { return $r; }

        $result = (new DraftRecords(Database::getInstance()))->save(
            $openid,
            InputFilter::post('pet_type', 'cat'),
            InputFilter::post('template_id', 'default'),
            (string) $this->request->post('data', '')
        );
        if (!$result['success']) {
            return $this->error($result['message']);
        }
        return $this->success(['draft_id' => $result['draft_id']]);
    }

    /** 获取草稿 GET /api/draft/get */
    public function get(array $params): Response
    {
        $openid = $this->requireAuthJson();
        if ($openid instanceof Response) { return $openid; }

        $rawDraftId = $this->request->query('draft_id');
        $draftId = null;
        if ($rawDraftId) {
            $draftId = filter_var($rawDraftId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($draftId === false) {
                return $this->error('无效的草稿ID', 400);
            }
        }
        $result = (new DraftRecords(Database::getInstance()))->get($openid, $draftId);
        if (!$result['success']) {
            return $this->error($result['message'], 404);
        }
        return $this->success($result['draft']);
    }

    /**
     * 生成预览图 POST /api/draft/preview
     */
    public function preview(array $params): Response
    {
        CsrfProtection::verifyOrDie();
        $openid = $this->requireAuthJson();
        if ($openid instanceof Response) { return $openid; }

        if ($r = $this->rateLimit('draft_preview', 20)) { return $r; }

        $draftId = $this->request->post('draft_id');
        if (!$draftId) {
            return $this->error('缺少草稿ID');
        }
        $draftId = filter_var($draftId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($draftId === false) {
            return $this->error('无效的草稿ID');
        }

        $result = (new DraftRecords(Database::getInstance()))->preview($openid, (int) $draftId);
        if (!$result['success']) {
            return $this->error($result['message'], (int) ($result['status'] ?? 400));
        }
        return $this->success(['preview_url' => $result['preview_url']]);
    }

}
