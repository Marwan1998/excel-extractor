<?php

namespace Tests\Unit;

use App\Services\ReportAutomation\WorkbookQcFindingFilter;
use App\Services\ReportAutomation\WorkbookQcHtmlReport;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class WorkbookQcFindingFilterTest extends TestCase
{
    public function test_code_lists_are_case_insensitive_and_unique(): void
    {
        $filter = new WorkbookQcFindingFilter();

        self::assertSame(['DUPLICATE_ROW', 'SUMMARY_SHORT'],
            $filter->parseCodes(' duplicate_row, SUMMARY_SHORT,duplicate_row '));
        self::assertSame([], $filter->parseCodes(''));
    }

    public function test_exclusion_wins_and_counts_reflect_the_filtered_result(): void
    {
        $filter = new WorkbookQcFindingFilter();
        $result = $filter->apply($this->result(),
            ['DUPLICATE_ROW', 'SUMMARY_SHORT'], ['SUMMARY_SHORT']);

        self::assertSame(3, $result['all_findings_count']);
        self::assertSame(['DUPLICATE_ROW'], array_column($result['findings'], 'code'));
        self::assertSame(['only' => ['DUPLICATE_ROW', 'SUMMARY_SHORT'],
            'excluded' => ['SUMMARY_SHORT']], $result['finding_code_filters']);
    }

    public function test_html_contains_only_the_selected_findings(): void
    {
        $result = (new WorkbookQcFindingFilter())->apply($this->result(),
            ['DUPLICATE_ROW'], ['SUMMARY_SHORT']);
        $render = new ReflectionMethod(WorkbookQcHtmlReport::class, 'render');
        $render->setAccessible(true);
        $html = $render->invoke(new WorkbookQcHtmlReport(), $result, ['drilling'], 15, false);

        self::assertSame(1, substr_count($html, 'data-code="DUPLICATE_ROW"'));
        self::assertStringNotContainsString('data-code="SUMMARY_SHORT"', $html);
        self::assertStringNotContainsString('data-code="COST_DECREASE"', $html);
        self::assertStringContainsString('1 of 3 detected findings after code filters', $html);
    }

    private function result(): array
    {
        return [
            'findings' => [
                ['group' => 'duplicates', 'severity' => 'error', 'code' => 'DUPLICATE_ROW',
                    'workbook' => 'drilling', 'cell' => 'A2', 'value' => '2 rows', 'detail' => 'Rows 2, 3'],
                ['group' => 'summary', 'severity' => 'info', 'code' => 'SUMMARY_SHORT',
                    'workbook' => 'drilling', 'cell' => 'N4', 'value' => 'Short', 'detail' => 'Short summary'],
                ['group' => 'trends', 'severity' => 'warning', 'code' => 'COST_DECREASE',
                    'workbook' => 'drilling', 'cell' => 'M5', 'value' => '80', 'detail' => 'Cost fell'],
            ],
            'rows' => ['drilling' => 4],
            'length_bands' => ['drilling' => ['within_limit' => 4, 'over_limit' => 0]],
            'missing_counts' => ['drilling' => ['well_name' => 0, 'field_name' => 0]],
            'checks' => ['basic', 'duplicates', 'trends', 'summary'],
        ];
    }
}
