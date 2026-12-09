<?php

namespace Observability\Laravel;

final class Sampler
{
    /**
     * @param  array<string, int>  $rates  Platform types => 0–100
     * @param  array<string, int>  $routeRates  Path pattern => 0–100 (DAT-030)
     * @param  array<string, int>  $commandRates  Command pattern => 0–100 (DAT-030)
     */
    public function __construct(
        private readonly string $projectKey,
        private readonly array $rates = [],
        private readonly array $routeRates = [],
        private readonly array $commandRates = [],
    ) {}

    public function shouldKeep(
        string $type,
        ?string $traceId = null,
        ?string $fallbackSeed = null,
        ?string $route = null,
        ?string $command = null,
        bool $forceSample = false,
    ): bool {
        // DAT-031: exceptions always bypass sampling.
        if ($forceSample || $type === 'exception') {
            return true;
        }

        $rate = $this->rateFor($type, $route, $command);

        if ($rate >= 100) {
            return true;
        }

        if ($rate <= 0) {
            return false;
        }

        $seed = $traceId !== null && $traceId !== ''
            ? $traceId
            : ($fallbackSeed !== null && $fallbackSeed !== '' ? $fallbackSeed : $this->projectKey.':'.$type);

        $bucket = hexdec(substr(hash('sha256', $this->projectKey.'|'.$type.'|'.$seed), 0, 8)) % 100;

        return $bucket < $rate;
    }

    public function rateFor(string $type, ?string $route = null, ?string $command = null): int
    {
        if ($type === 'exception') {
            return 100;
        }

        if ($type === 'http' && $route !== null && $route !== '') {
            $override = $this->matchPatternRate($route, $this->routeRates);

            if ($override !== null) {
                return $override;
            }
        }

        if ($type === 'command' && $command !== null && $command !== '') {
            $override = $this->matchPatternRate($command, $this->commandRates);

            if ($override !== null) {
                return $override;
            }
        }

        if (! array_key_exists($type, $this->rates)) {
            return 100;
        }

        return max(0, min(100, (int) $this->rates[$type]));
    }

    /**
     * @param  array<string, int>  $patterns
     */
    private function matchPatternRate(string $value, array $patterns): ?int
    {
        if ($patterns === []) {
            return null;
        }

        foreach ($patterns as $pattern => $rate) {
            if (! is_string($pattern) || $pattern === '') {
                continue;
            }

            if (IgnoreMatcher::matches($value, [$pattern])) {
                return max(0, min(100, (int) $rate));
            }
        }

        return null;
    }
}
