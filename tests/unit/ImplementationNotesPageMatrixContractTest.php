<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ImplementationNotesPageMatrixContractTest extends TestCase
{
    private const NOTES = APP_ROOT . '/implementation-notes.html';
    private const DISPOSITIONS = ['unified', 'justified-exception', 'needs-wechat-verification'];

    public function testPageMatrixCoversEveryVisiblePageAndHasNoUnresolvedCandidate(): void
    {
        self::assertFileExists(self::NOTES);
        $html = (string) file_get_contents(self::NOTES);

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        self::assertTrue($loaded);

        $xpath = new DOMXPath($document);
        $headings = $xpath->query('//section[h2[normalize-space() = "Page matrix"]]//thead/tr/th');
        self::assertNotFalse($headings);
        $actualHeadings = [];
        foreach ($headings as $heading) {
            $actualHeadings[] = trim((string) $heading->textContent);
        }
        self::assertSame([
            'ID',
            'Visible page / state',
            'Primary goal',
            'Dominant emphasis',
            'Interaction families',
            'Reachable states',
            'Comparison result',
            'Justified exception / retained guarantees',
            'Current-host verification needs',
            'Required evidence',
        ], $actualHeadings);

        $rows = $xpath->query('//tr[@data-page-id]');
        self::assertNotFalse($rows);

        $actualIds = [];
        foreach ($rows as $row) {
            self::assertInstanceOf(DOMElement::class, $row);
            $id = $row->getAttribute('data-page-id');
            self::assertArrayNotHasKey($id, $actualIds, 'Page matrix ID must be unique: ' . $id);
            $actualIds[$id] = true;

            $cells = $xpath->query('./td', $row);
            self::assertNotFalse($cells);
            self::assertSame(10, $cells->length, $id . ' must record every Page matrix field required by Issue #222');
            foreach (range(1, 9) as $index) {
                self::assertNotSame('', trim((string) $cells->item($index)->textContent), $id . ' contains an empty matrix field');
            }

            $reachableStates = trim((string) $cells->item(5)->textContent);
            self::assertMatchesRegularExpression(
                '/=(?:unified|justified-exception|needs-wechat-verification)(?:[；;]|$)/',
                $reachableStates,
                $id . ' must classify every reachable-state group'
            );
            self::assertStringNotContainsString('candidate', $reachableStates, $id . ' has an unresolved reachable state');

            $disposition = trim((string) $cells->item(6)->textContent);
            self::assertContains($disposition, self::DISPOSITIONS, $id . ' has an unsupported comparison result');

            $exception = trim((string) $cells->item(7)->textContent);
            if ($disposition === 'justified-exception') {
                foreach (['页面需要：', '基线不适合：', '差异：', '保留保证：'] as $requiredPart) {
                    self::assertStringContainsString($requiredPart, $exception, $id . ' must fully justify its exception');
                }
            } else {
                self::assertStringStartsWith('无', $exception, $id . ' must explicitly record that it has no justified exception');
            }

            $hostNeeds = trim((string) $cells->item(8)->textContent);
            if ($disposition === 'needs-wechat-verification') {
                self::assertStringContainsString('真实微信', $hostNeeds, $id . ' must name the current-host verification need');
            }
        }

        $expectedIds = ['P01', 'P02', 'P03', 'P04', 'P05', 'P06a'];
        for ($number = 8; $number <= 44; $number++) {
            $expectedIds[] = sprintf('P%02d', $number);
        }

        self::assertSame($expectedIds, array_keys($actualIds));
        self::assertSame(0, $xpath->query('//tr[@data-page-id]/td[normalize-space() = "candidate"]')->length);
        self::assertStringNotContainsString('candidate', $html);
        self::assertStringNotContainsString('等待最终可访问性', $html);
        self::assertStringNotContainsString('须重新执行完整 CI', $html);

        $h2nodes = $xpath->query('//h2');
        self::assertNotFalse($h2nodes);
        $h2 = [];
        foreach ($h2nodes as $node) {
            $h2[] = trim((string) $node->textContent);
        }
        self::assertSame(['Live deviations', 'Page matrix'], $h2);
    }
}
