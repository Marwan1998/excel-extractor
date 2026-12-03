<?php

namespace App\Console\Commands;

use App\Services\ReportAutomation\ReportFileDiscovery;
use App\Services\ReportAutomation\ReportStatusStore;
use App\Services\ReportAutomation\WorkbookReportPresence;
use Carbon\Carbon;
use Illuminate\Console\Command;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Throwable;

class MissingReports extends Command
{
    private const COMPANIES = ['AGOCO', 'AOO', 'SOC', 'WOC'];
    private const TYPES = ['drilling', 'workover'];

    protected $signature = 'reports:missing
                            {--days= : Show only the latest N available report dates}
                            {--only : Show only dates missing at least one company in DDR or DWR}
                            {--excel : Export one row per company absent from DDR or DWR}';

    protected $description = 'Show company/date gaps in the configured DDR and DWR workbooks with ledger status for context';

    public function handle(): int
    {
        $daysOption = $this->option('days');
        if ($daysOption !== null && (!ctype_digit((string) $daysOption) || (int) $daysOption < 1)) {
            $this->error('--days must be a positive whole number.');

            return 1;
        }

        $dates = [];
        $aliases = config('report_automation.company_aliases', []);
        $ledgerReports = [];
        $sourceReports = [];
        $undatedPaths = [];
        $sourceFoldersChecked = false;

        foreach ((new ReportStatusStore())->all() as $record) {
            $type = strtolower((string) ($record['report_type'] ?? ''));
            $company = strtoupper((string) ($record['company'] ?? ''));
            $company = strtoupper((string) ($aliases[$company] ?? $company));

            if (!in_array($type, self::TYPES, true) || !in_array($company, self::COMPANIES, true)) {
                continue;
            }

            $timestamp = strtotime((string) ($record['report_date'] ?? ''));
            if ($timestamp === false) {
                continue;
            }

            $date = date('Y-m-d', $timestamp);
            $dates[$date][$type][$company] = true;
            $identity = $this->reportIdentity($record);
            $existing = $ledgerReports[$date][$type][$company][$identity] ?? null;
            if ($existing === null || strcmp((string) ($record['updated_at'] ?? ''),
                (string) ($existing['updated_at'] ?? '')) >= 0) {
                $ledgerReports[$date][$type][$company][$identity] = $record;
            }
        }

        $roots = config('report_automation.roots', []);
        $configuredRoots = array_filter(['drilling', 'workover'], static function (string $type) use ($roots): bool {
            return trim((string) ($roots[$type] ?? '')) !== '';
        });
        if ($configuredRoots !== []) {
            if (count($configuredRoots) !== count(self::TYPES)) {
                $this->warn('Both source folders are needed to use file dates; continuing with workbooks and ledger.');
                $files = [];
            } else {
                try {
                    $files = (new ReportFileDiscovery())->discover();
                    $sourceFoldersChecked = true;
                } catch (Throwable $exception) {
                    $this->warn('Cannot verify source folders: '.$exception->getMessage()
                        .' Continuing with workbooks and ledger.');
                    $files = [];
                }
            }
            foreach ($files as $file) {
                $type = strtolower((string) ($file['report_type'] ?? ''));
                $company = strtoupper((string) ($file['company'] ?? ''));
                $company = strtoupper((string) ($aliases[$company] ?? $company));
                if (!in_array($type, self::TYPES, true) || !in_array($company, self::COMPANIES, true)) {
                    continue;
                }
                $sourceDate = $file['report_date'] ?: $this->inferSourceDate($file);
                $timestamp = strtotime((string) $sourceDate);
                if ($timestamp === false) {
                    $undatedPaths[] = (string) ($file['relative_path'] ?? $file['path'] ?? '');
                    continue;
                }
                $date = date('Y-m-d', $timestamp);
                $dates[$date][$type][$company] = true;
                $sourceReports[$date][$type][$company][$this->reportIdentity($file)] = $file;
            }
        } else {
            $this->warn('Source folders are not configured; dates come from workbooks and ledger only.');
        }

        $fileOnly = 0;
        foreach ($sourceReports as $date => $types) {
            foreach ($types as $type => $companies) {
                foreach ($companies as $company => $reports) {
                    foreach ($reports as $identity => $file) {
                        if (!$this->hasMatchingLedgerRecord(
                            $file, $ledgerReports[$date][$type][$company][$identity] ?? null
                        )) {
                            $fileOnly++;
                        }
                    }
                }
            }
        }
        $qc = [
            'source_mode' => $sourceFoldersChecked ? 'workbooks, ledger, and source folders'
                : 'workbooks and ledger',
            'file_only_reports' => $fileOnly,
            'undated_paths' => $undatedPaths,
        ];
        if ($undatedPaths !== []) {
            $this->warn(count($undatedPaths).' source file(s) have no date recognizable from the filename; review them in the Export QC sheet.');
        }
        if ($fileOnly > 0) {
            $this->info("{$fileOnly} source file(s) have no matching ledger entry or have changed since the ledger entry.");
        }

        try {
            $workbooks = (new WorkbookReportPresence())->read(self::TYPES);
        } catch (Throwable $exception) {
            $this->error('Cannot verify DDR/DWR workbook data: '.$exception->getMessage());
            return 1;
        }
        foreach ($workbooks['dates'] as $date => $_) {
            $dates[$date] = true;
        }
        $qc['invalid_workbook_dates'] = $workbooks['invalid_dates'];
        foreach ($workbooks['invalid_dates'] as $type => $count) {
            if ($count > 0) {
                $this->warn("{$count} {$type} workbook row(s) for the four companies have an unreadable report date.");
            }
        }

        if ($dates === []) {
            $this->info('No dated AGOCO, AOO, SOC, or WOC reports were found in the checked workbooks, ledger, or folders.');

            return $this->exportIfRequested([], $qc);
        }

        krsort($dates);
        if ($daysOption !== null) {
            $dates = array_slice($dates, 0, (int) $daysOption, true);
        }
        ksort($dates);

        $rows = [];
        $excelRows = [];
        $checkedDates = count($dates);
        foreach ($dates as $date => $_) {
            $missingByType = [];
            $statusDetails = [];
            foreach (self::TYPES as $type) {
                $missingByType[$type] = [];
                foreach (self::COMPANIES as $company) {
                    if (isset($workbooks['presence'][$date][$type][$company])) {
                        continue;
                    }
                    $missingByType[$type][] = $company;
                    $ledgerStatus = $this->ledgerStatuses($ledgerReports[$date][$type][$company] ?? []);
                    $excelRows[] = [$date, $type, $company, 'missing_in_workbook', $ledgerStatus];
                    $statusDetails[] = $type.' '.$company.': '.$ledgerStatus;
                }
            }

            if ($this->option('only') && $missingByType['drilling'] === []
                && $missingByType['workover'] === []) {
                continue;
            }

            $row = [date('m/d/Y', strtotime($date))];
            foreach (self::TYPES as $type) {
                $row[] = $missingByType[$type] === []
                    ? 'None' : implode(', ', $missingByType[$type]);
            }
            $row[] = $statusDetails === [] ? 'None' : implode('; ', $statusDetails);

            $rows[] = $row;
        }

        if ($rows === []) {
            $this->info("No missing or unconfirmed company reports in the {$checkedDates} selected report date(s).");
            return $this->exportIfRequested($excelRows, $qc);
        }

        $this->table(['Report Date', 'Missing Drilling', 'Missing Workover', 'Ledger Status'], $rows);
        $this->info('Checked '.$checkedDates.' available report date(s); displayed '.count($rows).'.');

        return $this->exportIfRequested($excelRows, $qc);
    }

    private function exportIfRequested(array $records, array $qc): int
    {
        if (!$this->option('excel')) {
            return 0;
        }

        try {
            $path = $this->exportExcel($records, $qc);
        } catch (Throwable $exception) {
            $this->error('Excel export failed: '.$exception->getMessage());
            return 1;
        }

        $this->info('Excel file: '.$path.' ('.count($records).' company/date gap(s) in DDR or DWR).');
        return 0;
    }

    private function reportIdentity(array $report): string
    {
        $path = ltrim(str_replace('\\', '/', trim((string) ($report['relative_path'] ?? ''))), '/');

        return $path !== '' ? strtolower($path)
            : 'fingerprint:'.(string) ($report['fingerprint'] ?? '');
    }

    private function hasMatchingLedgerRecord(array $file, ?array $record): bool
    {
        if ($record === null) {
            return false;
        }

        $fileModified = (string) ($file['modified_at'] ?? '');
        $recordModified = (string) ($record['modified_at'] ?? '');

        return $fileModified === '' || $recordModified === '' || $fileModified === $recordModified;
    }

    private function ledgerStatuses(array $ledger): string
    {
        if ($ledger === []) {
            return 'not_in_ledger';
        }

        $statuses = [];
        foreach ($ledger as $record) {
            $status = strtolower(trim((string) ($record['status'] ?? '')));
            $statuses[$status !== '' ? $status : 'unknown'] = true;
        }
        ksort($statuses);

        return implode(', ', array_keys($statuses));
    }

    private function inferSourceDate(array $file): ?string
    {
        $relativePath = (string) ($file['relative_path'] ?? '');
        $parts = explode('/', $relativePath);
        if (count($parts) < 4 || !preg_match('/^\d{4}$/', $parts[1])) {
            return null;
        }
        $year = (int) $parts[1];
        if (!preg_match('/^([A-Za-z]+)[\s_-]+\d{4}$/', $parts[2], $folder)) {
            return null;
        }
        $months = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4,
            'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8,
            'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
        $month = $months[strtolower(substr($folder[1], 0, 3))] ?? null;
        if ($month === null || (int) substr($parts[2], -4) !== $year) {
            return null;
        }
        $filename = pathinfo(end($parts), PATHINFO_FILENAME);
        if (preg_match('/\b(19|20)\d{2}\b/', $filename, $explicitYear)
            && (int) $explicitYear[0] !== $year) {
            return null;
        }
        $monthName = preg_quote(substr($folder[1], 0, 3), '/');
        $day = null;
        if (preg_match('/\b'.$monthName.'[a-z]*[\s,._-]*(\d{1,2})\b/i', $filename, $match)) {
            $day = (int) $match[1];
        } elseif (preg_match('/\b(\d{1,2})[\s,._-]*'.$monthName.'[a-z]*\b/i', $filename, $match)) {
            $day = (int) $match[1];
        }
        if ($day === null || !checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%02d/%02d/%04d', $month, $day, $year);
    }

    private function exportExcel(array $records, array $qc): string
    {
        $directory = (string) config('report_automation.state.exports_directory',
            storage_path('app/report-automation/exports'));
        if ($directory === '' || (!is_dir($directory)
            && !mkdir($directory, 0775, true) && !is_dir($directory))) {
            throw new RuntimeException("Cannot create Excel export directory: {$directory}");
        }

        $base = 'ddr_dwr_missings_reports_'.Carbon::now('Africa/Tripoli')->format('Y-m-d');
        $path = rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$base.'.xlsx';
        for ($suffix = 2; file_exists($path); $suffix++) {
            $path = rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR
                .$base.'_'.$suffix.'.xlsx';
        }

        $book = new Spreadsheet();
        try {
            $sheet = $book->getActiveSheet();
            $sheet->setTitle('Missing Reports');
            $sheet->fromArray(['Report Date', 'Type', 'Company', 'Workbook Status', 'Ledger Status'], null, 'A1');
            foreach ($records as $index => [$date, $type, $company, $workbookStatus, $ledgerStatus]) {
                $row = $index + 2;
                $sheet->getCell('A'.$row)->setValueExplicit(
                    ExcelDate::PHPToExcel(new \DateTimeImmutable($date)),
                    DataType::TYPE_NUMERIC
                );
                $sheet->getCell('B'.$row)->setValueExplicit($type, DataType::TYPE_STRING);
                $sheet->getCell('C'.$row)->setValueExplicit($company, DataType::TYPE_STRING);
                $sheet->getCell('D'.$row)->setValueExplicit($workbookStatus, DataType::TYPE_STRING);
                $sheet->getCell('E'.$row)->setValueExplicit($ledgerStatus, DataType::TYPE_STRING);
            }
            if ($records !== []) {
                $sheet->getStyle('A2:A'.(count($records) + 1))
                    ->getNumberFormat()->setFormatCode('mm/dd/yyyy');
            }
            $sheet->getStyle('A1:E1')->getFont()->setBold(true);
            $sheet->getColumnDimension('A')->setWidth(16);
            $sheet->getColumnDimension('B')->setWidth(15);
            $sheet->getColumnDimension('C')->setWidth(18);
            $sheet->getColumnDimension('D')->setWidth(23);
            $sheet->getColumnDimension('E')->setWidth(23);
            $sheet->freezePane('A2');
            $sheet->setAutoFilter('A1:E'.max(1, count($records) + 1));
            $check = $book->createSheet();
            $check->setTitle('Export QC');
            $check->fromArray([
                ['Generated at (Tripoli)', Carbon::now('Africa/Tripoli')->format('Y-m-d H:i:s')],
                ['Sources checked', $qc['source_mode']],
                ['Files without matching ledger entry', ''],
                ['Source files with unrecognized date', ''],
                ['DDR rows with unreadable date', ''],
                ['DWR rows with unreadable date', ''],
                ['Workbook status meaning', 'missing_in_workbook means no matching company and report date row exists in the configured DDR/DWR workbook.'],
                ['Ledger status meaning', 'The ledger status is diagnostic only and does not override workbook row presence. not_in_ledger means no dated matching ledger entry.'],
                ['Snapshot', 'This export shows workbook and ledger state at generation time, not a live view.'],
            ], null, 'A1');
            $check->getCell('B3')->setValue($qc['file_only_reports']);
            $check->getCell('B4')->setValue(count($qc['undated_paths']));
            $check->getCell('B5')->setValue($qc['invalid_workbook_dates']['drilling'] ?? 0);
            $check->getCell('B6')->setValue($qc['invalid_workbook_dates']['workover'] ?? 0);
            if ($qc['undated_paths'] !== []) {
                $check->setCellValue('A11', 'Undated source files to review');
                foreach ($qc['undated_paths'] as $index => $undatedPath) {
                    $check->setCellValue('A'.($index + 12), $undatedPath);
                }
            }
            $check->getColumnDimension('A')->setWidth(38);
            $check->getColumnDimension('B')->setWidth(100);
            $book->setActiveSheetIndex(0);
            (new Xlsx($book))->save($path);
        } finally {
            $book->disconnectWorksheets();
        }

        return $path;
    }
}
