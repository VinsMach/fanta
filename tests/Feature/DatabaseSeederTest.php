<?php

namespace Tests\Feature;

use App\Models\StoredProfile;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\DatabaseSeeder;
use RuntimeException;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    public function test_it_creates_accounts_workspace_and_default_profile(): void
    {
        config([
            'advisor.users' => [
                ['name' => 'Vincenzo', 'email' => 'owner@example.test', 'password' => 'secret-pass'],
                ['name' => 'Socio', 'email' => 'partner@example.test', 'password' => 'secret-pass'],
            ],
        ]);

        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(2, User::query()->count());
        $this->assertSame(1, Workspace::query()->count());
        $this->assertSame(1, StoredProfile::query()->count());

        $owner = User::query()->where('email', 'owner@example.test')->first();
        $this->assertNotNull($owner);
        $this->assertTrue($owner->is_host);
        $this->assertNotNull($owner->email_verified_at);

        $workspace = Workspace::query()->where('slug', 'la-nostra-sala')->first();
        $this->assertNotNull($workspace);
        $this->assertSame('La nostra lega', $workspace->name);
        $this->assertTrue($workspace->hasMember($owner));
        $this->assertSame('owner', $workspace->members()->where('users.id', $owner->id)->first()?->pivot->role);

        $this->assertDatabaseHas('league_profiles', [
            'workspace_id' => $workspace->id,
            'profile_id' => 'example-2026-27',
        ]);

        $this->post('/login', [
            'email' => 'owner@example.test',
            'password' => 'secret-pass',
        ])->assertRedirect('/app');
    }

    public function test_it_fails_when_passwords_are_missing(): void
    {
        config([
            'advisor.users' => [
                ['name' => 'Vincenzo', 'email' => 'owner@example.test', 'password' => ''],
                ['name' => 'Socio', 'email' => 'partner@example.test', 'password' => null],
            ],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_OWNER_PASSWORD');

        $this->seed(DatabaseSeeder::class);
    }
}
