<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once APP_ROOT . '/tests/unit/support/RecordingFakeDatabase.php';

/** PaymentReturn lookup and HTTP-adapter contracts. */
final class BuySuccessPageGateContractTest extends TestCase
{
    private function fakeDb(): BuySuccessPageGateRecordingDatabase
    {
        return new BuySuccessPageGateRecordingDatabase();
    }

    private function assertWhereHasNoSubjectPredicate(string $sql, string $context): void
    {
        $whereStart = stripos($sql, ' WHERE ');
        self::assertNotFalse($whereStart, $context . ' must use WHERE');
        $where = substr($sql, (int) $whereStart + 7);
        self::assertNotSame('', $where, $context . ' must expose a WHERE clause');
        foreach (['user_openid', 'user_phone', 'phone_bound_openid'] as $token) {
            self::assertStringNotContainsString($token, $where, $context . ' WHERE must not filter by subject');
        }
    }

    public function testBuySuccessPayloadRepositoryQueriesUseOrderOrCodeOnly(): void
    {
        $db = $this->fakeDb();
        $repo = new VoucherRepository($db);

        $repo->findSuccessPayloadByOutTradeNoForPaymentReturn('20260529123456abcdef12');
        self::assertCount(1, $db->queries);
        self::assertSame(['20260529123456abcdef12'], $db->queries[0]['params']);
        $this->assertWhereHasNoSubjectPredicate($db->queries[0]['sql'], 'payment return order lookup');

        $db->queries = [];
        $repo->findSuccessPayloadByCodeForPaymentReturn('XCABC12345');
        self::assertCount(1, $db->queries);
        self::assertSame(['XCABC12345'], $db->queries[0]['params']);
        $this->assertWhereHasNoSubjectPredicate($db->queries[0]['sql'], 'payment return voucher lookup');
    }

    public function testBuySuccessPageSeparatesManagedDeliveryFromHistoricalPaymentReturn(): void
    {
        $body = $this->extractMethodBody(
            (string) file_get_contents(APP_ROOT . '/controllers/BuyController.php'),
            'successPage'
        );
        $proof = $this->extractMethodBody(
            (string) file_get_contents(APP_ROOT . '/controllers/BuyController.php'),
            'resolveSuccessCheckout'
        );

        self::assertStringContainsString('resolveSuccessCheckout($checkoutId, $orderNumber)', $body);
        self::assertStringContainsString('CheckoutWindow::liveSessionRow($checkoutId)', $proof);
        self::assertStringContainsString('loadPaymentReturnProjection($orderNumber)', $body);
        self::assertStringContainsString('($delivery[\'kind\'] ?? \'\') === \'managed\'', $body);
        self::assertStringContainsString('renderPetMaterialDeliverySuccess', $body);
        self::assertStringContainsString('$this->paymentReturn()->resolve(', $body);
        self::assertLessThan(
            strpos($body, '$this->paymentReturn()->resolve('),
            strpos($body, 'renderPetMaterialDeliverySuccess'),
            '新交付订单必须在历史 PaymentReturn 前返回'
        );
        self::assertStringContainsString('if (is_array($checkout)) {', $body);
        self::assertStringContainsString("['kind' => 'unmanaged']", $body);
        self::assertStringNotContainsString('Managed delivery denied without checkout_id', $body);
        self::assertStringNotContainsString('queryOrder(', $body);
        self::assertStringNotContainsString('VoucherRepository', $body);
        self::assertStringNotContainsString('Database::', $body);
        self::assertStringNotContainsString('VoucherStatus::', $body);
        self::assertStringNotContainsString('issueClaimToken', $body);
    }

    public function testManagedDeliveryLookupRequiresCheckoutProofFirst(): void
    {
        $source = (string) file_get_contents(APP_ROOT . '/controllers/BuyController.php');
        foreach (['successPage', 'claimStatus', 'claimToken'] as $method) {
            $body = $this->extractMethodBody($source, $method);
            $lookup = strpos($body, 'loadPaymentReturnProjection($orderNumber)');
            self::assertNotFalse($lookup, $method . ' must classify a checkout-bound managed delivery');
            $proof = strpos($body, 'CheckoutWindow::liveSessionRow($checkoutId)');
            if ($proof === false) {
                $proof = strpos($body, 'liveCheckoutRow($checkoutId)');
            }
            if ($proof === false) {
                $proof = strpos($body, 'resolveSuccessCheckout($checkoutId, $orderNumber)');
            }
            self::assertNotFalse($proof, $method . ' must verify checkout proof before loading managed delivery');
            self::assertLessThan(
                $lookup,
                $proof,
                $method . ' must verify checkout proof before loading managed delivery'
            );
            if ($method === 'successPage') {
                self::assertStringContainsString('if (is_array($checkout)) {', $body);
                continue;
            }
            self::assertLessThan(
                $lookup,
                strpos($body, 'if (!$this->canRenderProcessingSuccess($orderNumber))'),
                $method . ' must reject an unproven order before loading managed delivery'
            );
        }
    }

    public function testManagedAnonymousPaymentReturnCarriesOnlyOpaqueRecoveryProofToClaimWorkspace(): void
    {
        $controller = (string) file_get_contents(APP_ROOT . '/controllers/BuyController.php');
        $view = (string) file_get_contents(APP_ROOT . '/views/pages/buy/success.php');

        $success = $this->extractMethodBody($controller, 'successPage');
        self::assertStringContainsString('renderPetMaterialDeliverySuccess(', $success);
        self::assertStringContainsString('$checkoutId', $success);
        $render = $this->extractMethodBody($controller, 'renderPetMaterialDeliverySuccess');
        self::assertStringContainsString('issueRecoveryFromCheckout($checkoutId)', $render);
        self::assertStringContainsString("['claim_recovery' => \$claimRecovery]", $render);
        self::assertStringNotContainsString("['claim_checkout' => \$checkoutId]", $render);
        self::assertStringNotContainsString("['order_number' => \$orderNumber]", $render);
        self::assertStringContainsString("\$primaryActionHref = \$deliveryWorkspaceUrl", $view);
        self::assertStringNotContainsString('claim_recovery.*order_number', $view);
    }

    public function testManagedPaymentReturnOffersProtectedUserCenterContinuation(): void
    {
        $view = (string) file_get_contents(APP_ROOT . '/views/pages/buy/success.php');

        self::assertStringContainsString("} elseif (\$deliveryMode && !\$deliveryRefunded)", $view);
        self::assertStringContainsString("\$primaryActionHref = \$deliveryWorkspaceUrl;", $view);
        self::assertStringContainsString("\$primaryActionLabel = \$deliveryWorkspaceLabel !== '' ? \$deliveryWorkspaceLabel : '查看订单详情';", $view);
    }

    public function testManagedPaymentReturnNeverPromisesDeliveryCompletion(): void
    {
        $body = $this->extractMethodBody(
            (string) file_get_contents(APP_ROOT . '/controllers/BuyController.php'),
            'petMaterialDeliverySuccessCopy'
        );

        self::assertStringContainsString("\$headline = \$paid ? '付款成功' : '正在确认付款结果';", $body);
        self::assertStringContainsString('付款确认后会开始生成寻宠素材。', $body);
        self::assertStringContainsString('寻宠素材正在生成，请稍后在微信里的「我的」查看。', $body);
        self::assertStringContainsString('寻宠素材已生成，请在微信里的「我的」查看订单。', $body);
        self::assertStringNotContainsString('付款成功，寻宠素材已生成', $body);
    }

    public function testClaimTokenRejectsManagedDeliveryBeforeHistoricalClaimIssue(): void
    {
        $body = $this->extractMethodBody(
            (string) file_get_contents(APP_ROOT . '/controllers/BuyController.php'),
            'claimToken'
        );

        self::assertStringContainsString('CsrfProtection::verifyOrDie', $body);
        self::assertStringContainsString('liveCheckoutRow($checkoutId)', $body);
        $proof = $this->extractMethodBody(
            (string) file_get_contents(APP_ROOT . '/controllers/BuyController.php'),
            'liveCheckoutRow'
        );
        self::assertStringContainsString('CheckoutWindow::liveSessionRow($checkoutId)', $proof);
        self::assertStringContainsString('loadPaymentReturnProjection($orderNumber)', $body);
        self::assertStringContainsString('($delivery[\'kind\'] ?? \'\') === \'managed\'', $body);
        self::assertStringContainsString("], 403);", $body);
        self::assertStringContainsString("], 410);", $body);
        self::assertStringContainsString('$this->paymentReturn()->issueClaim(', $body);
        self::assertLessThan(
            strpos($body, '$this->paymentReturn()->issueClaim('),
            strpos($body, '($delivery[\'kind\'] ?? \'\') === \'managed\''),
            '新交付订单必须在历史 claim 签发前被拒绝'
        );
        self::assertStringNotContainsString('VoucherRepository', $body);
        self::assertStringNotContainsString('VoucherClaimService', $body);
    }

    private function extractMethodBody(string $source, string $method): string
    {
        $declaration = 'function ' . $method . '(';
        $methodStart = strpos($source, $declaration);
        if ($methodStart === false) {
            self::fail('BuyController::' . $method . ' not found');
        }
        $brace = strpos($source, '{', $methodStart + strlen($declaration));
        if ($brace === false) {
            self::fail('BuyController::' . $method . ' body not found');
        }

        $depth = 1;
        for ($i = $brace + 1, $length = strlen($source); $i < $length; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($source, $brace + 1, $i - $brace - 1);
                }
            }
        }
        self::fail('BuyController::' . $method . ' body not closed');
    }
}

final class BuySuccessPageGateRecordingDatabase extends RecordingFakeDatabase
{
    /** @var array<int, array{sql:string,params:array}> */
    public array $queries = [];

    public function getRow($sql, $params = [])
    {
        $this->queries[] = ['sql' => (string) $sql, 'params' => $params];
        return null;
    }
}
