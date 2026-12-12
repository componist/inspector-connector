<?php

namespace Observability\Laravel;

use Observability\Laravel\Contracts\TelemetryTransport;
use Throwable;

/**
 * Captures PHP fatal errors and OOM via shutdown (APM-047).
 * Reserves a memory pad so OOM still has room for a minimal report.
 */
final class FatalErrorReporter
{
    /** @var list<int> */
    private const FATAL_TYPES = [
        E_ERROR,
        E_PARSE,
        E_CORE_ERROR,
        E_COMPILE_ERROR,
        E_USER_ERROR,
    ];

    private ?string $memoryPad = null;

    private bool $registered = false;

    private bool $reported = false;

    public function __construct(
        private readonly TelemetryTransport $client,
        private readonly ?BreadcrumbBuffer $breadcrumbs = null,
        private readonly ?TraceContext $traceContext = null,
        private readonly int $memoryPadBytes = 262_144,
    ) {}

    public function register(): void
    {
        if ($this->registered) {
            return;
        }

        $this->registered = true;
        $this->memoryPad = str_repeat('x', max(16_384, $this->memoryPadBytes));

        register_shutdown_function(function (): void {
            $this->handleShutdown();
        });
    }

    /**
     * @param  array{type: int, message: string, file: string, line: int}|null  $error
     */
    public function reportFromLastError(?array $error = null): bool
    {
        $error ??= error_get_last();

        if ($error === null || $this->reported) {
            return false;
        }

        if (! in_array($error['type'], self::FATAL_TYPES, true)) {
            return false;
        }

        $this->reported = true;
        $this->memoryPad = null;

        try {
            $message = (string) ($error['message'] ?? 'Fatal error');
            $oom = $this->isOutOfMemory($message);
            $file = isset($error['file']) && is_string($error['file']) ? $error['file'] : null;
            $line = isset($error['line']) && is_int($error['line']) ? $error['line'] : null;

            $this->traceContext?->forceSample();
            $traceId = $this->traceContext?->get();

            $payload = [
                'class' => 'Error',
                'message' => $this->clipMessage($message),
                'file' => $file,
                'line' => $line,
                'code' => (int) ($error['type'] ?? 0),
                'stacktrace' => $this->minimalStack($file, $line),
                'handled' => false,
                'fatal' => true,
                'oom' => $oom,
                'php_version' => PHP_VERSION,
                'hostname' => gethostname() ?: null,
            ];

            $crumbs = $this->breadcrumbs?->all() ?? [];

            if ($crumbs !== []) {
                $payload['breadcrumbs'] = $crumbs;
            }

            $event = [
                'type' => 'exception',
                'occurred_at' => gmdate('c'),
                'force_sample' => true,
                'payload' => $payload,
            ];

            if ($traceId !== null && $traceId !== '') {
                $event['trace_id'] = $traceId;
            }

            $this->client->send([$event], $traceId);

            if ($this->client instanceof Client) {
                $this->client->flush();
            }

            $this->breadcrumbs?->clear();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function handleShutdown(): void
    {
        try {
            $this->reportFromLastError();
        } catch (Throwable) {
            // Monitoring must never break shutdown.
        }
    }

    private function isOutOfMemory(string $message): bool
    {
        $lower = strtolower($message);

        return str_contains($lower, 'allowed memory size')
            || str_contains($lower, 'out of memory')
            || str_contains($lower, 'memory exhausted');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function minimalStack(?string $file, ?int $line): array
    {
        return [[
            'file' => $file,
            'line' => $line,
            'function' => null,
            'class' => 'Error',
        ]];
    }

    private function clipMessage(string $message): string
    {
        $max = 4000;

        if (strlen($message) <= $max) {
            return $message;
        }

        return substr($message, 0, $max).'…';
    }
}
