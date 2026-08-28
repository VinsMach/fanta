<?php

namespace Tests\Feature;

use App\Models\StoredProfile;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    public function test_it_creates_accounts_workspace_and_default_profile(): void
    {
        config(['advisor.users' => $this->accounts()]);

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

    public function test_it_skips_dataset_when_required_sources_are_missing(): void
    {
        $raw = storage_path('framework/testing/raw-'.uniqid());
        $out = storage_path('framework/testing/datasets-'.uniqid());
        File::ensureDirectoryExists($raw);
        File::ensureDirectoryExists($out);

        $template = json_decode((string) file_get_contents(resource_path('league/default_profile.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach (['current_sources', 'history_sources'] as $group) {
            foreach ($template[$group] as &$source) {
                $source['path'] = $raw.'/missing-'.$source['name'].'.'.$source['format'];
            }
            unset($source);
        }
        $profilePath = $raw.'/profile.json';
        file_put_contents($profilePath, json_encode($template, JSON_THROW_ON_ERROR));

        config([
            'advisor.users' => $this->accounts(),
            'advisor.seed_dataset' => true,
            'advisor.raw_dir' => $raw,
            'advisor.datasets_dir' => $out,
            'advisor.default_profile' => $profilePath,
        ]);

        try {
            $this->seed(DatabaseSeeder::class);
            $workspace = Workspace::query()->first();
            $this->assertNotNull($workspace);
            $this->assertFileDoesNotExist(
                $out.'/'.$workspace->storageKey().'/example-2026-27/2026-27/auction_data.json',
            );
        } finally {
            File::deleteDirectory($raw);
            File::deleteDirectory($out);
        }
    }

    public function test_it_builds_the_dataset_from_bundled_raw_files(): void
    {
        $out = storage_path('framework/testing/datasets-'.uniqid());
        File::ensureDirectoryExists($out);

        config([
            'advisor.users' => $this->accounts(),
            'advisor.seed_dataset' => true,
            'advisor.datasets_dir' => $out,
        ]);

        try {
            $this->seed(DatabaseSeeder::class);
            $workspace = Workspace::query()->first();
            $this->assertNotNull($workspace);
            $this->assertFileExists(
                $out.'/'.$workspace->storageKey().'/example-2026-27/2026-27/auction_data.json',
            );
        } finally {
            File::deleteDirectory($out);
        }
    }

    /**
     * @return list<array{name: string, email: string, password: string}>
     */
    private function accounts(): array
    {
        return [
            ['name' => 'Vincenzo', 'email' => 'owner@example.test', 'password' => 'secret-pass'],
            ['name' => 'Socio', 'email' => 'partner@example.test', 'password' => 'secret-pass'],
        ];
    }
}
