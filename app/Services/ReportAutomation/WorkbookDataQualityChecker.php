<?php

namespace App\Services\ReportAutomation;

use App\Services\RunExtraction\ResolvesWorkbookPath;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;

class WorkbookDataQualityChecker
{
    use ResolvesWorkbookPath;

    public const GROUPS = ['basic', 'duplicates', 'integrity', 'history', 'trends', 'summary'];

    private const COLUMNS = [
        'drilling' => [
            'company' => 'A',
            'report_date' => 'B',
            'field_name' => 'D',
            'well_name' => 'E',
            'rig_name' => 'F',
            'optional_date' => 'H',
            'numbers' => ['I' => 'target_depth', 'J' => 'progress', 'K' => 'current_depth',
                'L' => 'authorized_cost', 'M' => 'cumulative_cost'],
        ],
        'workover' => [
            'company' => 'B',
            'report_date' => 'A',
            'field_name' => 'D',
            'well_name' => 'E',
            'rig_name' => 'F',
            'optional_date' => 'H',
            'numbers' => ['I' => 'authorized_cost', 'J' => 'cumulative_cost'],
        ],
    ];

    private array $findings = [];
    private array $variants = [];
    private array $rowCounts = [];
    private array $lengthBands = [];
    private array $missingRecords = [];
    private array $missingCounts = [];
    private array $checks = [];
    private int $maxWellNameLength = 15;

    public function check(
        array $types,
        int $maxWellNameLength = 15,
        bool $includeMissing = false,
        array $checks = self::GROUPS,
        array $workbookPaths = []
    ): array
    {
        $this->findings = [];
        $this->variants = [];
        $this->rowCounts = [];
        $this->lengthBands = [];
        $this->missingRecords = [];
        $this->missingCounts = [];
        $this->maxWellNameLength = $maxWellNameLength;
        $this->checks = $checks;

        foreach ($types as $type) {
            if (!isset(self::COLUMNS[$type])) {
                throw new RuntimeException("Unknown workbook type: {$type}");
            }

            $configured = (string) ($workbookPaths[$type]
                ?? config("report_automation.workbooks.{$type}"));
            $source = $this->resolveWorkbookPathName($configured);
            if (!is_file($source)) {
                throw new RuntimeException("The {$type} workbook does not exist: {$source}");
            }

            $this->checkCopy($source, $type);
        }

        if (in_array('basic', $checks, true)) {
            $this->addVariantFindings();
            if ($includeMissing) {
                $this->findings = array_merge($this->findings, $this->missingRecords);
            }
        }

        return [
            'findings' => $this->findings,
            'rows' => $this->rowCounts,
            'length_bands' => $this->lengthBands,
            'missing_counts' => $this->missingCounts,
            'checks' => $checks,
        ];
    }

    private function checkCopy(string $source, string $type): void
    {
        $directory = storage_path('app/report-qc');
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException("Cannot create the QC temporary directory: {$directory}");
        }

        $temporary = tempnam($directory, "qc-{$type}-");
        if ($temporary === false) {
            throw new RuntimeException('Cannot create a temporary workbook copy.');
        }

        $workbook = null;
        try {
            clearstatcache(true, $source);
            $size = filesize($source);
            $modified = filemtime($source);
            if (!copy($source, $temporary)) {
                throw new RuntimeException("Cannot copy the {$type} workbook for QC.");
            }
            clearstatcache(true, $source);
            if ($size !== filesize($source) || $modified !== filemtime($source)) {
                throw new RuntimeException("The {$type} workbook changed while it was being copied. Please retry QC.");
            }

            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(false); // Date validation needs Excel number formats.
            $workbook = $reader->load($temporary);
            $sheet = $workbook->getActiveSheet();
            $this->checkSheet($sheet, $type);
            if (array_intersect($this->checks, WorkbookAdvancedQualityChecker::GROUPS)) {
                $advanced = new WorkbookAdvancedQualityChecker();
                $this->findings = array_merge($this->findings,
                    $advanced->check($sheet, $type, $this->checks));
            }
        } finally {
            if ($workbook instanceof Spreadsheet) {
                $workbook->disconnectWorksheets();
            }
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function checkSheet(Worksheet $sheet, string $type): void
    {
        $columns = self::COLUMNS[$type];
        $this->rowCounts[$type] = 0;

        for ($row = 2; $row <= $sheet->getHighestDataRow(); $row++) {
            $company = trim((string) $sheet->getCell($columns['company'].$row)->getValue());
            $field = trim((string) $sheet->getCell($columns['field_name'].$row)->getValue());
            $well = trim((string) $sheet->getCell($columns['well_name'].$row)->getValue());
            $rig = trim((string) $sheet->getCell($columns['rig_name'].$row)->getValue());
            $dateValue = $sheet->getCell($columns['report_date'].$row)->getValue();
            if ($company === '' && $field === '' && $well === '' && $rig === ''
                && ($dateValue === null || $dateValue === '')) {
                continue;
            }

            $this->rowCounts[$type]++;
            if (!in_array('basic', $this->checks, true)) {
                continue;
            }
            foreach (['field_name', 'well_name', 'rig_name'] as $name) {
                $column = $columns[$name];
                $value = trim((string) $sheet->getCell($column.$row)->getValue());
                if ($value !== '') {
                    $this->recordVariant($name, $value, $type, $column.$row);
                }
            }

            $context = '';
            if ($field === '' || $well === '') {
                $displayDate = $sheet->getCell($columns['report_date'].$row)->getFormattedValue();
                $context = "Company: {$company}; well: {$well}; report date: "
                    .$this->displayValue($displayDate);
            }
            if ($field === '') {
                $this->recordMissing('field_name', $type, $columns['field_name'].$row, $context);
            }
            $this->checkWellName($well, $type, $columns['well_name'].$row, $context);
            $this->checkDate($sheet, $columns['report_date'].$row, $type, 'report_date', false);
            $this->checkDate($sheet, $columns['optional_date'].$row, $type,
                $type === 'drilling' ? 'spud_date' : 'start_operation', true);

            foreach ($columns['numbers'] as $column => $name) {
                $cell = $sheet->getCell($column.$row);
                if ($cell->getDataType() !== DataType::TYPE_NUMERIC
                    || !is_numeric($cell->getValue())) {
                    $this->addFinding('error', 'NUMBER_TYPE', $type, $column.$row,
                        $this->displayValue($cell->getValue()), "{$name} must be a numeric Excel cell.");
                }
            }
        }
    }

    private function checkDate(
        Worksheet $sheet,
        string $address,
        string $type,
        string $name,
        bool $optional
    ): void {
        $cell = $sheet->getCell($address);
        $value = $cell->getValue();
        if ($optional && ($value === null || $value === '')) {
            return;
        }
        if ($cell->getDataType() !== DataType::TYPE_NUMERIC
            || !is_numeric($value)
            || (float) $value <= 0
            || !ExcelDate::isDateTime($cell)) {
            $this->addFinding('error', 'DATE_TYPE', $type, $address,
                $this->displayValue($value), "{$name} must be a numeric Excel date cell.");
        }
    }

    private function checkWellName(string $well, string $type, string $address, string $context): void
    {
        if ($well === '') {
            $this->recordMissing('well_name', $type, $address, $context);
            return;
        }

        $length = mb_strlen($well);
        $band = $length <= $this->maxWellNameLength ? 'within_limit' : 'over_limit';
        $this->lengthBands[$type][$band] = ($this->lengthBands[$type][$band] ?? 0) + 1;

        if ($length > $this->maxWellNameLength) {
            $this->addFinding('warning', 'WELL_NAME_LENGTH', $type, $address, $well,
                "Well name is {$length} characters; the review maximum is {$this->maxWellNameLength}.");
        }
    }

    private function recordMissing(string $name, string $type, string $address, string $context): void
    {
        $this->missingCounts[$type][$name] = ($this->missingCounts[$type][$name] ?? 0) + 1;
        $this->missingRecords[] = [
            'group' => 'basic',
            'severity' => 'info',
            'code' => strtoupper($name).'_MISSING',
            'workbook' => $type,
            'cell' => $address,
            'value' => '(blank)',
            'detail' => $context,
        ];
    }

    private function recordVariant(string $name, string $value, string $type, string $address): void
    {
        $key = $this->normalizedName($name, $value);
        if ($key === '') {
            return;
        }

        $variant = &$this->variants[$name][$key][$value];
        $variant['count'] = ($variant['count'] ?? 0) + 1;
        $workbook = $type === 'drilling' ? 'DDR' : 'DWR';
        $variant['workbooks'][$workbook] = true;
        if (count($variant['locations'] ?? []) < 4) {
            $variant['locations'][] = $workbook.'!'.$address;
        }
    }

    private function normalizedName(string $name, string $value): string
    {
        $key = preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtoupper($value));
        if ($name === 'field_name' && $key === 'LEHEIB') {
            return 'LEHIB';
        }

        return $key ?? '';
    }

    private function addVariantFindings(): void
    {
        foreach ($this->variants as $name => $groups) {
            foreach ($groups as $variants) {
                if (count($variants) < 2) {
                    continue;
                }

                $details = [];
                $workbooks = [];
                foreach ($variants as $value => $uses) {
                    $details[] = '"'.$value.'" ('.$uses['count'].'; '.implode(', ', $uses['locations']).')';
                    $workbooks += $uses['workbooks'];
                }

                $this->addFinding('warning', 'NAME_VARIANTS', implode('/', array_keys($workbooks)), '',
                    $name, implode(' vs ', $details));
            }
        }
    }

    private function addFinding(
        string $severity,
        string $code,
        string $workbook,
        string $cell,
        string $value,
        string $detail
    ): void {
        $this->findings[] = ['group' => 'basic']
            + compact('severity', 'code', 'workbook', 'cell', 'value', 'detail');
    }

    private function displayValue($value): string
    {
        return $value === null ? '(blank)' : (string) $value;
    }
}
