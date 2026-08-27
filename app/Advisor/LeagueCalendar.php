<?php

namespace App\Advisor;

use App\Advisor\Support\Tabular;

final class LeagueCalendar
{
    public const SCHEMA_VERSION = '1.0';

    public static function validate(array $calendar): void
    {
        $required = ['schema_version', 'league_id', 'teams', 'participants_count', 'matchdays'];
        $missing = array_values(array_diff($required, array_keys($calendar)));
        if ($missing !== []) {
            sort($missing);
            throw new \InvalidArgumentException('calendar: missing required fields ['.implode(', ', $missing).']');
        }
        if (($calendar['schema_version'] ?? null) !== self::SCHEMA_VERSION) {
            throw new \InvalidArgumentException("calendar: unsupported schema version {$calendar['schema_version']}");
        }
        if (! is_string($calendar['league_id'] ?? null) || trim($calendar['league_id']) === '') {
            throw new \InvalidArgumentException('calendar: league_id must be a non-empty string');
        }
        $teams = $calendar['teams'];
        if (! is_array($teams) || $teams === [] || array_filter($teams, fn ($team) => ! is_string($team) || trim($team) === '')) {
            throw new \InvalidArgumentException('calendar: teams must be a non-empty list of names');
        }
        if (count(array_unique($teams)) !== count($teams)) {
            throw new \InvalidArgumentException('calendar: teams must be unique');
        }
        if ($calendar['participants_count'] !== count($teams)) {
            throw new \InvalidArgumentException('calendar: participants_count must match teams');
        }
        if (! is_array($calendar['matchdays'])) {
            throw new \InvalidArgumentException('calendar: matchdays must be a list');
        }
        $numbers = [];
        $known = array_fill_keys($teams, true);
        foreach ($calendar['matchdays'] as $matchday) {
            if (! is_array($matchday)) {
                throw new \InvalidArgumentException('calendar: each matchday must be an object');
            }
            $number = $matchday['number'] ?? null;
            $serieA = $matchday['serie_a_matchday'] ?? null;
            $fixtures = $matchday['fixtures'] ?? null;
            if (! is_int($number) || $number < 1 || isset($numbers[$number])) {
                throw new \InvalidArgumentException('calendar: matchday numbers must be positive and unique');
            }
            if (! is_int($serieA) || $serieA < 1) {
                throw new \InvalidArgumentException("calendar: matchday {$number} has an invalid Serie A matchday");
            }
            if (! is_array($fixtures) || $fixtures === []) {
                throw new \InvalidArgumentException("calendar: matchday {$number} must contain fixtures");
            }
            $numbers[$number] = true;
            $playing = [];
            foreach ($fixtures as $fixture) {
                if (! is_array($fixture)) {
                    throw new \InvalidArgumentException("calendar: matchday {$number} contains an invalid fixture");
                }
                $home = $fixture['home'] ?? null;
                $away = $fixture['away'] ?? null;
                if (! is_string($home) || ! is_string($away) || $home === '' || $away === '') {
                    throw new \InvalidArgumentException("calendar: matchday {$number} has an incomplete fixture");
                }
                if ($home === $away) {
                    throw new \InvalidArgumentException("calendar: matchday {$number} contains a self fixture for '{$home}'");
                }
                if (! isset($known[$home], $known[$away])) {
                    throw new \InvalidArgumentException("calendar: matchday {$number} references an unknown team");
                }
                if (isset($playing[$home]) || isset($playing[$away])) {
                    throw new \InvalidArgumentException("calendar: team appears more than once in matchday {$number}");
                }
                $playing[$home] = true;
                $playing[$away] = true;
            }
        }
    }

    /**
     * @param  list<list<mixed>>  $grid
     */
    public static function parseLegacyTwoBlockGrid(array $grid, string $leagueId): array
    {
        if ($grid === [] || count($grid[0]) < 10) {
            throw new \InvalidArgumentException('legacy calendar: expected the two fixture blocks used by calendario_lega.xlsx');
        }
        $matchdays = [];
        foreach ([0, 6] as $start) {
            $headers = self::headers($grid, $start);
            foreach ($headers as $index => [$row, $number, $serieA]) {
                if (isset($matchdays[$number])) {
                    throw new \InvalidArgumentException("legacy calendar: duplicate league matchday {$number}");
                }
                $end = $headers[$index + 1][0] ?? count($grid);
                $fixtures = [];
                for ($fixtureRow = $row + 1; $fixtureRow < $end; $fixtureRow++) {
                    $home = self::text($grid[$fixtureRow][$start] ?? null);
                    $away = self::text($grid[$fixtureRow][$start + 3] ?? null);
                    if ($home === null && $away === null) {
                        continue;
                    }
                    if ($home === null || $away === null) {
                        throw new \InvalidArgumentException("legacy calendar: incomplete fixture at league matchday {$number}");
                    }
                    $fixtures[] = ['home' => $home, 'away' => $away];
                }
                if ($fixtures === []) {
                    throw new \InvalidArgumentException("legacy calendar: no fixtures at league matchday {$number}");
                }
                $matchdays[$number] = [
                    'number' => $number,
                    'serie_a_matchday' => $serieA,
                    'fixtures' => $fixtures,
                ];
            }
        }
        if ($matchdays === []) {
            throw new \InvalidArgumentException('legacy calendar: no league matchday headers found');
        }
        ksort($matchdays);
        $ordered = array_values($matchdays);
        $teams = [];
        foreach ($ordered as $day) {
            foreach ($day['fixtures'] as $fixture) {
                $teams[] = $fixture['home'];
                $teams[] = $fixture['away'];
            }
        }
        $teams = array_values(array_unique($teams));
        sort($teams);
        $calendar = [
            'schema_version' => self::SCHEMA_VERSION,
            'league_id' => $leagueId,
            'teams' => $teams,
            'participants_count' => count($teams),
            'matchdays' => $ordered,
        ];
        self::validate($calendar);

        return $calendar;
    }

    public static function preprocessLegacyCalendar(string $path, string $leagueId, string $sheetName = 'Calendario'): array
    {
        return self::parseLegacyTwoBlockGrid(Tabular::excelGrid($path, $sheetName), $leagueId);
    }

    public static function load(string $path, string $leagueId): array
    {
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'json') {
            $calendar = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            self::validate($calendar);

            return $calendar;
        }

        return self::preprocessLegacyCalendar($path, $leagueId);
    }

    /**
     * @param  list<list<mixed>>  $grid
     * @return list<array{0: int, 1: int, 2: int}>
     */
    private static function headers(array $grid, int $start): array
    {
        $headers = [];
        foreach ($grid as $row => $values) {
            $league = self::matchDay($values[$start] ?? null, '/(\d+)ª\s+Giornata\s+lega/i');
            if ($league === null) {
                continue;
            }
            $serieA = self::matchDay($values[$start + 2] ?? null, '/(\d+)ª\s+Giornata\s+serie\s+a/i');
            if ($serieA === null) {
                throw new \InvalidArgumentException("legacy calendar: Serie A matchday missing beside league matchday {$league}");
            }
            $headers[] = [$row, $league, $serieA];
        }

        return $headers;
    }

    private static function matchDay(mixed $value, string $pattern): ?int
    {
        $text = self::text($value);
        if ($text === null || ! preg_match($pattern, $text, $matches)) {
            return null;
        }

        return (int) $matches[1];
    }

    private static function text(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
