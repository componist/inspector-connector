<?php

namespace Observability\Laravel;

final class Sampler
{
    /**
     * @param  array<string, int>  $rates  Platform types => 0–100
     */
    public function __construct(
        private readonly string $projectKey,
        private readonly array $rates = [],
    ) {}

    public function shouldKeep(string $type, ?string $traceId = null, ?string $fallbackSeed = null): bool
    {
        $rate = $this->rateFor($type);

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

    public function rateFor(string $type): int
    {
        if (! array_key_exists($type, $this->rates)) {
            return 100;
        }

        return max(0, min(100, (int) $this->rates[$type]));
    }
}
