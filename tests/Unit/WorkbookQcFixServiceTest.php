<?php

namespace Tests\Unit;

use App\Services\ReportAutomation\WorkbookQcFixService;
use Illuminate\Support\Facades\Artisan;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Table;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Tests\TestCase;

class WorkbookQcFixServiceTest extends TestCase
{
    public function test_preview_and_apply_only_strict_date_and_number_fixes(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'qc-fix-source-');
        $events = tempnam(sys_get_temp_dir(), 'qc-fix-events-');
        $ledger = tempnam(sys_get_temp_dir(), 'qc-fix-ledger-');
        $backup = null;
        try {
            $this->writeFixture($source);
            config()->set('report_automation.workbooks.drilling', $source);
            config()->set('report_automation.state.event_log_file', $events);
            config()->set('report_automation.state.ledger_file', $ledger);
            $originalHash = hash_file('sha256', $source);
            $fixer = new WorkbookQcFixService();
            $plan = $fixer->preview('drilling', ['DATE_TYPE', 'NUMBER_TYPE']);

            self::assertSame($originalHash, hash_file('sha256', $source));
            self::assertCount(3, $plan['proposals']);
            self::assertSame(['B2', 'H2', 'I2'], array_column($plan['proposals'], 'cell'));
            $allCodes = \App\Services\ReportAutomation\WorkbookQcFindingFilter::CODES;
            $allPlan = $fixer->preview('drilling', $allCodes);
            self::assertContains('SUMMARY_SHORT', array_column($allPlan['manual_findings'], 'code'));
            try {
                $fixer->apply('drilling', ['DATE_TYPE', 'NUMBER_TYPE'], str_repeat('0', 64));
                self::fail('A stale plan hash should be rejected.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('stale', $exception->getMessage());
            }
            self::assertSame($originalHash, hash_file('sha256', $source));

            $result = $fixer->apply('drilling', ['DATE_TYPE', 'NUMBER_TYPE'], $plan['plan_hash']);
            $backup = $result['backup'];
            self::assertSame(3, $result['fixed_count']);
            self::assertSame($originalHash, hash_file('sha256', $backup));
            $book = IOFactory::load($source);
            try {
                $sheet = $book->getActiveSheet();
                foreach (['B2', 'H2', 'I2'] as $address) {
                    self::assertSame(DataType::TYPE_NUMERIC, $sheet->getCell($address)->getDataType());
                }
                self::assertSame(1234, $sheet->getCell('I2')->getValue());
                self::assertSame('NC115', $sheet->getCell('D2')->getValue());
                self::assertCount(1, $sheet->getTableCollection());
            } finally {
                $book->disconnectWorksheets();
            }
        } finally {
            foreach ([$source, $events, $ledger, $ledger.'.lock', $backup] as $path) {
                if ($path !== null && is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    public function test_apply_rejects_a_workbook_changed_after_preview(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'qc-fix-stale-');
        try {
            $this->writeFixture($source);
            config()->set('report_automation.workbooks.drilling', $source);
            $fixer = new WorkbookQcFixService();
            $plan = $fixer->preview('drilling', ['DATE_TYPE']);

            $book = IOFactory::load($source);
            $book->getActiveSheet()->setCellValue('D2', 'NC186');
            (new Xlsx($book))->save($source);
            $book->disconnectWorksheets();
            $changedHash = hash_file('sha256', $source);

            try {
                $fixer->apply('drilling', ['DATE_TYPE'], $plan['plan_hash']);
                self::fail('A changed workbook should invalidate the preview.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('stale', $exception->getMessage());
            }
            self::assertSame($changedHash, hash_file('sha256', $source));
        } finally {
            if (is_file($source)) {
                unlink($source);
            }
        }
    }

    public function test_command_preview_is_read_only_and_shows_manual_findings(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'qc-fix-command-');
        try {
            $this->writeFixture($source);
            config()->set('report_automation.workbooks.drilling', $source);
            $before = hash_file('sha256', $source);

            self::assertSame(0, Artisan::call('reports:qc:fix', [
                '--type' => 'drilling',
                '--finding-codes' => 'all',
                '--limit' => '2',
            ]));
            $output = Artisan::output();
            self::assertStringContainsString('Plan hash:', $output);
            self::assertStringContainsString('Valid date text: store as an Excel date.', $output);
            self::assertStringContainsString('SUMMARY_SHORT', $output);
            self::assertStringContainsString('Safe automatic fixes: 3', $output);
            self::assertSame($before, hash_file('sha256', $source));
        } finally {
            if (is_file($source)) {
                unlink($source);
            }
        }
    }

    public function test_workover_preview_uses_its_own_date_and_cost_columns(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'qc-fix-workover-');
        try {
            $book = new Spreadsheet();
            $sheet = $book->getActiveSheet();
            $sheet->fromArray(['Report Date', 'Company Name', 'Report Number',
                'Field Name', 'Well Name', 'Rig Name', 'Workover Objective',
                'Start Operation', 'Authorized Cost', 'Cumulative Cost',
                'Summary', 'Day'], null, 'A1');
            $sheet->fromArray([null, 'AOO', 1, 'NC115', 'B1-NC115', 'Rig 1',
                'ESP', null, null, 500, 'Workover operations continued and the well was secured.', null],
                null, 'A2');
            $sheet->getCell('A2')->setValueExplicit('11/03/2026', DataType::TYPE_STRING);
            $sheet->getCell('H2')->setValueExplicit('10/31/2026', DataType::TYPE_STRING);
            $sheet->getCell('I2')->setValueExplicit('150,000', DataType::TYPE_STRING);
            $sheet->addTable(new Table('A1:L2', 'WorkoverData'));
            (new Xlsx($book))->save($source);
            $book->disconnectWorksheets();
            config()->set('report_automation.workbooks.workover', $source);

            $plan = (new WorkbookQcFixService())->preview('workover',
                ['DATE_TYPE', 'NUMBER_TYPE']);
            self::assertSame(['A2', 'H2', 'I2'], array_column($plan['proposals'], 'cell'));
            self::assertSame('d-mmm-yy', $plan['proposals'][0]['format']);
            self::assertSame('mm/dd/yyyy', $plan['proposals'][1]['format']);
        } finally {
            if (is_file($source)) {
                unlink($source);
            }
        }
    }

    public function test_blank_and_dash_in_numeric_columns_become_zero_only(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'qc-fix-blank-');
        $events = tempnam(sys_get_temp_dir(), 'qc-fix-events-');
        $ledger = tempnam(sys_get_temp_dir(), 'qc-fix-ledger-');
        $backup = null;
        try {
            $this->writeFixture($source);
            $book = IOFactory::load($source);
            $sheet = $book->getActiveSheet();
            $sheet->getCell('I2')->setValueExplicit('', DataType::TYPE_STRING);
            $sheet->getCell('J2')->setValueExplicit('-', DataType::TYPE_STRING);
            $sheet->getCell('L2')->setValueExplicit('N/A', DataType::TYPE_STRING);
            $sheet->setCellValue('G2', '-');
            (new Xlsx($book))->save($source);
            $book->disconnectWorksheets();
            config()->set('report_automation.workbooks.drilling', $source);
            config()->set('report_automation.state.event_log_file', $events);
            config()->set('report_automation.state.ledger_file', $ledger);

            $fixer = new WorkbookQcFixService();
            $plan = $fixer->preview('drilling', ['NUMBER_TYPE']);
            self::assertSame(['I2', 'J2'], array_column($plan['proposals'], 'cell'));
            self::assertSame(0, $plan['proposals'][0]['to']);
            self::assertSame(0, $plan['proposals'][1]['to']);
            self::assertSame(DataType::TYPE_NUMERIC, $plan['proposals'][0]['to_type']);
            self::assertStringContainsString('Dash placeholder', $plan['proposals'][1]['reason']);
            self::assertSame(['L2'], array_column($plan['manual_findings'], 'cell'));
            $result = $fixer->apply('drilling', ['NUMBER_TYPE'], $plan['plan_hash']);
            $backup = $result['backup'];
            $book = IOFactory::load($source);
            $sheet = $book->getActiveSheet();
            foreach (['I2', 'J2'] as $address) {
                self::assertSame(0, $sheet->getCell($address)->getValue());
                self::assertSame(DataType::TYPE_NUMERIC, $sheet->getCell($address)->getDataType());
            }
            self::assertSame('N/A', $sheet->getCell('L2')->getValue());
            self::assertSame('-', $sheet->getCell('G2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            foreach ([$source, $events, $ledger, $ledger.'.lock', $backup] as $path) {
                if ($path !== null && is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    public function test_name_variants_preview_and_apply_only_safe_spelling(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'qc-fix-names-');
        $events = tempnam(sys_get_temp_dir(), 'qc-fix-events-');
        $ledger = tempnam(sys_get_temp_dir(), 'qc-fix-ledger-');
        $backup = null;
        try {
            $this->writeFixture($source);
            $book = IOFactory::load($source);
            $sheet = $book->getActiveSheet();
            $sheet->setCellValue('D2', 'NC115 - WSW');
            $sheet->setCellValue('F2', 'APETCO#102');
            $sheet->fromArray(['AOO', 46229, 2, 'NC115-WSW', 'B2-NC115',
                'APETCO/102', 'Drilling', null, 0, 0, 0, 0, 0,
                'Continued operations on the next well without interruption.', null], null, 'A3');
            $sheet->fromArray(['AOO', 46230, 3, 'NC115-WSW', 'B3-NC115',
                'APETCO/102', 'Drilling', null, 0, 0, 0, 0, 0,
                'Continued operations on a further well without interruption.', null], null, 'A4');
            $sheet->getTableCollection()[0]->setRange('A1:O4');
            (new Xlsx($book))->save($source);
            $book->disconnectWorksheets();
            config()->set('report_automation.workbooks.drilling', $source);
            config()->set('report_automation.state.event_log_file', $events);
            config()->set('report_automation.state.ledger_file', $ledger);
            $beforeHash = hash_file('sha256', $source);

            $fixer = new WorkbookQcFixService();
            $plan = $fixer->preview('drilling', ['NAME_VARIANTS']);
            self::assertSame($beforeHash, hash_file('sha256', $source));
            self::assertSame(['D2', 'F2'], array_column($plan['proposals'], 'cell'));
            self::assertSame(['NC115-WSW', 'APETCO/102'],
                array_column($plan['proposals'], 'to'));
            self::assertSame(DataType::TYPE_STRING, $plan['proposals'][0]['to_type']);
            self::assertStringContainsString('most frequent',
                $plan['proposals'][1]['reason']);

            $result = $fixer->apply('drilling', ['NAME_VARIANTS'], $plan['plan_hash']);
            $backup = $result['backup'];
            self::assertSame(2, $result['fixed_count']);
            $book = IOFactory::load($source);
            self::assertSame('NC115-WSW', $book->getActiveSheet()->getCell('D2')->getValue());
            self::assertSame('APETCO/102', $book->getActiveSheet()->getCell('F2')->getValue());
            self::assertSame('B1-NC115', $book->getActiveSheet()->getCell('E2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            foreach ([$source, $events, $ledger, $ledger.'.lock', $backup] as $path) {
                if ($path !== null && is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    public function test_ambiguous_name_variants_are_left_for_manual_review(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'qc-fix-ambiguous-');
        try {
            $this->writeFixture($source);
            $book = IOFactory::load($source);
            $sheet = $book->getActiveSheet();
            $sheet->setCellValue('D2', 'A-B');
            $sheet->fromArray(['AOO', 46229, 2, 'AB', 'B2-NC115', 'Rig 2',
                'Drilling', null, 0, 0, 0, 0, 0,
                'Continued operations on the next well without interruption.', null], null, 'A3');
            (new Xlsx($book))->save($source);
            $book->disconnectWorksheets();
            config()->set('report_automation.workbooks.drilling', $source);

            $plan = (new WorkbookQcFixService())->preview('drilling', ['NAME_VARIANTS']);
            self::assertSame([], $plan['proposals']);
            self::assertSame('NAME_VARIANTS', $plan['manual_findings'][0]['code']);
            self::assertStringContainsString('Punctuation changes',
                $plan['manual_findings'][0]['detail']);
        } finally {
            if (is_file($source)) {
                unlink($source);
            }
        }
    }

    private function writeFixture(string $path): void
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->fromArray(['Company Name', 'Report Date', 'Report Number:', 'Field Name',
            'Well Name', 'Rig Name', 'Well Objective', 'Spud Date', 'Target Depth, ft',
            'Progress Footage', 'Current Depth, ft', 'Authorized Cost',
            'Cumulative Cost', 'Summary', 'Days'], null, 'A1');
        $sheet->fromArray(['AOO', null, 1, 'NC115', 'B1-NC115', 'Rig 1', 'Drilling',
            null, null, 100, 100, 1000, 100,
            'Short', null], null, 'A2');
        $sheet->getCell('B2')->setValueExplicit('11/03/2026', DataType::TYPE_STRING);
        $sheet->getCell('H2')->setValueExplicit('10/31/2026', DataType::TYPE_STRING);
        $sheet->getCell('I2')->setValueExplicit('1,234', DataType::TYPE_STRING);
        $sheet->addTable(new Table('A1:O2', 'DrillingData'));
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
    }
}
