<?php

namespace App\Console\Commands;

use App\Services\ReportAutomation\WorkbookDataQualityChecker;
use App\Services\ReportAutomation\WorkbookQcHtmlReport;
use Illuminate\Console\Command;
use Throwable;

class QcWorkbookData extends Command
{
    protected $signature = 'reports:qc:data
                            {--type=all : all, drilling, or workover}
                            {--limit=0 : Maximum terminal findings to display; 0 shows all}
                            {--only= : Terminal finding code: DATE_TYPE, NUMBER_TYPE, NAME_VARIANTS, WELL_NAME_LENGTH, WELL_NAME_MISSING, FIELD_NAME_MISSING (missing codes require --include-missing)}
                            {--max-well-length=15 : Maximum well-name length before a warning}
                            {--include-missing : Include blank well and field names as informational findings}';

    protected $description = 'Read-only QC of DDR and DWR workbook values and naming variants';

    public function handle(): int
    {
        $type = strtolower((string) $this->option('type'));
        if (!in_array($type, ['all', 'drilling', 'workover'], true)) {
            $this->error('--type must be all, drilling, or workover.');
            return 1;
        }

        $limitOption = (string) $this->option('limit');
        if (!ctype_digit($limitOption)) {
            $this->error('--limit must be a non-negative whole number.');
            return 1;
        }
        $maximumOption = (string) $this->option('max-well-length');
        if (!ctype_digit($maximumOption) || (int) $maximumOption < 1 || (int) $maximumOption > 255) {
            $this->error('--max-well-length must be a whole number from 1 to 255.');
            return 1;
        }

        try {
            $types = $type === 'all' ? ['drilling', 'workover'] : [$type];
            $includeMissing = (bool) $this->option('include-missing');
            $result = (new WorkbookDataQualityChecker())->check(
                $types,
                (int) $maximumOption,
                $includeMissing
            );
            $htmlPath = (new WorkbookQcHtmlReport())->write(
                $result,
                $types,
                (int) $maximumOption,
                $includeMissing
            );
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());
            return 1;
        }

        $findings = $result['findings'];
        $totalFindings = count($findings);
        $counts = array_count_values(array_column($findings, 'code'));
        ksort($counts);
        $summary = [];
        foreach ($counts as $code => $count) {
            $summary[] = [$code, $count];
        }

        $this->table(['Finding', 'Count'], $summary);

        $lengthRows = [];
        foreach ($result['rows'] as $workbook => $rowCount) {
            $bands = $result['length_bands'][$workbook] ?? [];
            $lengthRows[] = [
                strtoupper($workbook),
                $bands['within_limit'] ?? 0,
                $bands['over_limit'] ?? 0,
            ];
        }
        $this->table(['Workbook', "Up to {$maximumOption}", "Over {$maximumOption}"], $lengthRows);

        $missingRows = [];
        foreach ($result['rows'] as $workbook => $rowCount) {
            $missing = $result['missing_counts'][$workbook] ?? [];
            $missingRows[] = [
                strtoupper($workbook),
                $missing['well_name'] ?? 0,
                $missing['field_name'] ?? 0,
            ];
        }
        $this->table(['Workbook', 'Missing well names', 'Missing field names'], $missingRows);

        $only = strtoupper(trim((string) $this->option('only')));
        if ($only !== '') {
            $findings = array_values(array_filter($findings, static function (array $finding) use ($only): bool {
                return $finding['code'] === $only;
            }));
        }

        $limit = (int) $limitOption;
        $visible = $limit === 0 ? $findings : array_slice($findings, 0, $limit);
        $rows = [];
        foreach ($visible as $finding) {
            $rows[] = [
                $finding['severity'],
                $finding['code'],
                $finding['workbook'],
                $finding['cell'],
                $finding['value'],
                $finding['detail'],
            ];
        }
        $this->table(['Severity', 'Code', 'Workbook', 'Cell', 'Value', 'Detail'], $rows);

        foreach ($result['rows'] as $workbook => $count) {
            $this->info(strtoupper($workbook).": checked {$count} data row(s).");
        }
        $this->info("Found {$totalFindings} finding(s) total; "
            .count($findings).' match the filter; displayed '.count($visible).'.');
        $this->info("Full HTML report: {$htmlPath}");

        return 0;
    }
}
