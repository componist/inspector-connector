<?php

namespace Observability\Laravel;

final class TraceContext
{
    private ?string $traceId = null;

    public function set(?string $traceId): void
    {
        $this->traceId = $traceId;
    }

    public function get(): ?string
    {
        return $this->traceId;
    }

    public function clear(): void
    {
        $this->traceId = null;
    }
}
