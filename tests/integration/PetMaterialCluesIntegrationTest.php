<?php

declare(strict_types=1);

require_once __DIR__ . '/IntegrationTestCase.php';
require_once APP_ROOT . '/core/modules/PetMaterialClues/PetMaterialClues.php';

final class PetMaterialCluesIntegrationTest extends IntegrationTestCase
{
    private string $owner;
    private string $otherOwner;
    private int $intentId = 0;
    private int $deliveryId = 0;
    private int $clueId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = 'clue-owner-' . bin2hex(random_bytes(6));
        $this->otherOwner = $this->owner . '-other';
        foreach ([$this->owner, $this->otherOwner] as $openid) {
            $this->db->insert('wx_users', ['openid' => $openid, 'username' => '线索测试用户']);
        }
        $order = 'CLUE_' . bin2hex(random_bytes(12));
        $this->intentId = (int) $this->db->insert('wx_payment_intents', [
            'out_trade_no' => $order, 'channel' => 'wechat_pay', 'amount' => '138.00',
            'plan_type' => 'standard', 'phone' => '13800138000',
        ]);
        $this->deliveryId = (int) $this->db->insert('wx_pet_deliveries', [
            'payment_intent_id' => $this->intentId, 'out_trade_no' => $order,
            'owner_openid' => $this->owner, 'contact_phone' => '13800138000', 'plan_type' => 'standard',
        ]);
        $this->clueId = (int) $this->db->insert('wx_pet_delivery_clues', [
            'delivery_id' => $this->deliveryId, 'public_id' => bin2hex(random_bytes(16)),
            'visitor_hash' => hash('sha256', $order), 'body' => '在公园看到相似的猫。',
        ]);
    }

    protected function tearDown(): void
    {
        $this->rollbackTransaction();
        $this->db->delete('wx_pet_delivery_clues', 'id = ?', [$this->clueId]);
        $this->db->delete('wx_pet_deliveries', 'id = ?', [$this->deliveryId]);
        $this->db->delete('wx_payment_intents', 'id = ?', [$this->intentId]);
        $this->db->delete('wx_users', 'openid IN (?, ?)', [$this->owner, $this->otherOwner]);
        parent::tearDown();
    }

    public function testRepeatedOwnerActionsSucceedWithoutChangingTheClueAgain(): void
    {
        $service = new PetMaterialClues($this->db);
        foreach (['archive', 'useful', 'archive'] as $action) {
            $expected = $action === 'archive'
                ? ['kind' => 'accepted', 'message' => '已归档。']
                : ['kind' => 'accepted', 'message' => '已标记为有用。'];
            self::assertSame($expected, $service->actForOwner($this->deliveryId, 1, $this->owner, $this->clueId, $action));
            $before = $this->db->getRowStrict('SELECT * FROM wx_pet_delivery_clues WHERE id = ?', [$this->clueId]);
            self::assertSame($action === 'archive' ? 'archived' : 'useful', $before['status']);
            self::assertSame($expected, $service->actForOwner($this->deliveryId, 1, $this->owner, $this->clueId, $action));
            self::assertSame($before, $this->db->getRowStrict('SELECT * FROM wx_pet_delivery_clues WHERE id = ?', [$this->clueId]));
            self::assertFalse($this->db->inTransaction());
        }
    }

    public function testRepeatedActionStillChecksOwnerVersionClueAndActiveAccount(): void
    {
        $service = new PetMaterialClues($this->db);
        $this->db->update('wx_pet_delivery_clues', ['status' => 'archived'], 'id = ?', [$this->clueId]);
        foreach ([
            [$this->deliveryId, 1, $this->otherOwner, $this->clueId],
            [$this->deliveryId, 2, $this->owner, $this->clueId],
            [0, 1, $this->owner, $this->clueId],
            [$this->deliveryId, 1, $this->owner, $this->clueId + 1],
        ] as [$deliveryId, $version, $owner, $clueId]) {
            self::assertSame('unavailable', $service->actForOwner($deliveryId, $version, $owner, $clueId, 'archive')['kind']);
            self::assertSame('archived', $this->db->getRowStrict('SELECT status FROM wx_pet_delivery_clues WHERE id = ?', [$this->clueId])['status']);
            self::assertFalse($this->db->inTransaction());
        }
        self::assertSame('accepted', $service->actForOwner($this->deliveryId, 1, $this->owner, $this->clueId, 'report')['kind']);
        self::assertSame('unavailable', $service->actForOwner($this->deliveryId, 1, $this->owner, $this->clueId, 'archive')['kind']);
        self::assertSame('reported', $this->db->getRowStrict('SELECT status FROM wx_pet_delivery_clues WHERE id = ?', [$this->clueId])['status']);
        $this->db->update('wx_pet_delivery_clues', ['status' => 'archived'], 'id = ?', [$this->clueId]);
        $this->db->update('wx_users', ['username' => '已注销'], 'openid = ?', [$this->owner]);
        self::assertSame('unavailable', $service->actForOwner($this->deliveryId, 1, $this->owner, $this->clueId, 'archive')['kind']);
        self::assertFalse($this->db->inTransaction());
    }
}
