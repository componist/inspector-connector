<?php

namespace Observability\Laravel;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Observability\Laravel\Contracts\TelemetryTransport;
use Throwable;

final class Client implements TelemetryTransport
{
    /** @var list<array<string, mixed>> */
    private array $buffer = [];

    private ?string $bufferedIdempotencyKey = null;

    private bool $flushing = false;

    public function __construct(
        private readonly HttpFactory $http,
        private readonly string $endpoint,
        private readonly string $projectKey,
        private readonly string $environment,
        private readonly float $timeout,
        private readonly bool $flushEagerly = false,
        private readonly ?TraceContext $traceContext = null,
    ) {}

    /**
     * Queue events for a non-blocking flush (web: process terminating; console: eager).
     *
     * @param  list<array<string, mixed>>  $events
     */
    public function send(array $events, ?string $idempotencyKey = null): void
    {
        if ($events === [] || $this->projectKey === '') {
            return;
        }

        $key = $idempotencyKey ?? $this->bufferedIdempotencyKey ?? (string) Str::uuid();
        $kept = $this->applySampling($events, $key);

        if ($kept === []) {
            return;
        }

        $this->bufferedIdempotencyKey ??= $key;

        foreach ($kept as $event) {
            $this->buffer[] = $event;
        }

        if ($this->flushEagerly) {
            $this->flush();
        }
    }

    /**
     * Post all buffered events once. Safe to call repeatedly; failures are swallowed.
     */
    public function flush(): void
    {
        try {
            $this->flushWithResult();
        } catch (Throwable) {
            // Monitoring must never break the host application.
        }
    }

    /**
     * Flush and return the HTTP outcome (used by observability:test).
     *
     * @return array{ok: bool, status: int|null, message: string, sent: int}
     */
    public function flushWithResult(): array
    {
        if ($this->flushing) {
            return [
                'ok' => false,
                'status' => null,
                'message' => 'Flush already in progress.',
                'sent' => 0,
            ];
        }

        if ($this->buffer === [] || $this->projectKey === '') {
            return [
                'ok' => true,
                'status' => null,
                'message' => 'Nothing to send.',
                'sent' => 0,
            ];
        }

        $this->flushing = true;
        $events = $this->buffer;
        $key = $this->bufferedIdempotencyKey ?? (string) Str::uuid();
        $this->buffer = [];
        $this->bufferedIdempotencyKey = null;

        try {
            $response = $this->post($events, $key);
            $status = $response->status();
            $ok = $response->successful();

            return [
                'ok' => $ok,
                'status' => $status,
                'message' => $ok
                    ? 'Ingest accepted.'
                    : 'Ingest rejected: HTTP '.$status,
                'sent' => count($events),
            ];
        } catch (Throwable $exception) {
            return [
                'ok' => false,
                'status' => null,
                'message' => $exception->getMessage() !== ''
                    ? $exception->getMessage()
                    : $exception::class,
                'sent' => 0,
            ];
        } finally {
            $this->flushing = false;
        }
    }

    /**
     * Bypass the buffer and ingest immediately (connection test).
     *
     * @param  list<array<string, mixed>>  $events
     * @return array{ok: bool, status: int|null, message: string, sent: int}
     */
    public function sendNow(array $events, ?string $idempotencyKey = null): array
    {
        if ($events === [] || $this->projectKey === '') {
            return [
                'ok' => false,
                'status' => null,
                'message' => $this->projectKey === ''
                    ? 'Project key is missing.'
                    : 'No events to send.',
                'sent' => 0,
            ];
        }

        $key = $idempotencyKey ?? (string) Str::uuid();
        $kept = $this->applySampling($events, $key);

        if ($kept === []) {
            return [
                'ok' => false,
                'status' => null,
                'message' => 'All events were dropped by sampling.',
                'sent' => 0,
            ];
        }

        try {
            $response = $this->post($kept, $key);
            $status = $response->status();
            $ok = $response->successful();

            return [
                'ok' => $ok,
                'status' => $status,
                'message' => $ok
                    ? 'Ingest accepted.'
                    : 'Ingest rejected: HTTP '.$status,
                'sent' => count($kept),
            ];
        } catch (Throwable $exception) {
            return [
                'ok' => false,
                'status' => null,
                'message' => $exception->getMessage() !== ''
                    ? $exception->getMessage()
                    : $exception::class,
                'sent' => 0,
            ];
        }
    }

    public function pendingCount(): int
    {
        return count($this->buffer);
    }

    public function configUrl(): string
    {
        if (str_ends_with($this->endpoint, '/ingest')) {
            return substr($this->endpoint, 0, -strlen('/ingest')).'/config';
        }

        return rtrim($this->endpoint, '/').'/config';
    }

    public function endpoint(): string
    {
        return $this->endpoint;
    }

    public function projectKeyConfigured(): bool
    {
        return $this->projectKey !== '';
    }

    /**
     * @param  list<array<string, mixed>>  $events
     */
    private function post(array $events, string $idempotencyKey): Response
    {
        return $this->http
            ->timeout($this->timeout)
            ->withToken($this->projectKey)
            ->withHeaders(SdkIdentity::headers())
            ->acceptJson()
            ->asJson()
            ->post($this->endpoint, [
                'schema_version' => '1',
                'environment' => $this->environment,
                'sdk' => SdkIdentity::payload(),
                'sent_at' => now()->toIso8601String(),
                'idempotency_key' => $idempotencyKey,
                'events' => $events,
            ]);
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @return list<array<string, mixed>>
     */
    private function applySampling(array $events, string $idempotencyKey): array
    {
        $sampling = config('observability.sampling');
        $rates = is_array($sampling) ? $sampling : [];
        $normalized = [];
        $routeRates = [];
        $commandRates = [];

        foreach ($rates as $type => $rate) {
            if (! is_string($type)) {
                continue;
            }

            if ($type === 'routes' && is_array($rate)) {
                $routeRates = $this->normalizePatternRates($rate);

                continue;
            }

            if ($type === 'commands' && is_array($rate)) {
                $commandRates = $this->normalizePatternRates($rate);

                continue;
            }

            if (! is_int($rate) && ! is_string($rate)) {
                continue;
            }

            if (! is_numeric($rate)) {
                continue;
            }

            $normalized[$type] = (int) $rate;
        }

        $sampler = new Sampler($this->projectKey, $normalized, $routeRates, $commandRates);
        $forceTrace = $this->traceContext?->shouldForceSample() === true;
        $kept = [];

        foreach ($events as $index => $event) {
            $type = is_string($event['type'] ?? null) ? $event['type'] : '';
            $traceId = isset($event['trace_id']) && is_string($event['trace_id'])
                ? $event['trace_id']
                : null;
            $payload = isset($event['payload']) && is_array($event['payload']) ? $event['payload'] : [];
            $route = isset($payload['path']) && is_string($payload['path']) ? $payload['path'] : null;
            $command = isset($payload['command']) && is_string($payload['command']) ? $payload['command'] : null;
            $forceSample = $forceTrace
                || (bool) ($event['force_sample'] ?? false)
                || $type === 'exception';

            if ($type === '' || $sampler->shouldKeep(
                $type,
                $traceId,
                $idempotencyKey.':'.$index,
                $route,
                $command,
                $forceSample,
            )) {
                if ($forceSample && $type !== '') {
                    $event['force_sample'] = true;
                }

                $kept[] = $event;
            }
        }

        return $kept;
    }

    /**
     * @param  array<mixed, mixed>  $raw
     * @return array<string, int>
     */
    private function normalizePatternRates(array $raw): array
    {
        $normalized = [];

        foreach ($raw as $pattern => $rate) {
            if (! is_string($pattern) || (! is_int($rate) && ! is_string($rate) && ! is_float($rate))) {
                continue;
            }

            if (! is_numeric($rate)) {
                continue;
            }

            $pattern = trim($pattern);

            if ($pattern === '') {
                continue;
            }

            $normalized[$pattern] = max(0, min(100, (int) $rate));
        }

        return $normalized;
    }
}
