<?php

namespace Tests\Unit;

use App\Services\ReportAutomation\WorkbookAdvancedQualityChecker;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Table;
use PHPUnit\Framework\TestCase;

class WorkbookAdvancedQualityCheckerTest extends TestCase
{
    public function test_all_groups_find_review_candidates_without_modifying_cells(): void
    {
        $book = $this->drillingBook();
        $sheet = $book->getActiveSheet();
        $before = $sheet->getCell('K7')->getValue();
        $findings = (new WorkbookAdvancedQualityChecker())->check($sheet, 'drilling',
            WorkbookAdvancedQualityChecker::GROUPS);
        $codes = array_column($findings, 'code');

        foreach (['DUPLICATE_ROW', 'DUPLICATE_WELL_DAY', 'WELL_FIELD_CHANGE',
            'WELL_START_CHANGE', 'FOOTAGE_MISMATCH', 'DEPTH_DECREASE',
            'COST_DECREASE', 'SUMMARY_MISSING', 'SUMMARY_REPEATED'] as $code) {
            self::assertContains($code, $codes);
        }
        self::assertNotContains('TABLE_RANGE', $codes);
        self::assertSame($before, $sheet->getCell('K7')->getValue());
        $book->disconnectWorksheets();
    }

    public function test_selected_group_does_not_run_other_checks(): void
    {
        $book = $this->drillingBook();
        $findings = (new WorkbookAdvancedQualityChecker())->check($book->getActiveSheet(),
            'drilling', ['duplicates']);
        self::assertNotEmpty($findings);
        self::assertSame(['duplicates'], array_values(array_unique(array_column($findings, 'group'))));
        $book->disconnectWorksheets();
    }

    public function test_integrity_reports_missing_table_and_wrong_header(): void
    {
        $book = $this->drillingBook(false);
        $book->getActiveSheet()->setCellValue('A1', 'Wrong header');
        $findings = (new WorkbookAdvancedQualityChecker())->check($book->getActiveSheet(),
            'drilling', ['integrity']);
        self::assertContains('HEADER_MISMATCH', array_column($findings, 'code'));
        self::assertContains('TABLE_MISSING', array_column($findings, 'code'));
        $book->disconnectWorksheets();
    }

    public function test_integrity_reports_rows_outside_table(): void
    {
        $book = $this->drillingBook(false);
        $book->getActiveSheet()->addTable(new Table('A1:O5', 'TestTable'));
        $findings = (new WorkbookAdvancedQualityChecker())->check($book->getActiveSheet(),
            'drilling', ['integrity']);
        self::assertContains('TABLE_RANGE', array_column($findings, 'code'), json_encode($findings));
        $book->disconnectWorksheets();
    }

    public function test_integrity_reports_blank_rows_inside_table(): void
    {
        $book = $this->drillingBook();
        $sheet = $book->getActiveSheet();
        foreach (range('A', 'O') as $column) {
            $sheet->getCell($column.'4')->setValue(null);
        }
        $findings = (new WorkbookAdvancedQualityChecker())->check($sheet, 'drilling', ['integrity']);
        self::assertContains('TABLE_EMPTY_ROWS', array_column($findings, 'code'));
        $book->disconnectWorksheets();
    }

    public function test_workover_trends_use_workover_columns(): void
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->fromArray(['Report Date', 'Company Name', 'Report Number', 'Field Name',
            'Well Name', 'Rig Name', 'Workover Objective', 'Start Operation',
            'Authorized Cost', 'Cumulative Cost', 'Summary', 'Day'], null, 'A1');
        $jan1 = ExcelDate::PHPToExcel(new \DateTime('2026-01-01'));
        $jan2 = ExcelDate::PHPToExcel(new \DateTime('2026-01-02'));
        $long = 'Continued tubing operations and secured the well overnight.';
        $sheet->fromArray([
            [$jan1, 'AOO', 1, 'NC115', 'B1-NC115', 'Rig 1', 'ESP', $jan1, 1000, 100, $long, null],
            [$jan2, 'AOO', 2, 'NC115', 'B1-NC115', 'Rig 1', 'ESP', $jan1, 1000, 80, $long, null],
        ], null, 'A2');
        $sheet->getStyle('A2:A3')->getNumberFormat()->setFormatCode('m/d/yyyy');
        $sheet->getStyle('H2:H3')->getNumberFormat()->setFormatCode('m/d/yyyy');
        $sheet->addTable(new Table('A1:L3', 'WorkoverTable'));
        $findings = (new WorkbookAdvancedQualityChecker())->check($sheet, 'workover',
            ['integrity', 'trends', 'summary']);
        self::assertContains('COST_DECREASE', array_column($findings, 'code'));
        self::assertContains('SUMMARY_REPEATED', array_column($findings, 'code'));
        self::assertNotContains('TABLE_MISSING', array_column($findings, 'code'));
        $book->disconnectWorksheets();
    }

    private function drillingBook(bool $withTable = true): Spreadsheet
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('DDR');
        $sheet->fromArray(['Company Name', 'Report Date', 'Report Number:', 'Field Name',
            'Well Name', 'Rig Name', 'Well Objective', 'Spud Date', 'Target Depth, ft',
            'Progress Footage', 'Current Depth, ft', 'Authorized Cost',
            'Cumulative Cost', 'Summary', 'Days'], null, 'A1');
        $jan1 = ExcelDate::PHPToExcel(new \DateTime('2026-01-01'));
        $jan2 = ExcelDate::PHPToExcel(new \DateTime('2026-01-02'));
        $jan3 = ExcelDate::PHPToExcel(new \DateTime('2026-01-03'));
        $jan4 = ExcelDate::PHPToExcel(new \DateTime('2026-01-04'));
        $jan5 = ExcelDate::PHPToExcel(new \DateTime('2026-01-05'));
        $long = 'Drilling continued with normal operations and circulation.';
        $rows = [
            ['AOO', $jan1, 1, 'NC115', 'B1-NC115', 'Rig 1', 'Drilling', $jan1, 1000, 100, 100, 1000, 100, $long, null],
            ['AOO', $jan1, 1, 'NC115', 'B1-NC115', 'Rig 1', 'Drilling', $jan1, 1000, 100, 100, 1000, 100, $long, null],
            ['AOO', $jan1, 1, 'NC115', 'B1-NC115', 'Rig 1', 'Drilling', $jan1, 1000, 100, 100, 1000, 100, 'Different same-day report with operational notes.', null],
            ['AOO', $jan2, 2, 'NC186', 'B1-NC115', 'Rig 1', 'Drilling', $jan2, 1000, 10, 90, 1000, 80, $long, null],
            ['AOO', $jan3, 3, 'NC186', 'B1-NC115', 'Rig 1', 'Drilling', $jan2, 1000, 10, 220, 1000, 150, $long, null],
            ['AOO', $jan4, 4, 'NC186', 'B1-NC115', 'Rig 1', 'Drilling', $jan2, 1000, 10, 150, 1000, 120, $long, null],
            ['AOO', $jan5, 5, 'NC186', 'B1-NC115', 'Rig 1', 'Drilling', $jan2, 1000, 10, 150, 1000, 120, null, null],
        ];
        $sheet->fromArray($rows, null, 'A2');
        $sheet->getStyle('B2:B8')->getNumberFormat()->setFormatCode('m/d/yyyy');
        $sheet->getStyle('H2:H8')->getNumberFormat()->setFormatCode('m/d/yyyy');
        if ($withTable) {
            $sheet->addTable(new Table('A1:O8', 'TestTable'));
        }
        return $book;
    }
}
