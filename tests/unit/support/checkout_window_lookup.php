<?php

declare(strict_types=1);

require_once APP_ROOT . '/core/modules/PaymentOperations/CheckoutWindow.php';

/** @return array<string,mixed>|null */
function wxc_test_live_checkout_row(string $raw): ?array
{
    return CheckoutWindow::liveSessionRow($raw);
}

function wxc_test_lock_checkout(string $raw): bool
{
    $id = CheckoutId::parse($raw);

    return $id instanceof CheckoutId && CheckoutWindow::lockForProvider($id);
}

function wxc_test_checkout_awaiting(string $raw): bool
{
    $id = CheckoutId::parse($raw);

    return $id instanceof CheckoutId && CheckoutWindow::inspectGet($id)->kind === BrowserCheckout::AWAITING;
}

/** @return array<string,mixed>|null */
function wxc_test_grace_checkout_row(string $raw): ?array
{
    $id = CheckoutId::parse($raw);
    if (!$id instanceof CheckoutId) {
        return null;
    }
    $view = CheckoutWindow::inspectGet($id);

    return $view->kind === BrowserCheckout::GRACE ? $view->graceAccess()->toArray() : null;
}
