<?php

namespace Tests\Feature;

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
        $this->getJson('/api/datasets/missing/auction_data.json')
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
}
