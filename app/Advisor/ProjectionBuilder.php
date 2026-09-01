<?php

namespace App\Advisor;

use App\Advisor\Support\Fuzzy;
use App\Advisor\Support\Tabular;
use App\Advisor\Support\Text;

final class ProjectionBuilder
{
    private const LISTONE_COLUMNS = ['Id', 'R', 'RM', 'Nome', 'Squadra', 'Qt.A', 'Qt.I', 'Diff.', 'Qt.A M', 'Qt.I M', 'Diff.M', 'FVM', 'FVM M'];

    private const STATS_COLUMNS = ['Id', 'R', 'Rm', 'Nome', 'Squadra', 'Pv', 'Mv', 'Fm', 'Gf', 'Gs', 'Rp', 'Rc', 'R+', 'R-', 'Ass', 'Amm', 'Esp', 'Au'];

    private const MATCH_COLUMNS = ['match_id', 'season', 'matchday', 'match_date', 'leg', 'home_team', 'away_team', 'home_goals', 'away_goals', 'played', 'source_sheet'];

    private const STARTER_STATUSES = ['TITOLARE', 'BALLOTTAGGIO', 'RISERVA'];

    private const GOALKEEPER_HIERARCHY = ['PRIMO', 'SECONDO', 'TERZO'];

    private const FIXTURE_HOME_PLAY_EFFECT = 0.025;

    private const FIXTURE_STRENGTH_PLAY_EFFECT = 0.009;

    private const FIXTURE_HOME_VOTE_EFFECT = 0.035;

    private const FIXTURE_DEFENCE_VOTE_EFFECT = 0.018;

    private const FIXTURE_HOME_BONUS_EFFECT = 0.045;

    private const FIXTURE_ATTACK_BONUS_EFFECT = 0.055;

    private const FIXTURE_AWAY_STD_EFFECT = 0.025;

    private const FIXTURE_OPPONENT_STD_EFFECT = 0.018;

    private const EUROPEAN_ROTATION_CYCLE = 3;

    private const EUROPEAN_ROTATION_PLAY_EFFECT = 0.070;

    private const EUROPEAN_ROTATION_BONUS_EFFECT = 0.020;

    private const DAILY_PLAY_BOUNDS = [0.05, 0.95];

    private const DAILY_VOTE_BOUNDS = [4.0, 8.0];

    private const DAILY_BONUS_BOUNDS = [-1.5, 2.5];

    private const DAILY_STD_BOUNDS = [0.25, 1.5];

    public function __construct(
        private readonly string $rawDir,
        private readonly string $outputDir,
        private readonly string $projectRoot,
        private readonly string $identityOverridesPath,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(LeagueProfile $profile, ?ModelConfig $config = null): array
    {
        $config ??= new ModelConfig;
        $config = new ModelConfig(
            seasonDays: (int) $profile->season()['serie_a_matchdays'],
            historyWeights: $config->historyWeights,
            europeanRotationDiscount: $config->europeanRotationDiscount,
            defaultStd: $config->defaultStd,
        );
        $league = LeagueConfig::fromProfile($profile);
        $resolver = new SourceResolver($this->rawDir, $this->projectRoot);
        $sources = $resolver->map($profile->currentSources());
        [$listone, $historyEntries, $calendar, $teams, $starters, $setPieces, $ceduti] = $this->loadRaw($profile, $resolver, $sources);
        $histories = array_column($historyEntries, 1);
        $leagueCalendar = $this->loadCanonicalLeagueCalendar($profile, $resolver, $sources);
        if ($leagueCalendar !== null) {
            foreach ($leagueCalendar['matchdays'] as &$day) {
                foreach ($day['fixtures'] as &$fixture) {
                    $fixture['home_team_id'] = Text::normalize($fixture['home']);
                    $fixture['away_team_id'] = Text::normalize($fixture['away']);
                }
            }
            unset($day, $fixture);
        }
        $guideSource = $sources['auction_guide'] ?? null;
        $guidePath = $guideSource ? $resolver->resolve($guideSource) : $this->rawDir.'/guide_asta_sosfanta.csv';
        $guide = is_file($guidePath) ? Tabular::csvRows($guidePath) : [];
        $guideById = self::activeAuctionGuide($guide, $listone);
        $cedutiIds = array_map(fn ($row) => (int) $row['Id'], array_filter($ceduti, fn ($row) => $row['Id'] !== null));
        $listone = array_values(array_filter($listone, fn ($row) => ! in_array((int) $row['Id'], $cedutiIds, true)));
        $overrides = $this->loadIdentityOverrides();
        $starterMatches = $this->matchManual($starters, $listone, 'titolari', $overrides);
        self::assertGoalkeeperHierarchy($starters, $starterMatches, $listone);
        $pieceMatches = $this->matchManual($setPieces, $listone, 'piazzati', $overrides);
        $output = $this->outputDir.'/'.$profile->profileId().'/'.str_replace('/', '-', $profile->season()['season']);
        if (! is_dir($output) && ! mkdir($output, 0775, true) && ! is_dir($output)) {
            throw new \RuntimeException("Unable to create {$output}");
        }
        $review = array_values(array_filter(
            array_merge($starterMatches, $pieceMatches),
            fn ($row) => ! in_array($row['metodo'], ['auto', 'manuale', 'override'], true),
        ));
        $this->writeCsv($output.'/matching_review.csv', $review);
        foreach ($starters as $index => $row) {
            $starters[$index]['id_matched'] = $starterMatches[$index]['id_matched'];
        }
        foreach ($setPieces as $index => $row) {
            $setPieces[$index]['id_matched'] = $pieceMatches[$index]['id_matched'];
        }
        $teamsByKey = [];
        foreach ($teams as $index => $team) {
            $key = Text::normalize($team['squadra']);
            $teams[$index]['team_key'] = $key;
            $teams[$index]['team_id'] = $key;
            $teamsByKey[$key] = $teams[$index];
        }
        $fixturesByTeam = [];
        foreach ($teams as $team) {
            $fixturesByTeam[$team['squadra']] = [];
        }
        foreach ($calendar as $match) {
            $matchday = (int) $match['matchday'];
            $home = $match['home_team'];
            $away = $match['away_team'];
            if (isset($fixturesByTeam[$home])) {
                $fixturesByTeam[$home][$matchday] = [
                    'team_id' => Text::normalize($home),
                    'matchday' => $matchday,
                    'date' => Tabular::dateString($match['match_date']),
                    'opponent' => $away,
                    'opponent_team_id' => Text::normalize($away),
                    'venue' => 'CASA',
                ];
            }
            if (isset($fixturesByTeam[$away])) {
                $fixturesByTeam[$away][$matchday] = [
                    'team_id' => Text::normalize($away),
                    'matchday' => $matchday,
                    'date' => Tabular::dateString($match['match_date']),
                    'opponent' => $home,
                    'opponent_team_id' => Text::normalize($home),
                    'venue' => 'TRASFERTA',
                ];
            }
        }
        $startersById = [];
        foreach ($starters as $row) {
            if ($row['id_matched'] !== null) {
                $startersById[(int) $row['id_matched']] = $row;
            }
        }
        $players = [];
        foreach ($listone as $player) {
            $playerId = (int) $player['Id'];
            $teamKey = Text::normalize($player['Squadra']);
            if (! isset($teamsByKey[$teamKey])) {
                throw new \InvalidArgumentException('squadre.csv lacks '.$player['Squadra']);
            }
            $team = $teamsByKey[$teamKey];
            $starterEntry = $startersById[$playerId] ?? null;
            $status = $starterEntry['status'] ?? null;
            $historicalPPlay = $this->weightedHistory($playerId, $histories, 'Pv', null, $config->historyWeights);
            $historicalPPlay = $historicalPPlay === null ? null : $historicalPPlay / 38;
            if ($status !== null) {
                $statusPPlay = ['TITOLARE' => 0.85, 'BALLOTTAGGIO' => 0.55, 'RISERVA' => 0.15][$status] ?? 0.30;
                $pPlay = $historicalPPlay === null ? $statusPPlay : 0.65 * $statusPPlay + 0.35 * $historicalPPlay;
            } else {
                $pPlay = $historicalPPlay;
                if ($pPlay === null) {
                    $importance = min(((float) $player['FVM']) / 100, 1);
                    $pPlay = 0.25 + 0.35 * $importance + 0.04 * (((float) $team['rating_att']) + ((float) $team['rating_dif']) - 10);
                }
            }
            if ($player['R'] !== 'P' && $this->hasEuropeanCup($team['coppa_europea'] ?? null)) {
                $pPlay *= $config->europeanRotationDiscount;
            }
            $pPlay = $this->clip($pPlay, 0.05, 0.95);
            $teamPrior = (((float) $team['rating_att']) - 5.5) * 0.045;
            $mv = $this->weightedHistory($playerId, $histories, 'Mv', 6.0 + $teamPrior, $config->historyWeights);
            $std = $this->voteStandardDeviation($playerId, $histories, $config->defaultStd[$player['R']]);
            $per90 = fn (string $column) => $this->weightedRatePerAppearance($playerId, $histories, $column, $config->historyWeights);
            $goal = $per90('Gf');
            $assist = $per90('Ass');
            $yellow = $per90('Amm');
            $red = $per90('Esp');
            $autogoal = $per90('Au');
            $malus = $yellow * -$league->scoringYellowCard + $red * -$league->scoringRedCard + $autogoal * -$league->scoringOwnGoal;
            $firstPenalty = false;
            foreach ($setPieces as $piece) {
                if ((int) $piece['id_matched'] === $playerId && ($piece['tipo'] ?? null) === 'RIGORI' && (int) ($piece['priorita'] ?? 0) === 1) {
                    $firstPenalty = true;
                    break;
                }
            }
            if ($firstPenalty) {
                $goal += 0.12;
            }
            $conceded = $player['R'] === 'P' ? $per90('Gs') : 0.0;
            $bonus = $goal * $league->scoringGoal + $assist * $league->scoringAssist - $malus + $conceded * $league->scoringGoalkeeperConcededGoal;
            $historical = [];
            foreach ($historyEntries as [$season, $frame]) {
                $row = $this->rowById($frame, $playerId);
                if ($row !== null) {
                    $historical[$season] = [];
                    foreach (['Pv', 'Mv', 'Fm', 'Gf', 'Gs', 'Rp', 'Rc', 'R+', 'R-', 'Ass', 'Amm', 'Esp', 'Au'] as $column) {
                        $historical[$season][$column] = $row[$column] ?? null;
                    }
                }
            }
            $eventRates = [
                'gol' => round($goal, 4),
                'assist' => round($assist, 4),
                'ammonizioni' => round($yellow, 4),
                'espulsioni' => round($red, 4),
                'autogol' => round($autogoal, 4),
                'gol_subiti' => round($conceded, 4),
            ];
            [$dailyPlay, $dailyVote, $dailyStd, $dailyBonus] = $this->fixtureProjectionArrays(
                $pPlay,
                $mv,
                $std,
                $bonus,
                $team,
                $fixturesByTeam[$player['Squadra']] ?? [],
                $teamsByKey,
                $config->seasonDays,
            );
            $venues = [];
            $teamFixtures = $fixturesByTeam[$player['Squadra']] ?? [];
            for ($day = 1; $day <= $config->seasonDays; $day++) {
                $venues[] = $teamFixtures[$day]['venue'] ?? null;
            }
            $players[] = [
                'id' => $playerId,
                'nome' => $player['Nome'],
                'ruolo' => $player['R'],
                'ruoli_mantra' => $player['RM'],
                'squadra' => $player['Squadra'],
                'team_id' => Text::normalize($player['Squadra']),
                'quotazioni' => [
                    'attuale' => (int) $player['Qt.A'],
                    'iniziale' => (int) $player['Qt.I'],
                    'differenza' => (int) $player['Diff.'],
                ],
                'fvm_original' => round((float) $player['FVM'], 2),
                'fvm_scaled' => round((float) $player['FVM'] * 0.75, 2),
                'guida_asta_fascia' => $guideById[$playerId]['fascia'] ?? null,
                'gerarchia_portiere' => $starterEntry['gerarchia_portiere'] ?? null,
                'disponibilita' => Tabular::jsonSafe([
                    'status' => $status ?? 'NON_CLASSIFICATO',
                    'nota' => $starterEntry['note'] ?? null,
                ]),
                'storico' => $historical,
                'proiezione' => [
                    'p_gioca' => round($pPlay, 4),
                    'voto_puro' => round($mv, 3),
                    'deviazione' => round($std, 3),
                    'bonus' => round($bonus, 3),
                    'fantavoto' => round($mv + $bonus, 3),
                ],
                'event_rates' => $eventRates,
                'p_gioca_per_giornata' => array_map(fn ($value) => round($value, 4), $dailyPlay),
                'voto_puro_mean_per_giornata' => array_map(fn ($value) => round($value, 3), $dailyVote),
                'voto_puro_std_per_giornata' => array_map(fn ($value) => round($value, 3), $dailyStd),
                'bonus_atteso_per_giornata' => array_map(fn ($value) => round($value, 3), $dailyBonus),
                'venue_per_giornata' => $venues,
            ];
        }
        $calendarRecords = [];
        foreach ($calendar as $match) {
            $record = $match;
            $record['home_team_id'] = Text::normalize($match['home_team']);
            $record['away_team_id'] = Text::normalize($match['away_team']);
            $record['match_date'] = Tabular::dateString($match['match_date']);
            $calendarRecords[] = $record;
        }
        $playersByTeam = [];
        foreach ($players as $player) {
            $playersByTeam[$player['squadra']][] = $player['id'];
        }
        $teamRecords = [];
        foreach ($teams as $team) {
            $record = $team;
            unset($record['team_key']);
            $fixtures = $fixturesByTeam[$team['squadra']];
            ksort($fixtures);
            $record['fixtures'] = array_values($fixtures);
            $record['player_ids'] = $playersByTeam[$team['squadra']] ?? [];
            $teamRecords[] = $record;
        }
        $setPieceRecords = [];
        $byTeam = [];
        foreach ($setPieces as $piece) {
            if ($piece['id_matched'] === null) {
                continue;
            }
            $byTeam[$piece['squadra']][$piece['tipo']][] = $piece;
        }
        foreach ($byTeam as $teamName => $kinds) {
            foreach ($kinds as $kind => $group) {
                $takers = [];
                foreach ($group as $taker) {
                    $player = $this->playerById($players, (int) $taker['id_matched']);
                    if ($player) {
                        $takers[] = [
                            'player_id' => $player['id'],
                            'nome' => $player['nome'],
                            'priorita' => (int) $taker['priorita'],
                        ];
                    }
                }
                usort($takers, fn ($a, $b) => $a['priorita'] <=> $b['priorita']);
                $setPieceRecords[] = [
                    'squadra' => $teamName,
                    'team_id' => Text::normalize($teamName),
                    'tipo' => $kind,
                    'takers' => $takers,
                ];
            }
        }
        $fingerprints = ArtifactFreshness::sourceFingerprints($profile, $resolver);
        $currentMatchdays = [];
        if (is_array($leagueCalendar) && isset($leagueCalendar['matchdays'])) {
            foreach ($leagueCalendar['matchdays'] as $day) {
                $currentMatchdays[] = $day['serie_a_matchday'];
            }
        } else {
            $season = $profile->season();
            $currentMatchdays = range($season['fantasy_start_matchday'], $season['fantasy_end_matchday']);
        }
        $payload = [
            'schema_version' => '1.0',
            'model_version' => '1.6',
            'players' => $players,
            'teams' => $teamRecords,
            'set_pieces' => $setPieceRecords,
            'league_rules' => $league->rulesPayload(),
            'calendario_serie_a' => $calendarRecords,
            'calendario_lega' => $leagueCalendar,
            'meta' => [
                'generato_il' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z'),
                'versione_modello' => '1.6',
                'profile' => [
                    'profile_id' => $profile->profileId(),
                    'profile_name' => $profile->name(),
                    'profile_hash' => $profile->configurationHash(),
                    'dataset_input_hash' => ArtifactFreshness::datasetInputHash($profile, $fingerprints),
                    'source_fingerprints' => $fingerprints,
                    'season' => $profile->season()['season'],
                ],
                'horizons' => [
                    'historical' => [
                        'matchdays' => $config->seasonDays,
                        'label' => 'storico '.$config->seasonDays,
                    ],
                    'current_league' => [
                        'serie_a_matchdays' => $currentMatchdays,
                        'label' => 'lega corrente '.count($currentMatchdays),
                    ],
                ],
                'assunzioni' => '75 minuti per voto; disponibilita da status e storico; gerarchia portieri esplicita; malus portieri incluso; lineup auto nel simulatore',
            ],
        ];
        $target = $output.'/auction_data.json';
        $temporary = $target.'.tmp';
        file_put_contents(
            $temporary,
            json_encode(Tabular::jsonSafe($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
        rename($temporary, $target);

        return $payload;
    }

    /**
     * Keep optional guide enrichment only for current listone players.
     * INFORTUNATO is a warning, not an auction tier.
     *
     * @param  list<array<string, mixed>>  $guide
     * @param  list<array<string, mixed>>  $listone
     * @return array<int, array<string, mixed>>
     */
    public static function activeAuctionGuide(array $guide, array $listone): array
    {
        $listoneIds = [];
        foreach ($listone as $row) {
            $listoneIds[(int) $row['Id']] = true;
        }
        $guideById = [];
        foreach ($guide as $entry) {
            $id = (int) ($entry['id_fantacalcio'] ?? 0);
            $fascia = strtoupper(trim((string) ($entry['fascia'] ?? '')));
            if ($fascia === 'INFORTUNATO') {
                continue;
            }
            if (isset($guideById[$id])) {
                throw new \InvalidArgumentException('guide_asta_sosfanta: IDs must be unique and present in the listone');
            }
            if (! isset($listoneIds[$id])) {
                throw new \InvalidArgumentException('guide_asta_sosfanta: IDs must be unique and present in the listone');
            }
            $guideById[$id] = $entry;
        }

        return $guideById;
    }

    public static function normalizeGoalkeeperHierarchy(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $parts = [];
        foreach (explode('/', (string) $value) as $part) {
            $normalized = strtoupper(trim($part));
            if ($normalized !== '') {
                $parts[] = $normalized;
            }
        }
        if ($parts === []) {
            return null;
        }
        $positions = [];
        foreach ($parts as $part) {
            $index = array_search($part, self::GOALKEEPER_HIERARCHY, true);
            if ($index === false) {
                throw new \InvalidArgumentException('titolari: invalid goalkeeper hierarchy '.json_encode($value));
            }
            $positions[] = $index;
        }
        $contiguous = range($positions[0], $positions[0] + count($parts) - 1);
        if (count(array_unique($parts)) !== count($parts) || $positions !== $contiguous) {
            throw new \InvalidArgumentException('titolari: invalid goalkeeper hierarchy '.json_encode($value));
        }

        return implode('/', $parts);
    }

    /**
     * @param  list<array<string, mixed>>  $starters
     * @param  list<array<string, mixed>>  $starterMatches
     * @param  list<array<string, mixed>>  $listone
     */
    public static function assertGoalkeeperHierarchy(array $starters, array $starterMatches, array $listone): void
    {
        $roles = [];
        foreach ($listone as $row) {
            $roles[(int) $row['Id']] = $row['R'] ?? null;
        }
        $seen = [];
        foreach ($starters as $index => $row) {
            if (($row['gerarchia_portiere'] ?? null) === null) {
                continue;
            }
            $givenId = is_numeric($row['id_fantacalcio'] ?? null) ? (int) $row['id_fantacalcio'] : null;
            if ($givenId !== null && ! isset($roles[$givenId])) {
                continue;
            }
            $match = $starterMatches[$index] ?? [];
            $label = trim(($row['squadra'] ?? '').' '.($row['nome'] ?? ''));
            if (! in_array($match['metodo'] ?? null, ['auto', 'manuale', 'override'], true) || $match['id_matched'] === null) {
                throw new \InvalidArgumentException('titolari: every goalkeeper hierarchy row must resolve to an active player ('.$label.')');
            }
            $id = (int) $match['id_matched'];
            if (isset($seen[$id])) {
                throw new \InvalidArgumentException('titolari: goalkeeper hierarchy player IDs must be unique');
            }
            $seen[$id] = true;
            if (($roles[$id] ?? null) !== 'P') {
                throw new \InvalidArgumentException('titolari: goalkeeper hierarchy can only be assigned to goalkeepers ('.$label.')');
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $sources
     * @return array{0: list<array<string, mixed>>, 1: list<array{0: string, 1: list<array<string, mixed>>}>, 2: list<array<string, mixed>>, 3: list<array<string, mixed>>, 4: list<array<string, mixed>>, 5: list<array<string, mixed>>, 6: list<array<string, mixed>>}
     */
    private function loadRaw(LeagueProfile $profile, SourceResolver $resolver, array $sources): array
    {
        $listonePath = $resolver->required($sources, 'player_list', 'listone_2026_27.xlsx');
        $listoneBook = Tabular::excelBook($listonePath, ['Tutti', 'Ceduti'], 2);
        $listone = $listoneBook['Tutti'];
        $ceduti = $listoneBook['Ceduti'];
        Tabular::requireColumns($listone, self::LISTONE_COLUMNS, 'listone');
        $ids = array_map(fn ($row) => $row['Id'], $listone);
        if (in_array(null, $ids, true) || count($ids) !== count(array_unique($ids))) {
            throw new \InvalidArgumentException('listone: Id must be present and unique');
        }
        Tabular::requireColumns($ceduti, ['Id'], 'ceduti');
        $historySources = $profile->historySources();
        usort($historySources, fn ($a, $b) => $this->seasonSortKey($a['season'] ?? $a['name']) <=> $this->seasonSortKey($b['season'] ?? $b['name']));
        $histories = [];
        foreach ($historySources as $source) {
            $frame = Tabular::excelRows($resolver->resolve($source), 'Tutti', 2);
            $label = $source['season'] ?? $source['name'];
            Tabular::requireColumns($frame, self::STATS_COLUMNS, "history {$label}");
            $histories[] = [$label, $frame];
        }
        $calendar = Tabular::excelRows($resolver->required($sources, 'serie_a_calendar', 'calendario_2026_27.xlsx'), 'matches', 1);
        Tabular::requireColumns($calendar, self::MATCH_COLUMNS, 'calendario');
        $byMatchday = [];
        foreach ($calendar as $match) {
            $day = (int) $match['matchday'];
            if ($day < 1 || $day > 38) {
                throw new \InvalidArgumentException('calendario: expected 380 matches, ten for each matchday');
            }
            $byMatchday[$day] = ($byMatchday[$day] ?? 0) + 1;
        }
        if (count($calendar) !== 380 || in_array(false, array_map(fn ($count) => $count === 10, $byMatchday), true)) {
            throw new \InvalidArgumentException('calendario: expected 380 matches, ten for each matchday');
        }
        $teams = Tabular::csvRows($resolver->required($sources, 'teams', 'squadre.csv'));
        $starters = Tabular::csvRows($resolver->required($sources, 'starters', 'titolari.csv'));
        $setPieces = Tabular::csvRows($resolver->required($sources, 'set_pieces', 'piazzati.csv'));
        Tabular::requireColumns($teams, ['squadra', 'rating_att', 'rating_dif', 'coppa_europea'], 'squadre');
        Tabular::requireColumns($starters, ['squadra', 'nome', 'id_fantacalcio', 'status', 'gerarchia_portiere'], 'titolari');
        Tabular::requireColumns($setPieces, ['squadra', 'nome', 'tipo', 'priorita'], 'piazzati');
        $invalidStatuses = [];
        foreach ($starters as $index => $row) {
            $status = strtoupper(trim((string) ($row['status'] ?? '')));
            if (! in_array($status, self::STARTER_STATUSES, true)) {
                $invalidStatuses[$status] = true;
            }
            $starters[$index]['status'] = $status;
            $starters[$index]['gerarchia_portiere'] = self::normalizeGoalkeeperHierarchy($row['gerarchia_portiere'] ?? null);
        }
        if ($invalidStatuses !== []) {
            $names = array_keys($invalidStatuses);
            sort($names);
            throw new \InvalidArgumentException('titolari: invalid status values ['.implode(', ', $names).']');
        }

        return [$listone, $histories, $calendar, $teams, $starters, $setPieces, $ceduti];
    }

    /**
     * @param  array<string, array<string, mixed>>  $sources
     * @return array<string, mixed>|null
     */
    private function loadCanonicalLeagueCalendar(LeagueProfile $profile, SourceResolver $resolver, array $sources): ?array
    {
        $declared = $sources['league_calendar'] ?? null;
        $required = (bool) ($declared['required'] ?? false);
        if ($declared && ! $resolver->existingPath($declared['path'])) {
            return null;
        }
        try {
            $source = $declared ? $resolver->resolve($declared) : $this->rawDir.'/calendario_lega.json';
            if (! is_file($source)) {
                $legacy = $this->rawDir.'/calendario_lega.xlsx';
                if (! is_file($legacy)) {
                    if (! $required) {
                        return null;
                    }
                    throw new \RuntimeException("Missing league fixture file: {$legacy}");
                }
                $calendar = LeagueCalendar::preprocessLegacyCalendar($legacy, $profile->profileId());
            } else {
                $calendar = LeagueCalendar::load($source, $profile->profileId());
            }
            $expected = $profile->participants()['team_names'];
            if (array_diff($calendar['teams'], $expected) !== [] || array_diff($expected, $calendar['teams']) !== []) {
                throw new \InvalidArgumentException('league calendar teams must match profile participants');
            }
            if (count($calendar['matchdays']) !== $profile->season()['fantasy_matchdays']) {
                throw new \InvalidArgumentException('league calendar matchdays must match profile fantasy_matchdays');
            }
            usort($calendar['matchdays'], fn ($a, $b) => $a['number'] <=> $b['number']);
            $numbers = array_column($calendar['matchdays'], 'number');
            if ($numbers !== range(1, $profile->season()['fantasy_matchdays'])) {
                throw new \InvalidArgumentException('league calendar matchdays must be consecutive starting at 1');
            }
            foreach ($calendar['matchdays'] as $index => &$day) {
                $day['serie_a_matchday'] = $profile->season()['fantasy_start_matchday'] + $index;
            }

            return [
                ...$calendar,
                'teams' => $expected,
                'participants_count' => count($expected),
                'league_id' => $profile->profileId(),
                'matchdays' => $calendar['matchdays'],
            ];
        } catch (\Throwable $error) {
            if (! $required) {
                return null;
            }

            throw $error;
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function loadIdentityOverrides(): array
    {
        $path = $this->identityOverridesPath;
        if (! is_file($path)) {
            return [];
        }
        $payload = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $entries = is_array($payload) && isset($payload['overrides']) ? $payload['overrides'] : $payload;
        if (! is_array($entries)) {
            throw new \InvalidArgumentException('identity override archive must be a list or contain an overrides list');
        }
        $result = [];
        foreach ($entries as $entry) {
            $key = ($entry['source'] ?? '').'|'.Text::normalize($entry['name'] ?? '').'|'.Text::normalize($entry['team'] ?? '');
            if (isset($result[$key]) || str_contains($key, '||') || ! isset($entry['id_fantacalcio'])) {
                throw new \InvalidArgumentException('duplicate or incomplete identity override');
            }
            $result[$key] = [
                'id_fantacalcio' => (int) $entry['id_fantacalcio'],
                'confirmed' => (bool) ($entry['confirmed'] ?? false),
            ];
        }

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $manual
     * @param  list<array<string, mixed>>  $listone
     * @param  array<string, array<string, mixed>>  $overrides
     * @return list<array<string, mixed>>
     */
    private function matchManual(array $manual, array $listone, string $source, array $overrides): array
    {
        $rows = [];
        $listoneIds = array_map(fn ($row) => (int) $row['Id'], $listone);
        foreach ($manual as $entry) {
            $override = $overrides[$source.'|'.Text::normalize($entry['nome']).'|'.Text::normalize($entry['squadra'])] ?? null;
            if ($override) {
                $playerId = $this->validateOverride($entry, $source, $override, $listone);
                $rows[] = ['nome_originale' => $entry['nome'], 'squadra' => $entry['squadra'], 'id_matched' => $playerId, 'score' => 100.0, 'metodo' => 'override', 'source' => $source, 'diagnostic' => null];

                continue;
            }
            $team = Text::normalize($entry['squadra']);
            $candidates = array_values(array_filter($listone, fn ($row) => Text::normalize($row['Squadra']) === $team));
            $givenId = is_numeric($entry['id_fantacalcio'] ?? null) ? (int) $entry['id_fantacalcio'] : null;
            if ($givenId !== null && in_array($givenId, $listoneIds, true)) {
                $rows[] = ['nome_originale' => $entry['nome'], 'squadra' => $entry['squadra'], 'id_matched' => $givenId, 'score' => 100.0, 'metodo' => 'manuale', 'source' => $source, 'diagnostic' => null];

                continue;
            }
            $query = Text::normalize($entry['nome']);
            $bestId = null;
            $score = 0.0;
            $bestIds = [];
            $surnameCounts = [];
            foreach ($candidates as $candidate) {
                $parts = explode(' ', Text::normalize($candidate['Nome']));
                $surname = $parts[0] ?? '';
                $surnameCounts[$surname] = ($surnameCounts[$surname] ?? 0) + 1;
            }
            foreach ($candidates as $candidate) {
                $candidateName = Text::normalize($candidate['Nome']);
                $parts = explode(' ', $candidateName);
                $aliases = [$candidateName];
                $queryAliases = [$query];
                if (count($parts) === 2 && strlen($parts[1]) === 1) {
                    $aliases[] = $parts[1].' '.$parts[0];
                    if (($surnameCounts[$parts[0]] ?? 0) === 1) {
                        $aliases[] = $parts[0];
                    }
                }
                $queryParts = explode(' ', $query);
                if (count($queryParts) > 1) {
                    $queryAliases[] = mb_substr($queryParts[0], 0, 1).' '.implode(' ', array_slice($queryParts, 1));
                }
                $current = 0.0;
                foreach ($queryAliases as $left) {
                    foreach ($aliases as $right) {
                        $current = max($current, Fuzzy::tokenSortRatio($left, $right));
                    }
                }
                if ($current > $score) {
                    $bestId = (int) $candidate['Id'];
                    $score = $current;
                    $bestIds = [$bestId];
                } elseif ($current == $score) {
                    $bestIds[] = (int) $candidate['Id'];
                }
            }
            $method = $score >= 90 && count($bestIds) > 1 ? 'ambiguo' : ($score >= 90 ? 'auto' : 'nessuno');
            $diagnostic = $method === 'ambiguo' ? 'multiple equally scored candidates' : ($method === 'nessuno' ? 'no confident candidate' : null);
            $rows[] = [
                'nome_originale' => $entry['nome'],
                'squadra' => $entry['squadra'],
                'id_matched' => $method === 'auto' ? $bestId : null,
                'score' => round($score, 1),
                'metodo' => $method,
                'source' => $source,
                'diagnostic' => $diagnostic,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $override
     * @param  list<array<string, mixed>>  $listone
     */
    private function validateOverride(array $entry, string $source, array $override, array $listone): int
    {
        $playerId = $override['id_fantacalcio'];
        $candidate = $this->rowById($listone, $playerId);
        if ($candidate === null) {
            throw new \InvalidArgumentException("identity override for {$source}:{$entry['nome']} references unknown Fantacalcio ID {$playerId}");
        }
        $matches = Text::normalize($entry['nome']) === Text::normalize($candidate['Nome'])
            && Text::normalize($entry['squadra']) === Text::normalize($candidate['Squadra']);
        if (! $matches && ! $override['confirmed']) {
            throw new \InvalidArgumentException("identity override for {$source}:{$entry['nome']} / {$entry['squadra']} does not match canonical ID {$playerId}; set confirmed=true to acknowledge it");
        }

        return $playerId;
    }

    /**
     * @param  list<list<array<string, mixed>>>  $histories
     */
    private function weightedHistory(int $playerId, array $histories, string $column, mixed $default, array $weights): mixed
    {
        [$values, $used] = $this->weightedValues($playerId, $histories, $column, $weights, in_array($column, ['Mv', 'Fm'], true));

        return $values === [] ? $default : $this->average($values, $used);
    }

    /**
     * @param  list<list<array<string, mixed>>>  $histories
     */
    private function weightedRatePerAppearance(int $playerId, array $histories, string $column, array $weights): float
    {
        $values = [];
        $used = [];
        foreach (array_reverse($histories) as $index => $frame) {
            $weight = $weights[$index] ?? $weights[array_key_last($weights)];
            $row = $this->rowById($frame, $playerId);
            if ($row && $row[$column] !== null && (float) $row['Pv'] > 0) {
                $values[] = ((float) $row[$column]) / ((float) $row['Pv']) / (75 / 90);
                $used[] = $weight;
            }
        }

        return $values === [] ? 0.0 : $this->average($values, $used);
    }

    /**
     * @param  list<list<array<string, mixed>>>  $histories
     */
    private function voteStandardDeviation(int $playerId, array $histories, float $default): float
    {
        $annualMeans = [];
        $appearances = 0.0;
        foreach ($histories as $frame) {
            $row = $this->rowById($frame, $playerId);
            if ($row && $row['Mv'] !== null && $row['Pv'] !== null && (float) $row['Pv'] > 0) {
                $annualMeans[] = (float) $row['Mv'];
                $appearances += (float) $row['Pv'];
            }
        }
        if (count($annualMeans) <= 1 || $appearances < 15) {
            return $default;
        }
        $mean = array_sum($annualMeans) / count($annualMeans);
        $variance = 0.0;
        foreach ($annualMeans as $value) {
            $variance += ($value - $mean) ** 2;
        }
        $std = sqrt($variance / (count($annualMeans) - 1));

        return $this->clip($std, 0.35, $default);
    }

    /**
     * @param  array<string, mixed>  $team
     * @param  array<int, array<string, mixed>>  $fixtures
     * @param  array<string, array<string, mixed>>  $teamsByKey
     * @return array{0: list<float>, 1: list<float>, 2: list<float>, 3: list<float>}
     */
    private function fixtureProjectionArrays(float $pPlay, float $mv, float $std, float $bonus, array $team, array $fixtures, array $teamsByKey, int $seasonDays): array
    {
        $ordered = [];
        for ($day = 1; $day <= $seasonDays; $day++) {
            $ordered[] = $fixtures[$day] ?? null;
        }
        foreach ($ordered as $fixture) {
            if ($fixture === null || ! isset($teamsByKey[Text::normalize($fixture['opponent'])])) {
                return [
                    array_fill(0, $seasonDays, $pPlay),
                    array_fill(0, $seasonDays, $mv),
                    array_fill(0, $seasonDays, $std),
                    array_fill(0, $seasonDays, $bonus),
                ];
            }
        }
        $ownAttack = (float) $team['rating_att'];
        $ownDefence = (float) $team['rating_dif'];
        $europeanTeam = $this->hasEuropeanCup($team['coppa_europea'] ?? null);
        $playSignals = $voteSignals = $bonusSignals = $stdSignals = [];
        foreach ($ordered as $fixture) {
            $opponent = $teamsByKey[Text::normalize($fixture['opponent'])];
            $home = $fixture['venue'] === 'CASA';
            $venue = $home ? 1.0 : -1.0;
            $attackEdge = $ownAttack - (float) $opponent['rating_dif'];
            $defenceEdge = $ownDefence - (float) $opponent['rating_att'];
            $rotation = $europeanTeam && ((int) $fixture['matchday'] % self::EUROPEAN_ROTATION_CYCLE === 0);
            $playSignals[] = $venue * self::FIXTURE_HOME_PLAY_EFFECT + ($attackEdge + $defenceEdge) * self::FIXTURE_STRENGTH_PLAY_EFFECT - ($rotation ? self::EUROPEAN_ROTATION_PLAY_EFFECT : 0);
            $voteSignals[] = $venue * self::FIXTURE_HOME_VOTE_EFFECT + $defenceEdge * self::FIXTURE_DEFENCE_VOTE_EFFECT;
            $bonusSignals[] = $venue * self::FIXTURE_HOME_BONUS_EFFECT + $attackEdge * self::FIXTURE_ATTACK_BONUS_EFFECT - ($rotation ? self::EUROPEAN_ROTATION_BONUS_EFFECT : 0);
            $stdSignals[] = -$venue * self::FIXTURE_AWAY_STD_EFFECT - $defenceEdge * self::FIXTURE_OPPONENT_STD_EFFECT;
        }

        return [
            $this->centerBounded($pPlay, $playSignals, self::DAILY_PLAY_BOUNDS),
            $this->centerBounded($mv, $voteSignals, self::DAILY_VOTE_BOUNDS),
            $this->centerBounded($std, $stdSignals, self::DAILY_STD_BOUNDS),
            $this->centerBounded($bonus, $bonusSignals, self::DAILY_BONUS_BOUNDS),
        ];
    }

    /**
     * @param  list<float>  $signals
     * @param  array{0: float, 1: float}  $bounds
     * @return list<float>
     */
    private function centerBounded(float $base, array $signals, array $bounds): array
    {
        if ($signals === []) {
            return [];
        }
        $base = $this->clip($base, $bounds[0], $bounds[1]);
        $mean = array_sum($signals) / count($signals);
        $centered = array_map(fn ($value) => $value - $mean, $signals);
        $amplitude = max(array_map('abs', $centered));
        if ($amplitude == 0.0) {
            return array_fill(0, count($signals), $this->clip($base, $bounds[0], $bounds[1]));
        }
        $min = min($centered);
        $max = max($centered);
        $scale = min(
            1.0,
            $min == 0.0 ? 1.0 : ($base - $bounds[0]) / -$min,
            $max == 0.0 ? 1.0 : ($bounds[1] - $base) / $max,
        );

        return array_map(fn ($value) => $base + $value * $scale, $centered);
    }

    /**
     * @param  list<list<array<string, mixed>>>  $histories
     * @return array{0: list<float>, 1: list<float>}
     */
    private function weightedValues(int $playerId, array $histories, string $column, array $weights, bool $requiresVote): array
    {
        $values = [];
        $used = [];
        foreach (array_reverse($histories) as $index => $frame) {
            $weight = $weights[$index] ?? $weights[array_key_last($weights)];
            $row = $this->rowById($frame, $playerId);
            if ($row && $row[$column] !== null && (! $requiresVote || (float) $row['Pv'] > 0)) {
                $values[] = (float) $row[$column];
                $used[] = $weight;
            }
        }

        return [$values, $used];
    }

    /**
     * @param  list<float>  $values
     * @param  list<float>  $weights
     */
    private function average(array $values, array $weights): float
    {
        $total = array_sum($weights);
        $sum = 0.0;
        foreach ($values as $index => $value) {
            $sum += $value * $weights[$index];
        }

        return $sum / $total;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>|null
     */
    private function rowById(array $rows, int $playerId): ?array
    {
        foreach ($rows as $row) {
            if ((int) $row['Id'] === $playerId) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $players
     * @return array<string, mixed>|null
     */
    private function playerById(array $players, int $playerId): ?array
    {
        foreach ($players as $player) {
            if ($player['id'] === $playerId) {
                return $player;
            }
        }

        return null;
    }

    /**
     * @return array{0: int, 1: int, 2: string}
     */
    private function seasonSortKey(string $label): array
    {
        preg_match_all('/\d+/', $label, $matches);
        $numbers = array_map('intval', $matches[0]);
        if ($numbers === []) {
            throw new \InvalidArgumentException("history source season must contain a year: {$label}");
        }
        $start = $numbers[0];
        if ($start < 100) {
            $start += 2000;
        }

        return [$start, $numbers[1] ?? 0, $label];
    }

    private function hasEuropeanCup(mixed $value): bool
    {
        return $value !== null && trim((string) $value) !== '';
    }

    private function clip(float $value, float $low, float $high): float
    {
        return max($low, min($high, $value));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function writeCsv(string $path, array $rows): void
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new \RuntimeException("Unable to write {$path}");
        }
        try {
            if ($rows === []) {
                fputcsv($handle, ['nome_originale', 'squadra', 'id_matched', 'score', 'metodo', 'source', 'diagnostic']);

                return;
            }
            fputcsv($handle, array_keys($rows[0]));
            foreach ($rows as $row) {
                fputcsv($handle, $row);
            }
        } finally {
            fclose($handle);
        }
    }
}
