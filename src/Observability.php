<?php

namespace Observability\Laravel;

use Illuminate\Support\Str;
use Throwable;

final class Observability
{
    public function __construct(
        private readonly Client $client,
        private readonly TraceContext $traceContext,
        private readonly ?BreadcrumbBuffer $breadcrumbs = null,
        private readonly ?ExceptionReporter $exceptions = null,
    ) {}

    /**
     * Leave a trail event attached to the next exception report (APM-045).
     *
     * @param  array<string, mixed>  $data
     */
    public function leaveBreadcrumb(
        string $message,
        string $type = 'default',
        string $category = 'manual',
        array $data = [],
    ): void {
        try {
            $this->breadcrumbs?->leave($type, $message, $category, $data);
        } catch (Throwable) {
            // Monitoring must never break the host application.
        }
    }

    /**
     * Report a caught exception as handled (or unhandled when $handled=false).
     */
    public function report(Throwable $throwable, bool $handled = true): void
    {
        try {
            $this->exceptions?->report($throwable, $handled);
        } catch (Throwable) {
            // Monitoring must never break the host application.
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function track(string $name, array $attributes = []): void
    {
        try {
            $this->client->send([
                [
                    'type' => 'business',
                    'occurred_at' => now()->toIso8601String(),
                    'trace_id' => $this->traceContext->get(),
                    'payload' => [
                        'name' => $name,
                        'properties' => $attributes,
                    ],
                ],
            ], $this->traceContext->get());
        } catch (Throwable) {
            // Monitoring must never break the host application.
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function customSpanEvent(string $name, array $attributes = []): void
    {
        try {
            $this->client->send([
                [
                    'type' => 'custom',
                    'occurred_at' => now()->toIso8601String(),
                    'trace_id' => $this->traceContext->get(),
                    'payload' => [
                        'name' => $name,
                        'kind' => 'custom',
                        'duration_ms' => 0,
                        'attributes' => $attributes,
                    ],
                ],
            ], $this->traceContext->get());
        } catch (Throwable) {
            // Monitoring must never break the host application.
        }
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @param  array<string, mixed>  $attributes
     * @return TReturn
     */
    public function span(string $name, callable $callback, array $attributes = [], string $kind = 'internal'): mixed
    {
        $started = microtime(true);
        $spanId = substr(str_replace('-', '', (string) Str::uuid()), 0, 16);

        try {
            return $callback();
        } finally {
            $durationMs = (int) round((microtime(true) - $started) * 1000);

            try {
                $this->client->send([
                    [
                        'type' => 'span',
                        'occurred_at' => now()->toIso8601String(),
                        'trace_id' => $this->traceContext->get(),
                        'span_id' => $spanId,
                        'payload' => [
                            'name' => $name,
                            'kind' => $kind,
                            'duration_ms' => $durationMs,
                            'attributes' => $attributes,
                        ],
                    ],
                ], $this->traceContext->get());
            } catch (Throwable) {
                // Monitoring must never break the host application.
            }
        }
    }
}
