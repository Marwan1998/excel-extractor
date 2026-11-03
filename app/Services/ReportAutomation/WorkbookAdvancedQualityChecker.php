<?php

namespace App\Services\ReportAutomation;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** Read-only checks on the temporary workbook copy used by the QC command. */
class WorkbookAdvancedQualityChecker
{
    public const GROUPS = ['duplicates', 'integrity', 'history', 'trends', 'summary'];

    private const COLUMNS = [
        'drilling' => ['last' => 'O', 'company' => 'A', 'date' => 'B', 'field' => 'D',
            'well' => 'E', 'start' => 'H', 'depth' => 'K', 'progress' => 'J',
            'cost' => 'M', 'summary' => 'N'],
        'workover' => ['last' => 'L', 'company' => 'B', 'date' => 'A', 'field' => 'D',
            'well' => 'E', 'start' => 'H', 'depth' => null, 'progress' => null,
            'cost' => 'J', 'summary' => 'K'],
    ];

    private const HEADERS = [
        'drilling' => ['Company Name', 'Report Date', 'Report Number:', 'Field Name',
            'Well Name', 'Rig Name', 'Well Objective', 'Spud Date', 'Target Depth, ft',
            'Progress Footage', 'Current Depth, ft', 'Authorized Cost',
            'Cumulative Cost', 'Summary', 'Days'],
        'workover' => ['Report Date', 'Company Name', 'Report Number', 'Field Name',
            'Well Name', 'Rig Name', 'Workover Objective', 'Start Operation',
            'Authorized Cost', 'Cumulative Cost', 'Summary', 'Day'],
    ];

    private const MAX_HISTORY_GAP_DAYS = 30;
    private const MIN_SUMMARY_LENGTH = 20;
    private const REPEATED_SUMMARY_LENGTH = 40;

    public function check(Worksheet $sheet, string $type, array $groups): array
    {
        $findings = [];
        $columns = self::COLUMNS[$type];
        $lastRow = $sheet->getHighestDataRow();

        if (in_array('integrity', $groups, true)) {
            $this->checkIntegrity($sheet, $type, $lastRow, $findings);
        }
        if (!array_intersect($groups, ['duplicates', 'history', 'trends', 'summary'])) {
            return $findings;
        }

        $exactRows = [];
        $wellDays = [];
        $wellHistory = [];
        for ($row = 2; $row <= $lastRow; $row++) {
            $values = $sheet->rangeToArray('A'.$row.':'.$columns['last'].$row, null, false, false)[0];
            $record = $this->record($sheet, $columns, $row, $values);
            if (!$record['occupied']) {
                continue;
            }
            if (in_array('duplicates', $groups, true)) {
                $hash = hash('sha256', json_encode($values, JSON_UNESCAPED_UNICODE
                    | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE));
                $exactRows[$hash][] = $row;
                if ($record['key'] !== '' && $record['date'] !== null) {
                    $wellDays[$record['key'].'|'.$record['date']][] = [
                        'row' => $row, 'hash' => $hash, 'well' => $record['well'],
                        'company' => $record['company'], 'date' => $record['date'],
                    ];
                }
            }
            if (in_array('summary', $groups, true)) {
                $this->checkSummary($record, $type, $findings);
            }
            if ($record['key'] !== '' && $record['date'] !== null
                && array_intersect($groups, ['history', 'trends', 'summary'])) {
                $wellHistory[$record['key']][] = $record;
            }
        }

        if (in_array('duplicates', $groups, true)) {
            $this->checkDuplicates($exactRows, $wellDays, $type, $findings);
        }
        if (array_intersect($groups, ['history', 'trends', 'summary'])) {
            $this->checkHistory($wellHistory, $type, $groups, $findings);
        }

        return $findings;
    }

    private function checkIntegrity(Worksheet $sheet, string $type, int $lastRow, array &$findings): void
    {
        foreach (self::HEADERS[$type] as $index => $header) {
            $address = Coordinate::stringFromColumnIndex($index + 1).'1';
            $actual = (string) $sheet->getCell($address)->getValue();
            if ($this->normalizedHeader($actual) !== $this->normalizedHeader($header)) {
                $this->add($findings, 'integrity', 'error', 'HEADER_MISMATCH', $type,
                    $address, $actual, 'Expected header: '.$header);
            }
        }

        $expectedLastColumn = self::COLUMNS[$type]['last'];
        $covering = null;
        foreach ($sheet->getTableCollection() as $table) {
            [$start, $end] = Coordinate::rangeBoundaries($table->getRange());
            if ($start[0] === 1 && (int) $start[1] === 1
                && $end[0] === Coordinate::columnIndexFromString($expectedLastColumn)) {
                $covering = $table;
                break;
            }
        }
        if ($covering === null) {
            $this->add($findings, 'integrity', 'error', 'TABLE_MISSING', $type,
                'A1', $sheet->getTitle(), 'No Excel table covers A1:'.$expectedLastColumn.' on the active sheet.');
            return;
        }
        [, $end] = Coordinate::rangeBoundaries($covering->getRange());
        if ((int) $end[1] !== $lastRow) {
            $this->add($findings, 'integrity', 'error', 'TABLE_RANGE', $type,
                $covering->getRange(), (string) $lastRow,
                'Excel table ends at row '.$end[1].'; last data row is '.$lastRow.'.');
        }
        $emptyRows = [];
        for ($row = 2; $row <= min((int) $end[1], $lastRow); $row++) {
            $values = $sheet->rangeToArray('A'.$row.':'.$expectedLastColumn.$row,
                null, false, false)[0];
            if (count(array_filter($values, static fn ($value): bool => $value !== null && $value !== '')) === 0) {
                $emptyRows[] = $row;
            }
        }
        if ($emptyRows !== []) {
            $this->add($findings, 'integrity', 'warning', 'TABLE_EMPTY_ROWS', $type,
                'A'.$emptyRows[0], count($emptyRows).' rows',
                'Completely blank rows inside the Excel table: '.$this->rowList($emptyRows).'.');
        }
    }

    private function record(Worksheet $sheet, array $columns, int $row, array $values): array
    {
        $value = static function (?string $column) use ($sheet, $row) {
            return $column === null ? null : $sheet->getCell($column.$row)->getValue();
        };
        $company = trim((string) $value($columns['company']));
        $well = trim((string) $value($columns['well']));
        $field = trim((string) $value($columns['field']));
        $dateValue = $value($columns['date']);
        $date = $this->excelDay($sheet, $columns['date'].$row);
        $start = $this->excelDay($sheet, $columns['start'].$row);
        $companyKey = $this->normalizedName($company);
        $wellKey = $this->normalizedName($well);
        $key = $companyKey !== '' && $wellKey !== '' && !in_array($wellKey, ['NA', 'UNKNOWN'], true)
            ? $companyKey.'|'.$wellKey : '';

        return [
            'row' => $row,
            'occupied' => $company !== '' || $field !== '' || $well !== ''
                || trim((string) $value('F')) !== '' || ($dateValue !== null && $dateValue !== ''),
            'company' => $company,
            'well' => $well,
            'field' => $field,
            'key' => $key,
            'date' => $date,
            'start' => $start,
            'depth' => $this->number($sheet, $columns['depth'], $row),
            'progress' => $this->number($sheet, $columns['progress'], $row),
            'cost' => $this->number($sheet, $columns['cost'], $row),
            'summary' => trim((string) $value($columns['summary'])),
            'summary_cell' => $columns['summary'].$row,
        ];
    }

    private function checkDuplicates(array $exactRows, array $wellDays, string $type, array &$findings): void
    {
        foreach ($exactRows as $rows) {
            if (count($rows) < 2) {
                continue;
            }
            $this->add($findings, 'duplicates', 'error', 'DUPLICATE_ROW', $type,
                'A'.$rows[0], count($rows).' rows', 'Identical values across all data columns: '
                .$this->rowList($rows).'.');
        }
        foreach ($wellDays as $matches) {
            if (count($matches) < 2 || count(array_unique(array_column($matches, 'hash'))) < 2) {
                continue;
            }
            $rows = array_column($matches, 'row');
            $this->add($findings, 'duplicates', 'warning', 'DUPLICATE_WELL_DAY', $type,
                'E'.$rows[0], $matches[0]['well'],
                $matches[0]['company'].' / '.$this->dateLabel($matches[0]['date'])
                .' has differing rows: '.$this->rowList($rows).'.');
        }
    }

    private function checkHistory(array $histories, string $type, array $groups, array &$findings): void
    {
        foreach ($histories as $records) {
            usort($records, static fn (array $a, array $b): int => [$a['date'], $a['row']] <=> [$b['date'], $b['row']]);
            $previous = null;
            foreach ($records as $record) {
                if ($previous === null) {
                    $previous = $record;
                    continue;
                }
                $gap = $record['date'] - $previous['date'];
                if ($gap < 1 || $gap > self::MAX_HISTORY_GAP_DAYS) {
                    $previous = $record;
                    continue;
                }
                if (in_array('history', $groups, true)) {
                    $this->checkWellHistory($previous, $record, $type, $findings);
                }
                if (in_array('trends', $groups, true)) {
                    $this->checkTrends($previous, $record, $gap, $type, $findings);
                }
                if (in_array('summary', $groups, true)) {
                    $this->checkRepeatedSummary($previous, $record, $gap, $type, $findings);
                }
                $previous = $record;
            }
        }
    }

    private function checkWellHistory(array $old, array $new, string $type, array &$findings): void
    {
        if ($old['field'] !== '' && $new['field'] !== ''
            && $this->normalizedName($old['field']) !== $this->normalizedName($new['field'])) {
            $this->add($findings, 'history', 'warning', 'WELL_FIELD_CHANGE', $type,
                'D'.$new['row'], $new['field'], $new['well'].' had field "'.$old['field']
                .'" at row '.$old['row'].'; now "'.$new['field'].'".');
        }
        if ($old['start'] !== null && $new['start'] !== null && $old['start'] !== $new['start']) {
            $label = $type === 'drilling' ? 'Spud date' : 'Start-operation date';
            $this->add($findings, 'history', 'warning', 'WELL_START_CHANGE', $type,
                'H'.$new['row'], $this->dateLabel($new['start']),
                $new['well'].': '.$label.' was '.$this->dateLabel($old['start'])
                .' at row '.$old['row'].'; now '.$this->dateLabel($new['start']).'.');
        }
    }

    private function checkTrends(array $old, array $new, int $gap, string $type, array &$findings): void
    {
        // A changed spud/start date may indicate a new campaign, not a trend.
        if ($old['start'] !== null && $new['start'] !== null && $old['start'] !== $new['start']) {
            return;
        }
        if ($type === 'drilling' && $old['depth'] !== null && $new['depth'] !== null
            && $old['depth'] > 0 && $new['depth'] > 0) {
            $delta = $new['depth'] - $old['depth'];
            if ($delta < 0) {
                $this->add($findings, 'trends', 'warning', 'DEPTH_DECREASE', $type,
                    'K'.$new['row'], (string) $new['depth'],
                    $new['well'].': current depth fell from '.$old['depth'].' at row '
                    .$old['row'].'. Check for sidetrack or correction.');
            } elseif ($gap === 1 && $new['progress'] !== null && $new['progress'] > 0
                && abs($delta - $new['progress']) > max(100, $new['progress'] * 0.5)) {
                $this->add($findings, 'trends', 'warning', 'FOOTAGE_MISMATCH', $type,
                    'J'.$new['row'], (string) $new['progress'],
                    $new['well'].': reported footage differs from one-day depth change ('
                    .$delta.') since row '.$old['row'].'.');
            }
        }
        if ($old['cost'] !== null && $new['cost'] !== null && $old['cost'] > 0
            && $new['cost'] < $old['cost'] - max(1, $old['cost'] * 0.01)) {
            $column = $type === 'drilling' ? 'M' : 'J';
            $this->add($findings, 'trends', 'warning', 'COST_DECREASE', $type,
                $column.$new['row'], (string) $new['cost'],
                $new['well'].': cumulative cost fell from '.$old['cost'].' at row '
                .$old['row'].'. Check for reset or correction.');
        }
    }

    private function checkSummary(array $record, string $type, array &$findings): void
    {
        $summary = $record['summary'];
        if ($summary === '' || in_array(mb_strtoupper($summary), ['N/A', 'NA', 'NONE', '-'], true)) {
            $this->add($findings, 'summary', 'warning', 'SUMMARY_MISSING', $type,
                $record['summary_cell'], $summary, 'Summary is empty or a placeholder.');
            return;
        }
        if (mb_strlen($summary) < self::MIN_SUMMARY_LENGTH) {
            $this->add($findings, 'summary', 'info', 'SUMMARY_SHORT', $type,
                $record['summary_cell'], $summary, 'Summary has fewer than 20 characters; review for completeness.');
        }
        if (mb_strpos($summary, "\u{FFFD}") !== false
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $summary)) {
            $this->add($findings, 'summary', 'warning', 'SUMMARY_TEXT', $type,
                $record['summary_cell'], mb_substr($summary, 0, 80),
                'Summary contains replacement or control characters.');
        }
    }

    private function checkRepeatedSummary(array $old, array $new, int $gap, string $type, array &$findings): void
    {
        if ($gap !== 1 || mb_strlen($new['summary']) < self::REPEATED_SUMMARY_LENGTH) {
            return;
        }
        $normalize = static fn (string $text): string => mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $text) ?? $text));
        if ($normalize($old['summary']) === $normalize($new['summary'])) {
            $this->add($findings, 'summary', 'info', 'SUMMARY_REPEATED', $type,
                $new['summary_cell'], mb_substr($new['summary'], 0, 80),
                $new['well'].' has an identical long summary on the previous report day (row '.$old['row'].').');
        }
    }

    private function excelDay(Worksheet $sheet, string $address): ?int
    {
        $cell = $sheet->getCell($address);
        $value = $cell->getValue();
        return $cell->getDataType() === DataType::TYPE_NUMERIC && is_numeric($value)
            && (float) $value > 0 && ExcelDate::isDateTime($cell) ? (int) floor((float) $value) : null;
    }

    private function number(Worksheet $sheet, ?string $column, int $row): ?float
    {
        if ($column === null) {
            return null;
        }
        $cell = $sheet->getCell($column.$row);
        return $cell->getDataType() === DataType::TYPE_NUMERIC && is_numeric($cell->getValue())
            ? (float) $cell->getValue() : null;
    }

    private function normalizedName(string $value): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtoupper($value)) ?? '';
    }

    private function normalizedHeader(string $value): string
    {
        return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $value) ?? $value));
    }

    private function dateLabel(int $serial): string
    {
        return ExcelDate::excelToDateTimeObject($serial)->format('m/d/Y');
    }

    private function rowList(array $rows): string
    {
        $shown = array_slice($rows, 0, 10);
        return implode(', ', $shown).(count($rows) > 10 ? ' … ('.count($rows).' total)' : '');
    }

    private function add(array &$findings, string $group, string $severity, string $code,
        string $workbook, string $cell, string $value, string $detail): void
    {
        $findings[] = compact('group', 'severity', 'code', 'workbook', 'cell', 'value', 'detail');
    }
}
