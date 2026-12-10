<?php

namespace Observability\Laravel\Watchers;

use Illuminate\Support\Facades\Event;
use Observability\Laravel\Client;
use Observability\Laravel\TraceContext;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class OctaneWatcher
{
    /** @var array<int, float> */
    private array $startedAt = [];

    public function __construct(
        private readonly Client $client,
        private readonly TraceContext $traceContext,
    ) {}

    public function register(): void
    {
        $this->listen('Laravel\\Octane\\Events\\RequestReceived', function (object $event): void {
            $key = $this->requestKey($event);

            if ($key !== null) {
                $this->startedAt[$key] = microtime(true);
            }
        });

        $this->listen('Laravel\\Octane\\Events\\RequestTerminated', function (object $event): void {
            $statusCode = $this->responseStatus($event);
            $this->record(
                metric: 'request',
                status: $statusCode !== null && $statusCode >= 500 ? 'failed' : 'ok',
                durationMs: $this->pullDuration($event),
                worker: $this->workerId($event),
            );
        });

        $this->listen('Laravel\\Octane\\Events\\TickReceived', function (object $event): void {
            $key = $this->requestKey($event) ?? spl_object_id($event);
            $this->startedAt[$key] = microtime(true);
        });

        $this->listen('Laravel\\Octane\\Events\\TickTerminated', function (object $event): void {
            $key = $this->requestKey($event) ?? spl_object_id($event);
            $started = $this->startedAt[$key] ?? null;
            unset($this->startedAt[$key]);
            $this->record(
                metric: 'tick',
                status: 'ok',
                durationMs: $started === null ? null : max(0, (int) round((microtime(true) - $started) * 1000)),
                worker: $this->workerId($event),
            );
        });

        $this->listen('Laravel\\Octane\\Events\\WorkerStarting', function (object $event): void {
            $this->record(metric: 'worker', status: 'ok', durationMs: null, worker: $this->workerId($event));
        });

        $this->listen('Laravel\\Octane\\Events\\WorkerStopping', function (object $event): void {
            $this->record(metric: 'worker', status: 'recycled', durationMs: null, worker: $this->workerId($event));
        });

        $this->listen('Laravel\\Octane\\Events\\WorkerErrorOccurred', function (object $event): void {
            $this->record(metric: 'worker', status: 'failed', durationMs: null, worker: $this->workerId($event));
        });
    }

    public static function server(mixed $value): string
    {
        $server = is_string($value) ? strtolower(trim($value)) : '';

        return in_array($server, ['swoole', 'roadrunner', 'frankenphp'], true) ? $server : 'unknown';
    }

    public function record(
        string $metric,
        string $status,
        ?int $durationMs,
        ?int $worker,
        ?int $memoryBytes = null,
        ?int $requestCount = null,
    ): void {
        if (! (bool) config('observability.collectors.octane', true)) {
            return;
        }

        $metric = in_array($metric, ['request', 'tick', 'worker'], true) ? $metric : 'tick';
        $status = in_array($status, ['ok', 'recycled', 'failed'], true) ? $status : 'ok';

        try {
            $this->client->send([[
                'type' => 'octane',
                'occurred_at' => now()->toIso8601String(),
                'trace_id' => $this->traceContext->get(),
                'payload' => [
                    'server' => self::server(config('octane.server')),
                    'metric' => $metric,
                    'status' => $status,
                    'worker' => $worker,
                    'memory_bytes' => $memoryBytes ?? memory_get_usage(true),
                    'duration_ms' => $durationMs,
                    'request_count' => $requestCount,
                ],
            ]]);
        } catch (Throwable) {
            // Monitoring must never break the host application.
        }
    }

    private function listen(string $class, callable $callback): void
    {
        if (! class_exists($class)) {
            return;
        }

        Event::listen($class, function (object $event) use ($callback): void {
            try {
                $callback($event);
            } catch (Throwable) {
                // Monitoring must never break the host application.
            }
        });
    }

    private function requestKey(object $event): ?int
    {
        if (! isset($event->request) || ! is_object($event->request)) {
            return null;
        }

        return spl_object_id($event->request);
    }

    private function pullDuration(object $event): ?int
    {
        $key = $this->requestKey($event);

        if ($key === null) {
            return null;
        }

        $started = $this->startedAt[$key] ?? null;
        unset($this->startedAt[$key]);

        if ($started === null) {
            return null;
        }

        return max(0, (int) round((microtime(true) - $started) * 1000));
    }

    private function responseStatus(object $event): ?int
    {
        if (! isset($event->response) || ! $event->response instanceof Response) {
            return null;
        }

        return $event->response->getStatusCode();
    }

    private function workerId(object $event): ?int
    {
        foreach (['workerId', 'worker'] as $property) {
            if (! isset($event->{$property})) {
                continue;
            }

            $value = $event->{$property};

            if (is_int($value)) {
                return max(0, min($value, 65535));
            }
        }

        return null;
    }
}
