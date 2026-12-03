<?php

namespace App\Services\ReportAutomation;

class WorkbookQcFindingFilter
{
    public const CODES = [
        'DATE_TYPE', 'NUMBER_TYPE', 'NAME_VARIANTS', 'WELL_NAME_LENGTH',
        'WELL_NAME_MISSING', 'FIELD_NAME_MISSING',
        'DUPLICATE_ROW', 'DUPLICATE_WELL_DAY',
        'HEADER_MISMATCH', 'TABLE_MISSING', 'TABLE_RANGE', 'TABLE_EMPTY_ROWS',
        'WELL_FIELD_CHANGE', 'WELL_START_CHANGE',
        'DEPTH_DECREASE', 'FOOTAGE_MISMATCH', 'COST_DECREASE',
        'SUMMARY_MISSING', 'SUMMARY_SHORT', 'SUMMARY_TEXT', 'SUMMARY_REPEATED',
    ];

    public function parseCodes(string $option): array
    {
        if (trim($option) === '') {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn (string $code): string => strtoupper(trim($code)),
            explode(',', $option)
        ))));
    }

    public function apply(array $result, array $only, array $excluded): array
    {
        $result['all_findings_count'] = count($result['findings']);
        $result['finding_code_filters'] = ['only' => $only, 'excluded' => $excluded];
        $onlyLookup = array_fill_keys($only, true);
        $excludedLookup = array_fill_keys($excluded, true);

        $result['findings'] = array_values(array_filter($result['findings'],
            static function (array $finding) use ($onlyLookup, $excludedLookup): bool {
                $code = $finding['code'];
                return ($onlyLookup === [] || isset($onlyLookup[$code]))
                    && !isset($excludedLookup[$code]);
            }));

        return $result;
    }
}
