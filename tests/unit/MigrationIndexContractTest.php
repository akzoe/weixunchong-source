<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class MigrationIndexContractTest extends TestCase
{
    public function testPetMaterialClaimMigrationOnlyExpandsManagedClaimStorage(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/database/MigrationRunner.php';
        $migration = (string) file_get_contents(
            $root . '/database/migrations/20260815_wx_pet_delivery_claim.sql'
        );
        $runner = new MigrationRunner($root . '/database/migrations');
        $load = (new ReflectionClass($runner))->getMethod('loadMigration');
        $load->setAccessible(true);
        $parsed = $load->invoke($runner, $root . '/database/migrations/20260815_wx_pet_delivery_claim.sql');

        self::assertCount(5, $parsed['statements']);
        foreach ([
            'purpose', 'candidate_openid_hash', 'otp_hash', 'sent_at',
            'invalidated_at', 'attempt_count', 'request_ip_hash', 'idx_claim_request',
            'wx_pet_delivery_claim_limits', 'uk_scope_window',
        ] as $needle) {
            self::assertStringContainsString($needle, $migration);
        }
        foreach (['wx_voucher', 'wx_submitted_info', 'wx_payment_intents', 'UPDATE wx_pet_deliveries'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $migration);
        }
    }

    public function testPetMaterialWorkerReceiptMigrationAddsOnlyLeaseAndArtifactFacts(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/database/MigrationRunner.php';
        $migration = (string) file_get_contents(
            $root . '/database/migrations/20260816_wx_pet_delivery_worker_receipts.sql'
        );
        $runner = new MigrationRunner($root . '/database/migrations');
        $load = (new ReflectionClass($runner))->getMethod('loadMigration');
        $load->setAccessible(true);
        $parsed = $load->invoke($runner, $root . '/database/migrations/20260816_wx_pet_delivery_worker_receipts.sql');

        self::assertCount(4, $parsed['statements']);
        foreach ([
            'lease_token_hash', 'lease_expires_at', 'next_attempt_at',
            'artifact_checksum', 'artifact_bytes', 'artifact_content_type',
            'generated_at', 'generator_version', 'idx_status_next_attempt', 'idx_status_lease',
        ] as $needle) {
            self::assertStringContainsString($needle, $migration);
        }
        foreach (['wx_voucher', 'wx_submitted_info', 'wx_payment_intents', 'UPDATE wx_pet_deliveries'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $migration);
        }
    }

    public function testPetMaterialPublicLifecycleMigrationAddsOnlyManagedPublicFacts(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/database/MigrationRunner.php';
        $path = $root . '/database/migrations/20260817_wx_pet_delivery_public_lifecycle.sql';
        $migration = (string) file_get_contents($path);
        $runner = new MigrationRunner($root . '/database/migrations');
        $load = (new ReflectionClass($runner))->getMethod('loadMigration');
        $load->setAccessible(true);
        $parsed = $load->invoke($runner, $path);

        self::assertCount(4, $parsed['statements']);
        foreach (['public_id', 'public_contact_enabled', 'closed_at', 'recovered_at', 'uk_public_id', 'idx_public_lifecycle'] as $needle) {
            self::assertStringContainsString($needle, $migration);
        }
        foreach (['wx_voucher', 'wx_submitted_info', 'wx_payment_intents', 'UPDATE wx_pet_deliveries'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $migration);
        }
    }

    public function testPetMaterialArtifactPurgeMigrationKeepsDeletionQueueManagedAndDurable(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/database/MigrationRunner.php';
        $path = $root . '/database/migrations/20260818_wx_pet_delivery_artifact_purges.sql';
        $migration = (string) file_get_contents($path);
        $runner = new MigrationRunner($root . '/database/migrations');
        $load = (new ReflectionClass($runner))->getMethod('loadMigration');
        $load->setAccessible(true);
        $parsed = $load->invoke($runner, $path);

        self::assertCount(1, $parsed['statements']);
        foreach (['wx_pet_delivery_artifact_purges', 'artifact_ref_hash', 'lease_token_hash', 'idx_status_next_attempt'] as $needle) {
            self::assertStringContainsString($needle, $migration);
        }
        foreach (['wx_voucher', 'wx_submitted_info', 'wx_payment_intents'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $migration);
        }
    }

    public function testPetMaterialPublicExpiryReminderMigrationKeepsReminderStateManaged(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/database/MigrationRunner.php';
        $path = $root . '/database/migrations/20260819_wx_pet_delivery_public_expiry_reminders.sql';
        $migration = (string) file_get_contents($path);
        $runner = new MigrationRunner($root . '/database/migrations');
        $load = (new ReflectionClass($runner))->getMethod('loadMigration');
        $load->setAccessible(true);
        $parsed = $load->invoke($runner, $path);

        self::assertCount(1, $parsed['statements']);
        foreach (['wx_pet_delivery_public_expiry_reminders', 'delivery_id', 'lease_token_hash', 'idx_status_next_attempt'] as $needle) {
            self::assertStringContainsString($needle, $migration);
        }
        foreach (['wx_voucher', 'wx_submitted_info', 'wx_payment_intents'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $migration);
        }
    }

    public function testMigrationRunnerOrdersDatePatchesBeforeRemainingAddMigrations(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/database/MigrationRunner.php';
        $runner = new MigrationRunner($root . '/database/migrations');
        $method = (new ReflectionClass($runner))->getMethod('migrationFilePaths');
        $method->setAccessible(true);

        $ordered = array_map('basename', $method->invoke($runner));

        $outTradeNo = array_search('20260419_add_out_trade_no.sql', $ordered, true);
        $voucherIndexes = array_search('add_voucher_indexes.sql', $ordered, true);
        $pendingRetry = array_search('add_pending_vouchers_next_retry_at.sql', $ordered, true);
        $firstDated = array_search('20260226_race_condition_indexes.sql', $ordered, true);
        $contractRepair = array_search('20260528_schema_verifier_contract_repair.sql', $ordered, true);
        $dropRedundantTransactionIndex = array_search('20260528_z_drop_redundant_wx_voucher_transaction_nonunique_index.sql', $ordered, true);

        self::assertIsInt($outTradeNo, 'dated migration must be present');
        self::assertIsInt($voucherIndexes, 'add_voucher_indexes migration must be present');
        self::assertIsInt($pendingRetry, 'early legacy add migration must be present');
        self::assertIsInt($firstDated, 'dated migrations must be present');
        self::assertIsInt($contractRepair, 'schema verifier repair migration must be present');
        self::assertIsInt($dropRedundantTransactionIndex, 'redundant transaction index cleanup migration must be present');
        self::assertLessThan($outTradeNo, $pendingRetry, 'selected legacy add migrations must remain before dated migrations');
        self::assertLessThan($voucherIndexes, $outTradeNo, 'dated column patches must run before remaining add_* index migrations');
        self::assertGreaterThan($contractRepair, $dropRedundantTransactionIndex, 'redundant transaction index cleanup must run after unique-index repair migrations');
    }

    public function testCliAdaptersDelegateMigrationOrchestrationToDeepModule(): void
    {
        $root = dirname(__DIR__, 2);
        $full = (string) file_get_contents($root . '/database/run_migration.php');
        $single = (string) file_get_contents($root . '/database/run_single_migration.php');
        $runner = (string) file_get_contents($root . '/database/MigrationRunner.php');

        self::assertStringContainsString('(new MigrationRunner())->applyAll()', $full);
        self::assertStringContainsString('(new MigrationRunner())->applyOne($filename)', $single);
        foreach ([$full, $single] as $adapter) {
            self::assertStringNotContainsString('MigrationConnection', $adapter);
            self::assertStringNotContainsString('wx_schema_migrations', $adapter);
            self::assertStringNotContainsString('file_get_contents', $adapter);
            self::assertStringNotContainsString('hash(', $adapter);
            self::assertStringNotContainsString('->query(', $adapter);
        }
        self::assertStringContainsString('array_key_exists($filename, $applied)', $runner);
        self::assertStringContainsString('$recordedChecksum === null || $recordedChecksum ===', $runner);
        self::assertStringContainsString('hash_equals($recordedChecksum, $migration[\'checksum\'])', $runner);
    }

    public function testVoucherTransactionIndexMigrationExists(): void
    {
        $root = dirname(__DIR__, 2);
        $migration = (string) file_get_contents($root . '/database/migrations/20260524_wx_voucher_transaction_index.sql');
        $health = (string) file_get_contents($root . '/core/modules/AdminHealth/AdminHealthInterface.php');

        self::assertStringContainsString('idx_wx_transaction_id', $health);
        self::assertStringContainsString('idx_wx_transaction_id', $migration);
        self::assertStringContainsString('wx_transaction_id', $migration);
        self::assertStringContainsString('INFORMATION_SCHEMA.STATISTICS', $migration);
        self::assertStringContainsString('ALTER TABLE `wx_voucher` ADD INDEX `idx_wx_transaction_id` (`wx_transaction_id`)', $migration);
    }

    public function testVoucherTransactionUniqueIndexMigrationExists(): void
    {
        $root = dirname(__DIR__, 2);
        $migration = (string) file_get_contents($root . '/database/migrations/20260527_wx_voucher_transaction_unique_index.sql');
        $sql = $this->stripSqlComments($migration);

        self::assertStringContainsString('wx_voucher', $sql);
        self::assertStringContainsString('wx_transaction_id', $sql);
        self::assertStringContainsString('INFORMATION_SCHEMA.STATISTICS', $sql);
        self::assertStringContainsString('NON_UNIQUE = 0', $sql);
        self::assertStringContainsString('SIGNAL SQLSTATE', $sql);
        self::assertMatchesRegularExpression(
            '/ALTER\s+TABLE\s+`wx_voucher`\s+ADD\s+UNIQUE\s+INDEX\s+`uk_wx_transaction_id`\s*\(\s*`wx_transaction_id`\s*\)/i',
            $sql
        );
    }

    public function testSchemaVerifierRequiresUniqueVoucherTransactionId(): void
    {
        $root = dirname(__DIR__, 2);
        $verifier = (string) file_get_contents($root . '/tools/verify-db-schema.php');

        self::assertStringContainsString("'label' => 'unique(wx_transaction_id)', 'unique' => true", $verifier);
        self::assertStringContainsString("'label' => 'unique(out_trade_no)', 'unique' => true", $verifier);
        self::assertStringContainsString("'label' => 'unique(filename)', 'unique' => true", $verifier);
        self::assertStringContainsString("'wx_schema_migrations' => [\n        'id', 'filename', 'checksum'", $verifier);
        self::assertStringContainsString('$requiredColumnContracts', $verifier);
        self::assertStringContainsString('MISMATCH COLUMN', $verifier);
        self::assertStringContainsString("\$withCounts = in_array('--with-counts'", $verifier);
        self::assertStringContainsString('$optionalLegacyTables', $verifier);
        self::assertStringContainsString('if ($withCounts)', $verifier);
        self::assertStringNotContainsString("'wx_pay_succeed',\n    'wx_pending_vouchers'", $verifier);
        self::assertStringNotContainsString("foreach (\$actualTables as \$table) {\n        \$countRow", $verifier);
    }

    public function testSchemaVerifierMatchesDraftCreationColumns(): void
    {
        $root = dirname(__DIR__, 2);
        $verifier = (string) file_get_contents($root . '/tools/verify-db-schema.php');
        $draftMigration = (string) file_get_contents($root . '/database/migrations/create_wx_drafts_table.sql');

        self::assertStringContainsString('`preview_image`', $draftMigration);
        self::assertStringNotContainsString("'current_step'", $verifier);
    }

    public function testOneOffDbFixerIsRetiredInFavorOfMigrationAndVerifier(): void
    {
        $root = dirname(__DIR__, 2);

        self::assertFileDoesNotExist($root . '/tools/fix-db-schema.sh');
        self::assertFileExists($root . '/tools/verify-db-schema.php');
        self::assertFileExists($root . '/database/run_single_migration.php');
        self::assertFileExists($root . '/database/migrations/alter_wx_submitted_info_add_missing_columns.sql');
    }

    public function testMigrationTrackerChecksumIsNullableInFreshDdl(): void
    {
        $root = dirname(__DIR__, 2);
        $store = (string) file_get_contents($root . '/database/MysqliMigrationStore.php');
        $migration = (string) file_get_contents($root . '/database/migrations/20260527_wx_schema_migrations_checksum_nullable.sql');

        self::assertStringContainsString('`checksum` CHAR(64) NULL', $store);
        self::assertStringNotContainsString('`checksum` CHAR(64) NOT NULL', $store);
        self::assertStringContainsString('ALTER TABLE `wx_schema_migrations`', $migration);
        self::assertStringContainsString('MODIFY `checksum` CHAR(64) NULL', $migration);
    }

    public function testRefundRetryGuardMigrationAddsMissingColumnsIndividually(): void
    {
        $root = dirname(__DIR__, 2);
        $sql = (string) file_get_contents($root . '/database/migrations/20260527_wx_refund_requests_retry_fields_guard.sql');

        foreach (['retry_count', 'next_retry_at', 'last_error'] as $column) {
            self::assertStringContainsString("COLUMN_NAME = '{$column}'", $sql);
            self::assertStringContainsString("ADD COLUMN `{$column}`", $sql);
        }

        self::assertStringContainsString('INFORMATION_SCHEMA.STATISTICS', $sql);
        self::assertStringContainsString("INDEX_NAME = 'idx_retry_scan'", $sql);
        self::assertStringContainsString('CREATE INDEX `idx_retry_scan`', $sql);
    }

    public function testVoucherOutTradeNoUniqueIndexMigrationExists(): void
    {
        $root = dirname(__DIR__, 2);
        $sql = $this->stripSqlComments((string) file_get_contents($root . '/database/migrations/20260528_wx_voucher_out_trade_no_unique_index.sql'));

        self::assertStringContainsString('out_trade_no', $sql);
        self::assertStringContainsString('UPDATE `wx_voucher` SET `out_trade_no` = NULL', $sql);
        self::assertStringContainsString('SIGNAL SQLSTATE', $sql);
        self::assertMatchesRegularExpression(
            '/ALTER\s+TABLE\s+`wx_voucher`\s+ADD\s+UNIQUE\s+INDEX\s+`uk_out_trade_no`\s*\(\s*`out_trade_no`\s*\)/i',
            $sql
        );
    }

    public function testRedundantVoucherTransactionNonUniqueIndexCleanupPreservesUniqueIndex(): void
    {
        $root = dirname(__DIR__, 2);
        $sql = $this->stripSqlComments((string) file_get_contents($root . '/database/migrations/20260528_z_drop_redundant_wx_voucher_transaction_nonunique_index.sql'));
        $verifier = (string) file_get_contents($root . '/tools/verify-db-schema.php');

        self::assertStringContainsString('idx_wx_transaction_id', $sql);
        self::assertStringContainsString('wx_transaction_id', $sql);
        self::assertStringContainsString('NON_UNIQUE = 1', $sql);
        self::assertStringContainsString('NON_UNIQUE = 0', $sql);
        self::assertMatchesRegularExpression(
            '/ALTER\s+TABLE\s+`wx_voucher`\s+DROP\s+INDEX\s+`idx_wx_transaction_id`/i',
            $sql
        );
        self::assertStringContainsString('REDUNDANT INDEX', $verifier);
        self::assertStringContainsString("'idx_wx_transaction_id'", $verifier);
        self::assertStringContainsString('hasIndexWithColumns', $verifier);
    }

    public function testSubmittedInfoCityIndexMigrationExists(): void
    {
        $root = dirname(__DIR__, 2);
        $sql = $this->stripSqlComments((string) file_get_contents($root . '/database/migrations/20260529_wx_submitted_info_city_columns.sql'));
        $composite = $this->stripSqlComments((string) file_get_contents($root . '/database/migrations/20260529_wx_submitted_info_city_composite_index.sql'));

        self::assertStringContainsString('wx_submitted_info', $sql);
        self::assertStringContainsString('pay_province', $sql);
        self::assertStringContainsString('pay_city', $sql);
        self::assertStringContainsString('idx_pay_city', $sql);
        self::assertStringContainsString('INFORMATION_SCHEMA.COLUMNS', $sql);
        self::assertStringContainsString('INFORMATION_SCHEMA.STATISTICS', $sql);
        self::assertMatchesRegularExpression('/ADD\s+COLUMN\s+`pay_city`/i', $sql);
        self::assertMatchesRegularExpression('/ADD\s+INDEX\s+`idx_pay_city`\s*\(\s*`pay_city`\s*\)/i', $sql);
        self::assertStringContainsString('idx_pay_city_state_time', $composite);
        self::assertStringContainsString('`pay_city`, `trade_state`, `order_state`, `pay_time_stamp`', $composite);
    }

    public function testPaymentIntentMigrationAndVerifierExist(): void
    {
        $root = dirname(__DIR__, 2);
        $sql = $this->stripSqlComments((string) file_get_contents($root . '/database/migrations/20260529_wx_payment_intents.sql'));
        $verifier = (string) file_get_contents($root . '/tools/verify-db-schema.php');

        self::assertStringContainsString('wx_payment_intents', $sql);
        self::assertStringContainsString('out_trade_no', $sql);
        self::assertStringContainsString('UNIQUE KEY `uk_out_trade_no`', $sql);
        self::assertStringContainsString("'wx_payment_intents' => [", $verifier);
        self::assertStringContainsString("'label' => 'unique(out_trade_no)'", $verifier);
    }

    public function testPaymentIntentOwnerMigrationIsNullableIndexedAndNeverBackfillsByPhone(): void
    {
        $root = dirname(__DIR__, 2);
        $migrationPath = $root . '/database/migrations/20260721_wx_payment_intent_owner.sql';
        self::assertFileExists($migrationPath);

        $sql = $this->stripSqlComments((string) file_get_contents($migrationPath));
        $verifier = (string) file_get_contents($root . '/tools/verify-db-schema.php');

        foreach (['owner_openid', 'draft_id', 'idx_owner_openid', 'idx_draft_id'] as $required) {
            self::assertStringContainsString($required, $sql);
        }
        self::assertDoesNotMatchRegularExpression('/\bUPDATE\s+`?wx_payment_intents`?/i', $sql);
        self::assertStringContainsString("'owner_openid' => ['type' => 'varchar(64)', 'nullable' => 'YES', 'default' => null]", $verifier);
        self::assertStringContainsString("'draft_id' => ['type' => 'int unsigned', 'nullable' => 'YES', 'default' => null]", $verifier);
    }


    public function testRefundRequestFinalDefenseIndexesMigrationAndVerifierExist(): void
    {
        $root = dirname(__DIR__, 2);
        $sql = $this->stripSqlComments((string) file_get_contents($root . '/database/migrations/20260606_refund_request_final_defense_indexes.sql'));
        $verifier = (string) file_get_contents($root . '/tools/verify-db-schema.php');
        $freshDdl = $this->stripSqlComments((string) file_get_contents($root . '/database/migrations/create_refund_requests_table.sql'));

        foreach (['uk_refund_no', 'active_refund_voucher_id', 'uk_active_refund_voucher', 'idx_user_phone_created'] as $needle) {
            self::assertStringContainsString($needle, $sql);
            self::assertStringContainsString($needle, $freshDdl);
        }
        self::assertStringContainsString('SIGNAL SQLSTATE', $sql);
        self::assertStringContainsString("'label' => 'unique(refund_no)'", $verifier);
        self::assertStringContainsString("'label' => 'unique(active_refund_voucher_id)'", $verifier);
        self::assertStringContainsString("'label' => 'idx_user_phone_created'", $verifier);
    }

    public function testHistoricalCleanupPreservesRefundGuardRows(): void
    {
        $root = dirname(__DIR__, 2);
        $cleaner = (string) file_get_contents($root . '/core/modules/HistoricalMaintenance/HistoricalDataCleaner.php');
        $database = (string) file_get_contents($root . '/core/Database.php');

        self::assertStringContainsString('deleteTerminalPendingVouchersBefore($cutoff)', $cleaner);
        self::assertStringContainsString('deleteRejectedRefundRequestsWithoutRefundNoBefore($cutoff)', $cleaner);
        self::assertStringNotContainsString("status IN ('processed','failed')", $database);
        self::assertStringContainsString("status = 'processed' AND created_at < ? AND processed_at < ?", $database);
        self::assertStringContainsString('v.wx_transaction_id = wx_pending_vouchers.transaction_id', $database);
        self::assertStringContainsString('v.out_trade_no = wx_pending_vouchers.out_trade_no', $database);
        self::assertStringContainsString('v.price = wx_pending_vouchers.amount', $database);
        self::assertStringContainsString("status = 'rejected'", $database);
        self::assertStringContainsString("(refund_no IS NULL OR refund_no = '')", $database);
        self::assertStringNotContainsString("status IN ('completed','failed','rejected')", $database);
    }

    public function testSchemaVerifierTreatsRetiredRedpacketTablesAsOptionalLegacy(): void
    {
        $root = dirname(__DIR__, 2);
        $verifier = (string) file_get_contents($root . '/tools/verify-db-schema.php');
        $expectedStart = strpos($verifier, '$expectedTables = [');
        $expectedEnd = strpos($verifier, '];', (int) $expectedStart);
        $legacyStart = strpos($verifier, '$optionalLegacyTables = [');
        $legacyEnd = strpos($verifier, '];', (int) $legacyStart);

        self::assertIsInt($expectedStart);
        self::assertIsInt($expectedEnd);
        self::assertIsInt($legacyStart);
        self::assertIsInt($legacyEnd);

        $expectedBlock = substr($verifier, $expectedStart, $expectedEnd - $expectedStart);
        $legacyBlock = substr($verifier, $legacyStart, $legacyEnd - $legacyStart);

        foreach (['wx_points_ledger', 'wx_redpacket_pool', 'wx_user_points'] as $table) {
            self::assertStringNotContainsString("'{$table}'", $expectedBlock);
            self::assertStringContainsString("'{$table}'", $legacyBlock);
        }
    }

    public function testVoucherOrderIdIndexMigrationAndVerifierExist(): void
    {
        $root = dirname(__DIR__, 2);
        $sql = $this->stripSqlComments((string) file_get_contents($root . '/database/migrations/20260606_refund_request_final_defense_indexes.sql'));
        $verifier = (string) file_get_contents($root . '/tools/verify-db-schema.php');

        self::assertStringContainsString('idx_order_id', $sql);
        self::assertStringContainsString('wx_voucher', $sql);
        self::assertStringContainsString("'label' => 'idx_order_id'", $verifier);
    }

    public function testPendingVoucherTransactionUniqueMigrationIsGuardedAgainstExistingEquivalentIndex(): void
    {
        $root = dirname(__DIR__, 2);
        $sql = $this->stripSqlComments((string) file_get_contents($root . '/database/migrations/20260226_race_condition_indexes.sql'));

        self::assertStringContainsString('INFORMATION_SCHEMA.STATISTICS', $sql);
        self::assertStringContainsString('NON_UNIQUE = 0', $sql);
        self::assertStringNotContainsString('ALTER TABLE wx_pending_vouchers ADD UNIQUE INDEX idx_pv_transaction_id (transaction_id);', $sql);
    }

    public function testSubmittedInfoOrderNumberCommentMatchesRepositoryContract(): void
    {
        $root = dirname(__DIR__, 2);
        $ddl = (string) file_get_contents($root . '/database/migrations/create_wx_submitted_info_table.sql');
        $repo = (string) file_get_contents($root . '/core/modules/OrderRecords/OrderRepository.php');

        self::assertStringContainsString('\d{14}[0-9a-fA-F]{8}', $repo);
        self::assertStringContainsString('YYYYMMDDHHMMSS + 8位十六进制', $ddl);
        self::assertStringContainsString('兼容历史18位数字', $ddl);
        self::assertStringNotContainsString('格式：XCYYYYMMDDHHMMSS', $ddl);
        self::assertStringNotContainsString('格式 XC + YYYYMMDDHHMMSS', $ddl);
    }

    public function testResetDbUsesCanonicalMigrationRunner(): void
    {
        $root = dirname(__DIR__, 2);
        $script = (string) file_get_contents($root . '/tests/tools/reset-db.sh');

        self::assertStringContainsString('APP_CONFIG_PATH="${ENV_FILE}" php "${PROJECT_ROOT}/database/run_migration.php"', $script);
        self::assertStringNotContainsString('run_mysql "${DB_NAME}" < "${sql_file}"', $script);
        self::assertStringNotContainsString('for phase_pattern in', $script);
    }

    public function testPetMaterialDeliveryMigrationIsAdditiveAndSchemaVerified(): void
    {
        $root = dirname(__DIR__, 2);
        $sql = $this->stripSqlComments((string) file_get_contents($root . '/database/migrations/20260810_wx_pet_material_delivery.sql'));
        $verifier = (string) file_get_contents($root . '/tools/verify-db-schema.php');

        foreach ([
            'wx_pet_deliveries',
            'wx_pet_delivery_versions',
            'wx_pet_delivery_jobs',
            'wx_pet_delivery_binding_candidates',
            'wx_pet_delivery_escalations',
        ] as $table) {
            self::assertStringContainsString('CREATE TABLE IF NOT EXISTS `' . $table . '`', $sql);
            self::assertStringContainsString("'{$table}'", $verifier);
        }
        self::assertStringNotContainsString('INSERT INTO', $sql);
        self::assertStringNotContainsString('UPDATE `wx_', $sql);
        self::assertStringNotContainsString('ALTER TABLE `wx_voucher`', $sql);
        self::assertStringNotContainsString('ALTER TABLE `wx_submitted_info`', $sql);
        self::assertStringNotContainsString('ALTER TABLE `wx_order_status`', $sql);
        self::assertStringContainsString('unique(payment_intent_id)', $verifier);
        self::assertStringContainsString('unique(delivery_id,version_number,material)', $verifier);
        self::assertStringContainsString('immediate_public_authorized', $verifier);
        $versionConsentMigration = (string) file_get_contents(
            $root . '/database/migrations/20260813_wx_pet_delivery_version_public_consent.sql'
        );
        $versionConsentBackfillMigration = (string) file_get_contents(
            $root . '/database/migrations/20260814_wx_pet_delivery_version_consent_backfill.sql'
        );
        self::assertStringContainsString('ALTER TABLE `wx_pet_delivery_versions`', $versionConsentMigration);
        self::assertStringContainsString('immediate_public_authorized', $versionConsentMigration);
        self::assertStringNotContainsString('UPDATE wx_pet_delivery_versions', $versionConsentMigration);
        self::assertStringContainsString('UPDATE wx_pet_delivery_versions', $versionConsentBackfillMigration);
        self::assertStringContainsString('FROM wx_pet_deliveries d', $versionConsentBackfillMigration);
        self::assertStringContainsString('d.id = wx_pet_delivery_versions.delivery_id', $versionConsentBackfillMigration);
        self::assertStringContainsString('version_number = 1', $versionConsentBackfillMigration);
        self::assertStringContainsString('d.auto_public_authorized = 1', $versionConsentBackfillMigration);
        self::assertStringNotContainsString('wx_voucher', $versionConsentBackfillMigration);
        self::assertStringNotContainsString('wx_submitted_info', $versionConsentBackfillMigration);
    }

    public function testManagedAfterSalesMigrationIsAdditiveAndSchemaVerified(): void
    {
        $root = dirname(__DIR__, 2);
        $sql = $this->stripSqlComments((string) file_get_contents(
            $root . '/database/migrations/20260820_wx_pet_delivery_aftersales.sql'
        ));
        $verifier = (string) file_get_contents($root . '/tools/verify-db-schema.php');

        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS `wx_pet_delivery_aftersales`', $sql);
        self::assertStringContainsString("ENUM('pending','processing','resolved')", $sql);
        self::assertStringContainsString('UNIQUE KEY `uk_delivery_version` (`delivery_id`, `version_number`)', $sql);
        self::assertStringContainsString('KEY `idx_status_requested` (`status`, `requested_at`)', $sql);
        self::assertStringNotContainsString('INSERT INTO', $sql);
        self::assertStringNotContainsString('UPDATE `wx_', $sql);
        self::assertStringNotContainsString('wx_voucher', $sql);
        self::assertStringNotContainsString('wx_refund_requests', $sql);
        foreach ([
            "'wx_pet_delivery_aftersales'",
            "'request_message' => ['type' => 'varchar(500)', 'nullable' => 'NO']",
            "'admin_note' => ['type' => 'varchar(500)', 'nullable' => 'YES', 'default' => null]",
            'unique(delivery_id,version_number)',
            'idx_status_requested',
        ] as $needle) {
            self::assertStringContainsString($needle, $verifier);
        }
    }

    public function testManagedPublicCluesMigrationIsAdditiveAndNotAJobTable(): void
    {
        $root = dirname(__DIR__, 2);
        $sql = $this->stripSqlComments((string) file_get_contents(
            $root . '/database/migrations/20260920_wx_pet_delivery_clues.sql'
        ));
        $verifier = (string) file_get_contents($root . '/tools/verify-db-schema.php');

        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS `wx_pet_delivery_clues`', $sql);
        self::assertStringContainsString("ENUM('new','archived','useful','reported')", $sql);
        self::assertStringContainsString('KEY `idx_delivery_status` (`delivery_id`, `status`)', $sql);
        self::assertStringContainsString('KEY `idx_public_visitor_created` (`public_id`, `visitor_hash`, `created_at`)', $sql);
        self::assertStringNotContainsString('wx_pet_delivery_jobs', $sql);
        self::assertStringNotContainsString('INSERT INTO', $sql);
        self::assertStringNotContainsString('wx_voucher', $sql);
        foreach ([
            "'wx_pet_delivery_clues'",
            "'body' => ['type' => 'varchar(500)', 'nullable' => 'NO']",
            'idx_delivery_status',
            'idx_public_visitor_created',
        ] as $needle) {
            self::assertStringContainsString($needle, $verifier);
        }
    }

    public function testManagedVersionActionsMigrationIsAdditiveAndDoesNotCopyMaterialBody(): void
    {
        $root = dirname(__DIR__, 2);
        $sql = $this->stripSqlComments((string) file_get_contents(
            $root . '/database/migrations/20260920_wx_pet_delivery_version_actions.sql'
        ));
        $verifier = (string) file_get_contents($root . '/tools/verify-db-schema.php');

        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS `wx_pet_delivery_version_actions`', $sql);
        self::assertStringContainsString("ENUM('owner_update','admin_candidate','withdraw','publish')", $sql);
        self::assertStringContainsString("ENUM('owner','admin','system')", $sql);
        self::assertStringContainsString('KEY `idx_delivery_created` (`delivery_id`, `created_at`)', $sql);
        self::assertStringNotContainsString('snapshot_json', $sql);
        self::assertStringNotContainsString('INSERT INTO', $sql);
        self::assertStringNotContainsString('wx_voucher', $sql);
        foreach ([
            "'wx_pet_delivery_version_actions'",
            "'reason' => ['type' => 'varchar(500)', 'nullable' => 'NO']",
            'idx_delivery_created',
        ] as $needle) {
            self::assertStringContainsString($needle, $verifier);
        }
    }

    public function testSchemaVerifierContractRepairMigrationCoversKnownDrift(): void
    {
        $root = dirname(__DIR__, 2);
        $sql = (string) file_get_contents($root . '/database/migrations/20260528_schema_verifier_contract_repair.sql');

        foreach (['wx_sms_verifications', 'v_douyin_submit_state', 'v_douyin_seo_state', 'uk_order_number', 'uk_wx_transaction_id'] as $needle) {
            self::assertStringContainsString($needle, $sql);
        }

        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS `wx_sms_verifications`', $sql);
        self::assertStringContainsString('information_schema.COLUMNS', $sql);
        self::assertStringContainsString('information_schema.STATISTICS', $sql);
        self::assertStringContainsString('SIGNAL SQLSTATE', $sql);
    }

    public function testVoucherFieldPatchMigrationsAreIdempotent(): void
    {
        $root = dirname(__DIR__, 2);
        foreach ([
            'database/migrations/20260416_auto_use_field.sql' => ['auto_use', 'auto_use_species'],
            'database/migrations/alter_wx_voucher_add_draft_id.sql' => ['draft_id', 'idx_draft_id'],
        ] as $relative => $needles) {
            $sql = (string) file_get_contents($root . '/' . $relative);
            self::assertStringContainsString('IF NOT EXISTS', $sql, $relative . ' 必须可重复执行');
            self::assertStringContainsString('INFORMATION_SCHEMA.COLUMNS', $sql, $relative . ' 必须先检查列存在性');
            foreach ($needles as $needle) {
                self::assertStringContainsString($needle, $sql);
            }
        }
    }

    public function testMigrationRunnerFailsClosedOnUnverifiedDuplicateSchemaErrors(): void
    {
        $root = dirname(__DIR__, 2);
        $source = (string) file_get_contents($root . '/database/MysqliMigrationStore.php');

        self::assertStringNotContainsString('IGNORABLE_SCHEMA_ERRORS', $source);
        self::assertStringNotContainsString('Skipped duplicate schema change', $source);
        self::assertStringContainsString('recoverDuplicateOrThrow', $source);
        self::assertStringContainsString('Migration schema drift', $source);
        self::assertStringContainsString('1050, 1060, 1061', $source);
    }

    public function testMigrationCliAdaptersReturnFailureForUnsafeCompletion(): void
    {
        $root = dirname(__DIR__, 2);

        exec(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/database/run_single_migration.php') . ' 2>&1',
            $usageOutput,
            $usageExit
        );
        self::assertSame(1, $usageExit);
        self::assertStringContainsString('usage:', implode("\n", $usageOutput));

        exec(
            'APP_CONFIG_PATH=' . escapeshellarg($root . '/tmp/missing-migration-config.php') . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/database/run_migration.php') . ' 2>&1',
            $failureOutput,
            $failureExit
        );
        self::assertSame(1, $failureExit);
        self::assertStringContainsString('Migration failed:', implode("\n", $failureOutput));
    }

    public function testParkedRedpacketSubsystemDropMigrationExists(): void
    {
        $root = dirname(__DIR__, 2);
        $sql = $this->stripSqlComments((string) file_get_contents($root . '/database/migrations/20260629_drop_parked_redpacket_subsystem.sql'));

        foreach ([
            'wx_redpacket_pool',
            'wx_redpacket_recharge',
            'wx_redpacket_claim',
            'wx_redpacket_withdraw',
            'wx_redemption_order',
            'wx_user_points',
            'wx_points_ledger',
        ] as $table) {
            self::assertMatchesRegularExpression(
                '/DROP\s+TABLE\s+IF\s+EXISTS\s+`' . preg_quote($table, '/') . '`/i',
                $sql,
                "drop 迁移必须包含 DROP TABLE IF EXISTS {$table}"
            );
        }
    }

    public function testDeadDay0SmsColumnsDropMigrationExists(): void
    {
        $root = dirname(__DIR__, 2);
        $sql = $this->stripSqlComments((string) file_get_contents($root . '/database/migrations/20260629_drop_dead_day0_sms_columns.sql'));

        self::assertStringContainsString('wx_voucher', $sql);
        self::assertStringContainsString('day0_sms_sent_at', $sql);
        self::assertStringContainsString('idx_day0_sms_pending', $sql);
        self::assertStringContainsString('INFORMATION_SCHEMA.COLUMNS', $sql);
        self::assertStringContainsString('INFORMATION_SCHEMA.STATISTICS', $sql);
        self::assertMatchesRegularExpression('/ALTER\s+TABLE\s+`wx_voucher`\s+DROP\s+COLUMN\s+`day0_sms_sent_at`/i', $sql);
        self::assertMatchesRegularExpression('/ALTER\s+TABLE\s+`wx_voucher`\s+DROP\s+INDEX\s+`idx_day0_sms_pending`/i', $sql);
    }

    public function testRedundantOutTradeNoNonUniqueIndexCleanupPreservesUniqueIndex(): void
    {
        $root = dirname(__DIR__, 2);
        $sql = $this->stripSqlComments((string) file_get_contents($root . '/database/migrations/add_z_drop_redundant_wx_voucher_out_trade_no_index.sql'));
        $verifier = (string) file_get_contents($root . '/tools/verify-db-schema.php');

        self::assertStringContainsString('idx_out_trade_no', $sql);
        self::assertStringContainsString('out_trade_no', $sql);
        self::assertStringContainsString('NON_UNIQUE = 1', $sql);
        self::assertStringContainsString('NON_UNIQUE = 0', $sql);
        self::assertMatchesRegularExpression('/ALTER\s+TABLE\s+`wx_voucher`\s+DROP\s+INDEX\s+`idx_out_trade_no`/i', $sql);
        self::assertStringContainsString("'index' => 'idx_out_trade_no'", $verifier);
        self::assertStringContainsString("'replacement' => 'unique(out_trade_no)'", $verifier);
        self::assertStringContainsString('hasIndexWithColumns', $verifier);
    }

    public function testRedundantOutTradeNoCleanupRunsAfterVoucherIndexBackfill(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/database/MigrationRunner.php';
        $runner = new MigrationRunner($root . '/database/migrations');
        $method = (new ReflectionClass($runner))->getMethod('migrationFilePaths');
        $method->setAccessible(true);

        $ordered = array_map('basename', $method->invoke($runner));
        $voucherIndexes = array_search('add_voucher_indexes.sql', $ordered, true);
        $dropRedundantOutTradeNo = array_search('add_z_drop_redundant_wx_voucher_out_trade_no_index.sql', $ordered, true);

        self::assertIsInt($voucherIndexes, 'add_voucher_indexes migration must be present');
        self::assertIsInt($dropRedundantOutTradeNo, 'out_trade_no redundant index cleanup migration must be present');
        self::assertGreaterThan(
            $voucherIndexes,
            $dropRedundantOutTradeNo,
            'redundant out_trade_no index cleanup must run after add_voucher_indexes re-adds idx_out_trade_no'
        );
    }

    public function testManagedRefundMigrationCreatesSeparateRefundLedgerAndSchemaContracts(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/database/MigrationRunner.php';
        $path = $root . '/database/migrations/20260821_wx_pet_delivery_refunds.sql';
        $sql = $this->stripSqlComments((string) file_get_contents($path));
        $verifier = (string) file_get_contents($root . '/tools/verify-db-schema.php');
        $runner = new MigrationRunner($root . '/database/migrations');
        $load = (new ReflectionClass($runner))->getMethod('loadMigration');
        $load->setAccessible(true);
        $parsed = $load->invoke($runner, $path);

        self::assertCount(5, $parsed['statements']);
        foreach ([
            'wx_pet_delivery_refunds', 'uk_aftersales_case_id', 'uk_payment_intent_id', 'uk_out_trade_no', 'uk_refund_no',
            'provider_transaction_id', 'payment_confirmed_at', 'unable_to_deliver', 'private_access_revoked_at',
            "ENUM('queued','running','succeeded','failed','cancelled')",
        ] as $needle) {
            self::assertStringContainsString($needle, $sql);
        }
        foreach ([
            'wx_pet_delivery_refunds', 'unique(aftersales_case_id)', 'unique(payment_intent_id)',
            'unique(out_trade_no)', 'unique(refund_no)', 'provider_transaction_id', 'payment_confirmed_at',
            'unable_to_deliver', 'private_access_revoked_at', "enum('queued','running','succeeded','failed','cancelled')",
        ] as $needle) {
            self::assertStringContainsString($needle, $verifier);
        }
        foreach (['wx_voucher', 'wx_submitted_info', 'INSERT INTO', 'UPDATE `wx_'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $sql);
        }
    }

    private function stripSqlComments(string $sql): string
    {
        $sql = preg_replace('/--[^\n]*(\n|$)/', ' ', $sql);
        $sql = preg_replace('#/\*.*?\*/#s', ' ', (string) $sql);
        return (string) $sql;
    }
}
