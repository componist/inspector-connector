<?php

namespace Observability\Laravel;

final class TraceContext
{
    private ?string $traceId = null;

    private bool $forceSample = false;

    public function set(?string $traceId): void
    {
        $this->traceId = $traceId;
    }

    public function get(): ?string
    {
        return $this->traceId;
    }

    /**
     * DAT-031: promote the current request/command trace so sibling events flush even if unsampled.
     */
    public function forceSample(): void
    {
        $this->forceSample = true;
    }

    public function shouldForceSample(): bool
    {
        return $this->forceSample;
    }

    public function clear(): void
    {
        $this->traceId = null;
        $this->forceSample = false;
    }
}
