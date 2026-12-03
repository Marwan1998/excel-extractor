<?php

namespace App\Console\Commands;

use App\Services\ReportAutomation\WorkbookDataQualityChecker;
use App\Services\ReportAutomation\WorkbookQcFindingFilter;
use App\Services\ReportAutomation\WorkbookQcHtmlReport;
use Illuminate\Console\Command;
use Throwable;

class QcWorkbookData extends Command
{
    protected $signature = 'reports:qc:data
                            {--type=all : all, drilling, or workover}
                            {--checks=all : Run all checks, or a comma-separated list: basic,duplicates,integrity,history,trends,summary}
                            {--skip-checks= : Comma-separated check groups to omit from --checks}
                            {--limit=0 : Maximum terminal findings to display; 0 shows all}
                            {--only-finding-codes= : Include only these comma-separated codes in terminal and HTML: DATE_TYPE, NUMBER_TYPE, NAME_VARIANTS, WELL_NAME_LENGTH, WELL_NAME_MISSING, FIELD_NAME_MISSING, DUPLICATE_ROW, DUPLICATE_WELL_DAY, HEADER_MISMATCH, TABLE_MISSING, TABLE_RANGE, TABLE_EMPTY_ROWS, WELL_FIELD_CHANGE, WELL_START_CHANGE, DEPTH_DECREASE, FOOTAGE_MISMATCH, COST_DECREASE, SUMMARY_MISSING, SUMMARY_SHORT, SUMMARY_TEXT, SUMMARY_REPEATED}
                            {--exclude-finding-codes= : Exclude comma-separated finding codes from terminal and HTML; takes precedence over --only-finding-codes}
                            {--max-well-length=15 : Maximum well-name length before a warning}
                            {--include-missing : Include blank well and field names as informational findings}';

    protected $description = 'Read-only QC of DDR and DWR workbook data, structure, and well history';

    public function handle(): int
    {
        $type = strtolower((string) $this->option('type'));
        if (!in_array($type, ['all', 'drilling', 'workover'], true)) {
            $this->error('--type must be all, drilling, or workover.');
            return 1;
        }
        $requested = strtolower(trim((string) $this->option('checks')));
        $checks = $requested === 'all' ? WorkbookDataQualityChecker::GROUPS
            : array_values(array_unique(array_filter(array_map('trim', explode(',', $requested)))));
        $skipped = array_values(array_unique(array_filter(array_map('trim',
            explode(',', strtolower((string) $this->option('skip-checks')))))));
        $unknown = array_diff(array_merge($checks, $skipped), WorkbookDataQualityChecker::GROUPS);
        if ($checks === [] || $unknown !== []) {
            $this->error('Check groups must be: '.implode(', ', WorkbookDataQualityChecker::GROUPS).'.');
            return 1;
        }
        $checks = array_values(array_filter(WorkbookDataQualityChecker::GROUPS,
            static fn (string $group): bool => in_array($group, $checks, true)
                && !in_array($group, $skipped, true)));
        if ($checks === []) {
            $this->error('All check groups were skipped.');
            return 1;
        }
        $filter = new WorkbookQcFindingFilter();
        $onlyCodes = $filter->parseCodes((string) $this->option('only-finding-codes'));
        $excludedCodes = $filter->parseCodes((string) $this->option('exclude-finding-codes'));
        $unknownCodes = array_values(array_diff(array_merge($onlyCodes, $excludedCodes),
            WorkbookQcFindingFilter::CODES));
        if ($unknownCodes !== []) {
            $this->error('Unknown finding code(s): '.implode(', ', $unknownCodes).'.');
            $this->line('Available codes: '.implode(', ', WorkbookQcFindingFilter::CODES).'.');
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
                $includeMissing,
                $checks
            );
            $result = $filter->apply($result, $onlyCodes, $excludedCodes);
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
        $totalFindings = $result['all_findings_count'];
        $counts = array_count_values(array_column($findings, 'code'));
        ksort($counts);
        $summary = [];
        foreach ($counts as $code => $count) {
            $summary[] = [$code, $count];
        }

        $this->table(['Finding', 'Count'], $summary);

        $groupCounts = array_count_values(array_column($findings, 'group'));
        $groupRows = [];
        foreach ($checks as $group) {
            $groupRows[] = [$group, $groupCounts[$group] ?? 0];
        }
        $this->table(['Check group', 'Findings'], $groupRows);

        if (in_array('basic', $checks, true)) {
            $lengthRows = [];
            $missingRows = [];
            foreach ($result['rows'] as $workbook => $rowCount) {
                $bands = $result['length_bands'][$workbook] ?? [];
                $missing = $result['missing_counts'][$workbook] ?? [];
                $lengthRows[] = [strtoupper($workbook),
                    $bands['within_limit'] ?? 0, $bands['over_limit'] ?? 0];
                $missingRows[] = [strtoupper($workbook),
                    $missing['well_name'] ?? 0, $missing['field_name'] ?? 0];
            }
            $this->table(['Workbook', "Up to {$maximumOption}", "Over {$maximumOption}"], $lengthRows);
            $this->table(['Workbook', 'Missing well names', 'Missing field names'], $missingRows);
        }

        $limit = (int) $limitOption;
        $visible = $limit === 0 ? $findings : array_slice($findings, 0, $limit);
        $rows = [];
        foreach ($visible as $finding) {
            $rows[] = [
                $finding['group'],
                $finding['severity'],
                $finding['code'],
                $finding['workbook'],
                $finding['cell'],
                $finding['value'],
                $finding['detail'],
            ];
        }
        $this->table(['Group', 'Severity', 'Code', 'Workbook', 'Cell', 'Value', 'Detail'], $rows);

        foreach ($result['rows'] as $workbook => $count) {
            $this->info(strtoupper($workbook).": checked {$count} data row(s).");
        }
        $this->info("Found {$totalFindings} finding(s) before code filters; "
            .count($findings).' included in terminal and HTML; displayed '.count($visible).' in terminal.');
        $this->info("HTML report: {$htmlPath}");

        return 0;
    }
}
