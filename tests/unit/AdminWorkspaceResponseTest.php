<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../admin/AdminWorkspaceResponse.php';

final class AdminWorkspaceResponseTest extends TestCase
{
    public function testWorkspaceRequiresExplicitJsonGetWithoutChangingNormalPageRequests(): void
    {
        $server = $_SERVER;
        try {
            $_SERVER = ['REQUEST_METHOD' => 'GET', 'HTTP_ACCEPT' => 'application/json'];
            self::assertFalse(AdminWorkspaceResponse::requested());
            $_SERVER['HTTP_X_WXC_WORKSPACE'] = '1';
            self::assertTrue(AdminWorkspaceResponse::requested());
            $_SERVER['REQUEST_METHOD'] = 'POST';
            self::assertFalse(AdminWorkspaceResponse::requested());
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['HTTP_ACCEPT'] = 'text/html';
            self::assertFalse(AdminWorkspaceResponse::requested());
        } finally {
            $_SERVER = $server;
        }
    }

    public function testVoucherListsExcludeRawRowsSearchSubjectsAndTickets(): void
    {
        $page = ['page' => 2, 'total' => 30, 'total_pages' => 2];
        $record = [
            'row' => ['id' => 12, 'status' => 'pending'],
            'fields' => ['user' => '130****0000'],
            'actions' => [['key' => 'approve']],
            'decision' => ['risk' => '查验原单'],
        ];
        $source = $record + ['source' => ['user_phone' => '13000000000'], 'action_payload' => ['unused']];
        $source['decision']['safe_payload'] = ['unused'];
        foreach (['orders', 'refund'] as $key) {
            $response = AdminWorkspaceResponse::project($key, ['collection' => [
                'rows' => [$source], 'pagination' => $page + ['links' => 'unused'],
                'filter' => ['status' => 'pending', 'ticket' => 'unused', 'advanced' => ['subject' => 'unused']],
            ]]);
            self::assertSame([$record], $response['rows']);
            self::assertSame($page, $response['pagination']);
            self::assertStringNotContainsString('unused', (string) json_encode($response));
        }
    }

    public function testMaterialQueuesExposeOnlyOperatorFieldsAndSeparateClueFailureFromEmpty(): void
    {
        $common = ['pagination' => ['page' => 1], 'status' => 'all'];
        $case = ['id' => 4, 'delivery_id' => 5, 'state' => 'APPLIED'];
        $sales = AdminWorkspaceResponse::project('aftersales', $common + [
            'cases' => [$case + ['owner_openid' => 'private']], 'reported_clues' => [], 'clues_available' => false,
        ]);
        self::assertSame([$case], $sales['rows']);
        self::assertFalse($sales['clues_available']);
        $refund = ['case_id' => 4, 'refund_amount' => '69.00', 'can_approve' => false];
        $refunds = AdminWorkspaceResponse::project('managed-refunds', $common + [
            'refunds' => [$refund + ['provider_transaction_id' => 'private']],
        ]);
        self::assertSame([$refund], $refunds['rows']);
    }

    public function testReportedContactsAreMaskedOrOmitted(): void
    {
        $response = AdminWorkspaceResponse::project('aftersales', [
            'status' => 'pending', 'cases' => [], 'pagination' => [], 'clues_available' => true,
            'reported_clues' => [['contact' => '13000001234', 'delivery_id' => 9], ['contact' => '1234']],
        ]);
        self::assertSame([['contact' => '130****1234'], ['contact' => '']], $response['reported_clues']);
    }

    public function testOverviewAndDiagnosticsNeverIncludeSensitiveOperations(): void
    {
        $view = ['tasks' => [], 'systemInfo' => ['php_version' => '7.4.33'], 'logs' => [], 'execution_scope' => []];
        self::assertSame(['tasks' => []], AdminWorkspaceResponse::project('home', $view));
        self::assertSame(['systemInfo' => $view['systemInfo']], AdminWorkspaceResponse::project('system', $view));
        $this->expectException(InvalidArgumentException::class);
        AdminWorkspaceResponse::project('unknown', $view);
    }
}
