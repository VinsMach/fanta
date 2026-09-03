<?php

namespace App\Advisor\SosFanta;

use App\Advisor\LeagueProfile;
use App\Advisor\PlayerIdentity;
use App\Advisor\SourceResolver;
use App\Advisor\Support\Tabular;
use Illuminate\Support\Facades\Http;

final class FormationUpdates
{
    public const MAX_PAGE_BYTES = 5_000_000;

    public const SOURCE = 'SOS Fanta Formazioni';

    public const SCHEMA = '1.0';

    public const SNAPSHOT_NAME = 'sosfanta-formations-v1';

    private const TEAM = '/^[A-ZÀ-Ý][A-ZÀ-Ý \'._-]+$/u';

    private const ALLOWED_STATUSES = ['TITOLARE', 'BALLOTTAGGIO', 'RISERVA'];

    private const STARTER_COLUMNS = ['squadra', 'nome', 'id_fantacalcio', 'status', 'note'];

    /**
     * @param  callable(string): string|null  $fetcher
     */
    public function __construct(
        private readonly string $updatesDir,
        private readonly string $rawDir,
        private readonly string $projectRoot,
        private readonly string $identityOverridesPath,
        private readonly mixed $fetcher = null,
    ) {}

    public static function formationsUrl(string $season): string
    {
        [$start, $end] = self::seasonYears($season);

        return 'https://www.sosfanta.com/asta-fantacalcio/'
            ."seriea-tutte-formazioni-tipo-fantacalcio-{$start}-{$end}-asta-consigli-chi-prendere/";
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function extractFormations(string $html, string $season): array
    {
        if (strlen($html) > self::MAX_PAGE_BYTES) {
            throw new SosFantaException('SOS Fanta ha restituito una pagina non valida o troppo grande.');
        }
        [$start, $end] = self::seasonYears($season);
        $dom = self::parseHtml($html);
        $xpath = new \DOMXPath($dom);
        $title = $xpath->query('//h1')->item(0);
        $article = $xpath->query('//*[@id="article-content"]')->item(0);
        $titleText = self::text($title);
        $seasonForms = [
            $start.'/'.substr((string) $end, -2),
            $start.'/'.$end,
            substr((string) $start, -2).'/'.substr((string) $end, -2),
            $start.'-'.$end,
            substr((string) $start, -2).'-'.substr((string) $end, -2),
        ];
        if (
            ! $article instanceof \DOMElement
            || ! str_contains(mb_strtolower($titleText), 'formazioni-tipo')
            || ! self::containsAny($titleText, $seasonForms)
        ) {
            throw new SosFantaException('La pagina SOS Fanta non contiene l\'articolo delle formazioni richiesto.');
        }

        $teams = [];
        $currentIndex = null;
        $stage = 'team';
        foreach ($article->getElementsByTagName('p') as $paragraph) {
            $text = self::text($paragraph);
            if ($text === '') {
                continue;
            }
            $strongNodes = self::tagged($xpath, $paragraph, 'strong|b');
            $strongText = count($strongNodes) === 1 ? self::text($strongNodes[0]) : '';
            $isTeam = $strongText !== '' && $text === $strongText && preg_match(self::TEAM, $strongText) === 1;
            if ($isTeam) {
                if ($currentIndex !== null && $stage !== 'team') {
                    throw new SosFantaException("La sezione formazioni di {$teams[$currentIndex]['team']} è incompleta o in disordine.");
                }
                $teams[] = ['team' => mb_convert_case(mb_strtolower($strongText), MB_CASE_TITLE, 'UTF-8')];
                $currentIndex = array_key_last($teams);
                $stage = 'formation';

                continue;
            }
            if ($currentIndex === null) {
                continue;
            }
            if ($stage === 'formation') {
                $emphasis = self::tagged($xpath, $paragraph, 'em|i');
                $label = count($emphasis) === 1 ? trim(self::text($emphasis[0]), ' :') : '';
                $value = mb_strtolower($label) === 'formazione-tipo' ? self::articleValue($text, 'Formazione-tipo') : null;
                if ($value === null) {
                    throw new SosFantaException("La sezione formazioni di {$teams[$currentIndex]['team']} contiene un paragrafo inatteso.");
                }
                $teams[$currentIndex]['formation_text'] = $value;
                $teams[$currentIndex]['slots'] = self::formationSlots($value, $teams[$currentIndex]['team']);
                $teams[$currentIndex]['diagnostics'] = self::formationDiagnostics($teams[$currentIndex]['slots']);
                $stage = 'ballots';

                continue;
            }
            if ($stage === 'ballots') {
                $value = self::articleValue($text, 'I ballottaggi');
                if ($value === null) {
                    throw new SosFantaException("La sezione formazioni di {$teams[$currentIndex]['team']} contiene un paragrafo inatteso.");
                }
                $teams[$currentIndex]['ballot_text'] = $value;
                $stage = 'team';
                $currentIndex = null;

                continue;
            }
            throw new SosFantaException('La sezione formazioni contiene un paragrafo inatteso.');
        }
        if ($stage !== 'team') {
            $last = $teams[array_key_last($teams)];
            throw new SosFantaException("La sezione formazioni di {$last['team']} è incompleta.");
        }
        $names = array_column($teams, 'team');
        if (count($teams) !== 20 || count(array_unique($names)) !== 20) {
            throw new SosFantaException('L\'articolo delle formazioni SOS Fanta deve contenere 20 squadre distinte.');
        }

        return array_values($teams);
    }

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>  $new
     * @return list<array<string, mixed>>
     */
    public static function semanticDiff(?array $old, array $new): array
    {
        if ($old === null) {
            return [];
        }
        $beforeByTeam = [];
        foreach ($old['teams'] ?? [] as $team) {
            $beforeByTeam[$team['team']] = $team;
        }
        $afterByTeam = [];
        foreach ($new['teams'] ?? [] as $team) {
            $afterByTeam[$team['team']] = $team;
        }
        $changes = [];
        foreach (array_keys($beforeByTeam + $afterByTeam) as $teamName) {
            $before = $beforeByTeam[$teamName] ?? null;
            $after = $afterByTeam[$teamName] ?? null;
            if ($before === $after) {
                continue;
            }
            $oldText = $before ? [$before['ballot_text']] : [];
            $newText = $after ? [$after['ballot_text']] : [];
            if ($before && $after && $before['ballot_text'] === $after['ballot_text']) {
                $oldText = [];
                $newText = [];
            }
            $changes[] = [
                'team' => $teamName,
                'change' => $before === null ? 'added' : ($after === null ? 'removed' : 'modified'),
                'old_formation' => $before['formation_text'] ?? null,
                'new_formation' => $after['formation_text'] ?? null,
                'old_slots' => $before['slots'] ?? [],
                'new_slots' => $after['slots'] ?? [],
                'old_text' => $oldText,
                'new_text' => $newText,
            ];
        }

        return $changes;
    }

    public function snapshotDirectory(string $profileId, string $season): string
    {
        self::formationsUrl($season);

        return $this->updatesDir.'/'.$profileId.'/'.str_replace('/', '-', $season).'/'.self::SNAPSHOT_NAME;
    }

    /**
     * @return array<string, mixed>
     */
    public function check(LeagueProfile $profile): array
    {
        $season = $profile->season()['season'];
        [$startersPath, $listonePath] = $this->sourcePaths($profile);
        $directory = $this->snapshotDirectory($profile->profileId(), $season);

        return $this->withLock($directory, function () use ($directory, $season, $startersPath, $listonePath) {
            $accepted = $this->readSnapshot($directory.'/accepted.json', $season);
            $latest = $this->fetchSnapshot($season);
            $audit = $this->auditStarters($latest, $startersPath, $listonePath);
            $this->writeJson($directory.'/latest.json', $latest);

            return $this->response($season, $accepted, $latest, $audit);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function status(LeagueProfile $profile): array
    {
        $season = $profile->season()['season'];
        $directory = $this->snapshotDirectory($profile->profileId(), $season);

        return $this->withLock($directory, function () use ($directory, $season, $profile) {
            $accepted = $this->readSnapshot($directory.'/accepted.json', $season);
            $latest = $this->readSnapshot($directory.'/latest.json', $season);
            if ($latest === null) {
                return [
                    'source' => 'sosfanta-formations',
                    'season' => $season,
                    'state' => 'never_checked',
                    'changes' => [],
                    'change_count' => 0,
                    'audit' => null,
                    'audit_hash' => null,
                    'bundle_available' => false,
                ];
            }
            [$startersPath, $listonePath] = $this->sourcePaths($profile);
            $audit = $this->auditStarters($latest, $startersPath, $listonePath);

            return $this->response($season, $accepted, $latest, $audit);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function accept(LeagueProfile $profile, string $expectedHash): array
    {
        $season = $profile->season()['season'];
        $directory = $this->snapshotDirectory($profile->profileId(), $season);

        return $this->withLock($directory, function () use ($directory, $season, $expectedHash) {
            $latest = $this->reviewedLatest($directory, $season, $expectedHash);
            $this->writeJson($directory.'/accepted.json', $latest);

            return [
                'source' => 'sosfanta-formations',
                'season' => $season,
                'state' => 'unchanged',
                'accepted_at' => $latest['fetched_at'],
                'content_hash' => $latest['content_hash'],
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public function auditStarters(array $snapshot, string $startersPath, string $playerListPath): array
    {
        $snapshot = $this->validateSnapshot($snapshot, (string) ($snapshot['season'] ?? ''));
        [$starters, $listone, $canonicalStarters, $canonicalListone] = $this->loadAuditSources($startersPath, $playerListPath);
        $articleRows = [];
        foreach ($snapshot['teams'] as $team) {
            foreach ($team['slots'] as $slot) {
                $expected = count($slot['candidates']) === 1 ? 'TITOLARE' : 'BALLOTTAGGIO';
                foreach ($slot['candidates'] as $name) {
                    $articleRows[] = [
                        'squadra' => $team['team'],
                        'nome' => $name,
                        'expected_status' => $expected,
                        'formation_text' => $team['formation_text'],
                        'ballot_text' => $team['ballot_text'],
                    ];
                }
            }
        }
        try {
            $identity = new PlayerIdentity($this->identityOverridesPath);
            $overrides = $identity->overrides();
            $articleMatches = $identity->match($articleRows, $listone, 'sosfanta-formations', $overrides);
            $csvMatches = $identity->match($starters, $listone, 'titolari', $overrides);
        } catch (\InvalidArgumentException $error) {
            throw new SosFantaException('Impossibile verificare le identità dei giocatori.', 0, $error);
        }

        $findings = [];
        $resolved = [];
        foreach ($snapshot['teams'] as $team) {
            foreach ($team['diagnostics'] as $diagnostic) {
                $findings[] = [
                    'issue' => 'source_structure',
                    'source' => 'article',
                    'team' => $team['team'],
                    'name' => null,
                    'id_fantacalcio' => null,
                    'match_method' => 'not_applicable',
                    'match_score' => 0.0,
                    'diagnostic' => $diagnostic,
                    'expected_status' => null,
                    'current_status' => null,
                    'formation_text' => $team['formation_text'],
                    'ballot_text' => $team['ballot_text'],
                ];
            }
        }
        $currentById = [];
        foreach ($csvMatches as $index => $match) {
            $identityRow = $this->identityResult($match);
            $row = $starters[$index];
            $details = ['source' => 'current_csv', 'team' => $row['squadra'], 'name' => $row['nome'], ...$identityRow];
            if ($identityRow['id_fantacalcio'] === null) {
                $findings[] = [
                    'issue' => 'unresolved_identity',
                    ...$details,
                    'expected_status' => null,
                    'current_status' => $row['status'],
                    'current_name' => $row['nome'],
                    'formation_text' => null,
                    'ballot_text' => null,
                ];

                continue;
            }
            $playerId = (int) $identityRow['id_fantacalcio'];
            $currentById[$playerId][] = $index;
            $resolved[] = $details;
            if (! in_array($row['status'], self::ALLOWED_STATUSES, true)) {
                $findings[] = [
                    'issue' => 'invalid_status',
                    ...$details,
                    'expected_status' => null,
                    'current_status' => $row['status'],
                    'current_name' => $row['nome'],
                    'formation_text' => null,
                    'ballot_text' => null,
                ];
            }
        }

        $corroborated = 0;
        foreach ($articleMatches as $index => $match) {
            $article = $articleRows[$index];
            $identityRow = $this->identityResult($match);
            $details = [
                'source' => 'article',
                'team' => $article['squadra'],
                'name' => $article['nome'],
                ...$identityRow,
                'expected_status' => $article['expected_status'],
                'formation_text' => $article['formation_text'],
                'ballot_text' => $article['ballot_text'],
            ];
            if ($identityRow['id_fantacalcio'] === null) {
                $findings[] = ['issue' => 'unresolved_identity', ...$details, 'current_status' => null];

                continue;
            }
            $playerId = (int) $identityRow['id_fantacalcio'];
            $resolved[] = $details;
            $rowIndexes = $currentById[$playerId] ?? [];
            if ($rowIndexes === []) {
                $findings[] = ['issue' => 'missing_row', ...$details, 'current_status' => null];

                continue;
            }
            if (count($rowIndexes) > 1) {
                $currentNames = array_map(fn ($rowIndex) => $starters[$rowIndex]['nome'], $rowIndexes);
                $findings[] = [
                    'issue' => 'duplicate_row',
                    ...$details,
                    'current_status' => null,
                    'current_name' => implode(', ', $currentNames),
                    'row_count' => count($rowIndexes),
                ];

                continue;
            }
            $currentRow = $starters[$rowIndexes[0]];
            $currentStatus = $currentRow['status'];
            if (! in_array($currentStatus, self::ALLOWED_STATUSES, true)) {
                continue;
            }
            if ($currentStatus !== $article['expected_status']) {
                $findings[] = [
                    'issue' => 'status_mismatch',
                    ...$details,
                    'current_status' => $currentStatus,
                    'current_name' => $currentRow['nome'],
                ];
            } else {
                $corroborated++;
            }
        }

        $counts = [];
        foreach (['source_structure', 'unresolved_identity', 'missing_row', 'duplicate_row', 'invalid_status', 'status_mismatch'] as $issue) {
            $counts[$issue] = count(array_filter($findings, fn ($finding) => $finding['issue'] === $issue));
        }

        return [
            'audit_hash' => self::canonicalHash([
                'content_hash' => $snapshot['content_hash'],
                'starters' => $canonicalStarters,
                'listone' => $canonicalListone,
            ]),
            'summary' => [
                'candidates' => count($articleRows),
                'corroborated' => $corroborated,
                ...$counts,
                'issue_count' => count($findings),
            ],
            'sources' => [
                'starters' => [
                    'path' => realpath($startersPath) ?: $startersPath,
                    'sha256' => hash_file('sha256', $startersPath) ?: '',
                ],
                'player_list' => [
                    'path' => realpath($playerListPath) ?: $playerListPath,
                    'sha256' => hash_file('sha256', $playerListPath) ?: '',
                ],
            ],
            'findings' => $findings,
            'resolved_identities' => $resolved,
            'current_rows' => $canonicalStarters,
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function seasonYears(string $season): array
    {
        if (! preg_match('/^(\d{4})\/(\d{2}|\d{4})$/', trim($season), $match)) {
            throw new SosFantaException('La stagione deve usare il formato YYYY/YY o YYYY/YYYY.');
        }
        $start = (int) $match[1];
        $rawEnd = $match[2];
        $end = strlen($rawEnd) === 2 ? (int) (substr((string) $start, 0, 2).$rawEnd) : (int) $rawEnd;
        if ($end !== $start + 1) {
            throw new SosFantaException('La stagione deve contenere due anni consecutivi.');
        }

        return [$start, $end];
    }

    private static function parseHtml(string $html): \DOMDocument
    {
        $dom = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $dom;
    }

    private static function text(?\DOMNode $node): string
    {
        if ($node === null) {
            return '';
        }

        return trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
    }

    /**
     * @return list<\DOMElement>
     */
    private static function tagged(\DOMXPath $xpath, \DOMElement $paragraph, string $expression): array
    {
        $nodes = [];
        foreach ($xpath->query('.//'.$expression, $paragraph) ?: [] as $node) {
            if ($node instanceof \DOMElement) {
                $nodes[] = $node;
            }
        }

        return $nodes;
    }

    private static function articleValue(string $text, string $label): ?string
    {
        if (! preg_match('/^'.preg_quote($label, '/').'\s*:\s*(.+)$/iu', $text, $match)) {
            return null;
        }

        return trim(rtrim(trim($match[1]), '.'));
    }

    /**
     * @return list<array{group: int, candidates: list<string>}>
     */
    private static function formationSlots(string $value, string $team): array
    {
        $groups = array_map('trim', explode(';', $value));
        if ($groups === [] || in_array('', $groups, true)) {
            throw new SosFantaException("La formazione di {$team} non è valida.");
        }
        $slots = [];
        foreach ($groups as $groupIndex => $group) {
            foreach (explode(',', $group) as $rawSlot) {
                $candidates = array_values(array_filter(array_map(
                    fn ($name) => trim(preg_replace('/\s+/u', ' ', $name) ?? ''),
                    explode('/', $rawSlot),
                ), fn ($name) => $name !== ''));
                if ($candidates === [] || count($candidates) !== count(array_unique($candidates))) {
                    throw new SosFantaException("La formazione di {$team} contiene uno slot non valido.");
                }
                $slots[] = ['group' => $groupIndex, 'candidates' => $candidates];
            }
        }
        if (! in_array(count($slots), [10, 11], true)) {
            throw new SosFantaException("La formazione di {$team} deve contenere 10 o 11 slot riconoscibili.");
        }

        return $slots;
    }

    /**
     * @param  list<array{group: int, candidates: list<string>}>  $slots
     * @return list<string>
     */
    private static function formationDiagnostics(array $slots): array
    {
        return count($slots) === 11
            ? []
            : ['The published formation contains '.count($slots).' slots instead of 11.'];
    }

    /**
     * @param  list<string>  $needles
     */
    private static function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchSnapshot(string $season): array
    {
        $url = self::formationsUrl($season);
        $teams = self::extractFormations($this->fetchPage($url), $season);

        return [
            'schema_version' => self::SCHEMA,
            'source' => self::SOURCE,
            'season' => $season,
            'fetched_at' => now('UTC')->toIso8601String(),
            'urls' => [$url],
            'content_hash' => self::canonicalHash($teams),
            'teams' => $teams,
        ];
    }

    private function fetchPage(string $url): string
    {
        if (is_callable($this->fetcher)) {
            return ($this->fetcher)($url);
        }
        try {
            $response = Http::timeout(20)
                ->withHeaders(['User-Agent' => 'Astario/1.0 (formation update checker)'])
                ->get($url);
        } catch (\Throwable) {
            throw new SosFantaException('SOS Fanta non è raggiungibile.');
        }
        if (! $response->successful()) {
            throw new SosFantaException('SOS Fanta ha risposto HTTP '.$response->status().'.');
        }
        $body = $response->body();
        if (strlen($body) > self::MAX_PAGE_BYTES) {
            throw new SosFantaException('SOS Fanta ha restituito una pagina troppo grande.');
        }

        return $body;
    }

    /**
     * @param  callable(): mixed  $callback
     */
    private function withLock(string $directory, callable $callback): mixed
    {
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new SosFantaException('Impossibile salvare lo snapshot delle formazioni.');
        }
        $handle = fopen($directory.'/lock', 'c+');
        if ($handle === false) {
            throw new SosFantaException('Impossibile salvare lo snapshot delle formazioni.');
        }
        try {
            if (! flock($handle, LOCK_EX)) {
                throw new SosFantaException('Impossibile salvare lo snapshot delle formazioni.');
            }

            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readSnapshot(string $path, string $season): ?array
    {
        if (! is_file($path)) {
            return null;
        }
        try {
            $value = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $error) {
            throw new SosFantaException('Lo snapshot delle formazioni SOS Fanta non è valido.', 0, $error);
        }

        return $this->validateSnapshot($value, $season);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateSnapshot(mixed $value, string $expectedSeason): array
    {
        $expectedKeys = ['schema_version', 'source', 'season', 'fetched_at', 'urls', 'content_hash', 'teams'];
        if (! is_array($value) || array_diff($expectedKeys, array_keys($value)) !== [] || array_diff(array_keys($value), $expectedKeys) !== []) {
            throw new SosFantaException('Lo snapshot delle formazioni SOS Fanta non è valido.');
        }
        try {
            new \DateTimeImmutable((string) ($value['fetched_at'] ?? ''));
        } catch (\Throwable $error) {
            throw new SosFantaException('Lo snapshot delle formazioni SOS Fanta non è valido.', 0, $error);
        }
        $teams = $value['teams'] ?? null;
        if (
            ($value['schema_version'] ?? null) !== self::SCHEMA
            || ($value['source'] ?? null) !== self::SOURCE
            || ($value['season'] ?? null) !== $expectedSeason
            || ($value['urls'] ?? null) !== [self::formationsUrl($expectedSeason)]
            || ! is_array($teams)
            || count($teams) !== 20
            || ! is_string($value['content_hash'] ?? null)
            || preg_match('/^[0-9a-f]{64}$/', $value['content_hash']) !== 1
        ) {
            throw new SosFantaException('Lo snapshot delle formazioni SOS Fanta non è valido o è incompatibile.');
        }
        $names = [];
        foreach ($teams as $team) {
            if (! $this->validTeam($team)) {
                throw new SosFantaException('Lo snapshot delle formazioni SOS Fanta non è valido o è incompatibile.');
            }
            $names[] = $team['team'];
        }
        if (count(array_unique($names)) !== 20) {
            throw new SosFantaException('Lo snapshot delle formazioni SOS Fanta non è valido o è incompatibile.');
        }
        if ($value['content_hash'] !== self::canonicalHash($teams)) {
            throw new SosFantaException('Lo snapshot delle formazioni SOS Fanta non ha superato il controllo di integrità.');
        }

        return $value;
    }

    private function validTeam(mixed $team): bool
    {
        if (! is_array($team) || array_diff(array_keys($team), ['team', 'formation_text', 'slots', 'ballot_text', 'diagnostics']) !== [] || array_diff(['team', 'formation_text', 'slots', 'ballot_text', 'diagnostics'], array_keys($team)) !== []) {
            return false;
        }
        foreach (['team', 'formation_text', 'ballot_text'] as $field) {
            if (! is_string($team[$field]) || $team[$field] === '') {
                return false;
            }
        }
        $slots = $team['slots'];
        if (! is_array($slots) || ! in_array(count($slots), [10, 11], true)) {
            return false;
        }
        $diagnostics = $team['diagnostics'];
        if (! is_array($diagnostics) || array_filter($diagnostics, fn ($item) => ! is_string($item) || $item === '') !== []) {
            return false;
        }
        $groups = [];
        foreach ($slots as $slot) {
            if (! is_array($slot) || array_diff(array_keys($slot), ['group', 'candidates']) !== [] || array_diff(['group', 'candidates'], array_keys($slot)) !== []) {
                return false;
            }
            $candidates = $slot['candidates'] ?? null;
            if (
                ! is_int($slot['group']) || $slot['group'] < 0
                || ! is_array($candidates) || $candidates === []
                || array_filter($candidates, fn ($name) => ! is_string($name) || trim($name) === '') !== []
                || count($candidates) !== count(array_unique($candidates))
            ) {
                return false;
            }
            $groups[] = $slot['group'];
        }
        $sorted = $groups;
        sort($sorted);
        if ($groups !== $sorted || array_values(array_unique($groups)) !== range(0, max($groups))) {
            return false;
        }
        try {
            $parsed = self::formationSlots($team['formation_text'], $team['team']);
        } catch (SosFantaException) {
            return false;
        }

        return $slots === $parsed && $diagnostics === self::formationDiagnostics($slots);
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function writeJson(string $path, array $value): void
    {
        $directory = dirname($path);
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new SosFantaException('Impossibile salvare lo snapshot delle formazioni.');
        }
        $temporary = tempnam($directory, 'snap');
        if ($temporary === false) {
            throw new SosFantaException('Impossibile salvare lo snapshot delle formazioni.');
        }
        file_put_contents($temporary, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        if (! rename($temporary, $path)) {
            @unlink($temporary);
            throw new SosFantaException('Impossibile salvare lo snapshot delle formazioni.');
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function sourcePaths(LeagueProfile $profile): array
    {
        $resolver = new SourceResolver($this->rawDir, $this->projectRoot);
        $sources = $resolver->map($profile->currentSources());
        $paths = [];
        foreach (['starters' => 'titolari.csv', 'player_list' => 'listone_2026_27.xlsx'] as $name => $fallback) {
            try {
                $paths[] = $resolver->required($sources, $name, $fallback);
            } catch (\Throwable $error) {
                throw new SosFantaException("Il profilo non dichiara una fonte {$name} valida.", 0, $error);
            }
        }
        foreach ($paths as $path) {
            if (! is_file($path)) {
                throw new SosFantaException('Le fonti titolari o listone non sono disponibili.');
            }
        }

        return [$paths[0], $paths[1]];
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: list<array<string, string>>, 3: list<array<string, mixed>>}
     */
    private function loadAuditSources(string $startersPath, string $playerListPath): array
    {
        try {
            $starters = Tabular::csvRows($startersPath);
        } catch (\Throwable $error) {
            throw new SosFantaException('Il CSV dei titolari non è disponibile o non è valido.', 0, $error);
        }
        if ($starters === [] || array_diff(self::STARTER_COLUMNS, array_keys($starters[0])) !== []) {
            throw new SosFantaException('Il CSV dei titolari non ha le colonne attese.');
        }
        $normalized = [];
        foreach ($starters as $row) {
            $clean = [];
            foreach (self::STARTER_COLUMNS as $column) {
                $clean[$column] = trim((string) ($row[$column] ?? ''));
            }
            $normalized[] = $clean;
        }
        try {
            $listone = Tabular::excelRows($playerListPath, 'Tutti', 2);
        } catch (\Throwable $error) {
            throw new SosFantaException('Il listone Fantacalcio non è disponibile o non è valido.', 0, $error);
        }
        if ($listone === [] || array_diff(['Id', 'Nome', 'Squadra'], array_keys($listone[0])) !== []) {
            throw new SosFantaException('Il listone Fantacalcio non ha le colonne attese.');
        }
        $players = [];
        $ids = [];
        foreach ($listone as $row) {
            if (! is_numeric($row['Id'] ?? null)) {
                throw new SosFantaException('Il listone Fantacalcio contiene ID non validi.');
            }
            $id = (int) $row['Id'];
            if (isset($ids[$id])) {
                throw new SosFantaException('Il listone Fantacalcio contiene ID non validi.');
            }
            $ids[$id] = true;
            $nome = trim((string) ($row['Nome'] ?? ''));
            $squadra = trim((string) ($row['Squadra'] ?? ''));
            if ($nome === '' || $squadra === '') {
                throw new SosFantaException('Il listone Fantacalcio contiene identità incomplete.');
            }
            $players[] = ['Id' => $id, 'Nome' => $nome, 'Squadra' => $squadra];
        }
        $canonicalStarters = $normalized;
        usort($canonicalStarters, fn ($left, $right) => [$left['squadra'], $left['nome'], $left['id_fantacalcio'], $left['status'], $left['note']]
            <=> [$right['squadra'], $right['nome'], $right['id_fantacalcio'], $right['status'], $right['note']]);
        $canonicalListone = $players;
        usort($canonicalListone, fn ($left, $right) => [$left['Id'], $left['Nome'], $left['Squadra']] <=> [$right['Id'], $right['Nome'], $right['Squadra']]);

        return [$normalized, $players, $canonicalStarters, $canonicalListone];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{id_fantacalcio: ?int, match_method: string, match_score: float, diagnostic: ?string}
     */
    private function identityResult(array $row): array
    {
        return [
            'id_fantacalcio' => $row['id_matched'] === null ? null : (int) $row['id_matched'],
            'match_method' => (string) $row['metodo'],
            'match_score' => (float) $row['score'],
            'diagnostic' => $row['diagnostic'] === null ? null : (string) $row['diagnostic'],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $accepted
     * @param  array<string, mixed>  $latest
     * @param  array<string, mixed>  $audit
     * @return array<string, mixed>
     */
    private function response(string $season, ?array $accepted, array $latest, array $audit): array
    {
        $changes = self::semanticDiff($accepted, $latest);
        $state = $accepted === null
            ? 'baseline_missing'
            : (($accepted['content_hash'] ?? null) === $latest['content_hash'] ? 'unchanged' : 'changed');
        $bundleAvailable = $accepted === null || $changes !== [] || ($audit['summary']['issue_count'] ?? 0) > 0;

        return [
            'source' => 'sosfanta-formations',
            'season' => $season,
            'state' => $state,
            'source_url' => $latest['urls'][0],
            'source_urls' => $latest['urls'],
            'checked_at' => $latest['fetched_at'],
            'accepted_at' => $accepted['fetched_at'] ?? null,
            'content_hash' => $latest['content_hash'],
            'changes' => $changes,
            'change_count' => count($changes),
            'audit' => [
                'audit_hash' => $audit['audit_hash'],
                'summary' => $audit['summary'],
                'sources' => $audit['sources'] ?? [],
                'findings' => $audit['findings'],
            ],
            'audit_hash' => $audit['audit_hash'],
            'bundle_available' => $bundleAvailable,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewedLatest(string $directory, string $season, string $expectedHash): array
    {
        $latest = $this->readSnapshot($directory.'/latest.json', $season);
        if ($latest === null) {
            throw new SosFantaException('Esegui prima un controllo delle formazioni SOS Fanta.');
        }
        if ($expectedHash === '' || $latest['content_hash'] !== $expectedHash) {
            throw new SosFantaException('Lo snapshot delle formazioni è cambiato: rivedi l\'ultimo controllo prima di continuare.');
        }

        return $latest;
    }

    public static function canonicalHash(mixed $value): string
    {
        return hash('sha256', json_encode(self::canonicalize($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::canonicalize(...), $value);
        }
        ksort($value);

        return array_map(self::canonicalize(...), $value);
    }
}
