<?php

namespace Tests\Unit;

use App\Advisor\ArtifactFreshness;
use App\Advisor\LeagueProfile;
use App\Advisor\SourceResolver;
use PHPUnit\Framework\TestCase;

class ArtifactFreshnessTest extends TestCase
{
    public function test_missing_sources_are_fingerprinted_without_hashes(): void
    {
        $profile = $this->profileWithSources('/missing-listone.xlsx');
        $resolver = new SourceResolver(sys_get_temp_dir(), sys_get_temp_dir());
        $fingerprints = ArtifactFreshness::sourceFingerprints($profile, $resolver);
        $listone = null;
        foreach ($fingerprints as $item) {
            if ($item['name'] === 'player_list') {
                $listone = $item;
                break;
            }
        }

        $this->assertNotNull($listone);
        $this->assertFalse($listone['exists']);
        $this->assertArrayNotHasKey('sha256', $listone);
        $this->assertSame(64, strlen(ArtifactFreshness::datasetInputHash($profile, $fingerprints)));
    }

    public function test_roster_input_hash_ignores_order_but_tracks_ownership(): void
    {
        $first = ['Alpha' => [2, 1], 'Beta' => [4, 3]];
        $reordered = ['Beta' => [3, 4], 'Alpha' => [1, 2]];
        $moved = ['Alpha' => [1, 3], 'Beta' => [2, 4]];

        $this->assertSame(
            ArtifactFreshness::rosterInputHash($first),
            ArtifactFreshness::rosterInputHash($reordered),
        );
        $this->assertNotSame(
            ArtifactFreshness::rosterInputHash($first),
            ArtifactFreshness::rosterInputHash($moved),
        );
    }

    public function test_file_content_changes_dataset_hash(): void
    {
        $dir = sys_get_temp_dir().'/astario-fresh-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $path = $dir.'/listone.xlsx';
        file_put_contents($path, 'alpha');
        $profile = $this->profileWithSources($path);
        $resolver = new SourceResolver($dir, $dir);
        $before = ArtifactFreshness::datasetInputHash($profile, ArtifactFreshness::sourceFingerprints($profile, $resolver));
        file_put_contents($path, 'beta');
        $after = ArtifactFreshness::datasetInputHash($profile, ArtifactFreshness::sourceFingerprints($profile, $resolver));
        $this->assertNotSame($before, $after);
        array_map('unlink', glob($dir.'/*') ?: []);
        rmdir($dir);
    }

    public function test_stale_dataset_is_rejected_and_legacy_payloads_are_allowed(): void
    {
        $profile = LeagueProfile::loadJson(dirname(__DIR__, 2).'/resources/league/default_profile.json');
        $resolver = new SourceResolver(sys_get_temp_dir(), sys_get_temp_dir());
        ArtifactFreshness::assertDatasetIsCurrent($profile, ['meta' => ['profile' => []]], $resolver);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('rigenera i dati');
        ArtifactFreshness::assertDatasetIsCurrent($profile, [
            'meta' => ['profile' => ['dataset_input_hash' => str_repeat('a', 64)]],
        ], $resolver);
    }

    private function profileWithSources(string $listonePath): LeagueProfile
    {
        $value = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/resources/league/default_profile.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        foreach ($value['current_sources'] as &$source) {
            if ($source['name'] === 'player_list') {
                $source['path'] = $listonePath;
            }
        }
        unset($source);

        return LeagueProfile::fromArray($value);
    }
}
