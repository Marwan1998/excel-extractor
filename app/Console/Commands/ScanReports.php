<?php

namespace App\Console\Commands;

use App\Services\ReportAutomation\ReportFileDiscovery;
use App\Services\ReportAutomation\ReportProcessor;
use App\Services\ReportAutomation\ReportQcRunSummary;
use App\Services\ReportAutomation\ReportStatusStore;
use Carbon\Carbon;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class ScanReports extends Command
{
    protected $signature = 'reports:scan
                            {--dry-run : Discover files without processing them}
                            {--limit=0 : Maximum number of discovered files to inspect}
                            {--exclude= : Exclude one status from per-file terminal output}
                            {--exclude-prev-months : Exclude report folders before the current month}
                            {--qc : Check committed data against the previous workbook; never blocks insertion; off by default}
                            {--force : Run even when automation is disabled}';

    protected $description = 'Discover and process new drilling and workover reports';

    public function handle(): int
    {
        if (!config('report_automation.enabled') && !$this->option('force')) {
            $this->info('Report automation is disabled. Set REPORT_AUTOMATION_ENABLED=true to enable it.');

            return 0;
        }

        $statusStore = new ReportStatusStore();
        $lock = $this->acquireRunLock();

        if ($lock === null) {
            $this->info('Another report automation scan is already running.');

            return 0;
        }

        try {
            $statusStore->appendEvent('scan_started', ['dry_run' => (bool) $this->option('dry-run')]);
            $minimumMonth = null;

            if ($this->option('exclude-prev-months')) {
                $minimumMonth = Carbon::now()->startOfMonth();
                $this->displayExcludedMonths($minimumMonth);
            }

            $reports = (new ReportFileDiscovery(null, null, null, null, false, $minimumMonth))->discover();
            $limit = max(0, (int) $this->option('limit'));

            if ($limit > 0) {
                $reports = array_slice($reports, 0, $limit);
            }

            $processor = new ReportProcessor(null, $statusStore, null, null, null,
                (bool) $this->option('qc'));

            if ($this->option('dry-run')) {
                $this->displayDiscoveredReports($reports, $processor);
                $statusStore->appendEvent('scan_completed', [
                    'dry_run' => true,
                    'discovered' => count($reports),
                ]);

                return 0;
            }

            $runSummary = [];
            $qcEnabled = (bool) $this->option('qc');
            $qcSummary = new ReportQcRunSummary();
            $excludedStatus = strtolower(trim((string) $this->option('exclude')));

            foreach ($reports as $report) {
                $result = $processor->process($report);
                $status = $result['status'] ?? 'unknown';
                $runSummary[$status] = ($runSummary[$status] ?? 0) + 1;
                if ($qcEnabled) {
                    $qcSummary->record($report, $result);
                }


                if ($excludedStatus === '' || strtolower($status) !== $excludedStatus) {
                    $this->line(sprintf(
                        '[%s] %s',
                        strtoupper($status),
                        $report['relative_path']
                    ));
                }
                if ($this->option('qc') && isset($result['qc'])) {
                    $this->line('  QC: '.$result['qc']['finding_count']
                        .' new finding(s); '.$result['qc']['report']);
                }
                if ($this->option('qc') && isset($result['qc_error'])) {
                    $this->warn('  QC failed after insertion: '.$result['qc_error']);
                }
                if ($this->option('qc') && isset($result['qc_log_error'])) {
                    $this->warn('  QC event could not be logged: '.$result['qc_log_error']);
                }
            }

            ksort($runSummary);


            $statusStore->appendEvent('scan_completed', [
                'dry_run' => false,
                'discovered' => count($reports),
                'summary' => $runSummary,
            ]);

            $this->info('Extraction results');
            $this->displaySummary($runSummary, count($reports));
            $this->displayQcSummary($qcEnabled, $qcSummary->summary());
            try {
                $statusStore->appendEvent('scan_qc_completed', [
                    'enabled' => $qcEnabled,
                ] + $qcSummary->summary());
            } catch (Throwable $exception) {
                $this->warn('QC summary could not be logged: '.$exception->getMessage());
            }

            return ($runSummary[ReportStatusStore::STATUS_FAILED] ?? 0) > 0 ? 1 : 0;
        } catch (Throwable $exception) {
            $statusStore->appendEvent('scan_failed', ['error' => $exception->getMessage()]);
            $this->error($exception->getMessage());

            return 1;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    protected function acquireRunLock()
    {
        $directory = (string) config('report_automation.state.lock_directory');

        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException("Unable to create the automation lock directory: {$directory}");
        }

        $handle = fopen($directory.'/scan.lock', 'c+');

        if ($handle === false) {
            throw new RuntimeException('Unable to open the report automation run lock.');
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    protected function displayDiscoveredReports(array $reports, ReportProcessor $processor): void
    {
        $rows = [];
        $willProcess = 0;

        foreach ($reports as $report) {
            $preview = $processor->preview($report);
            $willProcess += $preview['will_process'] ? 1 : 0;

            $rows[] = [
                $report['report_type'],
                $report['company'],
                $report['report_date'] ?? 'UNKNOWN',
                $report['stable'] ? 'yes' : 'no',
                $preview['action'],
                $report['relative_path'],
            ];
        }

        $this->table(['Type', 'Company', 'Date', 'Stable', 'Next Run', 'File'], $rows);
        $this->info('Discovered '.count($reports).' supported report file(s).');
        $this->info("A normal run would attempt extraction and insertion for {$willProcess} file(s).");
    }

    protected function displaySummary(array $summary, int $discovered): void
    {
        $rows = [];

        foreach ($summary as $status => $count) {
            $rows[] = [$status, $count];
        }

        $this->table(['Status', 'Count'], $rows);
        $this->info("Scan finished. {$discovered} supported report file(s) inspected.");
    }

    protected function displayQcSummary(bool $enabled, array $summary): void
    {
        $this->info('QC results');
        if (!$enabled) {
            $this->line('Not run (--qc was not supplied).');
            return;
        }

        $rows = [];
        foreach ($summary['counts'] as $status => $count) {
            $rows[] = [$status, $count];
        }
        $this->table(['QC status', 'Reports'], $rows);
        $this->info($summary['finding_count'].' new QC finding(s).');
        if ($summary['findings_by_code'] !== []) {
            $codes = [];
            foreach ($summary['findings_by_code'] as $code => $count) {
                $codes[] = [$code, $count];
            }
            $this->table(['Finding code', 'Count'], $codes);
        }
        if ($summary['failures'] !== []) {
            $failures = [];
            foreach ($summary['failures'] as $failure) {
                $failures[] = [$failure['file'], $failure['error']];
            }
            $this->table(['QC failed for', 'Error'], $failures);
        }
        if ($summary['event_log_failures'] > 0) {
            $this->warn($summary['event_log_failures'].' QC event(s) could not be logged.');
        }
    }

    protected function displayExcludedMonths(Carbon $minimumMonth): void
    {
        $months = [];

        for ($month = 1; $month < $minimumMonth->month; $month++) {
            $months[] = Carbon::create($minimumMonth->year, $month, 1)->format('F');
        }

        $currentYearMonths = $months === [] ? 'none' : implode(', ', $months);

        $this->info(sprintf(
            'Excluded: all years before %1$d and %2$s %1$d. Included from %3$s onward.',
            $minimumMonth->year,
            $currentYearMonths,
            $minimumMonth->format('F Y')
        ));
    }
}
