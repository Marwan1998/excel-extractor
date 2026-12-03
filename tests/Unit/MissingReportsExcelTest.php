<?php

namespace Tests\Unit;

use App\Services\ReportAutomation\ReportStatusStore;
use Illuminate\Support\Facades\Artisan;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class MissingReportsExcelTest extends TestCase
{
    public function test_excel_export_has_one_sorted_row_per_missing_company_and_preserves_prior_export(): void
    {
        $ledger = tempnam(sys_get_temp_dir(), 'missing-ledger-');
        $events = tempnam(sys_get_temp_dir(), 'missing-events-');
        $directory = sys_get_temp_dir().'/missing-exports-'.bin2hex(random_bytes(6));
        $workbookDirectory = sys_get_temp_dir().'/missing-workbooks-'.bin2hex(random_bytes(6));
        $exports = [];
        try {
            config()->set('report_automation.state.ledger_file', $ledger);
            config()->set('report_automation.state.event_log_file', $events);
            config()->set('report_automation.state.exports_directory', $directory);
            config()->set('report_automation.roots', []);
            $this->configureWorkbooks($workbookDirectory,
                [['2026-01-01', 'AGOCO'], ['2026-01-03', 'Sirte Oil Company']],
                [['2026-01-01', 'AKAKUS Oil Operations'], ['2026-01-03', 'WAHA Oil Company']]);
            $store = new ReportStatusStore();
            $this->addReport($store, 'first-drilling', '2026-01-01', 'drilling', 'AGOCO');
            $this->addReport($store, 'first-workover', '2026-01-01', 'workover', 'AOO');
            $this->addReport($store, 'last-drilling', '2026-01-03', 'drilling', 'SOC');
            $this->addReport($store, 'last-workover', '2026-01-03', 'workover', 'WAHA');

            self::assertSame(0, Artisan::call('reports:missing', [
                '--days' => '1',
                '--excel' => true,
            ]));
            $exports[] = $this->exportPathFromOutput();
            self::assertMatchesRegularExpression(
                '~ddr_dwr_missings_reports_\d{4}-\d{2}-\d{2}\.xlsx$~',
                $exports[0]
            );
            $book = IOFactory::load($exports[0]);
            try {
                $sheet = $book->getActiveSheet();
                self::assertSame(['Report Date', 'Type', 'Company', 'Workbook Status', 'Ledger Status'],
                    $sheet->rangeToArray('A1:E1', null, false, false)[0]);
                self::assertSame(7, $sheet->getHighestDataRow());
                self::assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('A2')->getDataType());
                self::assertSame('2026-01-03', ExcelDate::excelToDateTimeObject(
                    $sheet->getCell('A2')->getValue())->format('Y-m-d'));
                self::assertSame(['drilling', 'AGOCO'],
                    $sheet->rangeToArray('B2:C2', null, false, false)[0]);
                self::assertSame('missing_in_workbook', $sheet->getCell('D2')->getValue());
                self::assertSame('not_in_ledger', $sheet->getCell('E2')->getValue());
                self::assertSame(['workover', 'SOC'],
                    $sheet->rangeToArray('B7:C7', null, false, false)[0]);
            } finally {
                $book->disconnectWorksheets();
            }

            self::assertSame(0, Artisan::call('reports:missing', [
                '--only' => true,
                '--excel' => true,
            ]));
            $exports[] = $this->exportPathFromOutput();
            self::assertNotSame($exports[0], $exports[1]);
            self::assertFileExists($exports[0]);
            self::assertFileExists($exports[1]);
            $book = IOFactory::load($exports[1]);
            try {
                $sheet = $book->getActiveSheet();
                self::assertSame(13, $sheet->getHighestDataRow());
                self::assertSame('2026-01-01', ExcelDate::excelToDateTimeObject(
                    $sheet->getCell('A2')->getValue())->format('Y-m-d'));
                self::assertSame('2026-01-03', ExcelDate::excelToDateTimeObject(
                    $sheet->getCell('A8')->getValue())->format('Y-m-d'));
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            $this->removeWorkbooks($workbookDirectory);
            foreach (array_merge($exports, [$ledger, $events, $ledger.'.lock']) as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    public function test_excel_export_with_no_dated_reports_contains_headers_only(): void
    {
        $ledger = tempnam(sys_get_temp_dir(), 'missing-empty-ledger-');
        $events = tempnam(sys_get_temp_dir(), 'missing-empty-events-');
        $directory = sys_get_temp_dir().'/missing-empty-'.bin2hex(random_bytes(6));
        $workbookDirectory = sys_get_temp_dir().'/missing-workbooks-'.bin2hex(random_bytes(6));
        $export = null;
        try {
            config()->set('report_automation.state.ledger_file', $ledger);
            config()->set('report_automation.state.event_log_file', $events);
            config()->set('report_automation.state.exports_directory', $directory);
            config()->set('report_automation.roots', []);
            $this->configureWorkbooks($workbookDirectory, [], []);
            self::assertSame(0, Artisan::call('reports:missing', ['--excel' => true]));
            $export = $this->exportPathFromOutput();
            $book = IOFactory::load($export);
            try {
                self::assertSame(1, $book->getActiveSheet()->getHighestDataRow());
                self::assertSame(['Report Date', 'Type', 'Company', 'Workbook Status', 'Ledger Status'],
                    $book->getActiveSheet()->rangeToArray('A1:E1', null, false, false)[0]);
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            $this->removeWorkbooks($workbookDirectory);
            foreach ([$export, $ledger, $events, $ledger.'.lock'] as $path) {
                if ($path !== null && is_file($path)) {
                    unlink($path);
                }
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    public function test_workbook_rows_take_priority_over_source_files_and_failed_ledger_status(): void
    {
        $ledger = tempnam(sys_get_temp_dir(), 'missing-ledger-');
        $events = tempnam(sys_get_temp_dir(), 'missing-events-');
        $base = sys_get_temp_dir().'/missing-source-'.bin2hex(random_bytes(6));
        $drilling = $base.'/drilling';
        $workover = $base.'/workover';
        $sourceDirectory = $drilling.'/AOO/2026/Jan-2026';
        $source = $sourceDirectory.'/NOC DDR Jan. 07, 2026..pdf';
        $workoverDirectory = $workover.'/AOO/2026/Jan-2026';
        $workoverSource = $workoverDirectory.'/NOC WOV Jan, 07, 2026.pdf';
        $workbookDirectory = $base.'/workbooks';
        $export = null;
        try {
            mkdir($sourceDirectory, 0775, true);
            mkdir($workoverDirectory, 0775, true);
            file_put_contents($source, 'test fixture');
            file_put_contents($workoverSource, 'test fixture');
            config()->set('report_automation.state.ledger_file', $ledger);
            config()->set('report_automation.state.event_log_file', $events);
            config()->set('report_automation.state.exports_directory', $base.'/exports');
            config()->set('report_automation.roots', [
                'drilling' => $drilling,
                'workover' => $workover,
            ]);
            $this->configureWorkbooks($workbookDirectory,
                [['2026-01-07', 'AGOCO'], ['2026-01-07', 'AKAKUS Oil Operations'],
                    ['2026-01-07', 'Sirte Oil Company']],
                [['2026-01-07', 'AGOCO'], ['2026-01-07', 'AKAKUS Oil Operations'],
                    ['2026-01-07', 'Sirte Oil Company']]);
            $store = new ReportStatusStore();
            foreach (['AGOCO', 'SOC'] as $company) {
                $this->addReport($store, 'drilling-'.$company, '2026-01-07', 'drilling', $company);
            }
            foreach (['AGOCO', 'SOC'] as $company) {
                $this->addReport($store, 'workover-'.$company, '2026-01-07', 'workover', $company);
            }
            $this->addReport($store, 'drilling-AOO', '2026-01-07', 'drilling', 'AOO',
                ReportStatusStore::STATUS_FAILED);
            $this->addReport($store, 'workover-AOO', '2026-01-07', 'workover', 'AOO',
                ReportStatusStore::STATUS_WAITING);

            self::assertSame(0, Artisan::call('reports:missing', ['--excel' => true]));
            $export = $this->exportPathFromOutput();
            $book = IOFactory::load($export);
            try {
                $sheet = $book->getActiveSheet();
                self::assertSame(3, $sheet->getHighestDataRow());
                self::assertSame(['drilling', 'WOC', 'missing_in_workbook', 'not_in_ledger'],
                    $sheet->rangeToArray('B2:E2', null, false, false)[0]);
                self::assertSame(['workover', 'WOC', 'missing_in_workbook', 'not_in_ledger'],
                    $sheet->rangeToArray('B3:E3', null, false, false)[0]);
                self::assertSame(2, $book->getSheetByName('Export QC')->getCell('B3')->getValue());
                self::assertSame(0, $book->getSheetByName('Export QC')->getCell('B4')->getValue());
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            $this->removeWorkbooks($workbookDirectory);
            foreach ([$export, $source, $workoverSource, $ledger, $events, $ledger.'.lock'] as $path) {
                if ($path !== null && is_file($path)) {
                    unlink($path);
                }
            }
            foreach ([$base.'/exports', $sourceDirectory, dirname($sourceDirectory),
                dirname(dirname($sourceDirectory)), $drilling, $workoverDirectory,
                dirname($workoverDirectory), dirname(dirname($workoverDirectory)),
                $workover, $base] as $directory) {
                if (is_dir($directory)) {
                    rmdir($directory);
                }
            }
        }
    }

    public function test_unfinished_and_empty_ledger_statuses_are_flagged_but_completed_and_baselined_are_not(): void
    {
        $ledger = tempnam(sys_get_temp_dir(), 'missing-status-ledger-');
        $events = tempnam(sys_get_temp_dir(), 'missing-status-events-');
        $directory = sys_get_temp_dir().'/missing-status-'.bin2hex(random_bytes(6));
        $workbookDirectory = sys_get_temp_dir().'/missing-workbooks-'.bin2hex(random_bytes(6));
        $export = null;
        try {
            config()->set('report_automation.state.ledger_file', $ledger);
            config()->set('report_automation.state.event_log_file', $events);
            config()->set('report_automation.state.exports_directory', $directory);
            config()->set('report_automation.roots', []);
            $this->configureWorkbooks($workbookDirectory,
                [['2026-01-07', 'AGOCO'], ['2026-01-07', 'Sirte Oil Company']],
                [['2026-01-07', 'Sirte Oil Company']]);
            $store = new ReportStatusStore();
            $this->addReport($store, 'd-agoco', '2026-01-07', 'drilling', 'AGOCO');
            $this->addReport($store, 'd-aoo', '2026-01-07', 'drilling', 'AOO', ReportStatusStore::STATUS_FAILED);
            $this->addReport($store, 'd-aoo-completed', '2026-01-07', 'drilling', 'AOO');
            $store->record('d-soc-old', ReportStatusStore::STATUS_FAILED, [
                'report_date' => '2026-01-07', 'report_type' => 'drilling',
                'company' => 'SOC', 'relative_path' => 'SOC/2026/Jan-2026/report.docx',
            ]);
            $store->record('d-soc-new', ReportStatusStore::STATUS_BASELINED, [
                'report_date' => '2026-01-07', 'report_type' => 'drilling',
                'company' => 'SOC', 'relative_path' => 'SOC/2026/Jan-2026/report.docx',
            ]);
            $this->addReport($store, 'w-agoco', '2026-01-07', 'workover', 'AGOCO', ReportStatusStore::STATUS_WAITING);
            $this->addReport($store, 'w-aoo', '2026-01-07', 'workover', 'AOO', ReportStatusStore::STATUS_EMPTY);
            $this->addReport($store, 'w-soc', '2026-01-07', 'workover', 'SOC');

            self::assertSame(0, Artisan::call('reports:missing', ['--only' => true, '--excel' => true]));
            $terminal = Artisan::output();
            self::assertStringContainsString('drilling AOO: completed, failed', $terminal);
            self::assertStringContainsString('workover AGOCO: waiting', $terminal);
            self::assertSame(1, preg_match('/Excel file: (.+\.xlsx) \(/', $terminal, $match));
            $export = $match[1];
            $book = IOFactory::load($export);
            try {
                $sheet = $book->getActiveSheet();
                self::assertSame(6, $sheet->getHighestDataRow());
                self::assertSame(['drilling', 'AOO', 'missing_in_workbook', 'completed, failed'],
                    $sheet->rangeToArray('B2:E2', null, false, false)[0]);
                self::assertSame(['drilling', 'WOC', 'missing_in_workbook', 'not_in_ledger'],
                    $sheet->rangeToArray('B3:E3', null, false, false)[0]);
                self::assertSame(['workover', 'AGOCO', 'missing_in_workbook', 'waiting'],
                    $sheet->rangeToArray('B4:E4', null, false, false)[0]);
                self::assertSame(['workover', 'AOO', 'missing_in_workbook', 'empty'],
                    $sheet->rangeToArray('B5:E5', null, false, false)[0]);
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            $this->removeWorkbooks($workbookDirectory);
            foreach ([$export, $ledger, $events, $ledger.'.lock'] as $path) {
                if ($path !== null && is_file($path)) {
                    unlink($path);
                }
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    private function addReport(
        ReportStatusStore $store,
        string $fingerprint,
        string $date,
        string $type,
        string $company,
        string $status = ReportStatusStore::STATUS_COMPLETED
    ): void {
        $store->record($fingerprint, $status, [
            'report_date' => $date,
            'report_type' => $type,
            'company' => $company,
        ]);
    }

    private function exportPathFromOutput(): string
    {
        self::assertSame(1, preg_match('/Excel file: (.+\.xlsx) \(/', Artisan::output(), $match));
        return $match[1];
    }

    private function configureWorkbooks(string $directory, array $drilling, array $workover): void
    {
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
        foreach (['drilling' => $drilling, 'workover' => $workover] as $type => $rows) {
            $book = new Spreadsheet();
            try {
                $sheet = $book->getActiveSheet();
                $sheet->setTitle($type === 'drilling' ? 'DDR' : 'events');
                $sheet->fromArray($type === 'drilling'
                    ? ['Company Name', 'Report Date'] : ['Report Date', 'Company Name'], null, 'A1');
                foreach ($rows as $index => [$date, $company]) {
                    $excelDate = ExcelDate::PHPToExcel(new \DateTimeImmutable($date));
                    $row = $index + 2;
                    if ($type === 'drilling') {
                        $sheet->setCellValue('A'.$row, $company);
                        $sheet->setCellValue('B'.$row, $excelDate);
                    } else {
                        $sheet->setCellValue('A'.$row, $excelDate);
                        $sheet->setCellValue('B'.$row, $company);
                    }
                }
                (new Xlsx($book))->save($directory.'/'.$type.'.xlsx');
            } finally {
                $book->disconnectWorksheets();
            }
            config()->set("report_automation.workbooks.{$type}", $directory.'/'.$type.'.xlsx');
        }
    }

    private function removeWorkbooks(string $directory): void
    {
        foreach (['drilling', 'workover'] as $type) {
            $file = $directory.'/'.$type.'.xlsx';
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
}
