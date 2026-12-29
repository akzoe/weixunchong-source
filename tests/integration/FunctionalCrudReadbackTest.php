<?php

declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';

/** Actual MySQL create/update/read/delete with owner-scoped lookups. */
final class FunctionalCrudReadbackTest extends IntegrationTestCase
{
    public function testUserAndDraftPersistenceUpdatesAndDeletesRemainOwnerScoped(): void
    {
        $openid = 'oFunctional' . bin2hex(random_bytes(8));
        $outsider = 'oOther' . bin2hex(random_bytes(8));
        $initialName = '猫咪😺 & <strong>不执行</strong>';
        $updatedName = '已更正的主人昵称 🐾';

        $this->db->beginTransaction();
        try {
            $userId = (int) $this->db->insert('wx_users', [
                'openid' => $openid,
                'username' => $initialName,
            ]);
            self::assertGreaterThan(0, $userId);
            self::assertSame($initialName, $this->db->getRowStrict(
                'SELECT username FROM wx_users WHERE id = ? AND openid = ?',
                [$userId, $openid]
            )['username']);
            self::assertNull($this->db->getRowStrict(
                'SELECT username FROM wx_users WHERE id = ? AND openid = ?',
                [$userId, $outsider]
            ));

            $payload = ['pet_name' => '雪球🐈', 'description' => '朝阳公园 <script>alert(1)</script>'];
            $draftId = (int) $this->db->insert('wx_drafts', [
                'user_openid' => $openid,
                'pet_type' => 'cat',
                'template_id' => 'default',
                'data' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'status' => 'active',
            ]);
            self::assertGreaterThan(0, $draftId);
            self::assertNull($this->db->getRowStrict(
                'SELECT data FROM wx_drafts WHERE id = ? AND user_openid = ?',
                [$draftId, $outsider]
            ));
            $readback = $this->db->getRowStrict(
                'SELECT data FROM wx_drafts WHERE id = ? AND user_openid = ?',
                [$draftId, $openid]
            );
            self::assertSame($payload, json_decode((string) $readback['data'], true));

            self::assertSame(1, (int) $this->db->update(
                'wx_users', ['username' => $updatedName],
                'id = ? AND openid = ?', [$userId, $openid]
            ));
            self::assertSame($updatedName, $this->db->getRowStrict(
                'SELECT username FROM wx_users WHERE id = ? AND openid = ?',
                [$userId, $openid]
            )['username']);

            self::assertSame(0, (int) $this->db->delete(
                'wx_drafts', 'id = ? AND user_openid = ?', [$draftId, $outsider]
            ));
            self::assertNotNull($this->db->getRowStrict(
                'SELECT id FROM wx_drafts WHERE id = ? AND user_openid = ?',
                [$draftId, $openid]
            ));
            self::assertSame(1, (int) $this->db->delete(
                'wx_drafts', 'id = ? AND user_openid = ?', [$draftId, $openid]
            ));
            self::assertNull($this->db->getRowStrict(
                'SELECT id FROM wx_drafts WHERE id = ?', [$draftId]
            ));
            self::assertSame(1, (int) $this->db->delete(
                'wx_users', 'id = ? AND openid = ?', [$userId, $openid]
            ));
            self::assertNull($this->db->getRowStrict(
                'SELECT id FROM wx_users WHERE id = ?', [$userId]
            ));
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
        }
    }
}
