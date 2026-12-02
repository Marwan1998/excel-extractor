<?php

namespace Tests\Unit;

use App\Services\Pdf\NOCWellExtractor;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

class NOCWellExtractorReportDateTest extends TestCase
{
    public function test_numeric_date_beside_report_number_is_read_from_header(): void
    {
        $extractor = new NOCWellExtractor();
        $date = $this->callPrivate($extractor, 'extractReportDate', [[
            ['y' => 107.8, 'text' => 'Report Number: 36 30/11/2026'],
        ]]);

        self::assertSame('11/30/2026', $date);
    }

    public function test_well_row_date_is_not_treated_as_report_date(): void
    {
        $extractor = new NOCWellExtractor();
        $date = $this->callPrivate($extractor, 'extractReportDate', [[
            ['y' => 260.0, 'text' => '30/11/2026'],
        ]]);

        self::assertNull($date);
    }

    public function test_unreadable_header_date_can_fall_through_to_filename(): void
    {
        $extractor = new NOCWellExtractor();
        $internalDate = $this->callPrivate($extractor, 'extractReportDate', [[
            ['y' => 108.0, 'text' => 'Report Date: 30-Foo-2026'],
        ]]);
        $extractor->setSourceFilePath('/reports/30-11-2026-report.pdf');

        self::assertNull($internalDate);
        self::assertSame('11/30/2026', $this->callPrivate(
            $extractor, 'resolveReportDate', [$internalDate, '/storage/staging/a-hash.pdf']
        ));
    }

    public function test_original_filename_is_used_when_staged_pdf_has_no_date(): void
    {
        $extractor = new NOCWellExtractor();
        $extractor->setSourceFilePath(
            '/reports/30-11-2026-NOC Daily Drilling Report Grouped by Day.pdf'
        );

        $date = $this->callPrivate($extractor, 'resolveReportDate', [
            null, '/storage/staging/a-hash.pdf',
        ]);

        self::assertSame('11/30/2026', $date);
        self::assertTrue($extractor->usedFilenameReportDate());
    }

    public function test_internal_date_remains_preferred_over_filename(): void
    {
        $extractor = new NOCWellExtractor();
        $extractor->setSourceFilePath('/reports/29-11-2026.pdf');

        $date = $this->callPrivate($extractor, 'resolveReportDate', [
            '11/30/2026', '/storage/staging/a-hash.pdf',
        ]);

        self::assertSame('11/30/2026', $date);
        self::assertFalse($extractor->usedFilenameReportDate());
    }

    public function test_first_page_header_date_wins_even_when_later_pages_differ(): void
    {
        $extractor = new NOCWellExtractor();
        $date = $this->callPrivate($extractor, 'firstReportDate', [[
            ['lines' => [['y' => 108.0, 'text' => 'Report Date: 29-Nov-2026']]],
            ['lines' => [['y' => 108.0, 'text' => 'Report Date: 30-Nov-2026']]],
        ]]);

        self::assertSame('11/29/2026', $date);
    }

    public function test_unreadable_internal_and_filename_dates_still_fail(): void
    {
        $extractor = new NOCWellExtractor();
        $this->expectException(RuntimeException::class);

        $this->callPrivate($extractor, 'resolveReportDate', [
            null, '/storage/staging/a-hash.pdf',
        ]);
    }

    private function callPrivate(NOCWellExtractor $extractor, string $name, array $args)
    {
        $method = new ReflectionMethod($extractor, $name);
        $method->setAccessible(true);

        return $method->invokeArgs($extractor, $args);
    }
}
