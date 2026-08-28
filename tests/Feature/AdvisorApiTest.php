<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class AdvisorApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->signIn();
    }

    public function test_default_profile_is_available(): void
    {
        $response = $this->getJson('/api/default-profile');
        $response->assertOk()->assertJsonPath('profile_id', 'example-2026-27');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $response->json('configuration_hash'));
    }

    public function test_unknown_dataset_returns_not_found(): void
    {
        $this->getJson('/api/datasets/missing/2026-27/auction_data.json')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'dataset_not_found');
    }

    public function test_saving_a_profile_records_shared_activity(): void
    {
        $user = $this->signIn();
        $user->forceFill(['name' => 'Vincenzo'])->save();
        $profile = json_decode((string) file_get_contents(resource_path('league/default_profile.json')), true, 512, JSON_THROW_ON_ERROR);

        $this->putJson('/api/profiles/'.$profile['profile_id'], $profile)
            ->assertOk()
            ->assertJsonPath('profile_id', 'example-2026-27');

        $this->getJson('/api/activity')
            ->assertOk()
            ->assertJsonPath('activities.0.user', 'Vincenzo')
            ->assertJsonPath('activities.0.action', 'saved');
    }

    public function test_auction_state_is_shared_in_the_database(): void
    {
        $state = [
            'version' => 2,
            'teams' => [
                ['name' => 'Squadra 1', 'startingCredits' => 750],
                ['name' => 'Squadra 2', 'startingCredits' => 750],
            ],
            'history' => [],
            'undone' => [],
        ];

        $this->getJson('/api/auction-state/example-2026-27')
            ->assertOk()
            ->assertJsonPath('state', null);

        $this->putJson('/api/auction-state/example-2026-27', ['state' => $state])
            ->assertOk()
            ->assertJsonPath('state.version', 2)
            ->assertJsonPath('state.teams.0.name', 'Squadra 1');

        $this->getJson('/api/auction-state/example-2026-27')
            ->assertOk()
            ->assertJsonPath('state.teams.1.name', 'Squadra 2');
    }

    public function test_generate_returns_the_real_error_instead_of_a_generic_500(): void
    {
        $out = $this->tempDatasetDir();
        $profile = $this->defaultProfile();
        foreach ($profile['current_sources'] as &$source) {
            if ($source['name'] === 'player_list') {
                $source['path'] = base_path('README.md');
            }
        }
        unset($source);

        try {
            $response = $this->postJson('/api/generate', ['profile' => $profile]);
            $response->assertStatus(422)->assertJsonPath('error.code', 'invalid_source_data');
            $this->assertNotSame('Generation failed.', $response->json('error.message'));
            $this->assertNotSame('', (string) $response->json('error.message'));
        } finally {
            File::deleteDirectory($out);
        }
    }

    public function test_generate_builds_dataset_for_a_custom_profile_id(): void
    {
        $out = $this->tempDatasetDir();
        $profile = $this->defaultProfile();
        $profile['profile_id'] = 'test-mm-27';
        foreach ($profile['current_sources'] as &$source) {
            if ($source['name'] === 'league_calendar') {
                $source['path'] = base_path('README.md');
                $source['required'] = false;
            }
        }
        unset($source);

        try {
            $this->postJson('/api/generate', ['profile' => $profile])
                ->assertOk()
                ->assertJsonPath('profile_id', 'test-mm-27')
                ->assertJsonPath('dataset_path', 'test-mm-27/2026-27/auction_data.json');

            $this->getJson('/api/datasets/test-mm-27/2026-27/auction_data.json')
                ->assertOk()
                ->assertJsonPath('meta.profile.profile_id', 'test-mm-27');
            $this->getJson('/api/datasets/test-mm-27/2026-27/season_simulation.json')
                ->assertNotFound()
                ->assertJsonPath('error.code', 'dataset_not_found');
        } finally {
            File::deleteDirectory($out);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultProfile(): array
    {
        return json_decode((string) file_get_contents(resource_path('league/default_profile.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    private function tempDatasetDir(): string
    {
        $out = storage_path('framework/testing/datasets-'.uniqid());
        File::ensureDirectoryExists($out);
        config(['advisor.datasets_dir' => $out]);

        return $out;
    }
}
