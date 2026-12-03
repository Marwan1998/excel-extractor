<?php

namespace Tests\Unit;

use App\Services\ReportAutomation\WorkbookExtractionQualityCheck;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class WorkbookExtractionQualityCheckTest extends TestCase
{
    public function test_new_duplicate_is_reported_without_changing_either_workbook(): void
    {
        $baseline = tempnam(sys_get_temp_dir(), 'qc-before-');
        $candidate = tempnam(sys_get_temp_dir(), 'qc-after-');
        $report = null;
        try {
            $this->writeWorkbook($baseline, false);
            $this->writeWorkbook($candidate, true);
            $baselineHash = hash_file('sha256', $baseline);
            $candidateHash = hash_file('sha256', $candidate);

            $result = (new WorkbookExtractionQualityCheck())->check(
                'drilling', $baseline, $candidate
            );
            $report = $result['report'];

            self::assertGreaterThan(0, $result['finding_count']);
            self::assertArrayHasKey('DUPLICATE_ROW', $result['findings_by_code']);
            self::assertArrayNotHasKey('TABLE_MISSING', $result['findings_by_code']);
            self::assertFileExists($report);
            self::assertSame($baselineHash, hash_file('sha256', $baseline));
            self::assertSame($candidateHash, hash_file('sha256', $candidate));
        } finally {
            if ($report !== null && is_file($report)) {
                unlink($report);
            }
            if (is_file($baseline)) {
                unlink($baseline);
            }
            if (is_file($candidate)) {
                unlink($candidate);
            }
        }
    }

    private function writeWorkbook(string $path, bool $withDuplicate): void
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->fromArray(['Company Name', 'Report Date', 'Report Number:', 'Field Name',
            'Well Name', 'Rig Name', 'Well Objective', 'Spud Date', 'Target Depth, ft',
            'Progress Footage', 'Current Depth, ft', 'Authorized Cost',
            'Cumulative Cost', 'Summary', 'Days'], null, 'A1');
        $date = ExcelDate::PHPToExcel(new \DateTime('2026-01-01'));
        $row = ['AOO', $date, 1, 'NC115', 'B1-NC115', 'Rig 1', 'Drilling',
            $date, 1000, 100, 100, 1000, 100,
            'Drilling continued with normal operations and circulation.', null];
        $sheet->fromArray($row, null, 'A2');
        if ($withDuplicate) {
            $sheet->fromArray($row, null, 'A3');
        }
        $lastRow = $withDuplicate ? 3 : 2;
        $sheet->getStyle("B2:B{$lastRow}")->getNumberFormat()->setFormatCode('m/d/yyyy');
        $sheet->getStyle("H2:H{$lastRow}")->getNumberFormat()->setFormatCode('m/d/yyyy');
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
    }
}
