<?php

namespace Observability\Laravel\Watchers;

use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Observability\Laravel\Client;
use Observability\Laravel\IgnoreMatcher;
use Observability\Laravel\TraceContext;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class WebhookWatcher
{
    /** @var list<string> */
    private const DEFAULT_PATHS = [
        'webhooks',
        'webhooks/*',
        'webhook',
        'webhook/*',
        '*/webhooks',
        '*/webhooks/*',
        '*/webhook',
        '*/webhook/*',
    ];

    public function __construct(
        private readonly Client $client,
        private readonly TraceContext $traceContext,
    ) {}

    public function register(): void
    {
        Event::listen(RequestHandled::class, function (RequestHandled $event): void {
            $this->capture($event->request, $event->response);
        });
    }

    private function capture(Request $request, Response $response): void
    {
        if (! (bool) config('observability.collectors.webhook', true)) {
            return;
        }

        $path = ltrim($request->path(), '/');

        if ($path === '' || ! IgnoreMatcher::matches($path, $this->paths())) {
            return;
        }

        if (IgnoreMatcher::matches($path, [
            'api/v1/config*',
            'api/v1/ingest*',
            'api/v1/deployments*',
        ])) {
            return;
        }

        $status = $response->getStatusCode();
        $outcome = match (true) {
            $status >= 500 => 'failed',
            $status >= 400 => 'rejected',
            default => 'accepted',
        };

        try {
            $this->client->send([[
                'type' => 'webhook',
                'occurred_at' => now()->toIso8601String(),
                'trace_id' => $this->traceContext->get(),
                'payload' => [
                    'name' => $this->name($request),
                    'path' => mb_substr($path, 0, 2048),
                    'http_status' => $status,
                    'outcome' => $outcome,
                    'duration_ms' => $this->durationMs($request),
                ],
            ]]);
        } catch (Throwable) {
            // Monitoring must never break the host application.
        }
    }

    /**
     * @return list<string>
     */
    private function paths(): array
    {
        $configured = config('observability.webhooks.paths', self::DEFAULT_PATHS);

        if (! is_array($configured)) {
            return self::DEFAULT_PATHS;
        }

        return IgnoreMatcher::normalizeList($configured);
    }

    private function name(Request $request): string
    {
        $route = $request->route();
        $name = is_object($route) && method_exists($route, 'getName') ? $route->getName() : null;

        if (! is_string($name) || $name === '') {
            return 'webhook';
        }

        return mb_substr($name, 0, 255);
    }

    private function durationMs(Request $request): ?int
    {
        $started = $request->server('REQUEST_TIME_FLOAT');

        if (! is_float($started) && ! is_int($started)) {
            return null;
        }

        return max(0, (int) round((microtime(true) - (float) $started) * 1000));
    }
}
