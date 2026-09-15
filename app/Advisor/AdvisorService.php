<?php

namespace App\Advisor;

use App\Advisor\SosFanta\FormationUpdates;
use App\Models\AdvisorActivity;
use App\Models\AuctionState;
use App\Models\StoredProfile;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class AdvisorService
{
    public const PROFILE_NAME = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/';

    public const SOURCE_GROUPS = ['current_sources', 'history_sources'];

    public const SOURCE_SUFFIXES = [
        'current_sources' => [
            'player_list' => '.xlsx',
            'serie_a_calendar' => '.xlsx',
            'teams' => '.csv',
            'starters' => '.csv',
            'set_pieces' => '.csv',
            'auction_guide' => '.csv',
            'league_calendar' => '.xlsx',
        ],
        'history_sources' => [
            'stats_2025_26' => '.xlsx',
            'stats_2024_25' => '.xlsx',
            'stats_2023_24' => '.xlsx',
        ],
    ];

    public function __construct(
        private readonly string $datasetsDir,
        private readonly string $uploadsDir,
        private readonly string $updatesDir,
        private readonly string $rawDir,
        private readonly string $projectRoot,
        private readonly string $defaultProfilePath,
        private readonly string $identityOverridesPath,
        private readonly int $workspaceId,
    ) {}

    public static function forWorkspace(Workspace $workspace): self
    {
        $key = $workspace->storageKey();

        return new self(
            rtrim((string) config('advisor.datasets_dir'), '/').'/'.$key,
            rtrim((string) config('advisor.uploads_dir'), '/').'/'.$key,
            rtrim((string) config('advisor.updates_dir'), '/').'/'.$key,
            (string) config('advisor.raw_dir'),
            base_path(),
            (string) config('advisor.default_profile'),
            (string) config('advisor.identity_overrides'),
            $workspace->id,
        );
    }

    public function defaultProfile(): LeagueProfile
    {
        $template = LeagueProfile::loadJson($this->defaultProfilePath);
        $stored = $this->profiles()->where('profile_id', $template->profileId())->first()
            ?? $this->profiles()->latest('updated_at')->first();
        if ($stored) {
            return $this->withCalendarParticipants($this->validateProfile($stored->payload));
        }

        return $this->withCalendarParticipants($template);
    }

    /**
     * @return list<string>
     */
    public function profileIndex(): array
    {
        $names = $this->profiles()->orderBy('profile_id')->pluck('profile_id')->all();
        $defaultId = LeagueProfile::loadJson($this->defaultProfilePath)->profileId();
        if (! in_array($defaultId, $names, true)) {
            array_unshift($names, $defaultId);
        }

        return array_values($names);
    }

    public function loadSavedProfile(string $name): LeagueProfile
    {
        $this->assertProfileName($name);
        $stored = $this->profiles()->where('profile_id', $name)->first();
        if ($stored) {
            $profile = $this->validateProfile($stored->payload);
            if ($profile->profileId() !== $name) {
                throw new ProfileRequestException('The saved profile ID does not match its file name.');
            }

            return $this->withCalendarParticipants($profile);
        }
        $template = LeagueProfile::loadJson($this->defaultProfilePath);
        if ($template->profileId() === $name) {
            return $this->withCalendarParticipants($template);
        }

        throw new ProfileRequestException('The saved profile does not exist.');
    }

    /**
     * @param  array<string, mixed>  $request
     */
    public function resolveProfile(array $request): LeagueProfile
    {
        $inline = $request['profile'] ?? null;
        $savedId = $request['profile_id'] ?? null;
        if ($inline !== null && $savedId !== null) {
            throw new ProfileRequestException('Specify either profile or profile_id, not both.');
        }
        if (is_array($inline)) {
            return $this->withCalendarParticipants($this->validateProfile($inline));
        }
        if (is_string($inline)) {
            $savedId = $inline;
        }
        if (! is_string($savedId) || ! preg_match(self::PROFILE_NAME, $savedId)) {
            throw new ProfileRequestException('A profile object or valid saved profile_id is required.');
        }

        return $this->loadSavedProfile($savedId);
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public function saveProfile(string $name, array $value, ?User $actor = null): LeagueProfile
    {
        $this->assertProfileName($name);
        $profile = $this->validateProfile($value);
        if ($profile->profileId() !== $name) {
            throw new \InvalidArgumentException('profile_id must match the saved profile name');
        }
        $this->profiles()->updateOrCreate(
            [
                'workspace_id' => $this->workspaceId,
                'profile_id' => $name,
            ],
            [
                'name' => $profile->name(),
                'payload' => $profile->toArray(),
                'updated_by' => $actor?->id,
            ],
        );
        $this->recordActivity($actor, 'saved', $name, 'Profilo aggiornato.');

        return $profile;
    }

    /**
     * @return array<string, mixed>
     */
    public function generate(LeagueProfile $profile, ?User $actor = null): array
    {
        $this->ensureDirectories();
        $builder = new ProjectionBuilder(
            $this->rawDir,
            $this->datasetsDir,
            $this->projectRoot,
            $this->identityOverridesPath,
        );
        $builder->build($profile);
        $path = $this->auctionDatasetPath($profile);
        if (! is_file($this->datasetsDir.'/'.$path)) {
            $path = null;
        }
        $this->recordActivity($actor, 'generated', $profile->profileId(), 'Dataset rigenerato.');

        return [
            'profile_id' => $profile->profileId(),
            'profile_hash' => $profile->configurationHash(),
            'dataset_path' => $path,
            'dataset_manifest' => $this->datasetManifest(),
        ];
    }

    /**
     * @param  callable(string): string|null  $fetcher
     * @return array<string, mixed>
     */
    public function checkFormationUpdates(LeagueProfile $profile, mixed $fetcher = null): array
    {
        $this->ensureDirectories();

        return $this->formationUpdates($fetcher)->check($profile);
    }

    /**
     * @return array<string, mixed>
     */
    public function formationUpdateStatus(LeagueProfile $profile): array
    {
        $this->ensureDirectories();

        return $this->formationUpdates()->status($profile);
    }

    /**
     * @return array<string, mixed>
     */
    public function acceptFormationUpdates(LeagueProfile $profile, string $contentHash): array
    {
        $this->ensureDirectories();

        return $this->formationUpdates()->accept($profile, $contentHash);
    }

    /**
     * @param  callable(string): string|null  $fetcher
     */
    public function formationUpdates(mixed $fetcher = null): FormationUpdates
    {
        return new FormationUpdates(
            $this->updatesDir,
            $this->rawDir,
            $this->projectRoot,
            $this->identityOverridesPath,
            $fetcher,
        );
    }

    /**
     * Build the first auction dataset from files already in data/raw.
     *
     * @return array{status: 'generated'|'exists'|'missing_sources', dataset_path: ?string}
     */
    public function generateFromBundledSources(?User $actor = null): array
    {
        $profile = $this->defaultProfile();
        $relative = $this->auctionDatasetPath($profile);
        if (is_file($this->datasetsDir.'/'.$relative)) {
            return ['status' => 'exists', 'dataset_path' => $relative];
        }
        if (! $this->requiredSourcesArePresent($profile)) {
            return ['status' => 'missing_sources', 'dataset_path' => null];
        }

        $result = $this->generate($profile, $actor);

        return [
            'status' => 'generated',
            'dataset_path' => $result['dataset_path'],
        ];
    }

    public function requiredSourcesArePresent(LeagueProfile $profile): bool
    {
        $resolver = new SourceResolver($this->rawDir, $this->projectRoot);
        foreach ([...$profile->currentSources(), ...$profile->historySources()] as $source) {
            if (($source['required'] ?? true) && $resolver->existingPath($source['path']) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @param  array<string, list<int>>|null  $rosters
     * @return array<string, mixed>
     */
    public function simulate(
        LeagueProfile $profile,
        int $iterations = 1000,
        int $seed = 202627,
        ?User $actor = null,
        string $rosterMode = 'sample',
        ?array $rosters = null,
    ): array {
        if (! in_array($rosterMode, ['sample', 'auction'], true)) {
            throw new \InvalidArgumentException("roster_mode must be 'sample' or 'auction'.");
        }
        $outputDir = $this->datasetsDir.'/'.$profile->profileId().'/'.str_replace('/', '-', $profile->season()['season']);
        $payloadPath = $outputDir.'/auction_data.json';
        if (! is_file($payloadPath)) {
            throw new \RuntimeException('auction_data.json is missing; generate the dataset first.');
        }
        $payload = json_decode((string) file_get_contents($payloadPath), true, 512, JSON_THROW_ON_ERROR);
        if (empty($payload['calendario_lega'])) {
            throw new \InvalidArgumentException('League calendar is required to simulate the season.');
        }
        $resolver = new SourceResolver($this->rawDir, $this->projectRoot);
        ArtifactFreshness::assertDatasetIsCurrent($profile, $payload, $resolver);
        $league = LeagueConfig::fromProfile($profile);
        $simulator = new SeasonSimulator;
        $rosters = $rosterMode === 'auction'
            ? $simulator->normalizeRosters($payload, $rosters ?? [], $league)
            : $simulator->normalizeRosters($payload, $simulator->makeSampleRosters($payload, $league), $league);
        $result = $simulator->simulate($payload, $rosters, $iterations, $seed, $league);
        $datasetHash = $payload['meta']['profile']['dataset_input_hash'] ?? '';
        $rosterHash = ArtifactFreshness::rosterInputHash($rosters);
        $result['meta'] = [
            'dataset_input_hash' => $datasetHash !== '' ? $datasetHash : null,
            'simulation_input_hash' => ArtifactFreshness::simulationInputHash((string) $datasetHash, $profile, $rosterMode, $rosterHash),
            'roster_mode' => $rosterMode,
            'roster_input_hash' => $rosterHash,
            'seed' => $seed,
            'iterations' => $iterations,
            'simulator_version' => ArtifactFreshness::SIMULATOR_VERSION,
        ];
        if (! is_dir($outputDir) && ! mkdir($outputDir, 0775, true) && ! is_dir($outputDir)) {
            throw new \RuntimeException("Unable to write {$outputDir}");
        }
        $target = $outputDir.'/season_simulation.json';
        $temporary = $target.'.tmp';
        file_put_contents($temporary, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        rename($temporary, $target);
        $this->recordActivity(
            $actor,
            'simulated',
            $profile->profileId(),
            $rosterMode === 'auction'
                ? "Simulazione Monte Carlo sulle rose dell'asta ({$iterations} stagioni)."
                : "Simulazione Monte Carlo ({$iterations} stagioni).",
            ['iterations' => $iterations, 'seed' => $seed, 'roster_mode' => $rosterMode],
        );

        return $result;
    }

    /**
     * @param  array<string, mixed>  $profile
     * @return list<array<string, mixed>>
     */
    public function sourceStatus(array $profile): array
    {
        $loaded = $this->validateProfile($profile);
        $resolver = new SourceResolver($this->rawDir, $this->projectRoot);
        $statuses = [];
        foreach (self::SOURCE_GROUPS as $group) {
            foreach ($loaded->toArray()[$group] as $source) {
                $statuses[] = [
                    'group' => $group,
                    'name' => $source['name'],
                    'path' => $source['path'],
                    'exists' => $resolver->existingPath($source['path']) !== null,
                ];
            }
        }

        return $statuses;
    }

    /**
     * @return array{path: string, filename: string, size: int}
     */
    public function storeUpload(string $profileId, string $group, string $sourceName, string $filename, string $contents, ?User $actor = null): array
    {
        $this->assertProfileName($profileId);
        $suffix = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $expected = self::SOURCE_SUFFIXES[$group][$sourceName] ?? null;
        if ($expected === null || '.'.$suffix !== $expected) {
            throw new \InvalidArgumentException($expected ? "This source requires a {$expected} file." : 'Upload paths must identify a profile, source group, and source name.');
        }
        $size = strlen($contents);
        if ($size < 1 || $size > 50_000_000) {
            throw new \InvalidArgumentException('Upload size must be between 1 byte and 50 MB.');
        }
        $this->ensureDirectories();
        $target = $this->uploadsDir.'/'.$profileId.'/'.$group.'/'.$sourceName.$expected;
        $directory = dirname($target);
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new \RuntimeException('The source file could not be stored.');
        }
        $temporary = $target.'.tmp';
        file_put_contents($temporary, $contents);
        if ($group === 'current_sources' && $sourceName === 'league_calendar') {
            try {
                LeagueCalendar::preprocessLegacyCalendar($temporary, $profileId);
            } catch (\Throwable $error) {
                @unlink($temporary);
                throw new InvalidLeagueCalendarException(
                    $error->getMessage().'. Scarica il modello e tieni il foglio chiamato Calendario.',
                );
            }
        }
        rename($temporary, $target);
        $this->recordActivity($actor, 'uploaded', $profileId, "Caricato {$sourceName}.");

        return [
            'path' => $target,
            'filename' => basename($filename),
            'size' => $size,
        ];
    }

    /**
     * @return array{datasets: list<array<string, mixed>>}
     */
    public function datasetManifest(): array
    {
        if (! file_exists($this->datasetsDir)) {
            return ['datasets' => []];
        }
        if (! is_dir($this->datasetsDir)) {
            throw new \RuntimeException('Dataset storage is unavailable.');
        }
        $datasets = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->datasetsDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.json')) {
                $relative = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen(realpath($this->datasetsDir) ?: $this->datasetsDir))), '/');
                $datasets[] = [
                    'path' => $relative,
                    'size_bytes' => $file->getSize(),
                    'modified_at' => gmdate('c', $file->getMTime()),
                ];
            }
        }
        usort($datasets, fn ($a, $b) => $a['path'] <=> $b['path']);

        return ['datasets' => $datasets];
    }

    public function datasetPath(string $relativePath): string
    {
        if ($relativePath === '' || str_contains($relativePath, '\\') || ! str_ends_with($relativePath, '.json')) {
            throw new \InvalidArgumentException('Dataset paths must be relative JSON paths.');
        }
        $root = realpath($this->datasetsDir) ?: $this->datasetsDir;
        $candidate = $this->datasetsDir.'/'.$relativePath;
        $resolved = realpath($candidate) ?: $candidate;
        $rootPrefix = rtrim(str_replace('\\', '/', $root), '/').'/';
        $resolvedNormalized = str_replace('\\', '/', $resolved);
        if (! str_starts_with($resolvedNormalized, rtrim(str_replace('\\', '/', $root), '/'))) {
            throw new \InvalidArgumentException('Dataset paths must stay within dataset storage.');
        }

        return $resolved;
    }

    public function auctionDatasetPath(LeagueProfile $profile): string
    {
        return $profile->profileId().'/'.str_replace('/', '-', $profile->season()['season']).'/auction_data.json';
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public function validateProfile(array $value): LeagueProfile
    {
        try {
            $profile = LeagueProfile::fromArray($value);
        } catch (\InvalidArgumentException|\TypeError|\Error $error) {
            throw new ProfileRequestException($error->getMessage(), 0, $error);
        }
        if (! preg_match(self::PROFILE_NAME, $profile->profileId())) {
            throw new ProfileRequestException('profile_id must use letters, numbers, underscores, or hyphens.');
        }

        return $profile;
    }

    public function withCalendarParticipants(LeagueProfile $profile): LeagueProfile
    {
        $source = null;
        foreach ($profile->currentSources() as $item) {
            if ($item['name'] === 'league_calendar') {
                $source = $item;
                break;
            }
        }
        if ($source === null) {
            return $profile;
        }
        $resolver = new SourceResolver($this->rawDir, $this->projectRoot);
        $calendarPath = $resolver->existingPath($source['path']);
        if ($calendarPath === null) {
            return $profile;
        }
        try {
            $calendar = LeagueCalendar::load($calendarPath, $profile->profileId());
        } catch (\Throwable $error) {
            if (($source['required'] ?? false) === false) {
                return $profile;
            }

            throw $error;
        }
        $teams = $calendar['teams'];
        $userTeam = in_array($profile->participants()['user_team'], $teams, true)
            ? $profile->participants()['user_team']
            : $teams[0];

        return $profile->withParticipants($teams, $userTeam);
    }

    /**
     * @return array{state: ?array<string, mixed>, revision: int, updated_at: ?string, user: ?string}
     */
    public function auctionState(string $profileId): array
    {
        $this->assertProfileName($profileId);
        $stored = $this->auctions()->with('editor:id,name')->where('profile_id', $profileId)->first();
        if (! $stored) {
            return ['state' => null, 'revision' => 0, 'updated_at' => null, 'user' => null];
        }

        return $this->auctionSnapshot($stored);
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array{state: array<string, mixed>, revision: int, updated_at: ?string, user: ?string}
     */
    public function saveAuctionState(string $profileId, array $state, ?User $actor = null, ?int $expectedRevision = null): array
    {
        $this->assertProfileName($profileId);
        $payload = $this->validateAuctionState($state);

        return DB::transaction(function () use ($profileId, $payload, $actor, $expectedRevision) {
            $stored = $this->auctions()->where('profile_id', $profileId)->lockForUpdate()->first();
            if ($stored !== null && $expectedRevision !== null && (int) $stored->revision !== $expectedRevision) {
                throw new AuctionConflictException(
                    $this->auctionSnapshot($stored->loadMissing('editor:id,name')),
                    'Lo stato dell\'asta è cambiato su un altro schermo. Ricarico il tabellone.',
                );
            }
            if ($stored === null) {
                $stored = $this->auctions()->create([
                    'workspace_id' => $this->workspaceId,
                    'profile_id' => $profileId,
                    'payload' => $payload,
                    'revision' => 1,
                    'updated_by' => $actor?->id,
                ]);
            } else {
                $stored->forceFill([
                    'payload' => $payload,
                    'revision' => (int) $stored->revision + 1,
                    'updated_by' => $actor?->id,
                ])->save();
            }
            $stored->load('editor:id,name');

            return $this->auctionSnapshot($stored, $actor);
        });
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array{state: array<string, mixed>, revision: int, updated_at: ?string, user: ?string}
     */
    public function applyAuctionEvent(string $profileId, array $event, ?User $actor = null): array
    {
        $this->assertProfileName($profileId);

        return DB::transaction(function () use ($profileId, $event, $actor) {
            $stored = $this->auctions()->where('profile_id', $profileId)->lockForUpdate()->first();
            if ($stored === null) {
                throw new \InvalidArgumentException('Inizializza l\'asta prima di assegnare un giocatore.');
            }
            $payload = $this->validateAuctionState(is_array($stored->payload) ? $stored->payload : []);
            $type = $event['type'] ?? '';
            $stored->loadMissing('editor:id,name');
            $snapshot = $this->auctionSnapshot($stored, $actor);
            $payload = match ($type) {
                'assign' => $this->assignAuction($payload, $event, $snapshot),
                'undo' => $this->undoAuction($payload),
                'redo' => $this->redoAuction($payload),
                default => throw new \InvalidArgumentException('Tipo di evento asta non valido.'),
            };
            $stored->forceFill([
                'payload' => $payload,
                'revision' => (int) $stored->revision + 1,
                'updated_by' => $actor?->id,
            ])->save();
            $stored->load('editor:id,name');
            if ($type === 'assign') {
                $name = is_string($event['player_name'] ?? null) ? trim($event['player_name']) : '';
                if ($name === '') {
                    $name = 'Giocatore '.(string) ($event['playerId'] ?? $event['player_id'] ?? '');
                }
                $this->recordActivity($actor, 'auction', $profileId, mb_substr($name, 0, 80).' assegnato.');
            }

            return $this->auctionSnapshot($stored, $actor);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $event
     * @param  array{state: array<string, mixed>, revision: int, updated_at: ?string, user: ?string}  $snapshot
     * @return array<string, mixed>
     */
    private function assignAuction(array $payload, array $event, array $snapshot): array
    {
        $playerId = $event['playerId'] ?? $event['player_id'] ?? null;
        $owner = filter_var($event['owner'] ?? null, FILTER_VALIDATE_INT);
        $price = filter_var($event['price'] ?? null, FILTER_VALIDATE_INT);
        if (! is_scalar($playerId) || trim((string) $playerId) === '') {
            throw new \InvalidArgumentException('Giocatore non valido.');
        }
        $playerId = is_numeric($playerId) ? (int) $playerId : (string) $playerId;
        if ($owner === false || $owner < 0 || $owner >= count($payload['teams'])) {
            throw new \InvalidArgumentException('Squadra non valida.');
        }
        if ($price === false || $price < 1) {
            throw new \InvalidArgumentException('Prezzo non valido.');
        }
        foreach ($payload['history'] as $item) {
            if ((string) ($item['playerId'] ?? '') === (string) $playerId) {
                throw new AuctionConflictException($snapshot, 'Questo giocatore è già stato assegnato su un altro schermo.');
            }
        }
        $payload['history'][] = [
            'playerId' => $playerId,
            'owner' => $owner,
            'price' => $price,
            'identity' => $this->auctionIdentity($event['identity'] ?? null),
        ];
        $payload['undone'] = [];

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function undoAuction(array $payload): array
    {
        $last = array_pop($payload['history']);
        if ($last === null) {
            throw new \InvalidArgumentException('Non c\'è nulla da annullare.');
        }
        $payload['undone'][] = $last;

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function redoAuction(array $payload): array
    {
        $last = array_pop($payload['undone']);
        if ($last === null) {
            throw new \InvalidArgumentException('Non c\'è nulla da ripristinare.');
        }
        $payload['history'][] = $last;

        return $payload;
    }

    /**
     * @return array{state: array<string, mixed>, revision: int, updated_at: ?string, user: ?string}
     */
    private function auctionSnapshot(AuctionState $stored, ?User $actor = null): array
    {
        return [
            'state' => is_array($stored->payload) ? $stored->payload : null,
            'revision' => (int) $stored->revision,
            'updated_at' => $stored->updated_at?->toIso8601String(),
            'user' => $stored->editor?->name ?? $actor?->name,
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function validateAuctionState(array $state): array
    {
        $version = filter_var($state['version'] ?? null, FILTER_VALIDATE_INT);
        $teams = $state['teams'] ?? null;
        $history = $state['history'] ?? null;
        $undone = $state['undone'] ?? [];
        if ($version === false || $version < 1 || $version > 10) {
            throw new \InvalidArgumentException('Auction state version is invalid.');
        }
        if (! is_array($teams) || $teams === [] || count($teams) > 20) {
            throw new \InvalidArgumentException('Auction state teams are invalid.');
        }
        if (! is_array($history) || count($history) > 5000 || ! is_array($undone) || count($undone) > 5000) {
            throw new \InvalidArgumentException('Auction state history is invalid.');
        }

        return [
            'version' => $version,
            'teams' => array_values($teams),
            'history' => array_map($this->auctionHistoryItem(...), array_values($history)),
            'undone' => array_map($this->auctionHistoryItem(...), array_values($undone)),
        ];
    }

    private function auctionHistoryItem(mixed $item): mixed
    {
        if (! is_array($item)) {
            return $item;
        }
        $item['identity'] = $this->auctionIdentity($item['identity'] ?? null);

        return $item;
    }

    /**
     * @return array{name: string, team: string, role: string}|null
     */
    private function auctionIdentity(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        $name = is_string($value['name'] ?? null) ? mb_substr(trim($value['name']), 0, 120) : '';
        $team = is_string($value['team'] ?? null) ? mb_substr(trim($value['team']), 0, 120) : '';
        $role = is_string($value['role'] ?? null) ? mb_substr(trim($value['role']), 0, 8) : '';
        if ($name === '' && $team === '' && $role === '') {
            return null;
        }

        return ['name' => $name, 'team' => $team, 'role' => $role];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recentActivity(int $limit = 5): array
    {
        return AdvisorActivity::query()
            ->where('workspace_id', $this->workspaceId)
            ->with('user:id,name')
            ->latest()
            ->limit($limit)
            ->get()
            ->map(fn (AdvisorActivity $activity) => [
                'action' => $activity->action,
                'message' => $activity->message,
                'profile_id' => $activity->profile_id,
                'user' => $activity->user?->name,
                'created_at' => $activity->created_at?->toIso8601String(),
            ])
            ->all();
    }

    public function recordActivity(?User $actor, string $action, ?string $profileId, string $message, array $meta = []): void
    {
        AdvisorActivity::query()->create([
            'workspace_id' => $this->workspaceId,
            'user_id' => $actor?->id,
            'action' => $action,
            'profile_id' => $profileId,
            'message' => $message,
            'meta' => $meta === [] ? null : $meta,
        ]);
    }

    /**
     * @return Builder<StoredProfile>
     */
    private function profiles()
    {
        return StoredProfile::query()->where('workspace_id', $this->workspaceId);
    }

    /**
     * @return Builder<AuctionState>
     */
    private function auctions()
    {
        return AuctionState::query()->where('workspace_id', $this->workspaceId);
    }

    private function ensureDirectories(): void
    {
        foreach ([$this->datasetsDir, $this->uploadsDir, $this->updatesDir] as $directory) {
            if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
                throw new \RuntimeException("Unable to write {$directory}");
            }
        }
    }

    private function assertProfileName(string $name): void
    {
        if (! preg_match(self::PROFILE_NAME, $name)) {
            throw new \InvalidArgumentException('Profile names must use letters, numbers, underscores, or hyphens.');
        }
    }
}
