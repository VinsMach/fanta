<?php

namespace Tests\Unit;

use App\Advisor\Support\Tabular;
use Tests\TestCase;

class TabularTest extends TestCase
{
    public function test_serie_a_calendar_workbook_loads(): void
    {
        $rows = Tabular::excelRows(base_path('data/raw/calendario_2026_27.xlsx'), 'matches', 1);

        $this->assertGreaterThan(300, count($rows));
        $this->assertArrayHasKey('matchday', $rows[0]);
    }

    public function test_open_basedir_warnings_on_zip_paths_are_ignored(): void
    {
        $loaded = false;
        $method = new \ReflectionMethod(Tabular::class, 'withoutOpenBasedirWarnings');
        $result = $method->invoke(null, function () use (&$loaded) {
            $loaded = file_exists('/xl/tables/table1.xml');

            return 'ok';
        });

        $this->assertSame('ok', $result);
        $this->assertFalse($loaded);
    }
}
