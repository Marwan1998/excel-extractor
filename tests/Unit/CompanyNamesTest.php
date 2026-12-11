<?php

namespace Tests\Unit;

use App\Services\CompanyNames;
use App\Services\Pdf\NOCWellExtractor;
use App\Services\Pdf\NOCWellExtractorWorkover;
use ReflectionMethod;
use Tests\TestCase;

class CompanyNamesTest extends TestCase
{
    public function test_drilling_and_workover_use_the_same_configured_company_names(): void
    {
        $examples = [
            'Akakus Oil Operations' => 'AKAKUS Oil Operations',
            'Arabian Gulf Oil Company' => 'AGOCO',
            'Harouge Oil Operations' => 'HOO',
            'Harouge Oil Company' => 'HOO',
            'Sarir Oil Operation B.V.' => 'SOO',
            'Sirte Oil Company' => 'Sirte Oil Company',
            'Waha Oil Company' => 'Waha Oil Company',
            'Zueitina Oil Company' => 'ZOC',
            'Mellitah Oil & Gas B.V. Libyan Branch' => 'MOG',
            'Repsol Exp. Murzuq S.A' => 'Repsol Exp. Murzuq S.A',
            'Zallaf Co.' => 'Zallaf Oil and Gas',
            'ENI North Africa & BP' => 'ENI North Africa & BP',
            'SIPEX (Sonatrach)' => 'SIPEX (Sonatrach)',
            'ARKENU' => 'ARKENU',
        ];

        foreach ([new NOCWellExtractor(), new NOCWellExtractorWorkover()] as $extractor) {
            $method = new ReflectionMethod($extractor, 'normalizeCompanyName');
            $method->setAccessible(true);
            foreach ($examples as $source => $expected) {
                self::assertSame($expected, $method->invoke($extractor, $source, false), $source);
            }
            self::assertNull($method->invoke($extractor, 'Unknown Operations', false));
        }
    }

    public function test_canonical_display_names_and_folder_aliases_come_from_one_config(): void
    {
        self::assertSame('WOC', CompanyNames::code('WAHA Oil Company'));
        self::assertSame('WOC', CompanyNames::folderCode('waha'));
        self::assertSame('AOO', CompanyNames::code('AKAKUS Oil Operations'));
        self::assertSame('Waha Oil Company', CompanyNames::displayForCode('WOC'));

        config()->set('company_names.display.WOC', 'Configured Waha Name');
        self::assertSame('Configured Waha Name', CompanyNames::display('Waha Oil Company'));
    }
}
