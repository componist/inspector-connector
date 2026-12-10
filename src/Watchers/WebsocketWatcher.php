<?php

namespace Observability\Laravel\Watchers;

use Illuminate\Support\Facades\Event;
use Observability\Laravel\Client;
use Observability\Laravel\Support\WebsocketFrame;
use Observability\Laravel\TraceContext;
use Throwable;

final class WebsocketWatcher
{
    public function __construct(
        private readonly Client $client,
        private readonly TraceContext $traceContext,
    ) {}

    public function register(): void
    {
        $this->listen('Laravel\\Reverb\\Events\\MessageReceived', 'in');
        $this->listen('Laravel\\Reverb\\Events\\MessageSent', 'out');
    }

    /**
     * @param  'in'|'out'  $direction
     */
    public function capture(string $direction, string $message, ?int $durationMs = null): void
    {
        if (! (bool) config('observability.collectors.websocket', true)) {
            return;
        }

        $frame = WebsocketFrame::describe($message);

        if ($frame === null) {
            return;
        }

        try {
            $this->client->send([[
                'type' => 'websocket',
                'occurred_at' => now()->toIso8601String(),
                'trace_id' => $this->traceContext->get(),
                'payload' => [
                    'channel' => $frame['channel'],
                    'event' => $frame['event'],
                    'direction' => $direction === 'out' ? 'out' : 'in',
                    'status' => $frame['status'],
                    'duration_ms' => $durationMs,
                ],
            ]]);
        } catch (Throwable) {
            // Monitoring must never break the host application.
        }
    }

    /**
     * @param  'in'|'out'  $direction
     */
    private function listen(string $class, string $direction): void
    {
        if (! class_exists($class)) {
            return;
        }

        Event::listen($class, function (object $event) use ($direction): void {
            $message = $event->message ?? null;

            if (! is_string($message)) {
                return;
            }

            $this->capture($direction, $message);
        });
    }
}
