<?php

use PHPUnit\Framework\TestCase;

final class AftersalesStateTest extends TestCase
{
    public function testConstantValuesMatchEnglishConvention(): void
    {
        $this->assertSame('NOT_APPLIED', AftersalesState::NOT_APPLIED);
        $this->assertSame('APPLIED',     AftersalesState::APPLIED);
        $this->assertSame('IN_PROCESS',  AftersalesState::IN_PROCESS);
        $this->assertSame('COMPLETED',   AftersalesState::COMPLETED);
    }

    public function testLegacyChineseValueExposed(): void
    {
        // 历史 DB 存储兼容性入口；migration 后此值应在 DB 不再出现，但常量保留以防回滚
        $this->assertSame('未申请', AftersalesState::LEGACY_NOT_APPLIED_CN);
    }

    public function testAllContainsOnlyEnglishCanonical(): void
    {
        $this->assertSame(
            ['NOT_APPLIED', 'APPLIED', 'IN_PROCESS', 'COMPLETED'],
            AftersalesState::ALL
        );
        $this->assertNotContains('未申请', AftersalesState::ALL);
    }

    public function testIsAppliedTreatsCanonicalAndLegacyNotAppliedAsUnapplied(): void
    {
        $this->assertFalse(AftersalesState::isApplied('NOT_APPLIED'));
        $this->assertFalse(AftersalesState::isApplied('未申请'));
        $this->assertFalse(AftersalesState::isApplied(null));
        $this->assertFalse(AftersalesState::isApplied(''));
        $this->assertTrue(AftersalesState::isApplied('APPLIED'));
        $this->assertTrue(AftersalesState::isApplied('IN_PROCESS'));
        $this->assertTrue(AftersalesState::isApplied('COMPLETED'));
    }

    public function testLabelMapsCanonicalAndLegacyStates(): void
    {
        $this->assertSame('未申请', AftersalesState::label(null));
        $this->assertSame('未申请', AftersalesState::label(''));
        $this->assertSame('未申请', AftersalesState::label(AftersalesState::NOT_APPLIED));
        $this->assertSame('未申请', AftersalesState::label(AftersalesState::LEGACY_NOT_APPLIED_CN));
        $this->assertSame('审核中', AftersalesState::label(AftersalesState::APPLIED));
        $this->assertSame('处理中', AftersalesState::label(AftersalesState::IN_PROCESS));
        $this->assertSame('已完成', AftersalesState::label(AftersalesState::COMPLETED));
        $this->assertSame('weird', AftersalesState::label('weird'));
    }
}
