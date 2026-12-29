<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/admin/AdminRouter.php';

final class AdminRouterMatchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        AdminRouter::load(APP_ROOT . '/admin/config/routes.php');
    }

    public function testOrdersRefundAndVerifyAreAjax(): void
    {
        $refund = AdminRouter::match('orders', 'refund');
        self::assertSame('ajax', $refund['kind']);
        self::assertSame('refund', $refund['route']['method']);
        self::assertTrue($refund['route']['require_post']);

        $verify = AdminRouter::match('orders', 'verify');
        self::assertSame('ajax', $verify['kind']);
        self::assertSame('verify', $verify['route']['method']);
    }

    public function testOrdersWithoutActionStaysLayout(): void
    {
        $matched = AdminRouter::match('orders', '');
        self::assertSame('layout', $matched['kind']);
    }

    public function testRefundReviewMatchesAnyActionQuery(): void
    {
        $matched = AdminRouter::match('refund_review', 'anything');
        self::assertSame('ajax', $matched['kind']);
        self::assertSame('review', $matched['route']['method']);
    }

    public function testSystemControllerActionsMatchIndependentOfPage(): void
    {
        $refund = AdminRouter::match('home', 'executeRefund', 'system');
        self::assertSame('system', $refund['kind']);
        self::assertSame('executeRefund', $refund['action']['method']);
        self::assertTrue($refund['action']['require_post']);

        $logs = AdminRouter::match('orders', 'viewLogs', 'system');
        self::assertSame('system', $logs['kind']);
        self::assertSame('viewLogs', $logs['action']['method']);
    }

    public function testUnknownSystemActionFallsThroughToLayout(): void
    {
        $matched = AdminRouter::match('home', 'notAnAction', 'system');
        self::assertSame('layout', $matched['kind']);
    }

    public function testHomeAndUnknownPagesAreLayout(): void
    {
        self::assertSame('layout', AdminRouter::match('home', '')['kind']);
        self::assertSame('layout', AdminRouter::match('not-a-page', '')['kind']);
    }
}
