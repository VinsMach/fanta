<?php

namespace App\Advisor;

use App\Advisor\Support\Fuzzy;
use App\Advisor\Support\Text;

final class PlayerIdentity
{
    public function __construct(private readonly string $overridesPath) {}

    /**
     * @return array<string, array<string, mixed>>
     */
    public function overrides(): array
    {
        if (! is_file($this->overridesPath)) {
            return [];
        }
        $payload = json_decode((string) file_get_contents($this->overridesPath), true, 512, JSON_THROW_ON_ERROR);
        $entries = is_array($payload) && isset($payload['overrides']) ? $payload['overrides'] : $payload;
        if (! is_array($entries)) {
            throw new \InvalidArgumentException('identity override archive must be a list or contain an overrides list');
        }
        $result = [];
        foreach ($entries as $entry) {
            $key = ($entry['source'] ?? '').'|'.Text::normalize($entry['name'] ?? '').'|'.Text::normalize($entry['team'] ?? '');
            if (isset($result[$key]) || str_contains($key, '||') || ! isset($entry['id_fantacalcio'])) {
                throw new \InvalidArgumentException('duplicate or incomplete identity override');
            }
            $result[$key] = [
                'id_fantacalcio' => (int) $entry['id_fantacalcio'],
                'confirmed' => (bool) ($entry['confirmed'] ?? false),
            ];
        }

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $manual
     * @param  list<array<string, mixed>>  $listone
     * @param  array<string, array<string, mixed>>  $overrides
     * @return list<array<string, mixed>>
     */
    public function match(array $manual, array $listone, string $source, array $overrides): array
    {
        $rows = [];
        $listoneIds = array_map(fn ($row) => (int) $row['Id'], $listone);
        foreach ($manual as $entry) {
            $override = $overrides[$source.'|'.Text::normalize($entry['nome'] ?? '').'|'.Text::normalize($entry['squadra'] ?? '')] ?? null;
            if ($override) {
                $playerId = $this->validateOverride($entry, $source, $override, $listone);
                $rows[] = ['nome_originale' => $entry['nome'], 'squadra' => $entry['squadra'], 'id_matched' => $playerId, 'score' => 100.0, 'metodo' => 'override', 'source' => $source, 'diagnostic' => null];

                continue;
            }
            $team = Text::normalize($entry['squadra'] ?? '');
            $candidates = array_values(array_filter($listone, fn ($row) => Text::normalize($row['Squadra']) === $team));
            $givenId = is_numeric($entry['id_fantacalcio'] ?? null) ? (int) $entry['id_fantacalcio'] : null;
            if ($givenId !== null && in_array($givenId, $listoneIds, true)) {
                $rows[] = ['nome_originale' => $entry['nome'], 'squadra' => $entry['squadra'], 'id_matched' => $givenId, 'score' => 100.0, 'metodo' => 'manuale', 'source' => $source, 'diagnostic' => null];

                continue;
            }
            $query = Text::normalize($entry['nome'] ?? '');
            $bestId = null;
            $score = 0.0;
            $bestIds = [];
            $surnameCounts = [];
            foreach ($candidates as $candidate) {
                $parts = explode(' ', Text::normalize($candidate['Nome']));
                $surname = $parts[0] ?? '';
                $surnameCounts[$surname] = ($surnameCounts[$surname] ?? 0) + 1;
            }
            foreach ($candidates as $candidate) {
                $candidateName = Text::normalize($candidate['Nome']);
                $parts = explode(' ', $candidateName);
                $aliases = [$candidateName];
                $queryAliases = [$query];
                if (count($parts) === 2 && strlen($parts[1]) === 1) {
                    $aliases[] = $parts[1].' '.$parts[0];
                    if (($surnameCounts[$parts[0]] ?? 0) === 1) {
                        $aliases[] = $parts[0];
                    }
                }
                $queryParts = explode(' ', $query);
                if (count($queryParts) > 1) {
                    $queryAliases[] = mb_substr($queryParts[0], 0, 1).' '.implode(' ', array_slice($queryParts, 1));
                }
                $current = 0.0;
                foreach ($queryAliases as $left) {
                    foreach ($aliases as $right) {
                        $current = max($current, Fuzzy::tokenSortRatio($left, $right));
                    }
                }
                if ($current > $score) {
                    $bestId = (int) $candidate['Id'];
                    $score = $current;
                    $bestIds = [$bestId];
                } elseif ($current == $score) {
                    $bestIds[] = (int) $candidate['Id'];
                }
            }
            $method = $score >= 90 && count($bestIds) > 1 ? 'ambiguo' : ($score >= 90 ? 'auto' : 'nessuno');
            $diagnostic = $method === 'ambiguo' ? 'multiple equally scored candidates' : ($method === 'nessuno' ? 'no confident candidate' : null);
            $rows[] = [
                'nome_originale' => $entry['nome'],
                'squadra' => $entry['squadra'],
                'id_matched' => $method === 'auto' ? $bestId : null,
                'score' => round($score, 1),
                'metodo' => $method,
                'source' => $source,
                'diagnostic' => $diagnostic,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $override
     * @param  list<array<string, mixed>>  $listone
     */
    private function validateOverride(array $entry, string $source, array $override, array $listone): int
    {
        $playerId = $override['id_fantacalcio'];
        $candidate = null;
        foreach ($listone as $row) {
            if ((int) $row['Id'] === $playerId) {
                $candidate = $row;
                break;
            }
        }
        if ($candidate === null) {
            throw new \InvalidArgumentException("identity override for {$source}:{$entry['nome']} references unknown Fantacalcio ID {$playerId}");
        }
        $matches = Text::normalize($entry['nome']) === Text::normalize($candidate['Nome'])
            && Text::normalize($entry['squadra']) === Text::normalize($candidate['Squadra']);
        if (! $matches && ! $override['confirmed']) {
            throw new \InvalidArgumentException("identity override for {$source}:{$entry['nome']} / {$entry['squadra']} does not match canonical ID {$playerId}; set confirmed=true to acknowledge it");
        }

        return $playerId;
    }
}
