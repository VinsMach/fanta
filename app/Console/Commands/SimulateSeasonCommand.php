<?php

namespace App\Console\Commands;

use App\Advisor\AdvisorService;
use App\Advisor\LeagueProfile;
use Illuminate\Console\Command;

class SimulateSeasonCommand extends Command
{
    use ResolvesWorkspaceOption;

    protected $signature = 'advisor:simulate {--profile= : Path to a league profile JSON file} {--iterations=1000} {--seed=202627} {--workspace= : Sala slug or id}';

    protected $description = 'Run a Monte Carlo season simulation for the generated dataset';

    public function handle(): int
    {
        $advisor = AdvisorService::forWorkspace($this->workspace());
        $path = $this->option('profile');
        $profile = $path
            ? $advisor->withCalendarParticipants(LeagueProfile::loadJson($path))
            : $advisor->defaultProfile();
        $result = $advisor->simulate($profile, (int) $this->option('iterations'), (int) $this->option('seed'));
        $this->info("Simulated {$result['iterations']} seasons");

        return self::SUCCESS;
    }
}
