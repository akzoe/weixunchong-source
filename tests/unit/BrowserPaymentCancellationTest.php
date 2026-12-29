<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;
require_once APP_ROOT.'/core/modules/PaymentOperations/CheckoutHandoff.php';
require_once APP_ROOT.'/tests/unit/support/RecordingFakeDatabase.php';
final class BrowserPaymentCancellationTest extends TestCase
{
    /** @dataProvider uncertainStatuses */
    public function testBrowserAbortCannotMakeAProviderUncertainIntentSafeForAnotherPurchase(string $status): void
    {
        $_SESSION=[];
        if(session_status()!==PHP_SESSION_ACTIVE){session_start();}
        $property=wxc_test_accessible(new ReflectionProperty(Database::class,'instance'));
        $previous=$property->getValue();
        $property->setValue(null,new RecordingFakeDatabase(['status'=>$status]));
        try {
            $order='20261018000000abcdef12';
            $id=CheckoutGuard::issueCheckout($order,'13800138000',138.0,'standard');
            self::assertNotSame('',$id);
            $handoff=new CheckoutHandoff();
            self::assertTrue($handoff->paymentInFlight($order));
            $_POST=['checkout_id'=>$id];$_SERVER['REQUEST_METHOD']='POST';
            self::assertTrue($handoff->abortUnconfirmedAttempt(new Request()));
            self::assertTrue($handoff->paymentInFlight($order),'Browser cancellation is not provider evidence of unpaid or closed');
        } finally { $property->setValue(null,$previous);$_POST=[];$_SESSION=[]; }
    }
    public function uncertainStatuses(): array { return [['created'],['mismatched']]; }

    public function testDatabaseFailureCannotUnlockAnExistingProviderWait(): void
    {
        $_SESSION=[]; $property=wxc_test_accessible(new ReflectionProperty(Database::class,'instance'));
        $previous=$property->getValue();
        $property->setValue(null,new RecordingFakeDatabase(static function (): ?array { throw new RuntimeException('fixture read failure'); }));
        try {
            $order='20261018000000abcdef12'; $id=CheckoutGuard::issueCheckout($order,'13800138000',138.0,'standard');
            self::assertTrue(CheckoutWindow::lockForProvider(CheckoutId::parse($id)));
            $_POST=['checkout_id'=>$id];$_SERVER['REQUEST_METHOD']='POST';
            try { (new CheckoutHandoff())->abortUnconfirmedAttempt(new Request());self::fail('Unreadable payment facts must stop cancellation'); }
            catch(RuntimeException $error){self::assertSame('fixture read failure',$error->getMessage());}
            self::assertTrue(CheckoutWindow::pendingForOrder($order));
        } finally { $property->setValue(null,$previous);$_POST=[];$_SESSION=[]; }
    }

}
