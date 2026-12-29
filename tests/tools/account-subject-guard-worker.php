<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/bootstrap.php';
require_once APP_ROOT . '/core/modules/AccountSubject/AccountSubjectWriteGuard.php';

$outTradeNo = isset($argv[1]) ? trim((string) $argv[1]) : '';
if ($outTradeNo === '') {
    fwrite(STDERR, "missing out_trade_no\n");
    exit(2);
}

$db = Database::getInstance();
try {
    $db->beginTransaction();
    // Establish the transaction's repeatable-read snapshot before the owning checkout commits.
    $db->getRowStrict(
        'SELECT owner_openid, draft_id FROM wx_payment_intents WHERE out_trade_no = ? LIMIT 1',
        [$outTradeNo]
    );
    echo "READY\n";
    flush();
    fgets(STDIN);
    $subject = (new AccountSubjectWriteGuard($db))->lockVoucherCreationSubject(
        '',
        '13900139000',
        $outTradeNo
    );
    $db->commit();
    echo json_encode(['success' => true, 'subject' => $subject], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollback();
    }
    echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
