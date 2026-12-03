<?php

namespace App\Services\ReportAutomation;

use App\Services\RunExtraction\ResolvesWorkbookPath;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use RuntimeException;
use Throwable;
use ZipArchive;

class WorkbookQcFixService
{
    use ResolvesWorkbookPath;

    public const AUTOMATIC_CODES = ['DATE_TYPE', 'NUMBER_TYPE', 'NAME_VARIANTS'];

    public function preview(string $type, array $codes): array
    {
        if (!in_array($type, ['drilling', 'workover'], true)) {
            throw new RuntimeException("Unknown workbook type: {$type}");
        }

        $source = $this->sourcePath($type);
        $sha256 = hash_file('sha256', $source);
        if ($sha256 === false) {
            throw new RuntimeException("Cannot hash workbook: {$source}");
        }

        $checks = array_diff($codes, self::AUTOMATIC_CODES) === []
            ? ['basic'] : WorkbookDataQualityChecker::GROUPS;
        $findings = (new WorkbookDataQualityChecker())->check(
            [$type], 15, false, $checks, [$type => $source]
        )['findings'];
        $book = IOFactory::load($source);
        $sheet = $book->getActiveSheet();
        $selected = array_fill_keys($codes, true);
        $proposals = [];
        $manual = [];
        try {
            foreach ($findings as $finding) {
                if (!isset($selected[$finding['code']])) {
                    continue;
                }
                if ($finding['code'] === 'NAME_VARIANTS') {
                    continue; // Grouped finding; inspect every actual cell below.
                }
                $proposal = $this->proposal($sheet, $type, $finding);
                if ($proposal === null) {
                    $manual[] = $finding;
                } else {
                    $proposals[] = $proposal;
                }
            }
            if (isset($selected['NAME_VARIANTS'])) {
                [$nameProposals, $nameManual] = $this->nameVariantDecisions($sheet, $type);
                array_push($proposals, ...$nameProposals);
                array_push($manual, ...$nameManual);
            }
        } finally {
            $book->disconnectWorksheets();
        }
        if (hash_file('sha256', $source) !== $sha256) {
            throw new RuntimeException('The workbook changed during preview. Run the command again.');
        }

        $plan = [
            'type' => $type,
            'workbook' => $source,
            'workbook_sha256' => $sha256,
            'selected_codes' => $codes,
            'proposals' => $proposals,
            'manual_findings' => $manual,
        ];
        $plan['plan_hash'] = hash('sha256', json_encode($plan,
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        return $plan;
    }

    public function apply(string $type, array $codes, string $expectedPlanHash): array
    {
        $source = $this->sourcePath($type);
        $lockDirectory = (string) config('report_automation.state.lock_directory');
        if (!is_dir($lockDirectory)
            && !mkdir($lockDirectory, 0775, true)
            && !is_dir($lockDirectory)) {
            throw new RuntimeException("Cannot create workbook lock directory: {$lockDirectory}");
        }
        $lockPath = rtrim($lockDirectory, DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR.hash('sha256', $source).'.lock';
        $lock = fopen($lockPath, 'c+');
        if ($lock === false) {
            throw new RuntimeException("Cannot open workbook lock: {$lockPath}");
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException("Cannot lock workbook: {$source}");
            }
            $plan = $this->preview($type, $codes);
            if (!hash_equals($plan['plan_hash'], $expectedPlanHash)) {
                throw new RuntimeException('The preview is stale or options changed. Run preview again.');
            }
            if ($plan['proposals'] === []) {
                throw new RuntimeException('No safe automatic fixes are available in this plan.');
            }

            return $this->applyLocked($plan);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function proposal($sheet, string $type, array $finding): ?array
    {
        if (($finding['workbook'] ?? '') !== $type
            || !preg_match('/^[A-Z]+[2-9][0-9]*$/', (string) ($finding['cell'] ?? ''))) {
            return null;
        }
        $address = $finding['cell'];
        $cell = $sheet->getCell($address);
        $value = $cell->getValue();
        $dataType = $cell->getDataType();
        if ($dataType === DataType::TYPE_FORMULA) {
            return null;
        }

        if ($finding['code'] === 'NUMBER_TYPE') {
            $blank = $value === null || (is_string($value) && trim($value) === '');
            $dash = is_string($value) && trim($value) === '-';
            $number = ($blank || $dash) ? 0 : $this->strictNumber($value);
            if ($number === null) {
                return null;
            }
            return [
                'code' => 'NUMBER_TYPE',
                'cell' => $address,
                'from' => $value,
                'from_type' => $dataType,
                'to' => $number,
                'to_type' => DataType::TYPE_NUMERIC,
                'format' => null,
                'reason' => $blank
                    ? 'Blank numeric cell in an occupied report row: fill with 0.'
                    : ($dash
                        ? 'Dash placeholder in a numeric report column: replace with 0.'
                        : 'Valid numeric text: store as an Excel number.'),
            ];
        }
        if ($finding['code'] !== 'DATE_TYPE') {
            return null;
        }
        $serial = $this->strictDateSerial($value, $dataType);
        if ($serial === null) {
            return null;
        }
        $reportDateColumn = $type === 'drilling' ? 'B' : 'A';
        $format = strpos($address, $reportDateColumn) === 0
            ? 'd-mmm-yy' : 'mm/dd/yyyy';

        return [
            'code' => 'DATE_TYPE',
            'cell' => $address,
            'from' => $value,
            'from_type' => $dataType,
            'to' => $serial,
            'to_type' => DataType::TYPE_NUMERIC,
            'format' => $format,
            'reason' => 'Valid date text: store as an Excel date.',
        ];
    }

    private function nameVariantDecisions($sheet, string $type): array
    {
        $groups = [];
        $companyColumn = $type === 'drilling' ? 'A' : 'B';
        $reportDateColumn = $type === 'drilling' ? 'B' : 'A';
        foreach (['field_name' => 'D', 'well_name' => 'E', 'rig_name' => 'F'] as $name => $column) {
            for ($row = 2; $row <= $sheet->getHighestDataRow(); $row++) {
                $occupied = false;
                foreach ([$companyColumn, $reportDateColumn, 'D', 'E', 'F'] as $checkColumn) {
                    $check = $sheet->getCell($checkColumn.$row)->getValue();
                    if ($check !== null && trim((string) $check) !== '') {
                        $occupied = true;
                        break;
                    }
                }
                if (!$occupied) {
                    continue;
                }
                $cell = $sheet->getCell($column.$row);
                $value = trim((string) $cell->getValue());
                if ($value === '') {
                    continue;
                }
                $key = preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtoupper($value));
                if ($name === 'field_name' && $key === 'LEHEIB') {
                    $key = 'LEHIB';
                }
                if ($key !== '') {
                    $groups[$name][$key][$value]['cells'][] = [
                        'address' => $column.$row,
                        'value' => $cell->getValue(),
                        'type' => $cell->getDataType(),
                    ];
                }
            }
        }

        $proposals = [];
        $manual = [];
        foreach ($groups as $name => $keyGroups) {
            foreach ($keyGroups as $variants) {
                if (count($variants) < 2) {
                    continue;
                }
                $counts = [];
                $shapes = [];
                $cells = [];
                $hasFormula = false;
                foreach ($variants as $variant => $uses) {
                    $display = $this->cleanNameDisplay($name, $variant);
                    $counts[$display] = ($counts[$display] ?? 0) + count($uses['cells']);
                    $shapes[$this->nameShape($name, $display)] = true;
                    foreach ($uses['cells'] as $cell) {
                        $cells[] = $cell;
                        $hasFormula = $hasFormula || $cell['type'] === DataType::TYPE_FORMULA;
                    }
                }
                $reason = '';
                if (count($shapes) !== 1) {
                    $reason = 'Punctuation changes the name structure; choose a canonical name manually.';
                } elseif ($hasFormula) {
                    $reason = 'A name is formula-driven; review this group manually.';
                } else {
                    $hyphenated = array_filter(array_keys($counts),
                        static fn (string $value): bool =>
                            preg_match('/[\p{L}\p{N}]-[\p{L}\p{N}]/u', $value) === 1);
                    $candidates = $hyphenated !== [] ? $hyphenated : array_keys($counts);
                    $highest = max(array_intersect_key($counts, array_flip($candidates)));
                    $winners = array_values(array_filter($candidates,
                        static fn (string $value): bool => $counts[$value] === $highest));
                    if (count($winners) !== 1) {
                        $reason = 'Canonical spelling is tied; choose one manually.';
                    } else {
                        $canonical = $winners[0];
                        $choice = $hyphenated !== []
                            ? 'preferred well-formed hyphenated spelling'
                            : 'most frequent spelling';
                        foreach ($cells as $cell) {
                            if ($cell['value'] === $canonical) {
                                continue;
                            }
                            $proposals[] = [
                                'code' => 'NAME_VARIANTS',
                                'cell' => $cell['address'],
                                'from' => $cell['value'],
                                'from_type' => $cell['type'],
                                'to' => $canonical,
                                'to_type' => DataType::TYPE_STRING,
                                'format' => null,
                                'reason' => "{$name}: {$choice}; ".$this->variantCounts($variants),
                            ];
                        }
                    }
                }
                if ($reason !== '') {
                    $manual[] = [
                        'group' => 'basic',
                        'severity' => 'warning',
                        'code' => 'NAME_VARIANTS',
                        'workbook' => $type,
                        'cell' => '',
                        'value' => $name,
                        'detail' => $reason.' '.$this->variantCounts($variants),
                    ];
                }
            }
        }
        return [$proposals, $manual];
    }

    private function cleanNameDisplay(string $name, string $value): string
    {
        $clean = preg_replace('/\s*([\/#-])\s*/u', '$1', trim($value));
        $clean = preg_replace('/\s+/u', ' ', $clean);
        if ($name === 'rig_name') {
            $clean = preg_replace('/\s+/u', '', $clean);
        }
        return $clean;
    }

    private function nameShape(string $name, string $value): string
    {
        if ($name === 'field_name'
            && in_array(mb_strtoupper($value), ['LEHIB', 'LEHEIB'], true)) {
            return 'LEHIB';
        }
        $shape = mb_strtoupper($value);
        if ($name === 'rig_name') {
            $shape = str_replace('#', '/', $shape);
        }
        return $shape;
    }

    private function variantCounts(array $variants): string
    {
        $items = [];
        foreach ($variants as $variant => $uses) {
            $items[] = '"'.$variant.'" ('.count($uses['cells']).')';
        }
        return implode(' vs ', $items);
    }

    private function strictNumber($value)
    {
        if (!is_string($value)) {
            return null;
        }
        $text = trim($value);
        if (!preg_match('/^[+-]?(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d+)?$/D', $text)) {
            return null;
        }
        $plain = str_replace(',', '', $text);
        if (strlen(preg_replace('/\D/', '', $plain)) > 15) {
            return null; // Excel cannot preserve more than 15 significant digits.
        }
        $number = strpos($plain, '.') === false ? (int) $plain : (float) $plain;
        return is_finite((float) $number) ? $number : null;
    }

    private function strictDateSerial($value, string $dataType): ?float
    {
        if ($dataType === DataType::TYPE_NUMERIC && is_numeric($value)) {
            $date = (float) $value;
            $minimum = ExcelDate::PHPToExcel(new \DateTimeImmutable('1950-01-01'));
            $maximum = ExcelDate::PHPToExcel(new \DateTimeImmutable('2100-12-31'));
            return $date >= $minimum && $date <= $maximum ? $date : null;
        }
        if (!is_string($value)) {
            return null;
        }
        $text = trim($value);
        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/D', $text, $match)) {
            [$month, $day, $year] = [(int) $match[1], (int) $match[2], (int) $match[3]];
        } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $text, $match)) {
            [$year, $month, $day] = [(int) $match[1], (int) $match[2], (int) $match[3]];
        } else {
            return null;
        }
        if ($year < 1950 || $year > 2100 || !checkdate($month, $day, $year)) {
            return null;
        }
        return ExcelDate::PHPToExcel(new \DateTimeImmutable(sprintf(
            '%04d-%02d-%02d', $year, $month, $day
        )));
    }

    private function applyLocked(array $plan): array
    {
        $source = $plan['workbook'];
        $directory = storage_path('app/report-qc/fix-working');
        $backupDirectory = storage_path('app/report-qc/fix-backups');
        foreach ([$directory, $backupDirectory] as $path) {
            if (!is_dir($path) && !mkdir($path, 0775, true) && !is_dir($path)) {
                throw new RuntimeException("Cannot create QC fix directory: {$path}");
            }
        }
        $working = tempnam($directory, 'fix-');
        if ($working === false) {
            throw new RuntimeException('Cannot create a temporary workbook for fixing.');
        }
        $book = null;
        try {
            if (!copy($source, $working)) {
                throw new RuntimeException('Cannot copy the workbook for fixing.');
            }
            $book = IOFactory::load($working);
            $sheet = $book->getActiveSheet();
            foreach ($plan['proposals'] as $proposal) {
                $cell = $sheet->getCell($proposal['cell']);
                if ($cell->getValue() !== $proposal['from']
                    || $cell->getDataType() !== $proposal['from_type']) {
                    throw new RuntimeException('Cell changed since preview: '.$proposal['cell']);
                }
                $cell->setValueExplicit($proposal['to'], $proposal['to_type']);
                if ($proposal['format'] !== null) {
                    $sheet->getStyle($proposal['cell'])->getNumberFormat()
                        ->setFormatCode($proposal['format']);
                }
            }
            IOFactory::createWriter($book, 'Xlsx')->save($working);
            $book->disconnectWorksheets();
            $book = null;

            $this->verifyCandidate($plan, $working);
            if (hash_file('sha256', $source) !== $plan['workbook_sha256']) {
                throw new RuntimeException('The workbook changed while the fix was prepared.');
            }

            $backup = $backupDirectory.'/'.basename($source).'-'
                .gmdate('Ymd-His').'-'.substr($plan['plan_hash'], 0, 8)
                .'-'.bin2hex(random_bytes(3)).'.xlsx';
            if (!copy($source, $backup)
                || hash_file('sha256', $backup) !== $plan['workbook_sha256']) {
                throw new RuntimeException('Cannot verify the pre-fix workbook backup.');
            }

            $beside = dirname($source).'/.'.basename($source)
                .'.qc-fix-'.bin2hex(random_bytes(6)).'.tmp';
            try {
                if (!copy($working, $beside)) {
                    throw new RuntimeException('Cannot stage the fixed workbook beside the source.');
                }
                if (hash_file('sha256', $source) !== $plan['workbook_sha256']) {
                    throw new RuntimeException('The workbook changed before replacement.');
                }
                if (!rename($beside, $source)) {
                    throw new RuntimeException('Cannot replace the workbook. It may be open in Excel.');
                }
            } finally {
                if (is_file($beside)) {
                    unlink($beside);
                }
            }

            $result = [
                'type' => $plan['type'],
                'fixed_count' => count($plan['proposals']),
                'manual_count' => count($plan['manual_findings']),
                'backup' => $backup,
                'workbook' => $source,
                'plan_hash' => $plan['plan_hash'],
            ];
            try {
                (new ReportStatusStore())->appendEvent('qc_fix_applied', $result);
            } catch (Throwable $exception) {
                $result['event_log_error'] = $exception->getMessage();
            }
            return $result;
        } finally {
            if ($book instanceof Spreadsheet) {
                $book->disconnectWorksheets();
            }
            if (is_file($working)) {
                unlink($working);
            }
        }
    }

    private function verifyCandidate(array $plan, string $working): void
    {
        if ($this->zipParts($plan['workbook']) !== $this->zipParts($working)) {
            throw new RuntimeException('Workbook package components changed; fix was not applied.');
        }
        $this->assertSensitivePartsUnchanged($plan['workbook'], $working);
        $before = IOFactory::load($plan['workbook']);
        $after = IOFactory::load($working);
        try {
            if ($before->getSheetCount() !== $after->getSheetCount()) {
                throw new RuntimeException('Worksheet count changed; fix was not applied.');
            }
            $changed = array_fill_keys(array_column($plan['proposals'], 'cell'), true);
            foreach ($before->getAllSheets() as $index => $oldSheet) {
                $newSheet = $after->getSheet($index);
                if ($oldSheet->getTitle() !== $newSheet->getTitle()
                    || $oldSheet->getHighestDataRow() !== $newSheet->getHighestDataRow()
                    || $oldSheet->getHighestDataColumn() !== $newSheet->getHighestDataColumn()) {
                    throw new RuntimeException('Worksheet structure changed; fix was not applied.');
                }
                if ($this->tableRanges($oldSheet) !== $this->tableRanges($newSheet)) {
                    throw new RuntimeException('Excel table structure changed; fix was not applied.');
                }
                $last = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString(
                    $oldSheet->getHighestDataColumn()
                );
                for ($row = 1; $row <= $oldSheet->getHighestDataRow(); $row++) {
                    for ($column = 1; $column <= $last; $column++) {
                        $address = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($column).$row;
                        if ($index === $before->getActiveSheetIndex() && isset($changed[$address])) {
                            continue;
                        }
                        $old = $oldSheet->getCell($address);
                        $new = $newSheet->getCell($address);
                        if ($old->getValue() !== $new->getValue()
                            || $old->getDataType() !== $new->getDataType()
                            || $oldSheet->getStyle($address)->getHashCode()
                                !== $newSheet->getStyle($address)->getHashCode()) {
                            throw new RuntimeException("Unrelated cell changed at {$address}; fix was not applied.");
                        }
                    }
                }
            }
            foreach ($plan['proposals'] as $proposal) {
                $cell = $after->getActiveSheet()->getCell($proposal['cell']);
                $matches = $proposal['to_type'] === DataType::TYPE_NUMERIC
                    ? (float) $cell->getValue() === (float) $proposal['to']
                    : $cell->getValue() === $proposal['to'];
                if ($cell->getDataType() !== $proposal['to_type'] || !$matches) {
                    throw new RuntimeException('Proposed fix did not persist: '.$proposal['cell']);
                }
            }
        } finally {
            $before->disconnectWorksheets();
            $after->disconnectWorksheets();
        }

        $checker = new WorkbookDataQualityChecker();
        $beforeQc = $checker->check([$plan['type']], 15, false,
            WorkbookDataQualityChecker::GROUPS, [$plan['type'] => $plan['workbook']]);
        $afterQc = $checker->check([$plan['type']], 15, false,
            WorkbookDataQualityChecker::GROUPS, [$plan['type'] => $working]);
        $newFindings = (new WorkbookExtractionQualityCheck())->newFindings(
            $beforeQc['findings'], $afterQc['findings']
        );
        if ($newFindings !== []) {
            throw new RuntimeException('Fix introduced new QC findings; workbook was not replaced.');
        }
        foreach ($plan['proposals'] as $proposal) {
            foreach ($afterQc['findings'] as $finding) {
                if ($finding['code'] === $proposal['code']
                    && $finding['cell'] === $proposal['cell']) {
                    throw new RuntimeException('QC finding remained at '.$proposal['cell']
                        .'; workbook was not replaced.');
                }
            }
        }
    }

    private function zipParts(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException("Cannot open workbook package: {$path}");
        }
        try {
            $names = [];
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $names[] = $zip->getNameIndex($index);
            }
            sort($names);
            return $names;
        } finally {
            $zip->close();
        }
    }

    private function tableRanges($sheet): array
    {
        $tables = [];
        foreach ($sheet->getTableCollection() as $table) {
            $tables[$table->getName()] = $table->getRange();
        }
        ksort($tables);
        return $tables;
    }

    private function assertSensitivePartsUnchanged(string $source, string $candidate): void
    {
        $original = new ZipArchive();
        $updated = new ZipArchive();
        if ($original->open($source) !== true) {
            throw new RuntimeException('Cannot inspect original workbook package.');
        }
        try {
            if ($updated->open($candidate) !== true) {
                throw new RuntimeException('Cannot inspect candidate workbook package.');
            }
            try {
                foreach ($this->zipParts($source) as $part) {
                    if (!preg_match('~^(?:xl/(?:charts|drawings|pivotTables|externalLinks|'
                        .'connections|queryTables|embeddings|media|comments)/|'
                        .'customXml/|xl/vbaProject\.bin)~i', $part)) {
                        continue;
                    }
                    if ($original->getFromName($part) !== $updated->getFromName($part)) {
                        throw new RuntimeException(
                            "Native workbook component changed ({$part}); fix was not applied."
                        );
                    }
                }
            } finally {
                $updated->close();
            }
        } finally {
            $original->close();
        }
    }

    private function sourcePath(string $type): string
    {
        $configured = (string) config("report_automation.workbooks.{$type}");
        $source = $this->resolveWorkbookPathName($configured);
        if (!is_file($source)) {
            throw new RuntimeException("Workbook not found: {$source}");
        }
        return $source;
    }
}
