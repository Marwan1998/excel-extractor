<?php

namespace App\Services\ReportAutomation;

/**
 * Compares the committed workbook with its pre-insertion backup without modifying either.
 * Findings already present in the backup are omitted from the per-report result.
 */
class WorkbookExtractionQualityCheck
{
    public function check(string $type, string $currentPath, string $candidatePath): array
    {
        $checker = new WorkbookDataQualityChecker();
        $before = $checker->check([$type], 15, false,
            WorkbookDataQualityChecker::GROUPS, [$type => $currentPath]);
        $after = $checker->check([$type], 15, false,
            WorkbookDataQualityChecker::GROUPS, [$type => $candidatePath]);

        $newFindings = $this->newFindings($before['findings'], $after['findings']);
        $after['findings'] = $newFindings;
        $after['all_findings_count'] = count($newFindings);
        $after['scope_description'] = 'New findings after inserting this report, compared with the existing workbook.';

        $reportPath = (new WorkbookQcHtmlReport())->write($after, [$type], 15, false);
        $codes = array_count_values(array_column($newFindings, 'code'));
        ksort($codes);

        return [
            'finding_count' => count($newFindings),
            'findings_by_code' => $codes,
            'report' => $reportPath,
            'checked_at' => gmdate('c'),
        ];
    }

    public function newFindings(array $before, array $after): array
    {
        $existing = [];
        foreach ($before as $finding) {
            $key = $this->findingKey($finding);
            $existing[$key] = ($existing[$key] ?? 0) + 1;
        }

        $introduced = [];
        foreach ($after as $finding) {
            $key = $this->findingKey($finding);
            if (($existing[$key] ?? 0) > 0) {
                $existing[$key]--;
                continue;
            }
            $introduced[] = $finding;
        }

        return $introduced;
    }

    private function findingKey(array $finding): string
    {
        return json_encode([
            $finding['group'] ?? '',
            $finding['severity'] ?? '',
            $finding['code'] ?? '',
            $finding['workbook'] ?? '',
            $finding['cell'] ?? '',
            $finding['value'] ?? '',
            $finding['detail'] ?? '',
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
