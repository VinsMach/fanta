<?php

namespace App\Advisor;

final class LeagueProfile
{
    public const SCHEMA_VERSION = 1;

    public const ROLES = ['P', 'D', 'C', 'A'];

    public const TIE_BREAKERS = ['goal_difference', 'head_to_head', 'season_fantasy_score'];

    public const EXACT_TIE_POLICIES = ['shared_rank', 'sequential_rank'];

    public const UNPLACED_POLICIES = ['no_payout'];

    public const NOMINATION_POLICIES = ['call', 'call_by_role', 'random', 'random_by_role', 'alphabetical', 'alphabetical_by_role'];

    /**
     * @param  array<string, mixed>  $data
     */
    private function __construct(public readonly array $data) {}

    public function profileId(): string
    {
        return $this->data['profile_id'];
    }

    public function name(): string
    {
        return $this->data['name'];
    }

    /**
     * @return array<string, mixed>
     */
    public function season(): array
    {
        return $this->data['season'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function currentSources(): array
    {
        return $this->data['current_sources'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function historySources(): array
    {
        return $this->data['history_sources'];
    }

    /**
     * @return array<string, mixed>
     */
    public function participants(): array
    {
        return $this->data['participants'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->data;
    }

    /**
     * @return array<string, mixed>
     */
    public function toClientArray(): array
    {
        return [
            ...$this->data,
            'configuration_hash' => $this->configurationHash(),
        ];
    }

    public function configurationHash(): string
    {
        return hash('sha256', $this->canonicalJson());
    }

    public function canonicalJson(): string
    {
        return self::canonicalEncode($this->data);
    }

    public static function canonicalEncode(mixed $value): string
    {
        return self::encodeSorted($value);
    }

    public function dumpJson(?string $path = null, ?int $indent = 2): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
        $rendered = $indent === null
            ? self::canonicalEncode($this->data)."\n"
            : json_encode($this->sorted($this->data), $flags | JSON_PRETTY_PRINT)."\n";
        if ($path !== null) {
            file_put_contents($path, $rendered);
        }

        return $rendered;
    }

    public static function loadJson(string $path): self
    {
        try {
            $value = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \InvalidArgumentException('invalid league profile JSON: '.$error->getMessage(), 0, $error);
        }

        return self::fromArray($value);
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromArray(array $value): self
    {
        try {
            $season = $value['season'] ?? null;
            $auction = $value['auction'] ?? null;
            if (! is_array($season) || ! is_array($auction)) {
                throw new \InvalidArgumentException('invalid league profile: missing season or auction');
            }
            $auction['nomination_policy'] = [
                'round_robin' => 'call',
            ][$auction['nomination_policy'] ?? null] ?? ($auction['nomination_policy'] ?? null);
            $roleBudgets = $auction['role_budget_percentages'] ?? ['P' => 7, 'D' => 18, 'C' => 25, 'A' => 50];
            unset($auction['role_budget_percentages']);
            $auction['role_budget_flexibility_percent'] ??= 5;
            $season['fantasy_start_matchday'] ??= 1;
            $season['fantasy_end_matchday'] ??= $season['fantasy_matchdays'] ?? null;

            $data = [
                'profile_id' => $value['profile_id'],
                'name' => $value['name'],
                'schema_version' => $value['schema_version'],
                'season' => self::parseSeason($season),
                'current_sources' => array_map(self::parseSource(...), $value['current_sources']),
                'history_sources' => array_map(self::parseSource(...), $value['history_sources']),
                'participants' => self::parseParticipants($value['participants']),
                'credits' => self::parseCredits($value['credits']),
                'roster_slots' => self::parseRosterSlots($value['roster_slots'] ?? ['P' => 3, 'D' => 8, 'C' => 8, 'A' => 6]),
                'formations' => self::parseFormations($value['formations']),
                'bench_switch' => self::parseBenchSwitch($value['bench_switch']),
                'scoring' => self::parseScoring($value['scoring']),
                'virtual_goals' => self::parseVirtualGoals($value['virtual_goals']),
                'defense_modifier' => self::parseDefense($value['defense_modifier']),
                'standings' => self::parseStandings($value['standings']),
                'payouts' => self::parsePayouts($value['payouts']),
                'incomplete_lineup' => self::parseIncomplete($value['incomplete_lineup']),
                'auction' => self::parseAuction($auction, $roleBudgets),
            ];
        } catch (\TypeError|\Error $error) {
            throw new \InvalidArgumentException('invalid league profile: '.$error->getMessage(), 0, $error);
        }
        self::validateProfile($data);

        return new self($data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function withParticipants(array $teamNames, string $userTeam): self
    {
        $value = $this->data;
        $value['participants'] = self::parseParticipants([
            'team_names' => $teamNames,
            'user_team' => $userTeam,
        ]);
        self::validateProfile($value);

        return new self($value);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function validateProfile(array $data): void
    {
        self::require($data['schema_version'] === self::SCHEMA_VERSION, 'unsupported schema_version: '.$data['schema_version']);
        self::require(trim((string) $data['profile_id']) !== '', 'profile_id is required');
        self::require(trim((string) $data['name']) !== '', 'profile name is required');
        self::require($data['current_sources'] !== [], 'at least one current source is required');
        self::require($data['history_sources'] !== [], 'at least one history source is required');
        $currentNames = array_column($data['current_sources'], 'name');
        self::require(count($currentNames) === count(array_unique($currentNames)), 'current source names must be unique');
        $historyKeys = array_map(fn ($source) => $source['season'] ?? $source['name'], $data['history_sources']);
        self::require(count($historyKeys) === count(array_unique($historyKeys)), 'history source seasons must be unique');
        self::require(count($data['participants']['team_names']) >= count($data['payouts']['prizes']), 'payout ranks cannot exceed participants');
        $extraFormation = false;
        foreach ($data['formations']['allowed'] as $formation) {
            [$defenders, $midfielders] = array_map('intval', explode('-', $formation));
            if ($defenders < 3 || $midfielders < 3) {
                $extraFormation = true;
                break;
            }
        }
        if (! $extraFormation) {
            self::require(
                $data['bench_switch']['max_substitutions'] <= count($data['bench_switch']['bench_roles']),
                'max_substitutions cannot exceed bench size',
            );
        }
        $benchKeepers = count(array_filter($data['bench_switch']['bench_roles'], fn ($role) => $role === 'P'));
        self::require($data['roster_slots']['P'] >= $benchKeepers, 'bench has more goalkeepers than roster');
        $total = array_sum($data['roster_slots']);
        self::require($total >= 11 + count($data['bench_switch']['bench_roles']), 'roster cannot cover XI and bench');
    }

    /**
     * @param  array<string, mixed>  $season
     * @return array<string, mixed>
     */
    private static function parseSeason(array $season): array
    {
        self::require(trim((string) ($season['season'] ?? '')) !== '', 'season is required');
        self::positive($season['serie_a_matchdays'] ?? null, 'serie_a_matchdays');
        self::require(is_int($season['fantasy_start_matchday']) && ! is_bool($season['fantasy_start_matchday']), 'fantasy_start_matchday must be an integer');
        self::require(is_int($season['fantasy_end_matchday']) && ! is_bool($season['fantasy_end_matchday']), 'fantasy_end_matchday must be an integer');
        $start = $season['fantasy_start_matchday'];
        $end = $season['fantasy_end_matchday'];
        $serieA = $season['serie_a_matchdays'];
        self::require($start >= 1 && $start <= $end && $end <= $serieA, 'fantasy matchday range must satisfy 1 <= start <= end <= serie_a_matchdays');

        return [
            'season' => $season['season'],
            'serie_a_matchdays' => $serieA,
            'fantasy_start_matchday' => $start,
            'fantasy_end_matchday' => $end,
            'fantasy_matchdays' => $end - $start + 1,
        ];
    }

    /**
     * @param  array<string, mixed>  $source
     * @return array<string, mixed>
     */
    private static function parseSource(array $source): array
    {
        self::require(trim((string) ($source['name'] ?? '')) !== '', 'source name is required');
        self::require(trim((string) ($source['path'] ?? '')) !== '', 'source path is required');
        self::require(trim((string) ($source['format'] ?? '')) !== '', 'source format is required');
        $format = strtolower((string) $source['format']);
        self::require(in_array($format, ['csv', 'xlsx', 'json'], true), "unsupported source format: {$source['format']}");
        if (array_key_exists('season', $source) && $source['season'] !== null) {
            self::require(trim((string) $source['season']) !== '', 'source season cannot be blank');
        }

        return [
            'name' => $source['name'],
            'path' => $source['path'],
            'format' => $source['format'],
            'required' => $source['required'] ?? true,
            'season' => $source['season'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $participants
     * @return array<string, mixed>
     */
    private static function parseParticipants(array $participants): array
    {
        $names = array_values($participants['team_names'] ?? []);
        self::require(count($names) >= 2, 'at least two team names are required');
        self::require(! array_filter($names, fn ($name) => trim((string) $name) === ''), 'team names cannot be blank');
        self::require(count($names) === count(array_unique($names)), 'team names must be unique');
        self::require(in_array($participants['user_team'] ?? null, $names, true), 'user_team must be a team name');

        return [
            'team_names' => $names,
            'user_team' => $participants['user_team'],
        ];
    }

    /**
     * @param  array<string, mixed>  $credits
     * @return array<string, int>
     */
    private static function parseCredits(array $credits): array
    {
        self::positive($credits['starting'] ?? null, 'starting credits');
        self::positive($credits['entry_fee_eur'] ?? null, 'entry_fee_eur', true);

        return [
            'starting' => $credits['starting'],
            'entry_fee_eur' => $credits['entry_fee_eur'],
        ];
    }

    /**
     * @param  array<string, mixed>  $slots
     * @return array<string, int>
     */
    private static function parseRosterSlots(array $slots): array
    {
        $normalized = [];
        foreach (self::ROLES as $role) {
            self::positive($slots[$role] ?? null, "roster slot {$role}");
            $normalized[$role] = $slots[$role];
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $formations
     * @return array{allowed: list<string>}
     */
    private static function parseFormations(array $formations): array
    {
        $allowed = array_values($formations['allowed'] ?? []);
        self::require($allowed !== [], 'at least one formation is required');
        self::require(count($allowed) === count(array_unique($allowed)), 'formations must be unique');
        foreach ($allowed as $formation) {
            $parts = explode('-', (string) $formation);
            if (count($parts) !== 3 || array_filter($parts, fn ($part) => ! ctype_digit((string) $part))) {
                throw new \InvalidArgumentException("invalid formation: {$formation}");
            }
            [$defenders, $midfielders, $attackers] = array_map('intval', $parts);
            self::require($defenders >= 2 && $midfielders >= 1 && $attackers >= 1, "invalid formation: {$formation}");
            self::require($defenders + $midfielders + $attackers === 10, "formation must field ten outfield players: {$formation}");
        }

        return ['allowed' => $allowed];
    }

    /**
     * @param  array<string, mixed>  $bench
     * @return array<string, mixed>
     */
    private static function parseBenchSwitch(array $bench): array
    {
        $roles = array_values($bench['bench_roles'] ?? []);
        self::require(in_array($bench['mode'] ?? null, ['Basic', 'Strict', 'None'], true), 'switch mode must be Basic, Strict, or None');
        self::require(! array_filter($roles, fn ($role) => ! in_array($role, self::ROLES, true)), 'bench roles must be P, D, C, or A');
        self::positive($bench['max_substitutions'] ?? null, 'max_substitutions', true);

        return [
            'bench_roles' => $roles,
            'mode' => $bench['mode'],
            'max_substitutions' => $bench['max_substitutions'],
        ];
    }

    /**
     * @param  array<string, mixed>  $scoring
     * @return array<string, float>
     */
    private static function parseScoring(array $scoring): array
    {
        self::positive($scoring['goal'] ?? null, 'goal value');
        self::positive($scoring['assist'] ?? null, 'assist value', true);
        self::require(
            ($scoring['yellow_card'] ?? 1) <= 0
            && ($scoring['red_card'] ?? 1) <= 0
            && ($scoring['own_goal'] ?? 1) <= 0
            && ($scoring['goalkeeper_conceded_goal'] ?? 1) <= 0,
            'card, own-goal, and goalkeeper-conceded values must be non-positive',
        );

        return [
            'goal' => $scoring['goal'],
            'assist' => $scoring['assist'],
            'yellow_card' => $scoring['yellow_card'],
            'red_card' => $scoring['red_card'],
            'own_goal' => $scoring['own_goal'],
            'goalkeeper_conceded_goal' => $scoring['goalkeeper_conceded_goal'],
        ];
    }

    /**
     * @param  array<string, mixed>  $virtual
     * @return array<string, float>
     */
    private static function parseVirtualGoals(array $virtual): array
    {
        self::positive($virtual['threshold'] ?? null, 'virtual goal threshold');
        self::positive($virtual['step'] ?? null, 'virtual goal step');

        return [
            'threshold' => $virtual['threshold'],
            'step' => $virtual['step'],
        ];
    }

    /**
     * @param  array<string, mixed>  $defense
     * @return array<string, mixed>
     */
    private static function parseDefense(array $defense): array
    {
        self::require(trim((string) ($defense['table_name'] ?? '')) !== '', 'defense table_name is required');
        self::positive($defense['required_defenders'] ?? null, 'required_defenders');
        $tiers = array_values($defense['tiers'] ?? []);
        self::require($tiers !== [], 'at least one defense tier is required');
        $normalized = [];
        foreach ($tiers as $tier) {
            self::positive($tier['minimum_average'] ?? null, 'defense tier minimum');
            self::positive($tier['bonus'] ?? null, 'defense tier bonus', true);
            $normalized[] = [
                'minimum_average' => $tier['minimum_average'],
                'bonus' => $tier['bonus'],
            ];
        }
        $thresholds = array_column($normalized, 'minimum_average');
        $sorted = $thresholds;
        sort($sorted, SORT_NUMERIC);
        self::require($thresholds === $sorted && count($thresholds) === count(array_unique($thresholds)), 'defense tiers must have ascending unique thresholds');

        return [
            'enabled' => (bool) $defense['enabled'],
            'table_name' => $defense['table_name'],
            'required_defenders' => $defense['required_defenders'],
            'tiers' => $normalized,
        ];
    }

    /**
     * @param  array<string, mixed>  $standings
     * @return array<string, mixed>
     */
    private static function parseStandings(array $standings): array
    {
        self::positive($standings['win_points'] ?? null, 'win_points', true);
        self::positive($standings['draw_points'] ?? null, 'draw_points', true);
        self::positive($standings['loss_points'] ?? null, 'loss_points', true);
        self::require(
            $standings['win_points'] > $standings['draw_points'] && $standings['draw_points'] >= $standings['loss_points'],
            'standings points must satisfy win > draw >= loss',
        );
        $tieBreakers = array_values($standings['tie_breakers'] ?? []);
        self::require($tieBreakers !== [], 'at least one tie breaker is required');
        self::require(count($tieBreakers) === count(array_unique($tieBreakers)), 'tie_breakers must be unique');
        self::require(! array_filter($tieBreakers, fn ($rule) => ! in_array($rule, self::TIE_BREAKERS, true)), 'unsupported tie_breaker');
        self::require(in_array($standings['exact_tie_policy'] ?? null, self::EXACT_TIE_POLICIES, true), 'unsupported exact_tie_policy');

        return [
            'win_points' => $standings['win_points'],
            'draw_points' => $standings['draw_points'],
            'loss_points' => $standings['loss_points'],
            'tie_breakers' => $tieBreakers,
            'exact_tie_policy' => $standings['exact_tie_policy'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payouts
     * @return array<string, mixed>
     */
    private static function parsePayouts(array $payouts): array
    {
        $prizes = array_values($payouts['prizes'] ?? []);
        $ranks = array_column($prizes, 'rank');
        self::require($ranks !== [] && $ranks === range(1, count($ranks)), 'payout prizes must cover consecutive ranks starting at 1');
        self::require(in_array($payouts['unplaced_policy'] ?? null, self::UNPLACED_POLICIES, true), 'unsupported unplaced_policy');
        foreach ($prizes as $prize) {
            self::positive($prize['rank'] ?? null, 'payout rank');
            self::positive($prize['amount_eur'] ?? null, 'payout amount', true);
        }

        return [
            'prizes' => $prizes,
            'unplaced_policy' => $payouts['unplaced_policy'],
        ];
    }

    /**
     * @param  array<string, mixed>  $incomplete
     * @return array<string, mixed>
     */
    private static function parseIncomplete(array $incomplete): array
    {
        self::require(in_array($incomplete['policy'] ?? null, ['zero_score', 'forfeit', 'allow_partial'], true), 'invalid incomplete lineup policy');
        self::positive($incomplete['score'] ?? null, 'incomplete lineup score', true);
        self::require(($incomplete['policy'] !== 'zero_score') || $incomplete['score'] == 0, 'zero_score policy must use score zero');

        return [
            'policy' => $incomplete['policy'],
            'score' => $incomplete['score'],
        ];
    }

    /**
     * @param  array<string, mixed>  $auction
     * @param  array<string, mixed>  $roleBudgets
     * @return array<string, mixed>
     */
    private static function parseAuction(array $auction, array $roleBudgets): array
    {
        self::positive($auction['minimum_bid'] ?? null, 'minimum_bid');
        self::positive($auction['bid_increment'] ?? null, 'bid_increment');
        self::positive($auction['reserve_credits_per_open_slot'] ?? null, 'reserve_credits_per_open_slot', true);
        self::require(in_array($auction['nomination_policy'] ?? null, self::NOMINATION_POLICIES, true), 'unsupported nomination_policy');
        self::positive($auction['role_budget_flexibility_percent'] ?? null, 'role_budget_flexibility_percent', true);
        self::require(($auction['role_budget_flexibility_percent'] ?? 0) <= 100, 'role budget flexibility cannot exceed 100');
        $budgets = [
            'P' => $roleBudgets['P'] ?? 7,
            'D' => $roleBudgets['D'] ?? 18,
            'C' => $roleBudgets['C'] ?? 25,
            'A' => $roleBudgets['A'] ?? 50,
        ];
        foreach ($budgets as $value) {
            self::positive($value, 'role budget percentage', true);
        }
        self::require(abs(array_sum($budgets) - 100) < 1e-9, 'role budget percentages must sum to 100');

        return [
            'minimum_bid' => $auction['minimum_bid'],
            'bid_increment' => $auction['bid_increment'],
            'reserve_credits_per_open_slot' => $auction['reserve_credits_per_open_slot'],
            'nomination_policy' => $auction['nomination_policy'],
            'role_budget_percentages' => $budgets,
            'role_budget_flexibility_percent' => $auction['role_budget_flexibility_percent'],
        ];
    }

    private static function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new \InvalidArgumentException($message);
        }
    }

    private static function positive(mixed $value, string $name, bool $allowZero = false): void
    {
        self::require(is_numeric($value) && ! is_bool($value), "{$name} must be a number");
        self::require($allowZero ? $value >= 0 : $value > 0, $name.' must be '.($allowZero ? 'non-negative' : 'positive'));
    }

    private static function encodeSorted(mixed $value): string
    {
        return json_encode(self::sorted($value), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $isList = array_is_list($value);
        $value = array_map(self::sorted(...), $value);
        if (! $isList) {
            ksort($value);
        }

        return $value;
    }
}
