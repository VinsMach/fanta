<?php

namespace Tests\Unit;

use App\Advisor\LeagueProfile;
use PHPUnit\Framework\TestCase;

class LeagueProfileTest extends TestCase
{
    private function profilePath(): string
    {
        return dirname(__DIR__, 2).'/resources/league/default_profile.json';
    }

    public function test_default_profile_loads(): void
    {
        $profile = LeagueProfile::loadJson($this->profilePath());
        $data = $profile->toArray();

        $this->assertSame('example-2026-27', $profile->profileId());
        $this->assertSame(array_map(fn ($index) => "Squadra {$index}", range(1, 8)), $data['participants']['team_names']);
        $this->assertSame(38, $data['season']['serie_a_matchdays']);
        $this->assertSame(36, $data['season']['fantasy_matchdays']);
        $this->assertSame([1, 36], [$data['season']['fantasy_start_matchday'], $data['season']['fantasy_end_matchday']]);
        $this->assertSame(25, array_sum($data['roster_slots']));
        $this->assertSame(-1, $data['scoring']['goalkeeper_conceded_goal']);
        $this->assertSame(LeagueProfile::TIE_BREAKERS, $data['standings']['tie_breakers']);
        $this->assertSame('call', $data['auction']['nomination_policy']);
        $this->assertSame(7, $data['auction']['role_budget_percentages']['P']);
        $this->assertSame(5, $data['auction']['role_budget_flexibility_percent']);
        $this->assertSame($profile->configurationHash(), LeagueProfile::fromArray($profile->toArray())->configurationHash());
        $this->assertSame($profile->configurationHash(), $profile->toClientArray()['configuration_hash']);
        $this->assertSame($profile->configurationHash(), LeagueProfile::fromArray($profile->toClientArray())->configurationHash());
    }

    public function test_json_round_trip_hash_is_content_sensitive(): void
    {
        $profile = LeagueProfile::loadJson($this->profilePath());
        $changed = $profile->toArray();
        $changed['credits']['starting'] = 751;
        $this->assertNotSame(LeagueProfile::fromArray($changed)->configurationHash(), $profile->configurationHash());
    }

    public function test_validation_rejects_invalid_range(): void
    {
        $value = json_decode((string) file_get_contents($this->profilePath()), true);
        $value['season']['fantasy_end_matchday'] = 39;
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('range');
        LeagueProfile::fromArray($value);
    }

    public function test_legacy_round_robin_maps_to_call(): void
    {
        $value = json_decode((string) file_get_contents($this->profilePath()), true);
        $value['auction']['nomination_policy'] = 'round_robin';
        $this->assertSame('call', LeagueProfile::fromArray($value)->toArray()['auction']['nomination_policy']);
    }

    public function test_legacy_auction_uses_default_role_budgets(): void
    {
        $value = json_decode((string) file_get_contents($this->profilePath()), true);
        unset($value['auction']['role_budget_percentages'], $value['auction']['role_budget_flexibility_percent']);
        $auction = LeagueProfile::fromArray($value)->toArray()['auction'];
        $this->assertSame(['P' => 7, 'D' => 18, 'C' => 25, 'A' => 50], $auction['role_budget_percentages']);
        $this->assertSame(5, $auction['role_budget_flexibility_percent']);
    }
}
