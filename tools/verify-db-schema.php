#!/usr/bin/env php
<?php
/**
 * 数据库结构对齐验证工具
 *
 * 用途：验证当前运行数据库是否包含本项目代码会读写的 wx_* 表和字段。
 * 执行：php tools/verify-db-schema.php
 */

require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/EnvConfig.php';

$withCounts = in_array('--with-counts', $argv ?? [], true);

$expectedTables = [
    'wx_drafts',
    'wx_order_status',
    'wx_pending_vouchers',
    'wx_refund_channel_quarantines',
    'wx_refund_requests',
    'wx_schema_migrations',
    'wx_sms_verifications',
    'wx_sms_notices',
    'wx_submitted_info',
    'wx_users',
    'wx_voucher',
    'wx_payment_intents',
    'wx_pet_deliveries',
    'wx_pet_delivery_versions',
    'wx_pet_delivery_jobs',
    'wx_pet_delivery_binding_candidates',
    'wx_pet_delivery_claim_limits',
    'wx_pet_delivery_escalations',
    'wx_pet_delivery_artifact_purges',
    'wx_pet_delivery_public_expiry_reminders',
    'wx_pet_delivery_aftersales',
    'wx_pet_delivery_clues',
    'wx_pet_delivery_refunds',
    'wx_pet_delivery_version_actions',
];

// 停摆/历史子系统：DB 中可能存在但当前代码零引用、且不在 Database::ALLOWED_TABLES，
// 因此不纳入期望表、也不算 EXTRA TABLE。
//   · wx_redpacket_* / wx_user_points / wx_points_ledger / wx_redemption_order：
//     “转发领红包/积分”子系统（20260417 sprint1/sprint23 建表），从未接入路由与服务，
//     已确认不上线，由 20260629_drop_parked_redpacket_subsystem.sql 退役；
//     此处保留以容忍尚未执行该 drop 迁移的库（执行后为 no-op）。
//   · wx_pay_succeed：历史生产遗留表，本仓不读写。
$optionalLegacyTables = [
    'wx_points_ledger',
    'wx_redemption_order',
    'wx_redpacket_claim',
    'wx_redpacket_pool',
    'wx_redpacket_recharge',
    'wx_redpacket_withdraw',
    'wx_user_points',
    'wx_pay_succeed',
];

$writableTables = [
    'wx_users',
    'wx_voucher',
    'wx_submitted_info',
    'wx_drafts',
    'wx_payment_intents',
    'wx_pending_vouchers',
    'wx_refund_channel_quarantines',
    'wx_refund_requests',
    'wx_order_status',
    'wx_sms_verifications',
    'wx_sms_notices',
    'wx_pet_deliveries',
    'wx_pet_delivery_versions',
    'wx_pet_delivery_jobs',
    'wx_pet_delivery_binding_candidates',
    'wx_pet_delivery_claim_limits',
    'wx_pet_delivery_escalations',
    'wx_pet_delivery_artifact_purges',
    'wx_pet_delivery_public_expiry_reminders',
    'wx_pet_delivery_aftersales',
    'wx_pet_delivery_clues',
    'wx_pet_delivery_refunds',
    'wx_pet_delivery_version_actions',
];

$requiredIndexes = [
    'wx_order_status' => [
        ['label' => 'unique(order_number)', 'unique' => true, 'columns' => ['order_number']],
    ],
    'wx_submitted_info' => [
        ['label' => 'idx_pay_city_state_time', 'unique' => false, 'columns' => ['pay_city', 'trade_state', 'order_state', 'pay_time_stamp']],
    ],
    'wx_voucher' => [
        ['label' => 'unique(voucher_code)', 'unique' => true, 'columns' => ['voucher_code']],
        ['label' => 'unique(wx_transaction_id)', 'unique' => true, 'columns' => ['wx_transaction_id']],
        ['label' => 'unique(out_trade_no)', 'unique' => true, 'columns' => ['out_trade_no']],
        ['label' => 'idx_order_id', 'unique' => false, 'columns' => ['order_id']],
    ],
    'wx_pending_vouchers' => [
        ['label' => 'unique(transaction_id)', 'unique' => true, 'columns' => ['transaction_id']],
    ],
    'wx_refund_channel_quarantines' => [
        ['label' => 'primary(voucher_id)', 'unique' => true, 'columns' => ['voucher_id']],
        ['label' => 'idx_review_selection', 'unique' => false, 'columns' => ['review_status', 'last_selected_at', 'voucher_id']],
    ],
    'wx_refund_requests' => [
        ['label' => 'unique(refund_no)', 'unique' => true, 'columns' => ['refund_no']],
        ['label' => 'unique(active_refund_voucher_id)', 'unique' => true, 'columns' => ['active_refund_voucher_id']],
        ['label' => 'idx_user_phone_created', 'unique' => false, 'columns' => ['user_phone', 'created_at']],
    ],
    'wx_payment_intents' => [
        ['label' => 'unique(out_trade_no)', 'unique' => true, 'columns' => ['out_trade_no']],
        ['label' => 'idx_owner_openid', 'unique' => false, 'columns' => ['owner_openid']],
        ['label' => 'idx_draft_id', 'unique' => false, 'columns' => ['draft_id']],
    ],
    'wx_schema_migrations' => [
        ['label' => 'unique(filename)', 'unique' => true, 'columns' => ['filename']],
    ],
    'wx_pet_deliveries' => [
        ['label' => 'unique(payment_intent_id)', 'unique' => true, 'columns' => ['payment_intent_id']],
        ['label' => 'unique(out_trade_no)', 'unique' => true, 'columns' => ['out_trade_no']],
        ['label' => 'idx_owner_openid', 'unique' => false, 'columns' => ['owner_openid']],
        ['label' => 'idx_status_expires_at', 'unique' => false, 'columns' => ['status', 'expires_at']],
        ['label' => 'unique(public_id)', 'unique' => true, 'columns' => ['public_id']],
        ['label' => 'idx_public_lifecycle', 'unique' => false, 'columns' => ['status', 'expires_at']],
    ],
    'wx_pet_delivery_versions' => [
        ['label' => 'unique(delivery_id,version_number)', 'unique' => true, 'columns' => ['delivery_id', 'version_number']],
    ],
    'wx_pet_delivery_jobs' => [
        ['label' => 'unique(delivery_id,version_number,material)', 'unique' => true, 'columns' => ['delivery_id', 'version_number', 'material']],
        ['label' => 'unique(idempotency_key)', 'unique' => true, 'columns' => ['idempotency_key']],
        ['label' => 'idx_status_created', 'unique' => false, 'columns' => ['status', 'created_at']],
        ['label' => 'idx_status_next_attempt', 'unique' => false, 'columns' => ['status', 'next_attempt_at']],
        ['label' => 'idx_status_lease', 'unique' => false, 'columns' => ['status', 'lease_expires_at']],
    ],
    'wx_pet_delivery_binding_candidates' => [
        ['label' => 'unique(token_hash)', 'unique' => true, 'columns' => ['token_hash']],
        ['label' => 'idx_delivery_active', 'unique' => false, 'columns' => ['delivery_id', 'consumed_at', 'expires_at']],
        ['label' => 'idx_claim_request', 'unique' => false, 'columns' => ['delivery_id', 'purpose', 'sent_at']],
    ],
    'wx_pet_delivery_claim_limits' => [
        ['label' => 'unique(scope_hash,window_started_at)', 'unique' => true, 'columns' => ['scope_hash', 'window_started_at']],
    ],
    'wx_pet_delivery_escalations' => [
        ['label' => 'unique(delivery_id,version_number)', 'unique' => true, 'columns' => ['delivery_id', 'version_number']],
        ['label' => 'idx_status_requested', 'unique' => false, 'columns' => ['status', 'requested_at']],
    ],
    'wx_pet_delivery_aftersales' => [
        ['label' => 'unique(delivery_id,version_number)', 'unique' => true, 'columns' => ['delivery_id', 'version_number']],
        ['label' => 'idx_status_requested', 'unique' => false, 'columns' => ['status', 'requested_at']],
    ],
    'wx_sms_notices' => [
        ['label' => 'unique(event_type,source_id,occurrence)', 'unique' => true, 'columns' => ['event_type', 'source_id', 'occurrence']],
        ['label' => 'idx_sms_due', 'unique' => false, 'columns' => ['status', 'available_at', 'id']],
    ],
    'wx_pet_delivery_clues' => [
        ['label' => 'idx_delivery_status', 'unique' => false, 'columns' => ['delivery_id', 'status']],
        ['label' => 'idx_public_visitor_created', 'unique' => false, 'columns' => ['public_id', 'visitor_hash', 'created_at']],
    ],
    'wx_pet_delivery_version_actions' => [
        ['label' => 'idx_delivery_created', 'unique' => false, 'columns' => ['delivery_id', 'created_at']],
    ],
    'wx_pet_delivery_artifact_purges' => [
        ['label' => 'unique(artifact_ref_hash)', 'unique' => true, 'columns' => ['artifact_ref_hash']],
        ['label' => 'idx_status_next_attempt', 'unique' => false, 'columns' => ['status', 'next_attempt_at']],
        ['label' => 'idx_status_lease', 'unique' => false, 'columns' => ['status', 'lease_expires_at']],
    ],
    'wx_pet_delivery_public_expiry_reminders' => [
        ['label' => 'unique(delivery_id)', 'unique' => true, 'columns' => ['delivery_id']],
        ['label' => 'idx_status_next_attempt', 'unique' => false, 'columns' => ['status', 'next_attempt_at']],
        ['label' => 'idx_status_lease', 'unique' => false, 'columns' => ['status', 'lease_expires_at']],
    ],
    'wx_pet_delivery_refunds' => [
        ['label' => 'unique(aftersales_case_id)', 'unique' => true, 'columns' => ['aftersales_case_id']],
        ['label' => 'unique(payment_intent_id)', 'unique' => true, 'columns' => ['payment_intent_id']],
        ['label' => 'unique(out_trade_no)', 'unique' => true, 'columns' => ['out_trade_no']],
        ['label' => 'unique(refund_no)', 'unique' => true, 'columns' => ['refund_no']],
        ['label' => 'idx_status_next_retry', 'unique' => false, 'columns' => ['status', 'next_retry_at']],
        ['label' => 'idx_delivery_version', 'unique' => false, 'columns' => ['delivery_id', 'version_number']],
    ],
];

$requiredColumnContracts = [
    'wx_order_status' => [
        'order_number' => ['type' => 'varchar(32)', 'nullable' => 'NO'],
    ],
    'wx_pending_vouchers' => [
        'transaction_id' => ['type' => 'varchar(64)', 'nullable' => 'NO'],
        'out_trade_no' => ['type' => 'varchar(64)', 'nullable' => 'YES', 'default' => null],
        'amount' => ['type' => 'decimal(10,2)', 'nullable' => 'YES', 'default' => '0.00'],
        'retry_count' => ['type' => 'int unsigned', 'nullable' => 'YES', 'default' => '0'],
        'status' => ['type' => "enum('pending','processed','failed')", 'default' => 'pending'],
    ],
    'wx_payment_intents' => [
        'out_trade_no' => ['type' => 'varchar(64)', 'nullable' => 'NO'],
        'channel' => ['type' => 'varchar(32)', 'nullable' => 'NO'],
        'amount' => ['type' => 'decimal(10,2)', 'nullable' => 'NO'],
        'owner_openid' => ['type' => 'varchar(64)', 'nullable' => 'YES', 'default' => null],
        'draft_id' => ['type' => 'int unsigned', 'nullable' => 'YES', 'default' => null],
        'status' => ['type' => "enum('created','matched','mismatched')", 'nullable' => 'NO', 'default' => 'created'],
        'provider_transaction_id' => ['type' => 'varchar(128)', 'nullable' => 'YES', 'default' => null],
        'payment_confirmed_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
    ],
    'wx_refund_channel_quarantines' => [
        'voucher_id' => ['type' => 'int(11)', 'nullable' => 'NO'],
        'detected_channel' => ['type' => 'varchar(64)', 'nullable' => 'YES', 'default' => null],
        'reason' => ['type' => 'varchar(64)', 'nullable' => 'NO'],
        'first_seen_at' => ['type' => 'datetime', 'nullable' => 'NO'],
        'last_seen_at' => ['type' => 'datetime', 'nullable' => 'NO'],
        'last_selected_at' => ['type' => 'datetime', 'nullable' => 'NO'],
        'seen_count' => ['type' => 'int unsigned', 'nullable' => 'NO', 'default' => '1'],
        'review_status' => ['type' => 'varchar(32)', 'nullable' => 'NO', 'default' => 'pending'],
        'reviewed_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
        'reviewed_by' => ['type' => 'varchar(64)', 'nullable' => 'YES', 'default' => null],
        'review_note' => ['type' => 'varchar(500)', 'nullable' => 'YES', 'default' => null],
    ],
    'wx_refund_requests' => [
        'voucher_id' => ['type' => 'int(11)', 'nullable' => 'NO'],
        'refund_amount' => ['type' => 'decimal(10,2)', 'nullable' => 'NO'],
        'status' => ['type' => "enum('pending','approved','rejected','refunding','completed','failed')", 'nullable' => 'NO', 'default' => 'pending'],
        'refund_no' => ['type' => 'varchar(64)', 'nullable' => 'YES', 'default' => null],
        'retry_count' => ['type' => 'int unsigned', 'nullable' => 'NO', 'default' => '0'],
        'next_retry_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
        'last_error' => ['type' => 'varchar(500)', 'nullable' => 'YES', 'default' => null],
        'dispatch_token' => ['type' => 'varchar(64)', 'nullable' => 'YES', 'default' => null],
        'dispatch_started_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
    ],
    'wx_schema_migrations' => [
        'filename' => ['type' => 'varchar(191)', 'nullable' => 'NO'],
        'checksum' => ['type' => 'char(64)', 'nullable' => 'YES', 'default' => null],
    ],
    'wx_submitted_info' => [
        'order_number' => ['type' => 'varchar(32)', 'nullable' => 'NO'],
        'pay_plan' => ['type' => 'decimal(10,2)', 'nullable' => 'NO'],
        'trade_state' => ['type' => 'varchar(20)', 'default' => 'SUCCESS'],
        'order_state' => ['type' => 'varchar(20)'],
    ],
    'wx_users' => [
        'openid' => ['type' => 'varchar(64)', 'nullable' => 'NO'],
        'admin_role' => ['type' => 'varchar(20)', 'nullable' => 'YES', 'default' => null],
    ],
    'wx_voucher' => [
        'voucher_code' => ['type' => 'varchar(16)', 'nullable' => 'NO'],
        'user_openid' => ['type' => 'varchar(64)', 'nullable' => 'YES', 'default' => null],
        'plan_type' => ['type' => 'varchar(32)', 'nullable' => 'NO'],
        'price' => ['type' => 'decimal(10,2)', 'nullable' => 'NO'],
        'status' => ['type' => "enum('pending','used','refunding','refunded','expired')", 'default' => 'pending'],
        'auto_use' => ['type' => 'tinyint(1)', 'nullable' => 'NO', 'default' => '0'],
        'auto_use_species' => ['type' => 'varchar(10)', 'nullable' => 'YES', 'default' => null],
        'wx_transaction_id' => ['type' => 'varchar(64)', 'nullable' => 'YES', 'default' => null],
        'out_trade_no' => ['type' => 'varchar(64)', 'nullable' => 'YES', 'default' => null],
        'claim_token_hash' => ['type' => 'char(64)', 'nullable' => 'YES', 'default' => null],
        'payment_channel' => ['type' => 'varchar(16)', 'nullable' => 'YES', 'default' => null],
    ],
    'wx_pet_deliveries' => [
        'payment_intent_id' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'out_trade_no' => ['type' => 'varchar(64)', 'nullable' => 'NO'],
        'owner_openid' => ['type' => 'varchar(64)', 'nullable' => 'YES', 'default' => null],
        'contact_phone' => ['type' => 'varchar(20)', 'nullable' => 'NO'],
        'auto_public_authorized' => ['type' => 'tinyint(1)', 'nullable' => 'NO', 'default' => '0'],
        'status' => [
            'type' => "enum('awaiting_payment','generating','ready_private','generation_failed','public','contact_hidden','recovered','closed','expired','refunded')",
            'nullable' => 'NO',
            'default' => 'awaiting_payment',
        ],
        'public_id' => ['type' => 'char(32)', 'nullable' => 'YES', 'default' => null],
        'public_contact_enabled' => ['type' => 'tinyint(1)', 'nullable' => 'NO', 'default' => '0'],
        'current_version' => ['type' => 'int unsigned', 'nullable' => 'NO', 'default' => '1'],
        'public_version' => ['type' => 'int unsigned', 'nullable' => 'YES', 'default' => null],
        'private_access_revoked_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
        'refund_completed_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
    ],
    'wx_pet_delivery_versions' => [
        'delivery_id' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'version_number' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'snapshot_json' => ['type' => 'mediumtext', 'nullable' => 'NO'],
        'immediate_public_authorized' => ['type' => 'tinyint(1)', 'nullable' => 'NO', 'default' => '0'],
    ],
    'wx_pet_delivery_jobs' => [
        'delivery_id' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'version_number' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'material' => ['type' => "enum('page','phone','a4')", 'nullable' => 'NO'],
        'status' => ['type' => "enum('queued','running','succeeded','failed','cancelled')", 'nullable' => 'NO', 'default' => 'queued'],
        'idempotency_key' => ['type' => 'char(64)', 'nullable' => 'NO'],
        'attempt_count' => ['type' => 'int unsigned', 'nullable' => 'NO', 'default' => '0'],
        'lease_token_hash' => ['type' => 'char(64)', 'nullable' => 'YES', 'default' => null],
        'lease_expires_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
        'next_attempt_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
        'artifact_checksum' => ['type' => 'char(64)', 'nullable' => 'YES', 'default' => null],
        'artifact_bytes' => ['type' => 'bigint unsigned', 'nullable' => 'YES', 'default' => null],
        'artifact_content_type' => ['type' => 'varchar(100)', 'nullable' => 'YES', 'default' => null],
        'generated_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
        'generator_version' => ['type' => 'varchar(100)', 'nullable' => 'YES', 'default' => null],
        'cancelled_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
        'cancel_reason' => ['type' => 'varchar(64)', 'nullable' => 'YES', 'default' => null],
    ],
    'wx_pet_delivery_binding_candidates' => [
        'delivery_id' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'token_hash' => ['type' => 'char(64)', 'nullable' => 'NO'],
        'session_hash' => ['type' => 'char(64)', 'nullable' => 'NO'],
        'purpose' => ['type' => 'varchar(32)', 'nullable' => 'NO', 'default' => ''],
        'candidate_openid_hash' => ['type' => 'char(64)', 'nullable' => 'NO', 'default' => ''],
        'otp_hash' => ['type' => 'char(64)', 'nullable' => 'NO', 'default' => ''],
        'sent_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
        'expires_at' => ['type' => 'datetime', 'nullable' => 'NO'],
        'consumed_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
        'invalidated_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
        'attempt_count' => ['type' => 'int unsigned', 'nullable' => 'NO', 'default' => '0'],
        'request_ip_hash' => ['type' => 'char(64)', 'nullable' => 'NO', 'default' => ''],
        'consumed_openid' => ['type' => 'varchar(64)', 'nullable' => 'YES', 'default' => null],
    ],
    'wx_pet_delivery_claim_limits' => [
        'scope_hash' => ['type' => 'char(64)', 'nullable' => 'NO'],
        'window_started_at' => ['type' => 'datetime', 'nullable' => 'NO'],
        'request_count' => ['type' => 'int unsigned', 'nullable' => 'NO', 'default' => '0'],
    ],
    'wx_pet_delivery_escalations' => [
        'delivery_id' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'version_number' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'status' => ['type' => "enum('pending','processing','resolved')", 'nullable' => 'NO', 'default' => 'pending'],
    ],
    'wx_pet_delivery_aftersales' => [
        'delivery_id' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'version_number' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'status' => ['type' => "enum('pending','processing','resolved')", 'nullable' => 'NO', 'default' => 'pending'],
        'request_message' => ['type' => 'varchar(500)', 'nullable' => 'NO'],
        'user_message' => ['type' => 'varchar(500)', 'nullable' => 'YES', 'default' => null],
        'admin_note' => ['type' => 'varchar(500)', 'nullable' => 'YES', 'default' => null],
        'handled_by' => ['type' => 'varchar(64)', 'nullable' => 'YES', 'default' => null],
        'resolution_code' => ['type' => "enum('handled','unable_to_deliver')", 'nullable' => 'YES', 'default' => null],
        'decision_by' => ['type' => 'varchar(64)', 'nullable' => 'YES', 'default' => null],
        'decision_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
        'decision_note' => ['type' => 'varchar(500)', 'nullable' => 'YES', 'default' => null],
    ],
    'wx_sms_notices' => [
        'event_type' => ['type' => 'varchar(40)', 'nullable' => 'NO'],
        'source_id' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'occurrence' => ['type' => 'varchar(32)', 'nullable' => 'NO', 'default' => ''],
        'status' => ['type' => "enum('queued','unknown','accepted','skipped','failed')", 'nullable' => 'NO', 'default' => 'queued'],
    ],
    'wx_pet_delivery_clues' => [
        'delivery_id' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'public_id' => ['type' => 'char(32)', 'nullable' => 'NO'],
        'visitor_hash' => ['type' => 'char(64)', 'nullable' => 'NO'],
        'body' => ['type' => 'varchar(500)', 'nullable' => 'NO'],
        'contact_phone' => ['type' => 'varchar(11)', 'nullable' => 'YES', 'default' => null],
        'seen_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
        'status' => ['type' => "enum('new','archived','useful','reported')", 'nullable' => 'NO', 'default' => 'new'],
    ],
    'wx_pet_delivery_version_actions' => [
        'delivery_id' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'target_version' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'action' => ['type' => "enum('owner_update','admin_candidate','withdraw','publish')", 'nullable' => 'NO'],
        'actor_kind' => ['type' => "enum('owner','admin','system')", 'nullable' => 'NO'],
        'actor' => ['type' => 'varchar(64)', 'nullable' => 'NO'],
        'authorization_source' => ['type' => 'varchar(64)', 'nullable' => 'NO'],
        'reason' => ['type' => 'varchar(500)', 'nullable' => 'NO'],
    ],
    'wx_pet_delivery_refunds' => [
        'aftersales_case_id' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'delivery_id' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'version_number' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'payment_intent_id' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'out_trade_no' => ['type' => 'varchar(64)', 'nullable' => 'NO'],
        'payment_channel' => ['type' => 'varchar(16)', 'nullable' => 'NO'],
        'provider_transaction_id' => ['type' => 'varchar(128)', 'nullable' => 'NO'],
        'refund_amount' => ['type' => 'decimal(10,2)', 'nullable' => 'NO'],
        'refund_no' => ['type' => 'varchar(64)', 'nullable' => 'NO'],
        'status' => ['type' => "enum('approved','retry_pending','refunding','reconciliation_required','failed_review','completed')", 'nullable' => 'NO', 'default' => 'approved'],
        'provider_refund_id' => ['type' => 'varchar(128)', 'nullable' => 'YES', 'default' => null],
        'provider_succeeded_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
        'approved_by' => ['type' => 'varchar(64)', 'nullable' => 'NO'],
        'approved_at' => ['type' => 'datetime', 'nullable' => 'NO'],
        'retry_count' => ['type' => 'int unsigned', 'nullable' => 'NO', 'default' => '0'],
        'next_retry_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
        'last_error' => ['type' => 'varchar(500)', 'nullable' => 'YES', 'default' => null],
        'dispatch_token' => ['type' => 'varchar(64)', 'nullable' => 'YES', 'default' => null],
        'dispatch_started_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
        'refund_time' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
    ],
    'wx_pet_delivery_artifact_purges' => [
        'artifact_ref_hash' => ['type' => 'char(64)', 'nullable' => 'NO'],
        'status' => ['type' => "enum('queued','running','succeeded','failed')", 'nullable' => 'NO', 'default' => 'queued'],
        'attempt_count' => ['type' => 'int unsigned', 'nullable' => 'NO', 'default' => '0'],
        'lease_token_hash' => ['type' => 'char(64)', 'nullable' => 'YES', 'default' => null],
        'lease_expires_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
        'next_attempt_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
    ],
    'wx_pet_delivery_public_expiry_reminders' => [
        'delivery_id' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'status' => ['type' => "enum('queued','running','sent','failed')", 'nullable' => 'NO', 'default' => 'queued'],
        'attempt_count' => ['type' => 'int unsigned', 'nullable' => 'NO', 'default' => '0'],
        'lease_token_hash' => ['type' => 'char(64)', 'nullable' => 'YES', 'default' => null],
        'lease_expires_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
        'next_attempt_at' => ['type' => 'datetime', 'nullable' => 'YES', 'default' => null],
    ],
    'wx_pet_delivery_escalations' => [
        'delivery_id' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'version_number' => ['type' => 'int unsigned', 'nullable' => 'NO'],
        'status' => ['type' => "enum('pending','processing','resolved')", 'nullable' => 'NO', 'default' => 'pending'],
    ],
];

function normalizeContractValue($value): string
{
    if ($value === null) {
        return '__NULL__';
    }
    return strtolower(trim((string) $value, "'\" "));
}

function normalizeColumnTypeForContract($value): string
{
    $type = normalizeContractValue($value);
    $type = preg_replace('/\b(bigint|int)\(\d+\)/', '$1', $type);

    if (preg_match('/^enum\((.*)\)$/', (string) $type, $matches)) {
        $parts = str_getcsv($matches[1], ',', "'");
        $parts = array_map(static fn($part) => trim((string) $part), $parts);
        sort($parts, SORT_STRING);
        return 'enum(' . implode(',', $parts) . ')';
    }

    return (string) $type;
}

function columnContractDiff(array $actual, array $expected): array
{
    $diffs = [];
    if (isset($expected['type']) && normalizeColumnTypeForContract($actual['COLUMN_TYPE'] ?? '') !== normalizeColumnTypeForContract($expected['type'])) {
        $diffs[] = 'type expected=' . $expected['type'] . ' actual=' . (string) ($actual['COLUMN_TYPE'] ?? '');
    }
    if (isset($expected['nullable']) && strtoupper((string) ($actual['IS_NULLABLE'] ?? '')) !== strtoupper((string) $expected['nullable'])) {
        $diffs[] = 'nullable expected=' . $expected['nullable'] . ' actual=' . (string) ($actual['IS_NULLABLE'] ?? '');
    }
    if (array_key_exists('default', $expected)
        && normalizeContractValue($actual['COLUMN_DEFAULT'] ?? null) !== normalizeContractValue($expected['default'])) {
        $actualDefault = array_key_exists('COLUMN_DEFAULT', $actual) && $actual['COLUMN_DEFAULT'] !== null ? (string) $actual['COLUMN_DEFAULT'] : 'NULL';
        $expectedDefault = $expected['default'] === null ? 'NULL' : (string) $expected['default'];
        $diffs[] = 'default expected=' . $expectedDefault . ' actual=' . $actualDefault;
    }
    return $diffs;
}

function hasIndexWithColumns(array $indexesByTable, string $table, array $columns, ?bool $unique): bool
{
    foreach ($indexesByTable[$table] ?? [] as $index) {
        if (($index['columns'] ?? []) !== $columns) {
            continue;
        }
        if ($unique === null || (bool) ($index['unique'] ?? false) === $unique) {
            return true;
        }
    }
    return false;
}

$requiredColumns = [
    'wx_drafts' => [
        'id', 'user_openid', 'pet_type', 'template_id', 'data',
        'preview_image', 'status', 'created_at', 'updated_at',
    ],
    'wx_order_status' => [
        'id', 'order_number', 'last_update_time', 'v_page_state', 'v_top_state',
        'v_first_state', 'v_a4_poster_state', 'v_phone_poster_state', 'v_sms_state',
        'v_baidu_submit_state', 'v_baidu_seo_state', 'v_douyin_submit_state', 'v_douyin_seo_state',
        'v_ai_edit_state', 'v_PYQ_state', 'v_pdf_state',
    ],
    'wx_pending_vouchers' => [
        'id', 'transaction_id', 'out_trade_no', 'openid', 'amount', 'source', 'callback_data',
        'retry_count', 'last_error', 'status', 'next_retry_at', 'created_at', 'updated_at', 'processed_at',
    ],
    'wx_payment_intents' => [
        'id', 'out_trade_no', 'channel', 'amount', 'plan_type', 'phone', 'owner_openid', 'draft_id',
        'status', 'provider_transaction_id', 'payment_confirmed_at', 'created_at', 'updated_at',
    ],
    'wx_refund_channel_quarantines' => [
        'voucher_id', 'detected_channel', 'reason', 'first_seen_at', 'last_seen_at', 'last_selected_at',
        'seen_count', 'review_status', 'reviewed_at', 'reviewed_by', 'review_note',
    ],
    'wx_refund_requests' => [
        'id', 'voucher_id', 'voucher_code', 'user_openid', 'user_phone', 'refund_reason',
        'refund_amount', 'status', 'active_refund_voucher_id', 'admin_note', 'approved_by', 'approved_at', 'refund_no',
        'refund_time', 'retry_count', 'next_retry_at', 'last_error', 'dispatch_token', 'dispatch_started_at', 'created_at', 'updated_at',
    ],
    'wx_schema_migrations' => [
        'id', 'filename', 'checksum',
    ],
    'wx_sms_verifications' => [
        'id', 'phone', 'code_hash', 'purpose', 'attempts', 'expires_at', 'consumed_at',
        'created_at', 'request_ip', 'request_openid',
    ],
    'wx_submitted_info' => [
        'id', 'openid', 'submit_time', 'pay_name', 'pay_number',
        'pay_losttime', 'pay_lostarea', 'pay_province', 'pay_city', 'pay_district',
        'pay_species', 'pay_lostlocation', 'pay_petname', 'pay_furcolor', 'pay_pettype',
        'pay_petsex', 'pay_petsize', 'pay_photos', 'pay_content', 'pay_plan', 'vip_days',
        'order_number', 'pay_time', 'pay_time_stamp', 'search_submitted_at',
        'trade_code', 'trade_state', 'trade_msg',
        'order_state', 'order_msg', 'aftersales_state', 'aftersales_issue_type',
        'aftersales_contact_phone', 'aftersales_description', 'aftersales_apply_time',
        'aftersales_response', 'aftersales_response_time', 'aftersales_request',
        'aftersales_partial_amount', 'ai_polished_text',
        'ai_polished_at', 'ai_polish_status',
    ],
    'wx_users' => [
        'id', 'openid', 'username', 'avatar_url', 'admin_role', 'registration_time', 'last_visit_time',
    ],
    'wx_voucher' => [
        'id', 'voucher_code', 'user_openid', 'user_phone', 'plan_type', 'price', 'status',
        'auto_use', 'auto_use_species', 'purchase_time', 'expire_time', 'use_time', 'order_id',
        'draft_id', 'refund_time', 'wx_transaction_id', 'out_trade_no', 'claim_token_hash',
        'phone_bound_openid', 'phone_bound_at', 'wx_refund_id', 'source', 'payment_channel', 'ip',
    ],
    'wx_pet_deliveries' => [
        'id', 'payment_intent_id', 'out_trade_no', 'owner_openid', 'contact_phone', 'plan_type',
        'auto_public_authorized', 'status', 'current_version', 'public_version', 'public_id', 'public_contact_enabled', 'public_at',
        'contact_hidden_at', 'closed_at', 'recovered_at', 'private_access_revoked_at', 'refund_completed_at', 'expires_at', 'created_at', 'updated_at',
    ],
    'wx_pet_delivery_versions' => [
        'id', 'delivery_id', 'version_number', 'snapshot_json', 'immediate_public_authorized', 'created_at',
    ],
    'wx_pet_delivery_jobs' => [
        'id', 'delivery_id', 'version_number', 'material', 'status', 'idempotency_key',
        'attempt_count', 'started_at', 'lease_token_hash', 'lease_expires_at', 'next_attempt_at', 'completed_at', 'cancelled_at', 'cancel_reason',
        'artifact_ref', 'artifact_checksum', 'artifact_bytes', 'artifact_content_type', 'generated_at', 'generator_version',
        'receipt_json', 'safe_error', 'created_at', 'updated_at',
    ],
    'wx_pet_delivery_binding_candidates' => [
        'id', 'delivery_id', 'token_hash', 'session_hash', 'expires_at', 'consumed_at',
        'consumed_openid', 'created_at',
    ],
    'wx_pet_delivery_escalations' => [
        'id', 'delivery_id', 'version_number', 'status', 'requested_at', 'requested_by_openid',
        'admin_note', 'user_message', 'resolved_at',
    ],
    'wx_pet_delivery_aftersales' => [
        'id', 'delivery_id', 'version_number', 'status', 'resolution_code', 'request_message', 'user_message', 'admin_note',
        'decision_by', 'decision_at', 'decision_note', 'handled_by', 'requested_at', 'handled_at', 'resolved_at', 'created_at', 'updated_at',
    ],
    'wx_sms_notices' => [
        'id', 'event_type', 'source_id', 'occurrence', 'status', 'available_at', 'created_at', 'updated_at',
    ],
    'wx_pet_delivery_clues' => [
        'id', 'delivery_id', 'public_id', 'visitor_hash', 'body', 'contact_phone', 'seen_at', 'status', 'created_at', 'updated_at',
    ],
    'wx_pet_delivery_version_actions' => [
        'id', 'delivery_id', 'target_version', 'action', 'actor_kind', 'actor', 'authorization_source', 'reason', 'created_at',
    ],
    'wx_pet_delivery_refunds' => [
        'id', 'aftersales_case_id', 'delivery_id', 'version_number', 'payment_intent_id', 'out_trade_no', 'payment_channel',
        'provider_transaction_id', 'refund_amount', 'refund_no', 'status', 'provider_refund_id', 'provider_succeeded_at',
        'approved_by', 'approved_at', 'retry_count', 'next_retry_at', 'last_error', 'dispatch_token', 'dispatch_started_at',
        'refund_time', 'created_at', 'updated_at',
    ],
    'wx_pet_delivery_artifact_purges' => [
        'id', 'artifact_ref', 'artifact_ref_hash', 'status', 'attempt_count', 'lease_token_hash',
        'lease_expires_at', 'next_attempt_at', 'completed_at', 'safe_error', 'created_at', 'updated_at',
    ],
    'wx_pet_delivery_public_expiry_reminders' => [
        'id', 'delivery_id', 'status', 'attempt_count', 'lease_token_hash', 'lease_expires_at',
        'next_attempt_at', 'sent_at', 'safe_error', 'created_at', 'updated_at',
    ],
];

function printSection(string $title): void
{
    echo "\n{$title}\n";
    echo str_repeat('-', 80) . "\n";
}

echo "=================================================\n";
echo "数据库结构对齐验证工具\n";
echo "=================================================\n";

try {
    $db = Database::getInstance();
    $schemaRow = $db->getRow('SELECT DATABASE() AS db_name');
    $schemaName = (string) ($schemaRow['db_name'] ?? '');

    $tableRows = $db->getAll(
        "SELECT TABLE_NAME FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME LIKE 'wx\\_%'
         ORDER BY TABLE_NAME",
        [$schemaName]
    );
    $actualTables = array_map(static fn($row) => (string) $row['TABLE_NAME'], $tableRows);

    $columnRows = $db->getAll(
        "SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_KEY, EXTRA
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = ? AND TABLE_NAME LIKE 'wx\\_%'
         ORDER BY TABLE_NAME, ORDINAL_POSITION",
        [$schemaName]
    );
    $columnsByTable = [];
    foreach ($columnRows as $row) {
        $columnsByTable[(string) $row['TABLE_NAME']][(string) $row['COLUMN_NAME']] = $row;
    }

    $missingTables = array_values(array_diff($expectedTables, $actualTables));
    $extraTables = array_values(array_diff($actualTables, $expectedTables, $optionalLegacyTables));

    $missingColumns = [];
    $mismatchedColumns = [];
    foreach ($requiredColumns as $table => $columns) {
        foreach ($columns as $column) {
            if (!isset($columnsByTable[$table][$column])) {
                $missingColumns[] = [$table, $column];
            }
        }
    }

    foreach ($requiredColumnContracts as $table => $contracts) {
        foreach ($contracts as $column => $expected) {
            if (!isset($columnsByTable[$table][$column])) {
                continue;
            }
            $diffs = columnContractDiff($columnsByTable[$table][$column], $expected);
            if ($diffs) {
                $mismatchedColumns[] = [$table, $column, $diffs];
            }
        }
    }

    $missingWritableTables = array_values(array_diff($writableTables, $actualTables));

    $indexRows = $db->getAll(
        "SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = ? AND TABLE_NAME LIKE 'wx\\_%'
         GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE",
        [$schemaName]
    );
    $indexesByTable = [];
    foreach ($indexRows as $row) {
        $indexesByTable[(string) $row['TABLE_NAME']][(string) $row['INDEX_NAME']] = [
            'unique' => ((int) $row['NON_UNIQUE']) === 0,
            'columns' => explode(',', (string) $row['cols']),
        ];
    }

    $missingIndexes = [];
    $mismatchedIndexes = [];
    foreach ($requiredIndexes as $table => $indexes) {
        foreach ($indexes as $expected) {
            $found = false;
            foreach ($indexesByTable[$table] ?? [] as $actual) {
                $uniqueMatches = $expected['unique'] === null || $actual['unique'] === $expected['unique'];
                if ($uniqueMatches && $actual['columns'] === $expected['columns']) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $missingIndexes[] = [$table, $expected];
            }
        }
    }

    // 冗余非唯一索引：同列已有唯一索引时，单列非唯一索引纯属冗余（写放大）。
    // 覆盖 idx_wx_transaction_id（20260528_z 回收）与 idx_out_trade_no
    // （add_z_drop_redundant_wx_voucher_out_trade_no_index.sql 回收）。
    $redundantIndexCandidates = [
        ['index' => 'idx_wx_transaction_id', 'columns' => ['wx_transaction_id'], 'replacement' => 'unique(wx_transaction_id)'],
        ['index' => 'idx_out_trade_no', 'columns' => ['out_trade_no'], 'replacement' => 'unique(out_trade_no)'],
    ];
    $redundantIndexes = [];
    foreach ($redundantIndexCandidates as $candidate) {
        $candidateIndex = $indexesByTable['wx_voucher'][$candidate['index']] ?? null;
        if ($candidateIndex
            && ($candidateIndex['columns'] ?? []) === $candidate['columns']
            && (bool) ($candidateIndex['unique'] ?? false) === false
            && hasIndexWithColumns($indexesByTable, 'wx_voucher', $candidate['columns'], true)) {
            $redundantIndexes[] = ['wx_voucher', $candidate['index'], $candidate['replacement']];
        }
    }

    $allowedTables = (new ReflectionClass(Database::class))->getConstant('ALLOWED_TABLES') ?: [];
    sort($allowedTables);
    $expectedWritable = $writableTables;
    sort($expectedWritable);
    $writableMismatch = $allowedTables !== $expectedWritable;

    echo "数据库: {$schemaName}\n";
    echo "wx_* 表数量: " . count($actualTables) . "\n";
    echo "期望表数量: " . count($expectedTables) . "\n";

    printSection('表清单');
    foreach ($actualTables as $table) {
        if ($withCounts) {
            $countRow = $db->getRow('SELECT COUNT(*) AS n FROM `' . str_replace('`', '``', $table) . '`');
            printf("%-28s %8d rows\n", $table, (int) ($countRow['n'] ?? 0));
        } else {
            echo $table . "\n";
        }
    }

    if ($missingTables || $extraTables) {
        printSection('表差异');
        foreach ($missingTables as $table) {
            echo "MISSING TABLE\t{$table}\n";
        }
        foreach ($extraTables as $table) {
            echo "EXTRA TABLE\t{$table}\n";
        }
    }

    if ($missingColumns || $mismatchedColumns) {
        printSection('字段差异');
        foreach ($missingColumns as [$table, $column]) {
            echo "MISSING COLUMN\t{$table}.{$column}\n";
        }
        foreach ($mismatchedColumns as [$table, $column, $diffs]) {
            echo "MISMATCH COLUMN\t{$table}.{$column}\t" . implode('; ', $diffs) . "\n";
        }
    }

    if ($missingIndexes || $mismatchedIndexes) {
        printSection('索引差异');
        foreach ($missingIndexes as [$table, $expected]) {
            $kind = $expected['unique'] === true ? 'unique' : ($expected['unique'] === false ? 'non_unique' : 'any');
            echo "MISSING INDEX\t{$table}\t{$expected['label']}\texpected={$kind}:" . implode(',', $expected['columns']) . "\n";
        }
    }

    if ($redundantIndexes) {
        printSection('冗余索引');
        foreach ($redundantIndexes as [$table, $indexName, $replacement]) {
            echo "REDUNDANT INDEX\t{$table}\t{$indexName}\treplaced_by={$replacement}\n";
        }
    }

    if ($missingWritableTables || $writableMismatch) {
        printSection('写表白名单差异');
        foreach ($missingWritableTables as $table) {
            echo "WRITABLE TABLE MISSING IN DB\t{$table}\n";
        }
        if ($writableMismatch) {
            echo "Database::ALLOWED_TABLES 与工具期望不一致\n";
            echo "expected=" . implode(',', $expectedWritable) . "\n";
            echo "actual=" . implode(',', $allowedTables) . "\n";
        }
    }

    $hasError = $missingTables || $missingColumns || $mismatchedColumns || $missingIndexes || $mismatchedIndexes || $redundantIndexes || $missingWritableTables || $writableMismatch;
    if ($hasError) {
        echo "\n状态: 数据库与代码未完全对齐\n";
        exit(1);
    }

    echo "\n状态: 数据库与代码字段对齐\n";
    exit(0);
} catch (Throwable $e) {
    echo "错误: " . $e->getMessage() . "\n";
    echo "请检查数据库连接配置与 Docker MySQL 是否运行。\n";
    exit(2);
}
