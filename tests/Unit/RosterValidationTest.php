<?php

namespace Tests\Unit;

use App\Advisor\LeagueConfig;
use App\Advisor\RosterValidationError;
use App\Advisor\SeasonSimulator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RosterValidationTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'calendario_lega' => [
                'teams' => ['Alpha', 'Beta'],
                'matchdays' => [
                    [
                        'number' => 1,
                        'serie_a_matchday' => 1,
                        'fixtures' => [['home' => 'Alpha', 'away' => 'Beta']],
                    ],
                ],
            ],
            'players' => [
                ['id' => 1, 'ruolo' => 'P'],
                ['id' => 2, 'ruolo' => 'D'],
                ['id' => 3, 'ruolo' => 'P'],
                ['id' => 4, 'ruolo' => 'D'],
            ],
        ];
    }

    private function league(): LeagueConfig
    {
        return new LeagueConfig(participants: 2, rosterSlots: ['P' => 1, 'D' => 1]);
    }

    public function test_normalize_rosters_uses_calendar_order_and_sorted_player_ids(): void
    {
        $rosters = ['Beta' => [4, 3], 'Alpha' => [2, 1]];

        $this->assertSame(
            ['Alpha' => [1, 2], 'Beta' => [3, 4]],
            (new SeasonSimulator)->normalizeRosters($this->payload(), $rosters, $this->league()),
        );
    }

    /**
     * @return list<array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidRosters(): array
    {
        return [
            [['Alpha' => [1, 2]], 'exactly the calendar teams'],
            [['Alpha' => [1, 2], 'Beta' => [3, 99]], 'unknown player ID 99'],
            [['Alpha' => [1, 2], 'Beta' => [3, true]], 'player IDs must be integers'],
            [['Alpha' => [1, 2], 'Beta' => [2, 3]], 'duplicate player'],
            [['Alpha' => [1, 2], 'Beta' => [3]], 'expected 2 players'],
            [['Alpha' => [1, 3], 'Beta' => [2, 4]], 'expected 1 P players'],
        ];
    }

    /**
     * @param  array<string, mixed>  $rosters
     */
    #[DataProvider('invalidRosters')]
    public function test_normalize_rosters_rejects_invalid_real_auction_input(array $rosters, string $message): void
    {
        $this->expectException(RosterValidationError::class);
        $this->expectExceptionMessage($message);
        (new SeasonSimulator)->normalizeRosters($this->payload(), $rosters, $this->league());
    }
}
