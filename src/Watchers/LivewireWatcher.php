<?php

namespace Observability\Laravel\Watchers;

use Livewire\Livewire;
use Observability\Laravel\Client;
use Observability\Laravel\TraceContext;
use Throwable;

final class LivewireWatcher
{
    public function __construct(
        private readonly Client $client,
        private readonly TraceContext $traceContext,
    ) {}

    public function register(): void
    {
        if (! class_exists(Livewire::class)) {
            return;
        }

        try {
            Livewire::listen('component.hydrate', function ($component): void {
                $this->record('hydrate', $component);
            });

            Livewire::listen('component.dehydrate', function ($component): void {
                $this->record('dehydrate', $component);
            });
        } catch (Throwable) {
            // Livewire API differences must never break the host app.
        }
    }

    private function record(string $phase, mixed $component): void
    {
        if (! (bool) config('observability.collectors.livewire', true)) {
            return;
        }

        $name = is_object($component) ? $component::class : 'unknown';

        try {
            $this->client->send([
                [
                    'type' => 'span',
                    'occurred_at' => now()->toIso8601String(),
                    'trace_id' => $this->traceContext->get(),
                    'payload' => [
                        'name' => $name,
                        'kind' => 'livewire',
                        'duration_ms' => 0,
                        'attributes' => ['phase' => $phase],
                    ],
                ],
            ], $this->traceContext->get());
        } catch (Throwable) {
            // Monitoring must never break the host application.
        }
    }
}
