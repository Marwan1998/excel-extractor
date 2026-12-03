<?php

namespace Tests\Unit;

use App\Services\ReportAutomation\ReportProcessor;
use App\Services\ReportAutomation\ReportStatusStore;
use Tests\TestCase;

class ReportProcessorPostCommitQcTest extends TestCase
{
    public function test_qc_failure_does_not_change_a_completed_report_status(): void
    {
        $ledger = tempnam(sys_get_temp_dir(), 'qc-ledger-');
        $events = tempnam(sys_get_temp_dir(), 'qc-events-');
        try {
            $store = new ReportStatusStore($ledger, $events);
            $store->record('test-fingerprint', ReportStatusStore::STATUS_COMPLETED);
            $directory = sys_get_temp_dir();
            $processor = new ExposedPostCommitQcProcessor(null, $store, [
                'staging_directory' => $directory,
                'working_directory' => $directory,
                'backup_directory' => $directory,
                'lock_directory' => $directory,
            ], null, null, true);

            $result = $processor->checkAfterCommit([
                'report_type' => 'drilling',
                'relative_path' => 'AOO/test.pdf',
                'company' => 'AOO',
            ], 'test-fingerprint', $directory.'/nonexistent-qc-before.xlsx',
                $directory.'/nonexistent-qc-after.xlsx');

            self::assertArrayHasKey('qc_error', $result);
            self::assertSame(ReportStatusStore::STATUS_COMPLETED,
                $store->find('test-fingerprint')['status']);
            self::assertStringContainsString('extraction_qc_failed',
                file_get_contents($events));
        } finally {
            foreach ([$ledger, $events, $ledger.'.lock'] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }
}

class ExposedPostCommitQcProcessor extends ReportProcessor
{
    public function checkAfterCommit(
        array $report,
        string $fingerprint,
        string $backup,
        string $targetWorkbook
    ): array {
        return $this->runPostCommitQc($report, $fingerprint, $backup, $targetWorkbook);
    }
}
