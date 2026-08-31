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

    public function test_non_finite_numbers_become_null_cells(): void
    {
        $this->assertNull(Tabular::cell(NAN));
        $this->assertNull(Tabular::cell(INF));
        $this->assertSame(6.5, Tabular::cell(6.5));
    }

    public function test_csv_headers_strip_a_utf8_bom(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'astario-bom-');
        file_put_contents($path, "\xEF\xBB\xBFsquadra,nome\nNapoli,Buongiorno\n");

        try {
            $rows = Tabular::csvRows($path);
            $this->assertSame(['squadra', 'nome'], array_keys($rows[0]));
            $this->assertSame('Napoli', $rows[0]['squadra']);
        } finally {
            unlink($path);
        }
    }
}
