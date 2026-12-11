<?php

namespace App\Services\RunExtraction\Workover;

use App\Services\CompanyNames;
use App\Services\Pdf\AGOCOWellExtractorWorkover;
use App\Services\RunExtraction\ExtractionDumpWorkover;

use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Carbon\Carbon;


class AGOCOExtractionDumpWorkover extends ExtractionDumpWorkover
{
    public function __construct()
    {
        $this->extractorClass = AGOCOWellExtractorWorkover::class;
        $this->companyName = CompanyNames::displayForCode('AGOCO');
        $this->excelDBFileStoragePathName = (string) config('report_automation.workbooks.workover', 'storage/app/DWR.xlsx');
    }

}
