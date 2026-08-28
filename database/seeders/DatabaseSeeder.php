<?php

namespace Database\Seeders;

use App\Advisor\AdvisorService;
use App\Advisor\LeagueProfile;
use App\Models\StoredProfile;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $accounts = array_values(array_filter(
            config('advisor.users') ?? [],
            fn ($account) => is_array($account)
                && is_string($account['email'] ?? null)
                && $account['email'] !== ''
                && is_string($account['password'] ?? null)
                && strlen($account['password']) >= 8,
        ));

        if ($accounts === []) {
            throw new RuntimeException(
                'Imposta APP_OWNER_PASSWORD e APP_PARTNER_PASSWORD nel .env (almeno 8 caratteri), poi rilancia php artisan db:seed.',
            );
        }

        $users = [];
        foreach ($accounts as $index => $account) {
            $user = User::query()->updateOrCreate(
                ['email' => $account['email']],
                [
                    'name' => filled($account['name'] ?? null) ? $account['name'] : $account['email'],
                    'password' => $account['password'],
                ],
            );
            $user->forceFill([
                'email_verified_at' => $user->email_verified_at ?? now(),
                'is_host' => $index === 0,
            ])->save();
            $users[] = $user;
        }

        $workspace = Workspace::query()->firstOrCreate(
            ['slug' => 'la-nostra-sala'],
            ['name' => 'La nostra lega'],
        );
        if ($workspace->name === 'La nostra sala') {
            $workspace->forceFill(['name' => 'La nostra lega'])->save();
        }

        $memberships = [];
        foreach ($users as $index => $user) {
            $memberships[$user->id] = [
                'role' => $index === 0 ? 'owner' : 'member',
            ];
        }
        $workspace->members()->syncWithoutDetaching($memberships);

        $path = config('advisor.default_profile');
        if (! is_string($path) || ! is_file($path)) {
            $path = resource_path('league/default_profile.json');
        }
        if (! is_file($path)) {
            throw new RuntimeException('Profilo di default non trovato: '.$path);
        }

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

        if (! config('advisor.seed_dataset')) {
            return;
        }

        $result = AdvisorService::forWorkspace($workspace)->generateFromBundledSources($users[0] ?? null);
        if ($this->command === null) {
            return;
        }
        match ($result['status']) {
            'generated' => $this->command->info('Dataset creato da data/raw: '.$result['dataset_path']),
            'exists' => $this->command->comment('Dataset già presente: '.$result['dataset_path']),
            'missing_sources' => $this->command->warn('Fonti obbligatorie mancanti in data/raw: il dataset non è stato generato.'),
        };
    }
}
