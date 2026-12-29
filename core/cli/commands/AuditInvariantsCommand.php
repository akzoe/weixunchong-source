<?php
/**
 * audit:invariants — 资金安全状态机不变量巡检（只读）。
 *
 * 扫描历史 wx_voucher / wx_refund_requests / wx_submitted_info 及现行支付、交付、公开、退款的非法状态组合。
 *
 * 退出码：0 = 全部不变量成立；1 = 有违规（输出计数 + 样本 id）。
 * 供 cron / 上线前人工调用；检查全部只读，不修数据。
 */

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class AuditInvariantsCommand extends WxcCommand
{
    protected static $defaultName = 'audit:invariants';
    protected static $defaultDescription = '资金安全状态机不变量巡检（只读，违规时非零退出码）';

    /** 退款回调与本地状态同事务落库，但回调重试/补偿有在途窗口；15 分钟内不告警防误报 */
    private const IN_FLIGHT_GRACE = '15 MINUTE';

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        require_once APP_ROOT . '/core/Database.php';
        require_once APP_ROOT . '/core/modules/VoucherRecords/VoucherStatus.php';
        require_once APP_ROOT . '/core/modules/OrderRecords/OrderState.php';
        require_once APP_ROOT . '/core/modules/RuntimeHealth/HealthCheck.php';

        try {
            $db = Database::getInstance();
            $violations = 0;

            $output->writeln(sprintf('%s [START] audit:invariants', $this->timestamp()));

            foreach ($this->checks() as $name => $sql) {
                $rows = $db->getAllStrict($sql);
                if (empty($rows)) {
                    continue;
                }
                $violations++;
                $ids = implode(',', array_map(fn($r) => $r['id'], array_slice($rows, 0, 5)));
                $output->writeln(sprintf(
                    '%s [VIOLATION] %s count=%d sample_ids=%s',
                    $this->timestamp(),
                    $name,
                    count($rows),
                    $ids
                ));
            }

            if ($violations === 0) {
                $output->writeln(sprintf('%s [OK] all invariants hold', $this->timestamp()));
                return Command::SUCCESS;
            }

            $output->writeln(sprintf('%s [FAIL] %d invariant(s) violated', $this->timestamp(), $violations));
            return Command::FAILURE;
        } catch (\Throwable $e) {
            Logger::channel('cli')->error('[AuditInvariantsCommand] 执行失败: ' . $e->getMessage(), [
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            $output->writeln(sprintf('%s [ERROR] %s', $this->timestamp(), $e->getMessage()));
            return Command::FAILURE;
        }
    }

    /**
     * 19 项只读不变量。每条 SQL 返回违规行（仅 id），空结果 = 不变量成立；读取失败必须报错。
     * ponytail: LIMIT 200 封顶——巡检要的是"有没有病"，不是全量病历；超 200 条说明已经着火了。
     *
     * @return array<string, string>
     */
    private function checks(): array
    {
        $voucherStatuses = "'" . implode("','", VoucherStatus::ALL) . "'";
        $orderStates = "'" . implode("','", OrderState::ALL) . "'";
        $refundStatuses = "'pending','approved','rejected','refunding','completed','failed'";
        $grace = self::IN_FLIGHT_GRACE;
        $stalledMatch = HealthCheck::STALLED_PAYMENT_MATCH;
        // 注销会有意清除版本、作业、售后和授权记录，但保留脱敏交付/资金账本。
        $erased = "(d.status = 'closed' AND d.owner_openid IS NULL AND d.contact_phone = '' AND d.public_id IS NULL)";
        $validReceipt = "j.status = 'succeeded' AND j.material IN ('page','phone','a4') "
            . "AND j.artifact_ref IS NOT NULL AND j.artifact_ref <> '' "
            . "AND j.artifact_checksum REGEXP '^[a-f0-9]{64}$' AND j.artifact_bytes > 0 "
            . "AND j.generated_at IS NOT NULL AND j.generator_version IS NOT NULL AND j.generator_version <> '' "
            . "AND j.receipt_json IS NOT NULL AND j.receipt_json <> ''";

        return [
            // 非严格 sql_mode 会把出枚举值默默存成空串（2026-05-03 schema drift 实锤过一次）
            'voucher_status_illegal' =>
                "SELECT id, status FROM wx_voucher
                 WHERE status NOT IN ($voucherStatuses) LIMIT 200",

            'voucher_used_missing_use_time' =>
                "SELECT id FROM wx_voucher
                 WHERE status = 'used' AND use_time IS NULL LIMIT 200",

            'voucher_refunded_missing_refund_time' =>
                "SELECT id FROM wx_voucher
                 WHERE status = 'refunded' AND refund_time IS NULL LIMIT 200",

            // 券进了退款域却没有任何退款申请轨迹（审批链/直退都会先落 wx_refund_requests）
            'voucher_refund_state_missing_request' =>
                "SELECT v.id FROM wx_voucher v
                 WHERE v.status IN ('refunding','refunded')
                   AND NOT EXISTS (SELECT 1 FROM wx_refund_requests r WHERE r.voucher_id = v.id)
                 LIMIT 200",

            // 钱已退但券还处于可核销状态 = 双花窗口（used 券退款后合法保持 used）
            'refund_completed_voucher_still_active' =>
                "SELECT r.id FROM wx_refund_requests r
                 JOIN wx_voucher v ON v.id = r.voucher_id
                 WHERE r.status = 'completed'
                   AND v.status NOT IN ('refunded','used')
                   AND r.updated_at < NOW() - INTERVAL $grace
                 LIMIT 200",

            'refund_amount_out_of_range' =>
                "SELECT r.id FROM wx_refund_requests r
                 JOIN wx_voucher v ON v.id = r.voucher_id
                 WHERE r.refund_amount <= 0 OR r.refund_amount > v.price
                 LIMIT 200",

            'refund_status_illegal' =>
                "SELECT id, status FROM wx_refund_requests
                 WHERE status NOT IN ($refundStatuses) LIMIT 200",

            'order_state_illegal' =>
                "SELECT id, order_state FROM wx_submitted_info
                 WHERE order_state NOT IN ($orderStates) LIMIT 200",

            // 券必须挂支付引用——VoucherService 是唯一 INSERT 路径且必写双键，
            // 无双引用的券 = 绕过支付产线的发放（漂移检测，原 verify-data-consistency INV1）
            'voucher_missing_payment_ref' =>
                "SELECT id FROM wx_voucher
                 WHERE (wx_transaction_id IS NULL OR wx_transaction_id = '')
                   AND (out_trade_no IS NULL OR out_trade_no = '')
                 LIMIT 200",

            // 退款单必须落在存在的券上（原 verify-data-consistency INV7）
            'refund_request_orphan_voucher' =>
                "SELECT r.id FROM wx_refund_requests r
                 LEFT JOIN wx_voucher v ON v.id = r.voucher_id
                 WHERE v.id IS NULL
                 LIMIT 200",

            'managed_delivery_intent_invalid' =>
                "SELECT d.id FROM wx_pet_deliveries d LEFT JOIN wx_payment_intents i ON i.id = d.payment_intent_id
                 WHERE i.id IS NULL OR i.out_trade_no <> d.out_trade_no OR i.plan_type <> d.plan_type OR i.amount <= 0
                 LIMIT 200",

            // 支付确认与 provider 证据是独立事实位，保留既有 15 分钟在途宽限。
            'managed_delivery_payment_unconfirmed' =>
                "SELECT d.id FROM wx_pet_deliveries d JOIN wx_payment_intents i ON i.id = d.payment_intent_id
                 WHERE $stalledMatch OR (d.status <> 'awaiting_payment' AND NOT $erased
                   AND (i.status <> 'matched' OR i.provider_transaction_id IS NULL OR i.provider_transaction_id = '' OR i.payment_confirmed_at IS NULL)
                   AND d.updated_at < NOW() - INTERVAL $grace) LIMIT 200",

            'managed_delivery_current_version_missing' =>
                "SELECT d.id FROM wx_pet_deliveries d
                 WHERE NOT $erased AND NOT EXISTS (SELECT 1 FROM wx_pet_delivery_versions v
                   WHERE v.delivery_id = d.id AND v.version_number = d.current_version) LIMIT 200",

            // 已公开行更新期间仍展示旧 public_version，不能要求后继版本已生成。
            'managed_ready_receipts_missing' =>
                "SELECT d.id FROM wx_pet_deliveries d
                 WHERE d.status IN ('ready_private','public','contact_hidden','recovered')
                   AND (NOT EXISTS (SELECT 1 FROM wx_pet_delivery_versions v WHERE v.delivery_id = d.id
                     AND v.version_number = IF(d.status = 'ready_private', d.current_version, d.public_version))
                   OR (SELECT COUNT(DISTINCT j.material) FROM wx_pet_delivery_jobs j WHERE j.delivery_id = d.id
                     AND j.version_number = IF(d.status = 'ready_private', d.current_version, d.public_version)
                     AND $validReceipt) <> 3) LIMIT 200",

            'managed_public_authorization_missing' =>
                "SELECT d.id FROM wx_pet_deliveries d
                 WHERE d.status IN ('public','contact_hidden','recovered')
                   AND (d.public_id IS NULL OR d.public_id NOT REGEXP '^[a-f0-9]{32}$'
                   OR NOT EXISTS (SELECT 1 FROM wx_pet_delivery_versions v WHERE v.delivery_id = d.id
                     AND v.version_number = d.public_version AND (v.immediate_public_authorized = 1
                     OR EXISTS (SELECT 1 FROM wx_pet_delivery_version_actions a WHERE a.delivery_id = d.id
                       AND a.target_version = d.public_version AND a.action = 'publish'
                       AND a.actor_kind = 'owner' AND a.authorization_source = 'owner_openid')))) LIMIT 200",

            'managed_refund_evidence_invalid' =>
                "SELECT r.id FROM wx_pet_delivery_refunds r
                 LEFT JOIN wx_pet_deliveries d ON d.id = r.delivery_id
                 LEFT JOIN wx_payment_intents i ON i.id = r.payment_intent_id
                 LEFT JOIN wx_pet_delivery_aftersales c ON c.id = r.aftersales_case_id
                 WHERE d.id IS NULL OR i.id IS NULL OR d.payment_intent_id <> r.payment_intent_id
                   OR d.out_trade_no <> r.out_trade_no OR i.out_trade_no <> r.out_trade_no
                   OR r.refund_amount <= 0 OR r.refund_amount <> i.amount
                   OR i.provider_transaction_id IS NULL OR i.provider_transaction_id = ''
                   OR r.provider_transaction_id <> i.provider_transaction_id OR i.payment_confirmed_at IS NULL
                   OR (NOT $erased AND (c.id IS NULL OR c.delivery_id <> r.delivery_id
                     OR c.version_number <> r.version_number OR c.status <> 'resolved'
                     OR c.resolution_code IS NULL OR c.resolution_code <> 'unable_to_deliver'
                     OR c.decision_by IS NULL OR c.decision_by = '' OR c.decision_at IS NULL)) LIMIT 200",

            'managed_refund_completed_access_active' =>
                "SELECT r.id FROM wx_pet_delivery_refunds r JOIN wx_pet_deliveries d ON d.id = r.delivery_id
                 WHERE r.status = 'completed' AND (r.provider_succeeded_at IS NULL
                   OR (d.status <> 'refunded' AND NOT $erased) OR d.public_id IS NOT NULL
                   OR d.public_contact_enabled <> 0 OR d.private_access_revoked_at IS NULL
                   OR d.refund_completed_at IS NULL) LIMIT 200",

            'managed_refunded_jobs_active' =>
                "SELECT j.id FROM wx_pet_delivery_jobs j JOIN wx_pet_deliveries d ON d.id = j.delivery_id
                 WHERE d.status = 'refunded' AND j.status IN ('queued','running') LIMIT 200",

            'managed_job_receipt_invalid' =>
                "SELECT j.id FROM wx_pet_delivery_jobs j WHERE j.status = 'succeeded'
                 AND NOT (COALESCE(($validReceipt), 0)) LIMIT 200",
        ];
    }
}
