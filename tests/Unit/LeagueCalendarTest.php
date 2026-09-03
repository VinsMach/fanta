<?php

namespace Tests\Unit;

use App\Advisor\LeagueCalendar;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class LeagueCalendarTest extends TestCase
{
    /**
     * @return list<list<mixed>>
     */
    private function legacyGrid(): array
    {
        return [
            ['1ª Giornata lega', null, '3ª Giornata serie a', null, null, null, '2ª Giornata lega', null, '4ª Giornata serie a', null],
            ['Alpha', 0, 0, 'Beta', null, null, 'Alpha', 0, 0, 'Gamma'],
            ['Gamma', 0, 0, 'Delta', null, null, 'Beta', 0, 0, 'Delta'],
            ['3ª Giornata lega', null, '5ª Giornata serie a', null, null, null, null, null, null, null],
            ['Alpha', 0, 0, 'Delta', null, null, null, null, null, null],
            ['Beta', 0, 0, 'Gamma', null, null, null, null, null, null],
        ];
    }

    public function test_parser_infers_participants_and_fixture_counts(): void
    {
        $calendar = LeagueCalendar::parseLegacyTwoBlockGrid($this->legacyGrid(), 'friends');

        $this->assertSame(4, $calendar['participants_count']);
        $this->assertSame(['Alpha', 'Beta', 'Delta', 'Gamma'], $calendar['teams']);
        $this->assertSame([1, 2, 3], array_column($calendar['matchdays'], 'number'));
        $this->assertSame([2, 2, 2], array_map(fn ($day) => count($day['fixtures']), $calendar['matchdays']));
        $this->assertSame(
            [['home' => 'Alpha', 'away' => 'Gamma'], ['home' => 'Beta', 'away' => 'Delta']],
            $calendar['matchdays'][1]['fixtures'],
        );
    }

    public function test_parser_rejects_team_playing_twice(): void
    {
        $grid = $this->legacyGrid();
        $grid[2][0] = 'Alpha';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('more than once');
        LeagueCalendar::parseLegacyTwoBlockGrid($grid, 'friends');
    }

    public function test_template_is_a_parseable_legacy_workbook(): void
    {
        $path = sys_get_temp_dir().'/lega-cal-'.bin2hex(random_bytes(4)).'.xlsx';
        file_put_contents($path, LeagueCalendar::buildLegacyCalendarTemplate());
        $calendar = LeagueCalendar::preprocessLegacyCalendar($path, 'example');
        @unlink($path);

        $this->assertSame([
            'Squadra 1', 'Squadra 2', 'Squadra 3', 'Squadra 4',
            'Squadra 5', 'Squadra 6', 'Squadra 7', 'Squadra 8',
        ], $calendar['teams']);
        $this->assertSame(range(1, 36), array_column($calendar['matchdays'], 'number'));
        $this->assertTrue(array_reduce(
            $calendar['matchdays'],
            fn ($ok, $day) => $ok && count($day['fixtures']) === 4,
            true,
        ));
    }

    public function test_reader_reports_missing_calendario_sheet_clearly(): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->setTitle('Altro');
        $path = sys_get_temp_dir().'/lega-cal-missing-'.bin2hex(random_bytes(4)).'.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($path);
        $spreadsheet->disconnectWorksheets();

        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage("worksheet 'Calendario' is required");
            LeagueCalendar::preprocessLegacyCalendar($path, 'example');
        } finally {
            @unlink($path);
        }
    }
}
