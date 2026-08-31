<?php

namespace Tests\Feature;

use App\Advisor\SosFanta\FormationUpdates;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class SosFantaFormationApiTest extends TestCase
{
    private string $updatesDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->updatesDir = storage_path('framework/testing/updates-'.uniqid());
        File::ensureDirectoryExists($this->updatesDir);
        config(['advisor.updates_dir' => $this->updatesDir]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->updatesDir));
    }
    public function test_formation_status_is_never_checked_until_the_first_fetch(): void
    {
        $this->signIn();
        $profile = $this->defaultProfile();
        $this->postJson('/api/updates/sosfanta-formations/status', ['profile' => $profile])
            ->assertOk()
            ->assertJsonPath('state', 'never_checked')
            ->assertJsonPath('change_count', 0);
    }

    public function test_formation_check_accept_and_status_round_trip(): void
    {
        $this->signIn();
        $root = $this->tempDir();
        $html = $this->article();
        $teams = FormationUpdates::extractFormations($html, '2026/27');
        [$starters, $listone] = $this->writeSources($root, $teams);
        $profile = $this->defaultProfile();
        foreach ($profile['current_sources'] as &$source) {
            if ($source['name'] === 'starters') {
                $source['path'] = $starters;
            }
            if ($source['name'] === 'player_list') {
                $source['path'] = $listone;
            }
        }
        unset($source);
        Http::fake(['www.sosfanta.com/*' => Http::response($html, 200)]);

        $check = $this->postJson('/api/updates/sosfanta-formations/check', ['profile' => $profile]);
        $check->assertOk()
            ->assertJsonPath('state', 'baseline_missing')
            ->assertJsonPath('source', 'sosfanta-formations');

        $this->postJson('/api/updates/sosfanta-formations/accept', [
            'profile' => $profile,
            'content_hash' => $check->json('content_hash'),
        ])->assertOk()->assertJsonPath('state', 'unchanged');

        $this->postJson('/api/updates/sosfanta-formations/status', ['profile' => $profile])
            ->assertOk()
            ->assertJsonPath('state', 'unchanged')
            ->assertJsonPath('bundle_available', false);
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultProfile(): array
    {
        return json_decode((string) file_get_contents(resource_path('league/default_profile.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    private function article(): string
    {
        $teams = [
            'ATALANTA', 'BOLOGNA', 'CAGLIARI', 'COMO', 'FIORENTINA', 'GENOA', 'INTER',
            'JUVENTUS', 'LAZIO', 'LECCE', 'MILAN', 'NAPOLI', 'PARMA', 'PISA', 'ROMA',
            'SASSUOLO', 'TORINO', 'UDINESE', 'VERONA', 'VENEZIA',
        ];
        $sections = ['<p>Introduzione promozionale.</p>'];
        foreach ($teams as $index => $team) {
            $names = [];
            foreach (str_split('ABCDEFGHIJK') as $letter) {
                $names[] = "Player {$index}{$letter}";
            }
            $formation = $names[0].'; '.implode(', ', array_slice($names, 1, 4)).'; '.implode(', ', array_slice($names, 5, 3)).'; '.implode(', ', array_slice($names, 8));
            $sections[] = "<p><strong>{$team}</strong></p><p><em>Formazione-tipo</em>: {$formation}.</p><p><b>I ballottaggi:</b> Nessun dubbio per {$team}.</p>";
        }

        return "<html><h1>Formazioni-tipo Serie A 2026/27</h1><div id='article-content'>".implode('', $sections).'</div></html>';
    }

    /**
     * @param  list<array<string, mixed>>  $teams
     * @return array{0: string, 1: string}
     */
    private function writeSources(string $root, array $teams): array
    {
        $players = [];
        $rows = [];
        $playerId = 1;
        foreach ($teams as $team) {
            foreach ($team['slots'] as $slot) {
                foreach ($slot['candidates'] as $name) {
                    $players[] = [$playerId, $name, $team['team']];
                    $rows[] = [$team['team'], $name, $playerId, 'TITOLARE', ''];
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
        $sheet->fromArray($players, null, 'A3');
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($listone);

        return [$starters, $listone];
    }

    private function tempDir(): string
    {
        $directory = storage_path('framework/testing/sosfanta-api-'.uniqid());
        mkdir($directory, 0775, true);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($directory));

        return $directory;
    }
}
