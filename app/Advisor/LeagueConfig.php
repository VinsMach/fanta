<?php

namespace App\Advisor;

final class LeagueConfig
{
    /**
     * @param  array<string, int>  $rosterSlots
     * @param  list<string>  $allowedFormations
     * @param  list<string>  $benchRoles
     * @param  list<string>  $teamNames
     * @param  list<array{0: float, 1: float}>  $defenseTiers
     * @param  list<string>  $tieBreakers
     * @param  list<int>  $payouts
     */
    public function __construct(
        public readonly int $participants = 8,
        public readonly int $startingCredits = 750,
        public readonly int $entryFeeEur = 100,
        public readonly float $scoreThreshold = 66,
        public readonly float $pointsPerVirtualGoal = 5,
        public readonly bool $defenseModifierEnabled = true,
        public readonly string $defenseTable = 'LEAGUE',
        public readonly array $payouts = [300, 220, 100],
        public readonly array $allowedFormations = ['3-4-3', '3-5-2', '4-3-3', '4-4-2', '4-5-1', '5-3-2', '5-4-1'],
        public readonly array $benchRoles = ['P', 'P', 'D', 'D', 'D', 'C', 'C', 'C', 'A', 'A', 'A'],
        public readonly string $switchMode = 'Basic',
        public readonly int $maxSubstitutions = 3,
        public readonly array $rosterSlots = ['P' => 3, 'D' => 8, 'C' => 8, 'A' => 6],
        public readonly array $teamNames = [],
        public readonly string $userTeam = '',
        public readonly float $scoringGoal = 3,
        public readonly float $scoringAssist = 1,
        public readonly float $scoringYellowCard = -0.5,
        public readonly float $scoringRedCard = -1,
        public readonly float $scoringOwnGoal = -2,
        public readonly float $scoringGoalkeeperConcededGoal = -1,
        public readonly int $defenseRequiredDefenders = 4,
        public readonly array $defenseTiers = [[6.0, 1], [6.5, 2], [7.0, 3]],
        public readonly int $winPoints = 3,
        public readonly int $drawPoints = 1,
        public readonly int $lossPoints = 0,
        public readonly array $tieBreakers = ['goal_difference', 'head_to_head', 'season_fantasy_score'],
        public readonly string $exactTiePolicy = 'shared_rank',
        public readonly string $unplacedPayoutPolicy = 'no_payout',
        public readonly string $incompleteLineupPolicy = 'zero_score',
        public readonly float $incompleteLineupScore = 0,
    ) {}

    public static function fromProfile(LeagueProfile $profile): self
    {
        $data = $profile->toArray();

        return new self(
            participants: count($data['participants']['team_names']),
            teamNames: $data['participants']['team_names'],
            userTeam: $data['participants']['user_team'],
            startingCredits: (int) $data['credits']['starting'],
            entryFeeEur: (int) $data['credits']['entry_fee_eur'],
            scoreThreshold: (float) $data['virtual_goals']['threshold'],
            pointsPerVirtualGoal: (float) $data['virtual_goals']['step'],
            defenseModifierEnabled: (bool) $data['defense_modifier']['enabled'],
            defenseTable: $data['defense_modifier']['table_name'],
            defenseRequiredDefenders: (int) $data['defense_modifier']['required_defenders'],
            defenseTiers: array_map(
                fn ($tier) => [(float) $tier['minimum_average'], (float) $tier['bonus']],
                $data['defense_modifier']['tiers'],
            ),
            payouts: array_map(fn ($prize) => (int) $prize['amount_eur'], $data['payouts']['prizes']),
            unplacedPayoutPolicy: $data['payouts']['unplaced_policy'],
            allowedFormations: $data['formations']['allowed'],
            benchRoles: $data['bench_switch']['bench_roles'],
            switchMode: $data['bench_switch']['mode'],
            maxSubstitutions: (int) $data['bench_switch']['max_substitutions'],
            rosterSlots: [
                'P' => (int) $data['roster_slots']['P'],
                'D' => (int) $data['roster_slots']['D'],
                'C' => (int) $data['roster_slots']['C'],
                'A' => (int) $data['roster_slots']['A'],
            ],
            scoringGoal: (float) $data['scoring']['goal'],
            scoringAssist: (float) $data['scoring']['assist'],
            scoringYellowCard: (float) $data['scoring']['yellow_card'],
            scoringRedCard: (float) $data['scoring']['red_card'],
            scoringOwnGoal: (float) $data['scoring']['own_goal'],
            scoringGoalkeeperConcededGoal: (float) $data['scoring']['goalkeeper_conceded_goal'],
            winPoints: (int) $data['standings']['win_points'],
            drawPoints: (int) $data['standings']['draw_points'],
            lossPoints: (int) $data['standings']['loss_points'],
            tieBreakers: $data['standings']['tie_breakers'],
            exactTiePolicy: $data['standings']['exact_tie_policy'],
            incompleteLineupPolicy: $data['incomplete_lineup']['policy'],
            incompleteLineupScore: (float) $data['incomplete_lineup']['score'],
        );
    }

    /**
     * @return list<int>
     */
    public function netUtilitiesEur(): array
    {
        $utilities = array_map(fn ($amount) => $amount - $this->entryFeeEur, $this->payouts);
        $utilities[] = -$this->entryFeeEur;

        return $utilities;
    }

    /**
     * @return array<string, mixed>
     */
    public function rulesPayload(): array
    {
        return [
            'participants' => $this->participants,
            'starting_credits' => $this->startingCredits,
            'entry_fee_eur' => $this->entryFeeEur,
            'score_threshold' => $this->scoreThreshold,
            'points_per_virtual_goal' => $this->pointsPerVirtualGoal,
            'defense_modifier_enabled' => $this->defenseModifierEnabled,
            'defense_table' => $this->defenseTable,
            'allowed_formations' => $this->allowedFormations,
            'bench_roles' => $this->benchRoles,
            'switch_mode' => $this->switchMode,
            'max_substitutions' => $this->maxSubstitutions,
            'team_names' => $this->teamNames,
            'user_team' => $this->userTeam,
            'scoring_goal' => $this->scoringGoal,
            'scoring_assist' => $this->scoringAssist,
            'scoring_yellow_card' => $this->scoringYellowCard,
            'scoring_red_card' => $this->scoringRedCard,
            'scoring_own_goal' => $this->scoringOwnGoal,
            'scoring_goalkeeper_conceded_goal' => $this->scoringGoalkeeperConcededGoal,
            'defense_required_defenders' => $this->defenseRequiredDefenders,
            'defense_tiers' => $this->defenseTiers,
            'win_points' => $this->winPoints,
            'draw_points' => $this->drawPoints,
            'loss_points' => $this->lossPoints,
            'tie_breakers' => $this->tieBreakers,
            'exact_tie_policy' => $this->exactTiePolicy,
            'payouts' => $this->payouts,
            'unplaced_payout_policy' => $this->unplacedPayoutPolicy,
            'incomplete_lineup_policy' => $this->incompleteLineupPolicy,
            'incomplete_lineup_score' => $this->incompleteLineupScore,
            'roster_slots' => $this->rosterSlots,
            'net_utilities_eur' => $this->netUtilitiesEur(),
        ];
    }
}
