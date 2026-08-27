<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use App\Sale\SalaManager;
use Tests\TestCase;

class WorkspaceIsolationTest extends TestCase
{
    public function test_auction_state_is_isolated_between_sale(): void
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

        $alice = User::factory()->create(['name' => 'Alice']);
        $salaAlice = Workspace::factory()->create(['name' => 'Lega Alice']);
        $this->signIn($alice, $salaAlice);
        $this->putJson('/api/auction-state/example-2026-27', ['state' => $state])
            ->assertOk()
            ->assertJsonPath('state.teams.0.name', 'Squadra 1');
        $this->assertDatabaseHas('auction_states', [
            'workspace_id' => $salaAlice->id,
            'profile_id' => 'example-2026-27',
        ]);

        $bob = User::factory()->create(['name' => 'Bob']);
        $salaBob = Workspace::factory()->create(['name' => 'Lega Bob']);
        $this->signIn($bob, $salaBob);
        $this->getJson('/api/auction-state/example-2026-27')
            ->assertOk()
            ->assertJsonPath('state', null);

        $partner = User::factory()->create(['name' => 'Socio Alice']);
        $this->signIn($partner, $salaAlice);
        $this->getJson('/api/auction-state/example-2026-27')
            ->assertOk()
            ->assertJsonPath('state.teams.0.name', 'Squadra 1');
    }

    public function test_activity_is_isolated_between_sale(): void
    {
        $profile = json_decode((string) file_get_contents(resource_path('league/default_profile.json')), true, 512, JSON_THROW_ON_ERROR);
        $alice = User::factory()->create(['name' => 'Alice']);
        $this->signIn($alice, Workspace::factory()->create());
        $this->putJson('/api/profiles/'.$profile['profile_id'], $profile)->assertOk();

        $bob = User::factory()->create(['name' => 'Bob']);
        $this->signIn($bob, Workspace::factory()->create());
        $this->getJson('/api/activity')
            ->assertOk()
            ->assertJsonPath('activities', []);
        $this->getJson('/api/profiles')
            ->assertOk()
            ->assertJsonPath('profiles.0', 'example-2026-27');
        $this->assertFalse(
            collect($this->getJson('/api/activity')->json('activities'))->contains(fn ($item) => ($item['user'] ?? null) === 'Alice')
        );
    }

    public function test_host_can_create_an_isolated_sala(): void
    {
        $this->signInHost();
        $workspace = Workspace::factory()->create(['name' => 'Lega dei Mercoledì']);
        $marco = app(SalaManager::class)->invite(
            $workspace,
            'Marco',
            'marco@example.test',
            'password-lega',
            'owner',
        );

        $this->assertTrue($workspace->hasMember($marco));
        $this->post('/logout');
        $this->becomeGuest();
        $this->from('/login')->post('/login', [
            'email' => 'marco@example.test',
            'password' => 'password-lega',
        ])->assertRedirect('/app');
        $this->get('/app')->assertOk()->assertSee('Lega dei Mercoledì');
        $this->getJson('/api/auction-state/example-2026-27')
            ->assertOk()
            ->assertJsonPath('state', null);
    }

    public function test_host_is_not_automatically_a_member_of_a_new_sala(): void
    {
        $host = $this->signInHost();
        $workspace = Workspace::factory()->create(['name' => 'Lega esterna']);
        app(SalaManager::class)->invite(
            $workspace,
            'Giulia',
            'giulia@example.test',
            'password-lega',
            'owner',
        );

        $this->assertFalse($workspace->hasMember($host));
        $this->assertSame(1, $workspace->members()->count());
        $this->get('/admin/leghe')->assertOk();
    }
}
