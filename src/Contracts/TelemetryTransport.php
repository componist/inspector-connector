<?php

namespace Observability\Laravel\Contracts;

/**
 * Narrow send surface for reporters/watchers that only queue events.
 */
interface TelemetryTransport
{
    /**
     * @param  list<array<string, mixed>>  $events
     */
    public function send(array $events, ?string $idempotencyKey = null): void;
}
