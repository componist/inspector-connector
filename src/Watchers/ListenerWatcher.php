<?php

namespace Observability\Laravel\Watchers;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Events\Dispatcher;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use Observability\Laravel\Client;
use Observability\Laravel\Events\ObservedEventDispatcher;
use Observability\Laravel\TraceContext;
use Throwable;

final class ListenerWatcher
{
    /** @var list<string> */
    private const IGNORED_PREFIXES = [
        'Illuminate\\',
        'Laravel\\',
        'Symfony\\',
        'Observability\\Laravel\\',
        'Pest\\',
        'PHPUnit\\',
        'NunoMaduro\\',
        'Orchestra\\',
        'Mockery\\',
    ];

    /** @var array<string, string> */
    private array $queuedEventNames = [];

    public function __construct(
        private readonly Client $client,
        private readonly TraceContext $traceContext,
        private readonly Application $app,
    ) {}

    public function register(): void
    {
        $this->installDispatcher();

        Event::listen(JobProcessed::class, function (JobProcessed $event): void {
            $listener = $this->queuedListenerClass($event->job);

            if ($listener === null) {
                return;
            }

            $this->send(
                $this->pullQueuedEvent($listener),
                $listener,
                'handled',
                $this->durationFromJob($event->duration ?? null),
                true,
                null,
            );
        });

        Event::listen(JobFailed::class, function (JobFailed $event): void {
            $listener = $this->queuedListenerClass($event->job);

            if ($listener === null) {
                return;
            }

            $exception = $event->exception;
            $this->send(
                $this->pullQueuedEvent($listener),
                $listener,
                'failed',
                null,
                true,
                $exception instanceof Throwable ? $exception::class : null,
            );
        });
    }

    public function ignores(string $class): bool
    {
        foreach (self::IGNORED_PREFIXES as $prefix) {
            if (str_starts_with($class, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public function eventName(mixed $event): string
    {
        if (is_string($event) && $event !== '') {
            return mb_substr($event, 0, 255);
        }

        if (is_object($event)) {
            return mb_substr($event::class, 0, 255);
        }

        return 'unknown';
    }

    public function rememberQueuedEvent(string $listener, string $event): void
    {
        $this->queuedEventNames[$listener] = $event;
    }

    public function report(
        string $event,
        string $listener,
        string $status,
        ?float $startedAt,
        bool $queued,
        ?string $exceptionClass,
    ): void {
        $duration = $startedAt === null
            ? null
            : max(0, (int) round((microtime(true) - $startedAt) * 1000));

        $this->send($event, $listener, $status, $duration, $queued, $exceptionClass);
    }

    private function installDispatcher(): void
    {
        $events = $this->app->make('events');

        if (! $events instanceof Dispatcher) {
            return;
        }

        $observed = ObservedEventDispatcher::from($events);
        $observed->setListenerWatcher($this);
        $this->app->instance('events', $observed);
        Event::clearResolvedInstance('events');
    }

    private function queuedListenerClass(Job $job): ?string
    {
        $payload = $job->payload();
        $commandName = $payload['data']['commandName'] ?? null;

        if ($commandName !== 'Illuminate\\Events\\CallQueuedListener') {
            return null;
        }

        $listener = $payload['displayName'] ?? null;

        if (! is_string($listener) || $listener === '' || $this->ignores($listener)) {
            return null;
        }

        return $listener;
    }

    private function pullQueuedEvent(string $listener): string
    {
        $event = $this->queuedEventNames[$listener] ?? 'unknown';
        unset($this->queuedEventNames[$listener]);

        return $event;
    }

    private function durationFromJob(mixed $duration): ?int
    {
        if (! is_int($duration) && ! is_float($duration)) {
            return null;
        }

        return max(0, (int) round($duration));
    }

    private function send(
        string $event,
        string $listener,
        string $status,
        ?int $durationMs,
        bool $queued,
        ?string $exceptionClass,
    ): void {
        if (! (bool) config('observability.collectors.listener', true)) {
            return;
        }

        if ($this->ignores($listener)) {
            return;
        }

        try {
            $this->client->send([[
                'type' => 'listener',
                'occurred_at' => now()->toIso8601String(),
                'trace_id' => $this->traceContext->get(),
                'payload' => [
                    'event' => $event,
                    'listener' => mb_substr($listener, 0, 255),
                    'status' => $status === 'failed' ? 'failed' : 'handled',
                    'queued' => $queued,
                    'duration_ms' => $durationMs,
                    'exception_class' => $exceptionClass,
                ],
            ]]);
        } catch (Throwable) {
            // Monitoring must never break the host application.
        }
    }
}
