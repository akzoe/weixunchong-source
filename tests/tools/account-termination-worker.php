<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';
require_once APP_ROOT . '/core/modules/AccountTermination/AccountTerminationLifecycle.php';

$openid = isset($argv[1]) ? trim((string) $argv[1]) : '';
if ($openid === '') {
    fwrite(STDERR, "missing openid\n");
    exit(2);
}

try {
    $result = (new AccountTerminationLifecycle(Database::getInstance()))->terminate($openid);
    echo json_encode([
        'state' => $result->state(),
        'message' => $result->message(),
    ], JSON_UNESCAPED_UNICODE);
    exit($result->isTerminated() ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(3);
}
