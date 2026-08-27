<?php

namespace Database\Seeders;

use App\Advisor\LeagueProfile;
use App\Models\StoredProfile;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $accounts = array_values(array_filter(
            config('advisor.users'),
            fn ($account) => is_string($account['email'] ?? null)
                && is_string($account['password'] ?? null)
                && strlen($account['password']) >= 8,
        ));

        $users = [];
        foreach ($accounts as $index => $account) {
            $user = User::query()->updateOrCreate(
                ['email' => $account['email']],
                [
                    'name' => $account['name'] ?? $account['email'],
                    'password' => $account['password'],
                    'email_verified_at' => now(),
                ],
            );
            $user->forceFill(['is_host' => $index === 0])->save();
            $users[] = $user;
        }

        if ($users === []) {
            return;
        }

        $workspace = Workspace::query()->firstOrCreate(
            ['slug' => 'la-nostra-sala'],
            ['name' => 'La nostra lega'],
        );
        if ($workspace->name === 'La nostra sala') {
            $workspace->forceFill(['name' => 'La nostra lega'])->save();
        }

        foreach ($users as $index => $user) {
            if (! $workspace->hasMember($user)) {
                $workspace->members()->attach($user->id, [
                    'role' => $index === 0 ? 'owner' : 'member',
                ]);
            }
        }

        $path = config('advisor.default_profile');
        if (is_file($path)) {
            $profile = LeagueProfile::loadJson($path);
            StoredProfile::query()->firstOrCreate(
                [
                    'workspace_id' => $workspace->id,
                    'profile_id' => $profile->profileId(),
                ],
                [
                    'name' => $profile->name(),
                    'payload' => $profile->toArray(),
                ],
            );
        }
    }
}
