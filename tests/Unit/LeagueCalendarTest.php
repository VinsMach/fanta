<?php

namespace Tests\Unit;

use App\Advisor\LeagueCalendar;
use PHPUnit\Framework\TestCase;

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
}
