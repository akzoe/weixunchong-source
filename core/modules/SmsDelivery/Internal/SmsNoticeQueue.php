<?php

declare(strict_types=1);

/** Transactional notices never accept a recipient or message from a request. */
final class SmsNoticeQueue
{
    private Database $db;
    /** @var callable|null */
    private $sender;

    public function __construct(Database $db, ?callable $sender = null)
    {
        $this->db = $db;
        $this->sender = $sender;
    }

    /** @return array<string,int> */
    public function process(int $batch): array
    {
        if ($this->db->inTransaction()) {
            throw new LogicException('SMS dispatch requires an independent committed reservation');
        }
        $stats = ['accepted' => 0, 'skipped' => 0, 'deferred' => 0, 'unknown' => 0, 'failed' => 0];
        $rows = $this->db->getAllStrict(
            "SELECT id, event_type, source_id, occurrence, UNIX_TIMESTAMP(created_at) AS created "
            . "FROM wx_sms_notices WHERE status = 'queued' AND available_at <= NOW() ORDER BY available_at, id LIMIT ?",
            [max(1, min(50, $batch))]
        );
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            // Commit before calling Tencent. A lost response or a crash must never cause an automatic resend.
            if ($this->db->update('wx_sms_notices', ['status' => 'unknown'],
                "id = ? AND status = 'queued' AND available_at <= NOW()", [$id]) !== 1) {
                continue;
            }
            try {
                $outcome = $this->dispatch($row);
                $patch = ['status' => $outcome];
                if ($outcome === 'deferred') {
                    $patch = ['status' => 'queued', 'available_at' => date('Y-m-d H:i:s', time() + 65)];
                }
                if ($outcome !== 'unknown' && $this->db->update('wx_sms_notices', $patch,
                    "id = ? AND status = 'unknown'", [$id]) !== 1) {
                    throw new RuntimeException('SMS reservation lost');
                }
                $stats[$outcome]++;
            } catch (Throwable $error) {
                Logger::channel('sms')->warning('SMS outcome unknown, notice=' . $id);
                $stats['unknown']++;
            }
        }
        return $stats;
    }

    /** @param array<string,mixed> $row */
    private function dispatch(array $row): string
    {
        $event = (string) $row['event_type'];
        if (time() - (int) $row['created'] > 3600) {
            return 'skipped';
        }
        $target = $this->target($event, (int) $row['source_id'], (string) $row['occurrence']);
        if ($target === null || !preg_match('/^1[3-9][0-9]{9}$/D', $target['phone'])) {
            return 'skipped';
        }
        $phone = $target['phone'];
        // Visitors cannot generate an unlimited series of alerts to a single owner.
        if ($event === SmsDelivery::CLUE && RateLimiter::isBlocked('sms_clue_' . md5($phone), 1, 1800)) {
            return 'skipped';
        }
        $result = $this->sender !== null
            ? call_user_func($this->sender, $phone, $target['template'])
            : SmsService::send($phone, $target['template'], [], ['skip_user_check' => true, 'service_notice' => true]);
        if (($result['reason'] ?? '') === 'rate_limited') {
            return 'deferred'; // local refusal before network I/O
        }
        if ($event === SmsDelivery::CLUE) {
            RateLimiter::check('sms_clue_' . md5($phone), 1, 1800);
        }
        if (!empty($result['success'])) {
            return 'accepted';
        }
        return in_array($result['reason'] ?? '', ['curl_or_http_error', 'invalid_response'], true)
            ? 'unknown' : 'failed';
    }

    /** @return array{phone:string,template:string}|null */
    private function target(string $event, int $source, string $occurrence): ?array
    {
        $params = [$source];
        $template = $event;
        $managed = "SELECT d.contact_phone AS phone FROM wx_pet_deliveries d "
            . "JOIN wx_payment_intents i ON i.id = d.payment_intent_id AND i.out_trade_no = d.out_trade_no "
            . "AND i.status = 'matched' AND i.phone = d.contact_phone AND i.payment_confirmed_at IS NOT NULL "
            . "AND i.provider_transaction_id <> '' AND (i.owner_openid IS NULL OR i.owner_openid = '' OR i.owner_openid = d.owner_openid) "
            . "LEFT JOIN wx_users u ON u.openid = d.owner_openid AND COALESCE(u.username, '') <> '已注销' ";
        $legacy = "SELECT v.user_phone AS phone FROM wx_refund_requests r "
            . "JOIN wx_voucher v ON v.id = r.voucher_id AND v.voucher_code = r.voucher_code "
            . "AND v.user_phone = r.user_phone AND v.user_openid = r.user_openid "
            . "JOIN wx_users u ON u.openid = v.user_openid AND COALESCE(u.username, '') <> '已注销' "
            . "WHERE r.id = ? AND v.user_openid <> '' AND r.refund_amount > 0 AND r.refund_amount <= v.price "
            . "AND NOT EXISTS (SELECT 1 FROM wx_pet_deliveries d WHERE d.out_trade_no = v.out_trade_no) ";
        switch ($event) {
            case SmsDelivery::SUBMITTED:
                $sql = $managed . "WHERE d.id = ? AND (d.owner_openid IS NULL OR u.openid IS NOT NULL) "
                    . "AND d.current_version = 1 AND d.status IN ('generating','generation_failed','ready_private','public','contact_hidden')";
                break;
            case SmsDelivery::CLUE:
                $sql = $managed . "JOIN wx_pet_delivery_clues c ON c.delivery_id = d.id AND c.public_id = d.public_id "
                    . "WHERE c.id = ? AND c.status = 'new' AND u.openid IS NOT NULL "
                    . "AND d.status IN ('public','contact_hidden') AND (d.expires_at IS NULL OR d.expires_at > NOW())";
                break;
            case SmsDelivery::CLOSED:
                $sql = $managed . "WHERE d.id = ? AND u.openid IS NOT NULL AND d.status = 'closed' "
                    . "AND d.public_id IS NULL AND d.closed_at = ?";
                $params[] = $occurrence;
                break;
            case SmsDelivery::RESOLVED:
                $sql = $managed . "JOIN wx_pet_delivery_aftersales a ON a.delivery_id = d.id AND a.version_number = d.current_version "
                    . "WHERE a.id = ? AND a.status = 'resolved' AND a.resolved_at IS NOT NULL AND a.user_message <> '' "
                    . "AND u.openid IS NOT NULL AND d.status NOT IN ('awaiting_payment','refunded')";
                break;
            case SmsDelivery::REFUNDED:
                $template = 'refund_succeeded';
                $sql = $managed . "JOIN wx_pet_delivery_refunds r ON r.delivery_id = d.id AND r.payment_intent_id = i.id "
                    . "AND r.out_trade_no = i.out_trade_no AND r.provider_transaction_id = i.provider_transaction_id "
                    . "WHERE r.id = ? AND r.status = 'completed' AND r.provider_succeeded_at IS NOT NULL AND r.refund_time IS NOT NULL "
                    . "AND r.refund_amount = i.amount AND i.amount > 0 AND d.status = 'refunded' "
                    . "AND d.refund_completed_at IS NOT NULL AND u.openid IS NOT NULL";
                break;
            case SmsDelivery::VOUCHER_RECEIVED:
                $template = 'refund_received';
                $sql = $legacy . "AND r.status = 'pending' AND v.status <> 'refunded'";
                break;
            case SmsDelivery::VOUCHER_REJECTED:
                $template = 'aftersales_result';
                $sql = $legacy . "AND r.status = 'rejected' AND v.status <> 'refunded'";
                break;
            case SmsDelivery::VOUCHER_REFUNDED:
                $template = 'refund_succeeded';
                $sql = $legacy . "AND r.status = 'completed' AND r.refund_time IS NOT NULL AND r.refund_no <> '' "
                    . "AND v.status IN ('refunded','used') AND v.refund_time IS NOT NULL";
                break;
            default:
                return null;
        }
        $row = $this->db->getRowStrict($sql, $params);
        return $row === null ? null : ['phone' => (string) $row['phone'], 'template' => $template];
    }
}
