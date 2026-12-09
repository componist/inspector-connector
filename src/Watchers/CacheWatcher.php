<?php

namespace Observability\Laravel\Watchers;

use Illuminate\Cache\Events\CacheFailedOver;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Event;
use Observability\Laravel\Client;
use Observability\Laravel\IgnoreMatcher;
use Observability\Laravel\TraceContext;
use Throwable;

final class CacheWatcher
{
    /** @var list<array<string, mixed>> */
    private array $buffer = [];

    public function __construct(
        private readonly Client $client,
        private readonly TraceContext $traceContext,
    ) {}

    public function register(): void
    {
        Event::listen(CacheHit::class, function (CacheHit $event): void {
            $this->push('hit', $event->key, $event->storeName, hit: true);
        });

        Event::listen(CacheMissed::class, function (CacheMissed $event): void {
            $this->push('miss', $event->key, $event->storeName, hit: false);
        });

        Event::listen(KeyWritten::class, function (KeyWritten $event): void {
            $this->push('write', $event->key, $event->storeName);
        });

        Event::listen(KeyForgotten::class, function (KeyForgotten $event): void {
            $this->push('forget', $event->key, $event->storeName);
        });

        Event::listen(CacheFailedOver::class, function (CacheFailedOver $event): void {
            $this->push('failure', null, $event->storeName);
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function drain(): array
    {
        $events = $this->buffer;
        $this->buffer = [];

        return $events;
    }

    public function flush(): void
    {
        $events = $this->drain();

        if ($events === []) {
            return;
        }

        try {
            $this->client->send($events, $this->traceContext->get());
        } catch (Throwable) {
            // Monitoring must never break the host application.
        }
    }

    private function push(string $operation, ?string $key, ?string $store, ?bool $hit = null): void
    {
        if (! (bool) config('observability.collectors.cache', true)) {
            return;
        }

        if ($key !== null && $key !== '' && $this->shouldIgnoreKey($key)) {
            return;
        }

        if (count($this->buffer) >= 100) {
            return;
        }

        $payload = [
            'operation' => $operation,
            'store' => $store,
            'duration_ms' => 0,
        ];

        if ($key !== null && $key !== '') {
            $payload['key'] = $key;
        }

        if ($hit !== null) {
            $payload['hit'] = $hit;
        }

        $this->buffer[] = [
            'type' => 'cache',
            'occurred_at' => now()->toIso8601String(),
            'trace_id' => $this->traceContext->get(),
            'payload' => $payload,
        ];
    }

    private function shouldIgnoreKey(string $key): bool
    {
        $configured = config('observability.ignore.cache_keys', []);
        $patterns = is_array($configured) ? IgnoreMatcher::normalizeList($configured) : [];

        if ($patterns === []) {
            $patterns = [
                'illuminate:*',
                'framework/*',
                'framework:*',
                'laravel:*',
                'pulse:*',
                'nightwatch*',
                'nightwatch:*',
                'horizon*',
                'horizon:*',
                'telescope:*',
                'livewire:*',
                'filament:*',
                'boost:*',
                'observability:*',
                'inspector:*',
            ];
        }

        return IgnoreMatcher::matches($key, $patterns);
    }
}
