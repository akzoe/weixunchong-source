<?php

use PHPUnit\Framework\TestCase;

final class OrderStateTest extends TestCase
{
    public function testConstantValuesMatchDatabaseConvention(): void
    {
        $this->assertSame('PENDINGPAY', OrderState::PENDINGPAY);
        $this->assertSame('USING',      OrderState::USING);
        $this->assertSame('FINISHED',   OrderState::FINISHED);
        $this->assertSame('CANCELED',   OrderState::CANCELED);
        $this->assertSame('PENDINGUSE', OrderState::PENDINGUSE);
    }

    public function testAllContainsExactlyFiveCanonicalStates(): void
    {
        $this->assertSame(
            ['PENDINGPAY', 'USING', 'FINISHED', 'CANCELED', 'PENDINGUSE'],
            OrderState::ALL
        );
    }
}
