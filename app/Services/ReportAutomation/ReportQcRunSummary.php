<?php

namespace App\Services\ReportAutomation;

class ReportQcRunSummary
{
    private array $counts = [
        'clean' => 0,
        'findings' => 0,
        'failed' => 0,
        'not_run' => 0,
    ];
    private int $findingCount = 0;
    private array $findingCodes = [];
    private array $failures = [];
    private int $eventLogFailures = 0;

    public function record(array $report, array $result): void
    {
        if (isset($result['qc_error'])) {
            $this->counts['failed']++;
            $this->failures[] = [
                'file' => $report['relative_path'] ?? '',
                'error' => $result['qc_error'],
            ];
        } elseif (isset($result['qc'])) {
            $qc = $result['qc'];
            $count = (int) ($qc['finding_count'] ?? 0);
            $this->counts[$count > 0 ? 'findings' : 'clean']++;
            $this->findingCount += $count;
            foreach ($qc['findings_by_code'] ?? [] as $code => $quantity) {
                $this->findingCodes[$code] = ($this->findingCodes[$code] ?? 0) + (int) $quantity;
            }
        } else {
            // No insertion was committed, so there was nothing new to check.
            $this->counts['not_run']++;
        }

        if (isset($result['qc_log_error'])) {
            $this->eventLogFailures++;
        }
    }

    public function summary(): array
    {
        ksort($this->findingCodes);

        return [
            'counts' => $this->counts,
            'finding_count' => $this->findingCount,
            'findings_by_code' => $this->findingCodes,
            'failures' => $this->failures,
            'event_log_failures' => $this->eventLogFailures,
        ];
    }
}
