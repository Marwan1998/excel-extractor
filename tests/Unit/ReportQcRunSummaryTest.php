<?php

namespace Tests\Unit;

use App\Services\ReportAutomation\ReportQcRunSummary;
use PHPUnit\Framework\TestCase;

class ReportQcRunSummaryTest extends TestCase
{
    public function test_qc_results_are_counted_separately_from_extraction_statuses(): void
    {
        $summary = new ReportQcRunSummary();
        $summary->record(['relative_path' => 'AOO/one.pdf'], [
            'status' => 'completed',
            'qc' => ['finding_count' => 0, 'findings_by_code' => []],
        ]);
        $summary->record(['relative_path' => 'AOO/two.pdf'], [
            'status' => 'completed',
            'qc' => ['finding_count' => 2, 'findings_by_code' => ['NUMBER_TYPE' => 2]],
        ]);
        $summary->record(['relative_path' => 'AOO/three.pdf'], [
            'status' => 'completed',
            'qc_error' => 'QC reader failed',
        ]);
        $summary->record(['relative_path' => 'AOO/four.pdf'], [
            'status' => 'baselined',
            'skipped' => true,
        ]);

        $result = $summary->summary();
        self::assertSame([
            'clean' => 1,
            'findings' => 1,
            'failed' => 1,
            'not_run' => 1,
        ], $result['counts']);
        self::assertSame(2, $result['finding_count']);
        self::assertSame(['NUMBER_TYPE' => 2], $result['findings_by_code']);
        self::assertSame('AOO/three.pdf', $result['failures'][0]['file']);
    }
}
