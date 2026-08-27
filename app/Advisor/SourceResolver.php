<?php

namespace App\Advisor;

final class SourceResolver
{
    /**
     * @param  array<string, mixed>  $source
     */
    public function __construct(
        private readonly string $rawDir,
        private readonly string $projectRoot,
    ) {}

    /**
     * @param  array<string, mixed>  $source
     */
    public function resolve(array $source): ?string
    {
        foreach ($this->candidates($source['path']) as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        if ($source['required'] ?? true) {
            throw new \RuntimeException(
                "Missing required source '{$source['name']}'; searched: ".implode(', ', $this->candidates($source['path']))
            );
        }

        return $this->candidates($source['path'])[0] ?? null;
    }

    /**
     * @param  list<array<string, mixed>>  $sources
     * @return array<string, array<string, mixed>>
     */
    public function map(array $sources): array
    {
        $map = [];
        foreach ($sources as $source) {
            $map[$source['name']] = $source;
        }

        return $map;
    }

    /**
     * @param  array<string, array<string, mixed>>  $sources
     */
    public function required(array $sources, string $name, ?string $fallback = null): string
    {
        if (isset($sources[$name])) {
            return $this->resolve($sources[$name]);
        }
        if ($fallback !== null) {
            return $this->rawDir.DIRECTORY_SEPARATOR.$fallback;
        }
        throw new \InvalidArgumentException("profile current_sources must declare a '{$name}' source");
    }

    /**
     * @return list<string>
     */
    public function candidates(string $declared): array
    {
        if ($this->isAbsolute($declared)) {
            return [$declared];
        }

        return array_values(array_unique([
            $this->rawDir.DIRECTORY_SEPARATOR.$declared,
            $this->projectRoot.DIRECTORY_SEPARATOR.$declared,
            $declared,
        ]));
    }

    public function existingPath(string $declared): ?string
    {
        foreach ($this->candidates($declared) as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1;
    }
}
