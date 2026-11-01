<?php

namespace App\Console\Commands;

use App\Services\ReportAutomation\ReportStatusStore;
use Illuminate\Console\Command;

class MissingReports extends Command
{
    private const COMPANIES = ['AGOCO', 'AOO', 'SOC', 'WOC'];
    private const TYPES = ['drilling', 'workover'];

    protected $signature = 'reports:missing
                            {--days= : Show only the latest N available report dates}';

    protected $description = 'Show missing company reports by date and report type from the automation status ledger';

    public function handle(): int
    {
        $daysOption = $this->option('days');
        if ($daysOption !== null && (!ctype_digit((string) $daysOption) || (int) $daysOption < 1)) {
            $this->error('--days must be a positive whole number.');

            return 1;
        }

        $dates = [];
        $aliases = config('report_automation.company_aliases', []);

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
        }

        if ($dates === []) {
            $this->info('No dated AGOCO, AOO, SOC, or WOC reports were found in the status ledger.');

            return 0;
        }

        krsort($dates);
        if ($daysOption !== null) {
            $dates = array_slice($dates, 0, (int) $daysOption, true);
        }
        ksort($dates);

        $rows = [];
        foreach ($dates as $date => $reports) {
            $row = [date('m/d/Y', strtotime($date))];

            foreach (self::TYPES as $type) {
                $missing = array_values(array_diff(
                    self::COMPANIES,
                    array_keys($reports[$type] ?? [])
                ));
                $row[] = $missing === [] ? 'None' : implode(', ', $missing);
            }

            $rows[] = $row;
        }

        $this->table(['Report Date', 'Missing Drilling', 'Missing Workover'], $rows);
        $this->info('Checked '.count($rows).' available report date(s).');

        return 0;
    }
}
