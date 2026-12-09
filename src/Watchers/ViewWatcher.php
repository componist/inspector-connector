<?php

namespace Observability\Laravel\Watchers;

use Illuminate\Contracts\View\Engine;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\View as ViewInstance;
use Observability\Laravel\Client;
use Observability\Laravel\TraceContext;
use Throwable;

/**
 * Captures Blade/view render timing as telemetry type `view`.
 *
 * Prefers Illuminate\View\Events\ViewRendered when available; on Laravel 13
 * falls back to View::composer path→name map + engine wrapping for duration_ms.
 */
final class ViewWatcher
{
    private const MAX_BUFFER = 100;

    private const VIEW_RENDERED = 'Illuminate\\View\\Events\\ViewRendered';

    /** @var list<array<string, mixed>> */
    private array $buffer = [];

    /** @var array<string, string> path => view name */
    private array $pathNames = [];

    private bool $enginesWrapped = false;

    public function __construct(
        private readonly Client $client,
        private readonly TraceContext $traceContext,
    ) {}

    public function register(): void
    {
        if (class_exists(self::VIEW_RENDERED)) {
            Event::listen(self::VIEW_RENDERED, function (object $event): void {
                $this->recordFromViewRendered($event);
            });

            return;
        }

        View::composer('*', function (ViewInstance $view): void {
            if (! (bool) config('observability.collectors.views', true)) {
                return;
            }

            $path = $view->getPath();
            $name = $view->name();

            if (is_string($path) && $path !== '' && is_string($name) && $name !== '') {
                $this->pathNames[$path] = $name;
            }
        });

        $this->wrapEngines();
    }

    /**
     * Called by {@see ViewEngineTimer} after each engine get().
     */
    public function recordRender(string $path, int $durationMs): void
    {
        if (! (bool) config('observability.collectors.views', true)) {
            return;
        }

        $name = $this->pathNames[$path] ?? $this->nameFromPath($path);

        if ($name === '') {
            return;
        }

        $this->push($name, $durationMs, $path !== '' ? $path : null);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function drain(): array
    {
        $events = $this->buffer;
        $this->buffer = [];
        $this->pathNames = [];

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

    private function recordFromViewRendered(object $event): void
    {
        if (! (bool) config('observability.collectors.views', true)) {
            return;
        }

        $name = $this->stringProp($event, 'name')
            ?? $this->viewNameFromEvent($event);
        $durationMs = $this->durationFromEvent($event);

        if ($name === null || $name === '') {
            return;
        }

        $path = $this->stringProp($event, 'path');

        $this->push($name, $durationMs, $path);
    }

    private function wrapEngines(): void
    {
        if ($this->enginesWrapped) {
            return;
        }

        try {
            /** @var EngineResolver $resolver */
            $resolver = app('view.engine.resolver');
        } catch (Throwable) {
            return;
        }

        foreach (['blade', 'php', 'file'] as $engine) {
            try {
                $inner = $resolver->resolve($engine);
            } catch (Throwable) {
                continue;
            }

            if ($inner instanceof ViewEngineTimer) {
                continue;
            }

            $resolver->register($engine, function () use ($inner): Engine {
                return new ViewEngineTimer($inner, $this);
            });
        }

        $this->enginesWrapped = true;
    }

    private function push(string $name, int $durationMs, ?string $path): void
    {
        if (count($this->buffer) >= self::MAX_BUFFER) {
            return;
        }

        $payload = [
            'name' => $name,
            'duration_ms' => max(0, $durationMs),
        ];

        if ($path !== null && $path !== '') {
            // Basename only — avoid leaking absolute host paths into telemetry.
            $payload['path'] = basename(str_replace('\\', '/', $path));
        }

        $this->buffer[] = [
            'type' => 'view',
            'occurred_at' => now()->toIso8601String(),
            'trace_id' => $this->traceContext->get(),
            'payload' => $payload,
        ];
    }

    private function nameFromPath(string $path): string
    {
        if ($path === '') {
            return '';
        }

        $normalized = str_replace('\\', '/', $path);
        $base = basename($normalized);

        return preg_replace('/\.blade\.php$|\.php$/', '', $base) ?? $base;
    }

    private function viewNameFromEvent(object $event): ?string
    {
        if (! property_exists($event, 'view')) {
            return null;
        }

        $view = $event->view;

        if ($view instanceof ViewInstance) {
            return $view->name();
        }

        return null;
    }

    private function durationFromEvent(object $event): int
    {
        foreach (['durationMs', 'duration_ms', 'duration'] as $prop) {
            $value = $this->numericProp($event, $prop);
            if ($value !== null) {
                return max(0, (int) round($value));
            }
        }

        return 0;
    }

    private function stringProp(object $event, string $prop): ?string
    {
        if (! property_exists($event, $prop)) {
            return null;
        }

        $value = $event->{$prop};

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function numericProp(object $event, string $prop): ?float
    {
        if (! property_exists($event, $prop)) {
            return null;
        }

        $value = $event->{$prop};

        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        return null;
    }
}
