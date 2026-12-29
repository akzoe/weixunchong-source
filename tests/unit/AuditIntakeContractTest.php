<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/tools/validate-audit-intake.php';

final class AuditIntakeContractTest extends TestCase
{
    public function testCompleteHighOrCriticalCandidateIsActionable(): void
    {
        $report = <<<'MD'
# Audit Intake

## High candidates

### [High] Signed token replay window
**Affected file/line**: core/modules/UploadAuthorization/UploadToken.php:42
**Call path**: index.php -> UploadController::image -> UploadToken::verify
**Attack/failure prerequisite**: attacker obtains a valid upload token before expiry
**Existing defense**: token HMAC is checked in UploadToken::verify
**Reproduction/test suggestion**: add a PHPUnit case that reuses the same token twice and expects the second call to fail
MD;

        $result = AuditIntakeValidator::validateText($report);

        self::assertSame(1, $result['counts']['actionable']);
        self::assertSame(0, $result['counts']['backlog_unsupported']);
        self::assertSame(0, $result['counts']['backlog_summary_only']);
    }

    public function testIncompleteHighOrCriticalCandidateIsBacklogUnsupported(): void
    {
        $report = <<<'MD'
# Audit Intake

## Critical candidates

### 1. Database SQL注入风险
**位置**: core/Database.php:205
**描述**: query()方法仍可被调用。
MD;

        $result = AuditIntakeValidator::validateText($report);

        self::assertSame(0, $result['counts']['actionable']);
        self::assertSame(1, $result['counts']['backlog_unsupported']);
        self::assertSame(
            ['call_path', 'prerequisite', 'existing_defense', 'reproduction'],
            $result['items'][0]['missing_fields']
        );
    }

    public function testSummaryOnlyHighOrCriticalMentionIsBacklogSummaryOnly(): void
    {
        $report = <<<'MD'
# Audit Intake

### 核心框架层
- **Critical**: Database不安全反序列化、DEBUG_MODE认证绕过
- **High**: Session固定攻击
MD;

        $result = AuditIntakeValidator::validateText($report);

        self::assertSame(0, $result['counts']['actionable']);
        self::assertSame(0, $result['counts']['backlog_unsupported']);
        self::assertSame(3, $result['counts']['backlog_summary_only']);
    }

    public function testCurrentBugAuditReportCanBeClassifiedWithoutBecomingActionableByDefault(): void
    {
        $report = <<<'MD'
# Bug Audit Report

## High candidates

### 1. Database query helper is too broad
**Affected file/line**: core/Database.php:205
**Description**: query() can still be called by shared code and should remain backlog-only until a concrete call path, prerequisite, defense check, and reproduction are supplied.

### Summary
- **Critical**: DEBUG_MODE auth bypass
MD;

        $result = AuditIntakeValidator::validateText($report, 'inline current bug audit fixture');

        self::assertGreaterThan(0, $result['counts']['backlog_unsupported'] + $result['counts']['backlog_summary_only']);
        self::assertSame(0, $result['counts']['actionable']);
    }

    public function testCliTemplatePublishesRequiredEvidenceFields(): void
    {
        $template = AuditIntakeValidator::template();

        foreach ([
            'Affected file/line',
            'Call path',
            'Attack/failure prerequisite',
            'Existing defense',
            'Reproduction/test suggestion',
        ] as $field) {
            self::assertStringContainsString($field, $template);
        }
    }
}
