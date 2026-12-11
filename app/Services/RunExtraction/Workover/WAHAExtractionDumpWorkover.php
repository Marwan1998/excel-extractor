<?php

namespace App\Services\RunExtraction\Workover;

use App\Services\CompanyNames;
use PhpOffice\PhpSpreadsheet\IOFactory;
use App\Services\RunExtraction\ExtractionDump;
use App\Services\Pdf\WAHAWellExtractorWorkover;
use App\Services\RunExtraction\ExtractionDumpWorkover;

class WAHAExtractionDumpWorkover extends ExtractionDumpWorkover
{
    public function __construct()
    {
        $this->extractorClass = WAHAWellExtractorWorkover::class;
        $this->companyName = CompanyNames::displayForCode('WOC');
        $this->excelDBFileStoragePathName = (string) config('report_automation.workbooks.workover', 'storage/app/DWR.xlsx');
    }
}
