<?php

namespace App\Console\Commands;

use App\Services\ReportAutomation\WorkbookQcFindingFilter;
use App\Services\ReportAutomation\WorkbookQcFixService;
use Illuminate\Console\Command;
use Throwable;

class FixWorkbookQc extends Command
{
    protected $signature = 'reports:qc:fix
                            {--type=all : all, drilling, or workover; apply requires one workbook type}
                            {--finding-codes=all : all, or comma-separated QC finding codes}
                            {--limit=50 : Maximum proposed changes and manual findings shown per workbook; 0 shows all}
                            {--apply : Apply the exact previewed safe fixes}
                            {--plan-hash= : Hash printed by preview; required with --apply}';

    protected $description = 'Preview safe QC fixes; apply only with an unchanged preview hash';

    public function handle(): int
    {
        $type = strtolower(trim((string) $this->option('type')));
        if (!in_array($type, ['all', 'drilling', 'workover'], true)) {
            $this->error('--type must be all, drilling, or workover.');
            return 1;
        }
        $filter = new WorkbookQcFindingFilter();
        $requested = trim((string) $this->option('finding-codes'));
        $codes = strtolower($requested) === 'all'
            ? WorkbookQcFindingFilter::CODES : $filter->parseCodes($requested);
        $unknown = array_diff($codes, WorkbookQcFindingFilter::CODES);
        if ($codes === [] || $unknown !== []) {
            $this->error('Finding codes must be all or a comma-separated list of: '
                .implode(', ', WorkbookQcFindingFilter::CODES));
            return 1;
        }
        $limitOption = (string) $this->option('limit');
        if (!ctype_digit($limitOption)) {
            $this->error('--limit must be a non-negative whole number.');
            return 1;
        }
        $limit = (int) $limitOption;
        $apply = (bool) $this->option('apply');
        $planHash = trim((string) $this->option('plan-hash'));
        if ($apply && ($type === 'all' || !preg_match('/^[a-f0-9]{64}$/D', $planHash))) {
            $this->error('--apply requires --type=drilling or workover and the 64-character --plan-hash from preview.');
            return 1;
        }
        if (!$apply && $planHash !== '') {
            $this->error('--plan-hash is used only with --apply.');
            return 1;
        }

        $fixer = new WorkbookQcFixService();
        try {
            if ($apply) {
                $result = $fixer->apply($type, $codes, $planHash);
                $this->info('Applied '.$result['fixed_count'].' safe fix(es) to '.strtoupper($type).'.');
                $this->line('Manual-review findings not changed: '.$result['manual_count']);
                $this->line('Backup: '.$result['backup']);
                if (isset($result['event_log_error'])) {
                    $this->warn('Fix completed, but the event could not be logged: '
                        .$result['event_log_error']);
                }
                return 0;
            }

            $this->line('Automatic rules: '.implode(', ', WorkbookQcFixService::AUTOMATIC_CODES)
                .'. Other selected findings require manual review.');
            foreach ($type === 'all' ? ['drilling', 'workover'] : [$type] as $workbookType) {
                $plan = $fixer->preview($workbookType, $codes);
                $this->info(strtoupper($workbookType).' fix preview');
                $this->line('Workbook: '.$plan['workbook']);
                $this->line('Safe automatic fixes: '.count($plan['proposals'])
                    .'; manual-review findings: '.count($plan['manual_findings']));
                $proposalRows = [];
                $visible = $limit === 0 ? $plan['proposals']
                    : array_slice($plan['proposals'], 0, $limit);
                foreach ($visible as $proposal) {
                    $proposalRows[] = [
                        $proposal['code'], $proposal['cell'],
                        $proposal['from'] === null || $proposal['from'] === ''
                            ? '(blank)' : (string) $proposal['from'],
                        (string) $proposal['to'],
                        $proposal['format'] ?? '(unchanged)',
                        $proposal['reason'],
                    ];
                }
                $this->table(['Code', 'Cell', 'Current', 'Proposed', 'Number format', 'Why'], $proposalRows);
                $manualCounts = array_count_values(array_column($plan['manual_findings'], 'code'));
                ksort($manualCounts);
                $this->table(['Manual-review code', 'Count'], array_map(
                    static fn ($code, $count): array => [$code, $count],
                    array_keys($manualCounts), array_values($manualCounts)
                ));
                $manualVisible = $limit === 0 ? $plan['manual_findings']
                    : array_slice($plan['manual_findings'], 0, $limit);
                $manualRows = [];
                foreach ($manualVisible as $finding) {
                    $manualRows[] = [
                        $finding['code'], $finding['cell'],
                        $finding['value'], $finding['detail'],
                    ];
                }
                if ($manualRows !== []) {
                    $this->table(['Manual code', 'Cell', 'Value', 'Reason'], $manualRows);
                }
                $this->line('Plan hash: '.$plan['plan_hash']);
                if ($plan['proposals'] !== []) {
                    $this->line('To apply this exact preview: php artisan reports:qc:fix --type='
                        .$workbookType.' --finding-codes='.$requested
                        .' --apply --plan-hash='.$plan['plan_hash']);
                }
                if (count($visible) < count($plan['proposals'])) {
                    $this->line('Showing '.count($visible).' of '.count($plan['proposals'])
                        .' proposed fixes; use --limit=0 to see all.');
                }
                if (count($manualVisible) < count($plan['manual_findings'])) {
                    $this->line('Showing '.count($manualVisible).' of '
                        .count($plan['manual_findings'])
                        .' manual-review findings; use --limit=0 to see all.');
                }
            }
            return 0;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());
            return 1;
        }
    }
}
