<?php

namespace Tests\Unit;

use App\Advisor\LeagueConfig;
use App\Advisor\RandomEngine;
use App\Advisor\SeasonSimulator;
use PHPUnit\Framework\TestCase;

class SeasonSimulatorTest extends TestCase
{
    /**
     * @return array<int, array<string, mixed>>
     */
    private function players(): array
    {
        $roles = [1 => 'P', 2 => 'D', 3 => 'D', 4 => 'D', 5 => 'D', 6 => 'C', 7 => 'C', 8 => 'C', 9 => 'C', 10 => 'A', 11 => 'A', 12 => 'A', 13 => 'A'];
        $players = [];
        foreach ($roles as $playerId => $role) {
            $players[$playerId] = [
                'id' => $playerId,
                'ruolo' => $role,
                'squadra' => 'Club',
                'p_gioca_per_giornata' => [1.0],
                'voto_puro_mean_per_giornata' => [in_array($playerId, [5, 13], true) ? 9.0 : 10.0],
                'voto_puro_std_per_giornata' => [0.0],
                'bonus_atteso_per_giornata' => [0.0],
            ];
        }

        return $players;
    }

    private function draw(array $absent = []): callable
    {
        return function (array $player) use ($absent) {
            if (in_array($player['id'], $absent, true)) {
                return ['id' => $player['id'], 'ruolo' => $player['ruolo'], 'selection_value' => 0.0, 'plays' => false];
            }
            $vote = $player['id'] === 5 ? 20.0 : ($player['id'] === 12 ? 1.0 : 10.0);

            return ['id' => $player['id'], 'ruolo' => $player['ruolo'], 'selection_value' => $vote, 'plays' => true, 'pure' => $vote, 'fantavote' => $vote];
        };
    }

    public function test_playing_starter_is_not_replaced_by_higher_scoring_bench_player(): void
    {
        $simulator = new SeasonSimulator;
        [, $lineup] = $simulator->teamScore(
            range(1, 13),
            $this->players(),
            0,
            [],
            new RandomEngine(1),
            new LeagueConfig(defenseModifierEnabled: false),
            $this->draw(),
        );

        $this->assertSame([1, 2, 3, 4, 6, 7, 8, 9, 10, 11, 12], array_column($lineup, 'id'));
    }

    public function test_absent_starter_is_replaced_only_by_the_same_role(): void
    {
        $simulator = new SeasonSimulator;
        [, $lineup] = $simulator->teamScore(
            range(1, 13),
            $this->players(),
            0,
            [],
            new RandomEngine(1),
            new LeagueConfig(defenseModifierEnabled: false),
            $this->draw([12]),
        );

        $this->assertSame([1, 2, 3, 4, 6, 7, 8, 9, 10, 11, 13], array_column($lineup, 'id'));
    }

    public function test_points_always_precede_configured_tie_breakers(): void
    {
        $keys = (new SeasonSimulator)->standingKeys(
            ['Higher', 'Lower'],
            ['Higher' => 10, 'Lower' => 9],
            ['Higher' => 0, 'Lower' => 99],
            ['Higher' => 0, 'Lower' => 0],
            ['Higher' => 0, 'Lower' => 99],
            ['Higher' => ['Lower' => 0], 'Lower' => ['Higher' => 3]],
            ['goal_difference', 'head_to_head', 'season_fantasy_score'],
        );
        $ordered = ['Higher', 'Lower'];
        usort($ordered, fn ($a, $b) => $keys[$b] <=> $keys[$a]);
        $this->assertSame(['Higher', 'Lower'], $ordered);
    }

    public function test_head_to_head_uses_only_tie_group(): void
    {
        $common = [
            'names' => ['Alpha', 'Beta', 'Other'],
            'points' => ['Alpha' => 10, 'Beta' => 10, 'Other' => 7],
            'goalsFor' => ['Alpha' => 8, 'Beta' => 7, 'Other' => 20],
            'goalsAgainst' => ['Alpha' => 7, 'Beta' => 7, 'Other' => 0],
            'seasonScores' => ['Alpha' => 100.0, 'Beta' => 90.0, 'Other' => 0.0],
            'directPoints' => [
                'Alpha' => ['Beta' => 0, 'Other' => 3],
                'Beta' => ['Alpha' => 3, 'Other' => 0],
                'Other' => ['Alpha' => 0, 'Beta' => 0],
            ],
        ];
        $simulator = new SeasonSimulator;
        $goalFirst = $simulator->standingKeys(...[...$common, 'tieBreakers' => ['goal_difference', 'head_to_head']]);
        $headFirst = $simulator->standingKeys(...[...$common, 'tieBreakers' => ['head_to_head', 'goal_difference']]);
        $goalOrder = ['Alpha', 'Beta', 'Other'];
        $headOrder = ['Alpha', 'Beta', 'Other'];
        usort($goalOrder, fn ($a, $b) => $goalFirst[$b] <=> $goalFirst[$a]);
        usort($headOrder, fn ($a, $b) => $headFirst[$b] <=> $headFirst[$a]);
        $this->assertSame(['Alpha', 'Beta'], array_slice($goalOrder, 0, 2));
        $this->assertSame(['Beta', 'Alpha'], array_slice($headOrder, 0, 2));
    }
}
