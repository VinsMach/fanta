<?php

namespace App\Advisor;

final class ArtifactFreshness
{
    public const SIMULATOR_VERSION = '1.1';

    /**
     * @return list<array<string, mixed>>
     */
    public static function sourceFingerprints(LeagueProfile $profile, SourceResolver $resolver): array
    {
        $result = [];
        foreach (['current_sources' => $profile->currentSources(), 'history_sources' => $profile->historySources()] as $group => $sources) {
            foreach ($sources as $source) {
                $path = $resolver->existingPath($source['path']);
                $item = [
                    'group' => $group,
                    'name' => $source['name'],
                    'path' => $source['path'],
                ];
                if ($path === null) {
                    $item['exists'] = false;
                    $result[] = $item;

                    continue;
                }
                $item['exists'] = true;
                $item['size_bytes'] = filesize($path);
                $item['modified_at'] = gmdate('c', filemtime($path) ?: time());
                $item['sha256'] = hash_file('sha256', $path) ?: '';
                $result[] = $item;
            }
        }

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $fingerprints
     */
    public static function datasetInputHash(LeagueProfile $profile, array $fingerprints): string
    {
        $data = $profile->toArray();

        return hash('sha256', LeagueProfile::canonicalEncode([
            'season' => $data['season'],
            'current_sources' => $data['current_sources'],
            'history_sources' => $data['history_sources'],
            'scoring' => $data['scoring'],
            'participants' => $data['participants'],
            'sources' => $fingerprints,
        ]));
    }

    /**
     * @param  array<string, list<int>>  $rosters
     */
    public static function rosterInputHash(array $rosters): string
    {
        ksort($rosters);
        $normalized = [];
        foreach ($rosters as $ids) {
            $sorted = array_values($ids);
            sort($sorted);
            $normalized[] = $sorted;
        }

        return hash('sha256', LeagueProfile::canonicalEncode($normalized));
    }

    public static function simulationInputHash(
        string $datasetHash,
        LeagueProfile $profile,
        string $rosterMode = 'sample',
        ?string $rosterHash = null,
    ): string {
        $data = $profile->toArray();

        return hash('sha256', LeagueProfile::canonicalEncode([
            'dataset_input_hash' => $datasetHash,
            'simulation_version' => self::SIMULATOR_VERSION,
            'defense_modifier' => $data['defense_modifier'],
            'formations' => $data['formations'],
            'bench_switch' => $data['bench_switch'],
            'virtual_goals' => $data['virtual_goals'],
            'standings' => $data['standings'],
            'payouts' => $data['payouts'],
            'entry_fee_eur' => $data['credits']['entry_fee_eur'],
            'incomplete_lineup' => $data['incomplete_lineup'],
            'roster_slots' => $data['roster_slots'],
            'roster_mode' => $rosterMode,
            'roster_input_hash' => $rosterHash,
        ]));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function assertDatasetIsCurrent(LeagueProfile $profile, array $payload, SourceResolver $resolver): void
    {
        $expected = $payload['meta']['profile']['dataset_input_hash'] ?? null;
        if (! is_string($expected) || $expected === '') {
            return;
        }
        $current = self::datasetInputHash($profile, self::sourceFingerprints($profile, $resolver));
        if ($current !== $expected) {
            throw new \InvalidArgumentException('Le fonti o il profilo sono cambiati: rigenera i dati prima di simulare.');
        }
    }
}
