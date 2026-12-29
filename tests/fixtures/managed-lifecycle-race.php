<?php
declare(strict_types=1);

// Separate PHP process/connection, synchronized by the parent over stdin/stdout.
require dirname(__DIR__) . '/bootstrap.php';
if (PHP_SAPI !== 'cli' || !preg_match('/_test$/', (string) EnvConfig::get('DB_NAME'))) {
    throw new LogicException('Managed race fixture requires a CLI test database');
}
$facts = json_decode((string) fgets(STDIN), true);
if (!is_array($facts)) {
    throw new InvalidArgumentException('Missing race facts');
}
$db = Database::getInstance();
$db->executeTestSql("SET SESSION time_zone = '" . date('P') . "'");
fwrite(STDOUT, "READY\n");
fflush(STDOUT);
if (trim((string) fgets(STDIN)) !== 'GO') {
    throw new LogicException('Missing race start');
}
if ($facts['action'] === 'claim') {
    $service = new PetMaterialClaim($db, null, 'integration-claim-secret');
    $result = $service->claim($facts['order'], $facts['phone'], $facts['otp'], $facts['owner'], 'race-session', '127.0.0.1');
} elseif ($facts['action'] === 'refund') {
    $service = new PetMaterialRefund($db, null, static function (int $id, string $number): array {
        return ['kind' => 'accepted', 'state' => 'REFUND_PROCESSING', 'refund_no' => $number];
    });
    $result = $service->approveAuthorizedCase($facts['case_id'], $facts['admin']);
} elseif ($facts['action'] === 'generation_stop_after_store') {
    // Mimics process loss after a successful private write but before its SQL
    // receipt. The parent SIGKILLs this worker at the STORED handshake.
    $path = (string) ($facts['artifact_path'] ?? '');
    if (strpos($path, APP_ROOT . '/tmp/') !== 0) {
        throw new LogicException('Synthetic artifact must be inside the test temp directory');
    }
    $worker = new PetMaterialDelivery(
        $db,
        static function (string $key, string $content) use ($path): array {
            if (file_put_contents($path, $content, LOCK_EX) !== strlen($content)) {
                throw new RuntimeException('Synthetic artifact write failed');
            }
            fwrite(STDOUT, "STORED\n");
            fflush(STDOUT);
            while (true) { usleep(100000); }
        },
        null,
        static function (string $material): array {
            return ['content' => 'interrupted-' . $material, 'extension' => 'txt',
                'content_type' => 'text/plain', 'renderer_version' => 'interrupt-v1'];
        }
    );
    $worker->runGenerationWorker(1);
    throw new LogicException('Interrupt worker unexpectedly returned');
} elseif ($facts['action'] === 'callback_replay') {
    // The verified provider callback uses intent -> delivery in one transaction.
    // No external gateway or signature bypass is exposed outside this test fixture.
    $result = $db->runInTransaction(static function () use ($db, $facts): array {
        if (!(new PaymentIntentRepository($db))->recordVerifiedCallback(
            (string) $facts['order'], (string) $facts['provider_transaction_id']
        )) {
            throw new RuntimeException('existing provider payment evidence is unavailable');
        }
        $outcome = (new PetMaterialDelivery($db))->confirmVerifiedPaymentIfManaged((string) $facts['order']);
        return ['kind' => $outcome['kind'], 'started' => (bool) ($outcome['started'] ?? false)];
    });
} else {
    throw new InvalidArgumentException('Unknown race action');
}
fwrite(STDOUT, json_encode($result) . "\n");
