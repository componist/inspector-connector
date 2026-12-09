<?php

namespace Observability\Laravel\Host\Contracts;

interface HostSnapshotSection
{
    public function key(): string;

    /**
     * @return array<string, mixed>|list<mixed>|null Null when unavailable.
     */
    public function collect(): ?array;
}
