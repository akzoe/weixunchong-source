<?php

require_once __DIR__ . '/../../../Database.php';

final class DraftRepository
{
    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    public function findLatestActiveIdByOpenid(string $openid): ?int
    {
        if ($openid === '') {
            return null;
        }

        $draft = $this->db->getRow(
            "SELECT id FROM wx_drafts WHERE user_openid = ? AND status = 'active' ORDER BY updated_at DESC LIMIT 1",
            [$openid]
        );

        return $draft && !empty($draft['id']) ? (int) $draft['id'] : null;
    }
}
