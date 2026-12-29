<?php

use PHPUnit\Framework\TestCase;

/**
 * VoucherRepositoryTransitionTest — S1 (2026-05-19)
 *
 * 覆盖：
 *   1. VoucherStatus::TRANSITIONS 包含五种凭证状态
 *   2. VoucherRepository 的输入守护（非法转换、status 字段保护、空 patch 保护）
 *
 * 不覆盖（属集成范围）：
 *   - 实际 DB CAS 写 + affected_rows 行为
 *   - 与控制器事务边界的交互
 */
final class VoucherRepositoryTransitionTest extends TestCase
{
    public function testMatrixCoversAllFiveOriginStates(): void
    {
        $this->assertSame(
            ['pending', 'used', 'refunding', 'refunded', 'expired'],
            array_keys(VoucherStatus::TRANSITIONS),
            'TRANSITIONS keys must be exactly the 5 canonical statuses in declaration order'
        );
    }

    public function testRepositoryTransitionStatusRejectsStatusInExtras(): void
    {
        // 不构造 Database：守护在 DB 调用之前抛出
        $repo = $this->makeRepoWithoutDb();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('extras must not contain "status"');
        $repo->transitionStatus(1, VoucherStatus::PENDING, VoucherStatus::USED, ['status' => 'used']);
    }

    public function testRepositoryTransitionStatusRejectsIllegalTransition(): void
    {
        $repo = $this->makeRepoWithoutDb();
        $this->expectException(IllegalVoucherTransition::class);
        $repo->transitionStatus(1, VoucherStatus::USED, VoucherStatus::PENDING);
    }

    public function testRepositoryAttachFieldsRejectsEmptyPatch(): void
    {
        $repo = $this->makeRepoWithoutDb();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('patch must not be empty');
        $repo->attachFields(1, VoucherStatus::USED, []);
    }

    public function testRepositoryAttachFieldsRejectsStatusInPatch(): void
    {
        $repo = $this->makeRepoWithoutDb();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('use transitionStatus');
        $repo->attachFields(1, VoucherStatus::USED, ['status' => 'refunded']);
    }

    /**
     * 构造 VoucherRepository 但不调用 DB：所有守护断言都在 $this->db->update 之前。
     * 这里传入一个未连接的 Database 实例就足够，因为本测试集只验证守护抛错路径。
     */
    private function makeRepoWithoutDb(): VoucherRepository
    {
        // 用反射跳过 Database 构造（避免连接真实 DB）
        $rc = new \ReflectionClass(Database::class);
        $stub = $rc->newInstanceWithoutConstructor();
        return new VoucherRepository($stub);
    }
}
