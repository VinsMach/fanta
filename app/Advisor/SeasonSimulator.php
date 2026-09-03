<?php

namespace App\Advisor;

final class SeasonSimulator
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, list<int>>
     */
    public function makeSampleRosters(array $payload, LeagueConfig $league): array
    {
        $names = $this->calendarTeams($payload);
        if (count($names) !== $league->participants) {
            throw new \InvalidArgumentException("Expected {$league->participants} fantasy teams in the league calendar");
        }
        $rosters = array_fill_keys($names, []);
        foreach (array_values($league->rosterSlots) as $roleIndex => $slots) {
            $role = array_keys($league->rosterSlots)[$roleIndex];
            $candidates = array_values(array_filter($payload['players'], fn ($player) => $player['ruolo'] === $role));
            usort($candidates, fn ($a, $b) => $b['fvm_scaled'] <=> $a['fvm_scaled']);
            $required = count($names) * $slots;
            if (count($candidates) < $required) {
                throw new \InvalidArgumentException("Not enough {$role} players to create sample rosters");
            }
            $baseOrder = array_merge(array_slice($names, $roleIndex), array_slice($names, 0, $roleIndex));
            for ($slotRound = 0; $slotRound < $slots; $slotRound++) {
                $order = $slotRound % 2 === 0 ? $baseOrder : array_reverse($baseOrder);
                $slice = array_slice($candidates, $slotRound * count($names), count($names));
                foreach ($order as $index => $owner) {
                    $rosters[$owner][] = $slice[$index]['id'];
                }
            }
        }

        return $rosters;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, list<int>>  $rosters
     * @return array<string, mixed>
     */
    public function simulate(array $payload, array $rosters, int $iterations = 1000, int $seed = 202627, ?LeagueConfig $league = null): array
    {
        $league ??= new LeagueConfig;
        $rosters = $this->normalizeRosters($payload, $rosters, $league);
        $players = [];
        foreach ($payload['players'] as $player) {
            $players[$player['id']] = $player;
        }
        $fixturesByDay = $this->calendarMatchdays($payload);
        $expected = range(1, count($fixturesByDay));
        if (array_keys($fixturesByDay) !== $expected && array_values(array_keys($fixturesByDay)) !== $expected) {
            ksort($fixturesByDay);
            if (array_keys($fixturesByDay) !== $expected) {
                throw new \InvalidArgumentException('League calendar matchdays must be consecutive starting at 1');
            }
        }
        $rng = new RandomEngine($seed);
        $names = $this->calendarTeams($payload);
        $ranks = array_fill_keys($names, array_fill(0, $league->participants, 0));
        $utilities = array_fill_keys($names, []);
        $pointsOutcomes = array_fill_keys($names, []);
        $scoreOutcomes = array_fill_keys($names, []);
        $scenarios = [];
        foreach ($names as $name) {
            $scenarios[$name] = ['best_score' => -INF, 'worst_score' => INF];
        }
        $net = $league->netUtilitiesEur();
        for ($iteration = 0; $iteration < $iterations; $iteration++) {
            $points = array_fill_keys($names, 0);
            $goalsFor = array_fill_keys($names, 0);
            $goalsAgainst = array_fill_keys($names, 0);
            $directPoints = [];
            foreach ($names as $name) {
                $directPoints[$name] = array_fill_keys(array_diff($names, [$name]), 0);
            }
            $seasonScores = array_fill_keys($names, 0.0);
            foreach ($fixturesByDay as $leagueDay => $fixtures) {
                $serieDay = (int) $fixtures[0]['serie_a_matchday'];
                $factors = $this->serieAFactors($payload, $serieDay, $rng);
                $scores = [];
                foreach ($names as $name) {
                    [$scores[$name]] = $this->teamScore($rosters[$name], $players, $serieDay - 1, $factors, $rng, $league);
                }
                foreach ($fixtures as $fixture) {
                    $home = $fixture['home_team'];
                    $away = $fixture['away_team'];
                    $homeGoals = $this->goals($scores[$home], $league);
                    $awayGoals = $this->goals($scores[$away], $league);
                    $goalsFor[$home] += $homeGoals;
                    $goalsAgainst[$home] += $awayGoals;
                    $goalsFor[$away] += $awayGoals;
                    $goalsAgainst[$away] += $homeGoals;
                    if ($homeGoals > $awayGoals) {
                        $homePoints = $league->winPoints;
                        $awayPoints = $league->lossPoints;
                    } elseif ($awayGoals > $homeGoals) {
                        $homePoints = $league->lossPoints;
                        $awayPoints = $league->winPoints;
                    } else {
                        $homePoints = $awayPoints = $league->drawPoints;
                    }
                    $points[$home] += $homePoints;
                    $points[$away] += $awayPoints;
                    $directPoints[$home][$away] += $homePoints;
                    $directPoints[$away][$home] += $awayPoints;
                }
                foreach ($names as $name) {
                    $seasonScores[$name] += $scores[$name];
                }
            }
            $standingKeys = $this->standingKeys($names, $points, $goalsFor, $goalsAgainst, $seasonScores, $directPoints, $league->tieBreakers);
            $ordered = $names;
            usort($ordered, fn ($a, $b) => $standingKeys[$b] <=> $standingKeys[$a]);
            $previousKey = null;
            $sharedRank = 0;
            foreach ($ordered as $rank => $name) {
                $standingKey = $standingKeys[$name];
                if ($league->exactTiePolicy === 'shared_rank' && $standingKey === $previousKey) {
                    $effectiveRank = $sharedRank;
                } else {
                    $effectiveRank = $rank;
                    $sharedRank = $rank;
                }
                $previousKey = $standingKey;
                $ranks[$name][$effectiveRank]++;
                $utilities[$name][] = $net[$effectiveRank] ?? -$league->entryFeeEur;
                $pointsOutcomes[$name][] = $points[$name];
                $scoreOutcomes[$name][] = $seasonScores[$name];
                if ($seasonScores[$name] > $scenarios[$name]['best_score']) {
                    $scenarios[$name]['best_score'] = round($seasonScores[$name], 2);
                    $scenarios[$name]['best_points'] = $points[$name];
                    $scenarios[$name]['best_rank'] = $effectiveRank + 1;
                }
                if ($seasonScores[$name] < $scenarios[$name]['worst_score']) {
                    $scenarios[$name]['worst_score'] = round($seasonScores[$name], 2);
                    $scenarios[$name]['worst_points'] = $points[$name];
                    $scenarios[$name]['worst_rank'] = $effectiveRank + 1;
                }
            }
        }
        $summary = [];
        foreach ($names as $name) {
            $rankProbabilities = array_map(fn ($count) => round($count / $iterations, 4), $ranks[$name]);
            $summary[$name] = [
                'rank_probabilities' => $rankProbabilities,
                'top3_probability' => round(array_sum(array_slice($ranks[$name], 0, 3)) / $iterations, 4),
                'expected_utility' => round(array_sum($utilities[$name]) / $iterations, 2),
                'expected_points' => round(array_sum($pointsOutcomes[$name]) / $iterations, 2),
                'expected_score' => round(array_sum($scoreOutcomes[$name]) / $iterations, 2),
                'score_p05' => round($this->quantile($scoreOutcomes[$name], 0.05), 2),
                'score_p95' => round($this->quantile($scoreOutcomes[$name], 0.95), 2),
            ];
        }

        return [
            'iterations' => $iterations,
            'teams' => $summary,
            'scenarios' => $scenarios,
            'diagnostics' => ['matchdays' => count($fixturesByDay), 'seed' => $seed],
            'rosters' => $rosters,
        ];
    }

    /**
     * @param  array<string, list<int>>  $rosters
     * @param  array<int, array<string, mixed>>  $players
     */
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $rosters
     * @return array<string, list<int>>
     */
    public function normalizeRosters(array $payload, mixed $rosters, LeagueConfig $league): array
    {
        if (! is_array($rosters)) {
            throw new RosterValidationError('Rosters must be an object keyed by calendar team name');
        }
        $names = $this->calendarTeams($payload);
        if (count($names) !== $league->participants) {
            throw new RosterValidationError("Expected {$league->participants} fantasy teams in the league calendar");
        }
        $missing = array_values(array_diff($names, array_keys($rosters)));
        $unexpected = array_values(array_diff(array_keys($rosters), $names));
        sort($missing);
        sort($unexpected);
        if ($missing !== [] || $unexpected !== []) {
            $details = [];
            if ($missing !== []) {
                $details[] = 'missing '.json_encode($missing);
            }
            if ($unexpected !== []) {
                $details[] = 'unexpected '.json_encode($unexpected);
            }
            throw new RosterValidationError('Rosters must contain exactly the calendar teams: '.implode(', ', $details));
        }
        $playerRows = $payload['players'] ?? null;
        if (! is_array($playerRows)) {
            throw new RosterValidationError('Dataset players are unavailable');
        }
        $players = [];
        foreach ($playerRows as $player) {
            $playerId = is_array($player) ? ($player['id'] ?? null) : null;
            if (! is_int($playerId) || isset($players[$playerId])) {
                throw new RosterValidationError('Dataset player IDs must be unique integers');
            }
            $players[$playerId] = $player;
        }
        $assigned = [];
        $normalized = [];
        $expectedSize = array_sum($league->rosterSlots);
        foreach ($names as $team) {
            $roster = $rosters[$team];
            if (! is_array($roster)) {
                throw new RosterValidationError("{$team}: roster must be a list of player IDs");
            }
            foreach ($roster as $playerId) {
                if (! is_int($playerId)) {
                    throw new RosterValidationError("{$team}: player IDs must be integers");
                }
            }
            if (count($roster) !== $expectedSize) {
                throw new RosterValidationError("{$team}: expected {$expectedSize} players, received ".count($roster));
            }
            foreach ($roster as $playerId) {
                if (! isset($players[$playerId])) {
                    throw new RosterValidationError("{$team}: unknown player ID {$playerId}");
                }
            }
            if (count($roster) !== count(array_unique($roster)) || array_intersect($assigned, $roster)) {
                throw new RosterValidationError("{$team}: duplicate player within or across rosters");
            }
            $assigned = array_merge($assigned, $roster);
            foreach ($league->rosterSlots as $role => $count) {
                $have = 0;
                foreach ($roster as $playerId) {
                    if ($players[$playerId]['ruolo'] === $role) {
                        $have++;
                    }
                }
                if ($have !== $count) {
                    throw new RosterValidationError("{$team}: expected {$count} {$role} players, received {$have}");
                }
            }
            $sorted = array_values($roster);
            sort($sorted);
            $normalized[$team] = $sorted;
        }

        return $normalized;
    }

    /**
     * @param  array<string, list<int>>  $rosters
     * @param  array<int, array<string, mixed>>  $players
     */
    public function validateRosters(array $rosters, array $players, LeagueConfig $league): void
    {
        $this->normalizeRosters(
            [
                'calendario_lega' => ['teams' => array_keys($rosters)],
                'players' => array_values($players),
            ],
            $rosters,
            $league,
        );
    }

    /**
     * @param  list<string>  $names
     * @param  array<string, int>  $points
     * @param  array<string, int>  $goalsFor
     * @param  array<string, int>  $goalsAgainst
     * @param  array<string, float>  $seasonScores
     * @param  array<string, array<string, int>>  $directPoints
     * @param  list<string>  $tieBreakers
     * @return array<string, list<int|float>>
     */
    public function standingKeys(
        array $names,
        array $points,
        array $goalsFor,
        array $goalsAgainst,
        array $seasonScores,
        array $directPoints,
        array $tieBreakers,
    ): array {
        $headToHead = [];
        foreach ($names as $name) {
            $headToHead[$name] = 0;
            foreach ($directPoints[$name] as $opponent => $score) {
                if ($points[$opponent] === $points[$name]) {
                    $headToHead[$name] += $score;
                }
            }
        }
        $values = [
            'goal_difference' => [],
            'head_to_head' => $headToHead,
            'season_fantasy_score' => $seasonScores,
        ];
        foreach ($names as $name) {
            $values['goal_difference'][$name] = $goalsFor[$name] - $goalsAgainst[$name];
        }
        $keys = [];
        foreach ($names as $name) {
            $key = [$points[$name]];
            foreach ($tieBreakers as $rule) {
                $key[] = $values[$rule][$name];
            }
            $keys[$name] = $key;
        }

        return $keys;
    }

    /**
     * @param  list<int>  $roster
     * @param  array<int, array<string, mixed>>  $players
     * @param  array<string, float>  $factors
     * @return array{0: float, 1: list<array<string, mixed>>}
     */
    public function teamScore(array $roster, array $players, int $dayIndex, array $factors, RandomEngine $rng, LeagueConfig $league, ?callable $draw = null): array
    {
        $draw ??= fn (array $player, int $index, RandomEngine $engine, float $factor) => $this->drawOutcome($player, $index, $engine, $factor);
        $preLineup = [];
        foreach ($roster as $playerId) {
            $player = $players[$playerId];
            $probability = $player['p_gioca_per_giornata'][$dayIndex];
            $preLineup[] = [
                'id' => $playerId,
                'ruolo' => $player['ruolo'],
                'selection_value' => $probability * ($player['voto_puro_mean_per_giornata'][$dayIndex] + $player['bonus_atteso_per_giornata'][$dayIndex]),
            ];
        }
        $starters = $this->chooseLineup($preLineup, $league);
        $starterIds = array_column($starters, 'id');
        $benchPool = array_values(array_filter($preLineup, fn ($player) => ! in_array($player['id'], $starterIds, true)));
        $benchLimits = array_count_values($league->benchRoles);
        $bench = [];
        foreach ($benchLimits as $role => $limit) {
            $rolePlayers = array_values(array_filter($benchPool, fn ($player) => $player['ruolo'] === $role));
            usort($rolePlayers, fn ($a, $b) => $b['selection_value'] <=> $a['selection_value']);
            $bench = array_merge($bench, array_slice($rolePlayers, 0, $limit));
        }
        $drawn = [];
        foreach ($roster as $playerId) {
            $drawn[$playerId] = $draw($players[$playerId], $dayIndex, $rng, $factors[$players[$playerId]['squadra']] ?? 0);
        }
        foreach ($drawn as &$outcome) {
            if (isset($outcome['events'])) {
                [$goals, $assists, $yellow, $red, $ownGoals, $conceded] = $outcome['events'];
                $outcome['fantavote'] = $outcome['pure']
                    + $goals * $league->scoringGoal
                    + $assists * $league->scoringAssist
                    + $yellow * $league->scoringYellowCard
                    + $red * $league->scoringRedCard
                    + $ownGoals * $league->scoringOwnGoal
                    + $conceded * $league->scoringGoalkeeperConcededGoal;
            }
        }
        unset($outcome);
        $playingStarters = [];
        foreach ($starters as $player) {
            if ($drawn[$player['id']]['plays']) {
                $playingStarters[] = $drawn[$player['id']];
            }
        }
        $replacements = [];
        if ($league->switchMode === 'None') {
            $bench = [];
        }
        foreach ($benchLimits as $role => $limit) {
            if (count($replacements) >= $league->maxSubstitutions) {
                break;
            }
            $missing = 0;
            foreach ($starters as $player) {
                if ($player['ruolo'] === $role) {
                    $missing++;
                }
            }
            foreach ($playingStarters as $player) {
                if ($player['ruolo'] === $role) {
                    $missing--;
                }
            }
            $available = [];
            foreach ($bench as $player) {
                if ($player['ruolo'] === $role && $drawn[$player['id']]['plays']) {
                    $available[] = $drawn[$player['id']];
                }
            }
            $take = min($missing, $limit, $league->maxSubstitutions - count($replacements));
            $replacements = array_merge($replacements, array_slice($available, 0, max(0, $take)));
        }
        $finalLineup = array_merge($playingStarters, $replacements);
        if (count($finalLineup) !== 11) {
            if (in_array($league->incompleteLineupPolicy, ['zero_score', 'forfeit'], true)) {
                return [$league->incompleteLineupScore, $finalLineup];
            }

            return [array_sum(array_column($finalLineup, 'fantavote')), $finalLineup];
        }
        $score = array_sum(array_column($finalLineup, 'fantavote'));
        $keeper = null;
        $defenderVotes = [];
        foreach ($finalLineup as $player) {
            if ($player['ruolo'] === 'P') {
                $keeper = $player['pure'];
            }
            if ($player['ruolo'] === 'D') {
                $defenderVotes[] = $player['pure'];
            }
        }
        if ($league->defenseModifierEnabled) {
            $score += DefenseModifier::bonus(
                $keeper,
                $defenderVotes,
                $league->defenseTable,
                $league->defenseTiers,
                $league->defenseRequiredDefenders,
            );
        }

        return [$score, $finalLineup];
    }

    /**
     * @param  list<array<string, mixed>>  $available
     * @return list<array<string, mixed>>
     */
    private function chooseLineup(array $available, LeagueConfig $league): array
    {
        $byRole = [];
        foreach ($available as $player) {
            $byRole[$player['ruolo']][] = $player;
        }
        foreach ($byRole as &$group) {
            usort($group, fn ($a, $b) => $b['selection_value'] <=> $a['selection_value']);
        }
        unset($group);
        $best = [];
        $bestValue = -INF;
        foreach ($league->allowedFormations as $formation) {
            $counts = $this->formationCounts($formation);
            $ok = true;
            foreach ($counts as $role => $count) {
                if (count($byRole[$role] ?? []) < $count) {
                    $ok = false;
                    break;
                }
            }
            if (! $ok) {
                continue;
            }
            $lineup = [];
            foreach ($counts as $role => $count) {
                $lineup = array_merge($lineup, array_slice($byRole[$role], 0, $count));
            }
            $value = array_sum(array_column($lineup, 'selection_value'));
            if ($value > $bestValue) {
                $best = $lineup;
                $bestValue = $value;
            }
        }

        return $best;
    }

    /**
     * @return array<string, int>
     */
    private function formationCounts(string $formation): array
    {
        [$defenders, $midfielders, $attackers] = array_map('intval', explode('-', $formation));

        return ['P' => 1, 'D' => $defenders, 'C' => $midfielders, 'A' => $attackers];
    }

    /**
     * @param  array<string, mixed>  $player
     * @return array<string, mixed>
     */
    public function drawOutcome(array $player, int $dayIndex, RandomEngine $rng, float $teamFactor): array
    {
        $probability = $player['p_gioca_per_giornata'][$dayIndex];
        $outcome = [
            'id' => $player['id'],
            'ruolo' => $player['ruolo'],
            'selection_value' => $probability * ($player['voto_puro_mean_per_giornata'][$dayIndex] + $player['bonus_atteso_per_giornata'][$dayIndex]),
            'plays' => $rng->random() < $probability,
        ];
        if (! $outcome['plays']) {
            return $outcome;
        }
        $pureVote = $this->clip($rng->normal($player['voto_puro_mean_per_giornata'][$dayIndex] + $teamFactor, $player['voto_puro_std_per_giornata'][$dayIndex]), 4, 10);
        $rates = $player['event_rates'] ?? [];
        $goals = $rng->poisson(max(0, $rates['gol'] ?? 0));
        $assists = $rng->poisson(max(0, $rates['assist'] ?? 0));
        $yellow = $rng->poisson(max(0, $rates['ammonizioni'] ?? 0));
        $red = $rng->poisson(max(0, $rates['espulsioni'] ?? 0));
        $ownGoals = $rng->poisson(max(0, $rates['autogol'] ?? 0));
        $conceded = $player['ruolo'] === 'P' ? $rng->poisson(max(0, $rates['gol_subiti'] ?? 0)) : 0;
        $outcome['pure'] = $pureVote;
        $outcome['events'] = [$goals, $assists, $yellow, $red, $ownGoals, $conceded];
        $outcome['fantavote'] = $pureVote + $goals * 3 + $assists - $yellow * 0.5 - $red - $ownGoals * 2 - $conceded;
        $outcome['selection_value'] = $pureVote + $player['bonus_atteso_per_giornata'][$dayIndex];

        return $outcome;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, float>
     */
    private function serieAFactors(array $payload, int $serieDay, RandomEngine $rng): array
    {
        $factors = [];
        foreach ($payload['calendario_serie_a'] as $fixture) {
            if ((int) $fixture['matchday'] !== $serieDay) {
                continue;
            }
            $quality = $rng->normal(0, 0.16);
            $factors[$fixture['home_team']] = $quality;
            $factors[$fixture['away_team']] = -$quality;
        }

        return $factors;
    }

    private function goals(float $score, LeagueConfig $league): int
    {
        if ($score < $league->scoreThreshold) {
            return 0;
        }

        return 1 + (int) floor(($score - $league->scoreThreshold) / $league->pointsPerVirtualGoal);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function calendarTeams(array $payload): array
    {
        $calendar = $payload['calendario_lega'];
        if (isset($calendar['teams']) && is_array($calendar['teams'])) {
            return array_values($calendar['teams']);
        }
        $teams = [];
        foreach ($calendar as $fixture) {
            $teams[$fixture['home_team']] = true;
            $teams[$fixture['away_team']] = true;
        }
        $names = array_keys($teams);
        sort($names);

        return $names;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, list<array<string, mixed>>>
     */
    private function calendarMatchdays(array $payload): array
    {
        $calendar = $payload['calendario_lega'];
        if (isset($calendar['matchdays'])) {
            $days = [];
            foreach ($calendar['matchdays'] as $day) {
                $days[$day['number']] = array_map(fn ($fixture) => [
                    'home_team' => $fixture['home'],
                    'away_team' => $fixture['away'],
                    'serie_a_matchday' => $day['serie_a_matchday'],
                ], $day['fixtures']);
            }
            ksort($days);

            return $days;
        }
        $fixtures = [];
        foreach ($calendar as $fixture) {
            $fixtures[(int) $fixture['league_matchday']][] = $fixture;
        }
        ksort($fixtures);

        return $fixtures;
    }

    /**
     * @param  list<float>  $values
     */
    private function quantile(array $values, float $fraction): float
    {
        sort($values, SORT_NUMERIC);
        $count = count($values);
        if ($count === 0) {
            return 0;
        }
        $position = ($count - 1) * $fraction;
        $lower = (int) floor($position);
        $upper = (int) ceil($position);
        $weight = $position - $lower;

        return $values[$lower] * (1 - $weight) + $values[$upper] * $weight;
    }

    private function clip(float $value, float $low, float $high): float
    {
        return max($low, min($high, $value));
    }
}
