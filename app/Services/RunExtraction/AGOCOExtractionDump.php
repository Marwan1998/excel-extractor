<?php

namespace App\Services\RunExtraction;

use App\Services\CompanyNames;
use App\Services\Pdf\AGOCOWellExtractor;
use PhpOffice\PhpSpreadsheet\IOFactory;
use App\Services\RunExtraction\ExtractionDump;

class AGOCOExtractionDump extends ExtractionDump
{
    public function __construct()
    {
        $this->extractorClass = AGOCOWellExtractor::class;
        $this->companyName = CompanyNames::displayForCode('AGOCO');
        $this->excelDBFileStoragePathName = (string) config('report_automation.workbooks.drilling', 'storage/app/DDR.xlsx');
    }
}
