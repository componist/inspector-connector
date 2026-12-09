<?php

namespace Observability\Laravel\Watchers;

use Illuminate\Contracts\View\Engine;

/**
 * Decorates a view engine to measure render duration (Laravel 13 has no ViewRendered event).
 *
 * Forwards non-contract methods (e.g. CompilerEngine::forgetCompiledOrNotExpired) so
 * artisan view:clear / optimize keep working while the blade engine is wrapped.
 */
final class ViewEngineTimer implements Engine
{
    public function __construct(
        private readonly Engine $inner,
        private readonly ViewWatcher $watcher,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function get($path, array $data = []): string
    {
        $started = microtime(true);

        try {
            return $this->inner->get($path, $data);
        } finally {
            $durationMs = max(0, (int) round((microtime(true) - $started) * 1000));
            $this->watcher->recordRender(is_string($path) ? $path : '', $durationMs);
        }
    }

    /**
     * @param  list<mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->inner->{$method}(...$arguments);
    }
}
