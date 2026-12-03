<?php

namespace App\Services\ReportAutomation;

use App\Services\RunExtraction\ResolvesWorkbookPath;
use DateTimeImmutable;
use DateTimeInterface;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use RuntimeException;

class WorkbookReportPresence
{
    use ResolvesWorkbookPath;

    private const COLUMNS = [
        'drilling' => ['company' => 'A', 'date' => 'B'],
        'workover' => ['company' => 'B', 'date' => 'A'],
    ];

    private const COMPANY_NAMES = [
        'AGOCO' => 'AGOCO',
        'ARABIAN GULF OIL COMPANY' => 'AGOCO',
        'AOO' => 'AOO',
        'AKAKUS OIL OPERATIONS' => 'AOO',
        'SOC' => 'SOC',
        'SIRTE OIL COMPANY' => 'SOC',
        'WOC' => 'WOC',
        'WAHA' => 'WOC',
        'WAHA OIL COMPANY' => 'WOC',
    ];

    public function read(array $types): array
    {
        $presence = [];
        $dates = [];
        $invalidDates = [];

        foreach ($types as $type) {
            if (!isset(self::COLUMNS[$type])) {
                throw new RuntimeException("Unknown workbook type: {$type}");
            }
            $configured = (string) config("report_automation.workbooks.{$type}", '');
            $source = $this->resolveWorkbookPathName($configured);
            if (!is_file($source)) {
                throw new RuntimeException("The {$type} workbook does not exist: {$source}");
            }
            $this->readCopy($source, $type, $presence, $dates, $invalidDates);
        }

        return [
            'presence' => $presence,
            'dates' => $dates,
            'invalid_dates' => $invalidDates,
        ];
    }

    private function readCopy(
        string $source,
        string $type,
        array &$presence,
        array &$dates,
        array &$invalidDates
    ): void {
        $directory = storage_path('app/report-qc');
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException("Cannot create the workbook QC directory: {$directory}");
        }
        $temporary = tempnam($directory, "missing-{$type}-");
        if ($temporary === false) {
            throw new RuntimeException('Cannot create a temporary workbook copy.');
        }

        $book = null;
        try {
            clearstatcache(true, $source);
            $size = filesize($source);
            $modified = filemtime($source);
            if (!copy($source, $temporary)) {
                throw new RuntimeException("Cannot copy the {$type} workbook for the missing-report check.");
            }
            clearstatcache(true, $source);
            if ($size !== filesize($source) || $modified !== filemtime($source)) {
                throw new RuntimeException("The {$type} workbook changed while it was copied. Please retry.");
            }

            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(true);
            $reader->setReadFilter(new class implements IReadFilter {
                public function readCell($columnAddress, $row, $worksheetName = ''): bool
                {
                    return $row === 1 || $columnAddress === 'A' || $columnAddress === 'B';
                }
            });
            $book = $reader->load($temporary);
            $sheet = $book->getActiveSheet();
            $columns = self::COLUMNS[$type];
            $companyHeader = $this->normalizeHeader($sheet->getCell($columns['company'].'1')->getValue());
            $dateHeader = $this->normalizeHeader($sheet->getCell($columns['date'].'1')->getValue());
            if ($companyHeader !== 'company name' || $dateHeader !== 'report date') {
                throw new RuntimeException("The {$type} workbook has unexpected company/date headers.");
            }

            $invalidDates[$type] = 0;
            for ($row = 2; $row <= $sheet->getHighestDataRow(); $row++) {
                $company = $this->companyCode($sheet->getCell($columns['company'].$row)->getValue());
                if ($company === null) {
                    continue;
                }
                $date = $this->dateKey($sheet->getCell($columns['date'].$row)->getValue());
                if ($date === null) {
                    $invalidDates[$type]++;
                    continue;
                }
                $presence[$date][$type][$company] = ($presence[$date][$type][$company] ?? 0) + 1;
                $dates[$date] = true;
            }
        } finally {
            if ($book instanceof Spreadsheet) {
                $book->disconnectWorksheets();
            }
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function normalizeHeader($value): string
    {
        return strtolower(preg_replace('/\s+/', ' ', trim((string) $value)));
    }

    private function companyCode($value): ?string
    {
        $name = strtoupper(preg_replace('/\s+/', ' ', trim((string) $value)));

        return self::COMPANY_NAMES[$name] ?? null;
    }

    private function dateKey($value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_numeric($value) && (float) $value > 0) {
            $date = ExcelDate::excelToDateTimeObject((float) $value);

            return $date->format('Y-m-d');
        }
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        foreach (['!m/d/Y', '!n/j/Y', '!Y-m-d', '!d-M-y', '!d-M-Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, trim($value));
            if ($date !== false && $date->format(substr($format, 1)) === trim($value)) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }
}
