<?php

namespace Observability\Laravel\Watchers;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Observability\Laravel\BreadcrumbBuffer;
use Observability\Laravel\Client;
use Observability\Laravel\Database\ExplainSqlGuard;
use Observability\Laravel\Database\SlowQueryPlanBuffer;
use Observability\Laravel\IgnoreMatcher;
use Observability\Laravel\TraceContext;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class RequestWatcher
{
    /** @var list<array{sql: string, connection: string, duration_ms: float}> */
    private array $queries = [];

    private ?float $startedAt = null;

    private ?string $traceId = null;

    public function __construct(
        private readonly Client $client,
        private readonly TraceContext $traceContext,
        private readonly CacheWatcher $cacheWatcher,
        private readonly ViewWatcher $viewWatcher,
        private readonly SlowQueryPlanBuffer $slowQueryPlanBuffer,
        private readonly ?BreadcrumbBuffer $breadcrumbs = null,
    ) {}

    public function register(): void
    {
        $this->startedAt = microtime(true);
        $this->traceId = str_replace('-', '', (string) Str::uuid());
        $this->traceContext->set($this->traceId);
        $this->breadcrumbs?->clear();

        try {
            if (
                (bool) config('observability.exceptions.breadcrumbs', true)
                && $this->appRequest() !== null
            ) {
                $request = $this->appRequest();
                $method = strtoupper($request->method());
                $path = '/'.ltrim($request->path(), '/');
                $this->breadcrumbs?->leave(
                    'navigation',
                    $method.' '.$path,
                    'http',
                    ['method' => $method, 'path' => $path],
                );
            }
        } catch (Throwable) {
            // Breadcrumbs must never break request instrumentation.
        }

        DB::listen(function (QueryExecuted $event): void {
            if (! (bool) config('observability.collectors.queries', true)) {
                return;
            }

            $durationMs = (float) $event->time;
            $this->queries[] = [
                'sql' => $event->sql,
                'connection' => $event->connectionName,
                'duration_ms' => $durationMs,
            ];

            try {
                if ((bool) config('observability.exceptions.breadcrumbs', true)) {
                    $sql = mb_substr((string) $event->sql, 0, 200);
                    $this->breadcrumbs?->leave(
                        'query',
                        $sql,
                        'db',
                        [
                            'connection' => (string) $event->connectionName,
                            'duration_ms' => (int) round($durationMs),
                        ],
                    );
                }
            } catch (Throwable) {
                // Breadcrumbs must never break query instrumentation.
            }

            if ((bool) config('observability.collectors.db_query_plans', false)) {
                $threshold = (float) config('observability.slow_query_ms', 100);
                if ($durationMs >= $threshold && ExplainSqlGuard::isSafe($event->sql)) {
                    $fingerprint = hash('sha256', $event->sql);
                    $this->slowQueryPlanBuffer->push(
                        $event->sql,
                        (string) $event->connectionName,
                        $fingerprint,
                        $durationMs,
                    );
                }
            }
        });

        Event::listen(RequestHandled::class, function (RequestHandled $event): void {
            $this->flush($event->request, $event->response);
        });
    }

    private function appRequest(): ?Request
    {
        try {
            if (! function_exists('request')) {
                return null;
            }

            $request = request();

            return $request instanceof Request ? $request : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function flush(Request $request, Response $response): void
    {
        $path = ltrim($request->path(), '/');
        $ignorePaths = config('observability.ignore.paths', []);
        $patterns = is_array($ignorePaths) ? IgnoreMatcher::normalizeList($ignorePaths) : [];

        // Built-in self-protection for platform APIs (also shipped via remote ignore).
        $patterns = IgnoreMatcher::union($patterns, [
            'api/v1/config*',
            'api/v1/ingest*',
            'api/v1/deployments*',
        ]);

        if (IgnoreMatcher::matches($path, $patterns)) {
            $this->traceContext->clear();

            return;
        }

        if (
            ! (bool) config('observability.collectors.http', true)
            && $this->queries === []
            && ! (bool) config('observability.collectors.cache', true)
            && ! (bool) config('observability.collectors.middleware', true)
            && ! (bool) config('observability.collectors.views', true)
        ) {
            return;
        }

        $durationMs = (int) round(((microtime(true) - ($this->startedAt ?? microtime(true))) * 1000));
        $events = [];

        if ((bool) config('observability.collectors.http', true)) {
            $events[] = [
                'type' => 'http',
                'occurred_at' => now()->toIso8601String(),
                'trace_id' => $this->traceId,
                'payload' => [
                    'method' => $request->method(),
                    'path' => '/'.ltrim($request->path(), '/'),
                    'status_code' => $response->getStatusCode(),
                    'duration_ms' => $durationMs,
                    'memory_peak_bytes' => memory_get_peak_usage(true),
                ],
            ];
        }

        if ((bool) config('observability.collectors.middleware', true)) {
            $middleware = $request->route()?->gatherMiddleware() ?? [];
            foreach ($middleware as $name) {
                if (! is_string($name) || $name === '') {
                    continue;
                }

                $events[] = [
                    'type' => 'span',
                    'occurred_at' => now()->toIso8601String(),
                    'trace_id' => $this->traceId,
                    'payload' => [
                        'name' => $name,
                        'kind' => 'middleware',
                        'duration_ms' => 0,
                    ],
                ];
            }
        }

        if ((bool) config('observability.collectors.queries', true)) {
            foreach ($this->queries as $query) {
                $events[] = [
                    'type' => 'query',
                    'occurred_at' => now()->toIso8601String(),
                    'trace_id' => $this->traceId,
                    'payload' => [
                        'sql' => $query['sql'],
                        'connection' => $query['connection'],
                        'duration_ms' => (int) round($query['duration_ms']),
                    ],
                ];
            }
        }

        $events = [...$events, ...$this->cacheWatcher->drain(), ...$this->viewWatcher->drain()];

        if ($events === []) {
            $this->traceContext->clear();

            return;
        }

        try {
            $this->client->send($events, $this->traceId);
        } catch (Throwable) {
            // Monitoring must never break the host application.
        } finally {
            $this->traceContext->clear();
        }
    }
}
