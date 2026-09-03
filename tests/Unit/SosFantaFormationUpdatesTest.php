<?php

namespace Tests\Unit;

use App\Advisor\LeagueProfile;
use App\Advisor\SosFanta\FormationUpdates;
use App\Advisor\SosFanta\SosFantaException;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class SosFantaFormationUpdatesTest extends TestCase
{
    /**
     * @var list<string>
     */
    private const TEAMS = [
        'ATALANTA', 'BOLOGNA', 'CAGLIARI', 'COMO', 'FIORENTINA', 'GENOA', 'INTER',
        'JUVENTUS', 'LAZIO', 'LECCE', 'MILAN', 'NAPOLI', 'PARMA', 'PISA', 'ROMA',
        'SASSUOLO', 'TORINO', 'UDINESE', 'VERONA', 'VENEZIA',
    ];

    public function test_url_and_realistic_parser(): void
    {
        $this->assertSame(
            'https://www.sosfanta.com/asta-fantacalcio/seriea-tutte-formazioni-tipo-fantacalcio-2026-2027-asta-consigli-chi-prendere/',
            FormationUpdates::formationsUrl('2026/27'),
        );
        $this->assertSame(FormationUpdates::formationsUrl('2026/2027'), FormationUpdates::formationsUrl('2026/27'));
        $teams = FormationUpdates::extractFormations($this->article(), '2026/27');
        $this->assertCount(20, $teams);
        $this->assertSame('Atalanta', $teams[0]['team']);
        $this->assertSame(['Player 0B', 'Player 0C', 'Player 0D'], $teams[0]['slots'][1]['candidates']);
        $this->assertCount(11, $teams[0]['slots']);
        $this->assertSame([], $teams[0]['diagnostics']);
        $this->assertFalse(str_ends_with($teams[0]['formation_text'], '.'));

        $tenPlayer = FormationUpdates::extractFormations(str_replace(', Player 0M', '', $this->article()), '2026/27');
        $this->assertCount(10, $tenPlayer[0]['slots']);
        $this->assertStringContainsString('10 slots', $tenPlayer[0]['diagnostics'][0]);
    }

    public function test_parser_rejects_invalid_inputs(): void
    {
        $this->expectException(SosFantaException::class);
        FormationUpdates::formationsUrl('2026/28');
    }

    public function test_parser_rejects_wrong_season_title(): void
    {
        $this->expectException(SosFantaException::class);
        FormationUpdates::extractFormations(str_replace('2026/27', '2025/26', $this->article()), '2026/27');
    }

    public function test_parser_rejects_unexpected_paragraph(): void
    {
        $this->expectException(SosFantaException::class);
        FormationUpdates::extractFormations(str_replace(
            '<p><b>I ballottaggi:</b> Player 0B insidia Player 0A.</p>',
            '<p>Unexpected.</p><p><b>I ballottaggi:</b> Player 0B insidia Player 0A.</p>',
            $this->article(),
        ), '2026/27');
    }

    public function test_parser_rejects_missing_team(): void
    {
        $this->expectException(SosFantaException::class);
        FormationUpdates::extractFormations(str_replace('<p><strong>VENEZIA</strong></p>', '', $this->article()), '2026/27');
    }

    public function test_parser_rejects_too_few_slots(): void
    {
        $this->expectException(SosFantaException::class);
        FormationUpdates::extractFormations(str_replace(', Player 0L, Player 0M', '', $this->article()), '2026/27');
    }

    public function test_parser_rejects_oversized_page(): void
    {
        $this->expectException(SosFantaException::class);
        FormationUpdates::extractFormations(str_repeat('x', FormationUpdates::MAX_PAGE_BYTES + 1), '2026/27');
    }

    public function test_semantic_diff_is_team_focused(): void
    {
        $old = ['teams' => FormationUpdates::extractFormations($this->article(), '2026/27')];
        $new = ['teams' => FormationUpdates::extractFormations($this->article('Replacement/Player 0A', 'Replacement is preferred.'), '2026/27')];
        $changes = FormationUpdates::semanticDiff($old, $new);
        $this->assertCount(1, $changes);
        $this->assertSame('Atalanta', $changes[0]['team']);
        $this->assertSame(['Player 0B insidia Player 0A'], $changes[0]['old_text']);
        $this->assertSame(['Replacement is preferred'], $changes[0]['new_text']);
        $sameProse = ['teams' => FormationUpdates::extractFormations($this->article('Replacement/Player 0A'), '2026/27')];
        $this->assertSame([], FormationUpdates::semanticDiff($old, $sameProse)[0]['old_text']);
    }

    public function test_audit_statuses_and_unresolved_identity(): void
    {
        $root = $this->tempDir();
        $teams = FormationUpdates::extractFormations($this->article(), '2026/27');
        [$starters, $listone] = $this->writeSources($root, $teams, [1 => 'RISERVA', 2 => 'INVALID']);
        $updates = $this->updates($root);
        $snapshot = [
            'schema_version' => '1.0',
            'source' => 'SOS Fanta Formazioni',
            'season' => '2026/27',
            'fetched_at' => '2026-08-31T12:00:00+00:00',
            'urls' => [FormationUpdates::formationsUrl('2026/27')],
            'content_hash' => FormationUpdates::canonicalHash($teams),
            'teams' => $teams,
        ];
        $audit = $updates->auditStarters($snapshot, $starters, $listone);
        $this->assertSame(1, $audit['summary']['status_mismatch']);
        $this->assertSame(1, $audit['summary']['invalid_status']);
        $this->assertNotSame('', $audit['audit_hash']);
        $this->assertSame(realpath($starters) ?: $starters, $audit['sources']['starters']['path']);
        $this->assertSame(64, strlen($audit['sources']['player_list']['sha256']));
        $this->assertArrayHasKey('formation_text', $audit['findings'][0]);

        $rows = array_map('str_getcsv', file($starters));
        $headers = $rows[0];
        $rows[1][array_search('id_fantacalcio', $headers, true)] = '';
        $rows[1][array_search('nome', $headers, true)] = 'Nobody';
        $handle = fopen($starters, 'w');
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        fclose($handle);
        $unresolved = $updates->auditStarters($snapshot, $starters, $listone);
        $this->assertGreaterThanOrEqual(1, $unresolved['summary']['unresolved_identity']);
    }

    public function test_initial_check_accept_status_and_change(): void
    {
        $root = $this->tempDir();
        $teams = FormationUpdates::extractFormations($this->article(), '2026/27');
        [$starters, $listone] = $this->writeSources($root, $teams);
        $profile = $this->profileWithSources($starters, $listone);
        $html = $this->article();
        $updates = $this->updates($root, fn () => $html);
        $initial = $updates->check($profile);
        $this->assertSame('baseline_missing', $initial['state']);
        $this->assertTrue($initial['bundle_available']);

        $accepted = $updates->accept($profile, $initial['content_hash']);
        $this->assertSame('unchanged', $accepted['state']);
        $status = $updates->status($profile);
        $this->assertSame('unchanged', $status['state']);
        $this->assertFalse($status['bundle_available']);

        $changedHtml = $this->article('Replacement/Player 0A');
        $changed = $this->updates($root, fn () => $changedHtml)->check($profile);
        $this->assertSame('changed', $changed['state']);
        $this->assertTrue($changed['bundle_available']);
        $this->assertNotSame($initial['audit_hash'], $changed['audit_hash']);
    }

    public function test_never_checked_and_namespace(): void
    {
        $root = $this->tempDir();
        $updates = $this->updates($root);
        $status = $updates->status($this->profileWithSources($root.'/missing.csv', $root.'/missing.xlsx'));
        $this->assertSame('never_checked', $status['state']);
        $this->assertNull($status['audit']);
        $this->assertFalse($status['bundle_available']);
        $this->assertSame('sosfanta-formations-v1', basename($updates->snapshotDirectory('example-2026-27', '2026/27')));

        $snapshot = $updates->snapshotDirectory('example-2026-27', '2026/27').'/latest.json';
        file_put_contents($snapshot, '{}');
        $this->expectException(SosFantaException::class);
        $updates->status($this->profileWithSources($root.'/missing.csv', $root.'/missing.xlsx'));
    }

    public function test_stale_accept_hash_is_rejected(): void
    {
        $root = $this->tempDir();
        $teams = FormationUpdates::extractFormations($this->article(), '2026/27');
        [$starters, $listone] = $this->writeSources($root, $teams);
        $profile = $this->profileWithSources($starters, $listone);
        $updates = $this->updates($root, fn () => $this->article());
        $updates->check($profile);
        $this->expectException(SosFantaException::class);
        $updates->accept($profile, 'deadbeef');
    }

    private function article(string $firstSlot = 'Player 0A', string $firstBallot = 'Player 0B insidia Player 0A.'): string
    {
        $sections = ['<p>Introduzione promozionale.</p>', "<div class='ad'>advertisement</div>"];
        foreach (self::TEAMS as $index => $team) {
            $goalkeeper = $index === 0 ? $firstSlot : "Player {$index}A";
            $defense = $index === 0
                ? 'Player 0B/Player 0C/Player 0D, Player 0E, Player 0F'
                : "Player {$index}B, Player {$index}C, Player {$index}D";
            $formation = "{$goalkeeper}; {$defense}; Player {$index}G, Player {$index}H, Player {$index}I, Player {$index}J; "
                ."Player {$index}K, Player {$index}L, Player {$index}M";
            $ballot = $index === 0 ? $firstBallot : "Nessun dubbio per {$team}.";
            $sections[] = "<p><strong>{$team}</strong></p>"
                ."<p><em>Formazione-tipo</em>: {$formation}.</p>"
                ."<div class='ad'>ad {$index}</div><p><b>I ballottaggi:</b> {$ballot}</p>";
        }

        return "<html><h1>Formazioni-tipo Serie A 2026/27</h1><div id='article-content'>".implode('', $sections).'</div></html>';
    }

    /**
     * @param  list<array<string, mixed>>  $teams
     * @param  array<int, string>  $statuses
     * @return array{0: string, 1: string}
     */
    private function writeSources(string $root, array $teams, array $statuses = []): array
    {
        $players = [];
        $rows = [];
        $playerId = 1;
        foreach ($teams as $team) {
            foreach ($team['slots'] as $slot) {
                foreach ($slot['candidates'] as $name) {
                    $players[] = ['Id' => $playerId, 'Nome' => $name, 'Squadra' => $team['team']];
                    $rows[] = [
                        $team['team'],
                        $name,
                        $playerId,
                        $statuses[$playerId] ?? (count($slot['candidates']) === 1 ? 'TITOLARE' : 'BALLOTTAGGIO'),
                        '',
                    ];
                    $playerId++;
                }
            }
        }
        $starters = $root.'/titolari.csv';
        $handle = fopen($starters, 'w');
        fputcsv($handle, ['squadra', 'nome', 'id_fantacalcio', 'status', 'note']);
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        fclose($handle);
        $listone = $root.'/listone.xlsx';
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Tutti');
        $sheet->fromArray(['Id', 'Nome', 'Squadra'], null, 'A2');
        $sheet->fromArray(array_map(fn ($player) => [$player['Id'], $player['Nome'], $player['Squadra']], $players), null, 'A3');
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($listone);

        return [$starters, $listone];
    }

    /**
     * @param  callable(string): string|null  $fetcher
     */
    private function updates(string $root, mixed $fetcher = null): FormationUpdates
    {
        return new FormationUpdates(
            $root.'/updates',
            $root,
            $root,
            resource_path('league/identity_overrides.json'),
            $fetcher,
        );
    }

    private function profileWithSources(string $starters, string $listone): LeagueProfile
    {
        $payload = json_decode((string) file_get_contents(resource_path('league/default_profile.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($payload['current_sources'] as &$source) {
            if ($source['name'] === 'starters') {
                $source['path'] = $starters;
            }
            if ($source['name'] === 'player_list') {
                $source['path'] = $listone;
            }
        }
        unset($source);

        return LeagueProfile::fromArray($payload);
    }

    private function tempDir(): string
    {
        $directory = storage_path('framework/testing/sosfanta-'.uniqid());
        mkdir($directory, 0775, true);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($directory));

        return $directory;
    }
}
