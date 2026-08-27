<?php

namespace App\Console\Commands;

use App\Advisor\AdvisorService;
use App\Advisor\LeagueProfile;
use Illuminate\Console\Command;

class GenerateDatasetCommand extends Command
{
    use ResolvesWorkspaceOption;

    protected $signature = 'advisor:generate {--profile= : Path to a league profile JSON file} {--workspace= : Sala slug or id}';

    protected $description = 'Build player projections for the active league profile';

    public function handle(): int
    {
        $advisor = AdvisorService::forWorkspace($this->workspace());
        $profile = $this->profile($advisor);
        $result = $advisor->generate($profile);
        $this->info('Exported dataset to '.$result['dataset_path']);

        return self::SUCCESS;
    }

    private function profile(AdvisorService $advisor): LeagueProfile
    {
        $path = $this->option('profile');
        if ($path) {
            return $advisor->withCalendarParticipants(LeagueProfile::loadJson($path));
        }

        return $advisor->defaultProfile();
    }
}
