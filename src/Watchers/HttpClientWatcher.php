<?php

namespace Observability\Laravel\Watchers;

use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\Event;
use Observability\Laravel\BreadcrumbBuffer;
use Observability\Laravel\Client;
use Observability\Laravel\TraceContext;
use Throwable;

final class HttpClientWatcher
{
    public function __construct(
        private readonly Client $client,
        private readonly TraceContext $traceContext,
        private readonly ?BreadcrumbBuffer $breadcrumbs = null,
    ) {}

    public function register(): void
    {
        Event::listen(ResponseReceived::class, function (ResponseReceived $event): void {
            if (! (bool) config('observability.collectors.external_http', true)) {
                return;
            }

            $url = (string) $event->request->url();

            if ($this->isObservabilityEndpoint($url)) {
                return;
            }

            $transferStats = $event->response->transferStats;
            $durationMs = $transferStats !== null
                ? (int) round(((float) $transferStats->getTransferTime()) * 1000)
                : 0;
            $method = $event->request->method();
            $status = $event->response->status();

            try {
                if ((bool) config('observability.exceptions.breadcrumbs', true)) {
                    $this->breadcrumbs?->leave(
                        'http',
                        strtoupper($method).' '.$url.', '.$status,
                        'http',
                        [
                            'method' => $method,
                            'status_code' => $status,
                            'duration_ms' => $durationMs,
                        ],
                    );
                }
            } catch (Throwable) {
                // Breadcrumbs must never break HTTP client instrumentation.
            }

            $this->send([
                'type' => 'external_http',
                'occurred_at' => now()->toIso8601String(),
                'trace_id' => $this->traceContext->get(),
                'payload' => [
                    'method' => $method,
                    'url' => $url,
                    'host' => parse_url($url, PHP_URL_HOST) ?: null,
                    'status_code' => $status,
                    'duration_ms' => $durationMs,
                    'failed' => $event->response->serverError(),
                ],
            ]);
        });

        Event::listen(ConnectionFailed::class, function (ConnectionFailed $event): void {
            if (! (bool) config('observability.collectors.external_http', true)) {
                return;
            }

            $url = (string) $event->request->url();

            if ($this->isObservabilityEndpoint($url)) {
                return;
            }

            $this->send([
                'type' => 'external_http',
                'occurred_at' => now()->toIso8601String(),
                'trace_id' => $this->traceContext->get(),
                'payload' => [
                    'method' => $event->request->method(),
                    'url' => $url,
                    'host' => parse_url($url, PHP_URL_HOST) ?: null,
                    'status_code' => null,
                    'duration_ms' => 0,
                    'failed' => true,
                    'error_message' => $event->exception->getMessage(),
                ],
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function send(array $event): void
    {
        try {
            $this->client->send([$event]);
        } catch (Throwable) {
            // Monitoring must never break the host application.
        }
    }

    private function isObservabilityEndpoint(string $url): bool
    {
        $endpoint = (string) config('observability.endpoint', '');

        if ($endpoint === '') {
            return false;
        }

        if (str_starts_with($url, $endpoint)) {
            return true;
        }

        if (str_ends_with($endpoint, '/ingest')) {
            $configUrl = substr($endpoint, 0, -strlen('/ingest')).'/config';

            return str_starts_with($url, $configUrl);
        }

        return false;
    }
}
