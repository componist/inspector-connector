<?php

namespace Observability\Laravel\Watchers;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Observability\Laravel\BreadcrumbBuffer;
use Observability\Laravel\Client;
use Observability\Laravel\TraceContext;
use Throwable;

final class LogWatcher
{
    /** @var array<string, int> */
    private const LEVEL_RANK = [
        'debug' => 100,
        'info' => 200,
        'notice' => 250,
        'warning' => 300,
        'error' => 400,
        'critical' => 500,
        'alert' => 550,
        'emergency' => 600,
    ];

    public function __construct(
        private readonly Client $client,
        private readonly TraceContext $traceContext,
        private readonly ?BreadcrumbBuffer $breadcrumbs = null,
    ) {}

    public function register(): void
    {
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            if (! (bool) config('observability.collectors.logs', true)) {
                return;
            }

            $level = strtolower((string) $event->level);

            if (! $this->passesMinLevel($level)) {
                return;
            }

            $context = $this->sanitizeContext($event->context);
            $message = mb_substr((string) $event->message, 0, 4000);

            try {
                if ((bool) config('observability.exceptions.breadcrumbs', true)) {
                    $this->breadcrumbs?->leave(
                        'log',
                        '['.$level.'] '.$message,
                        'log',
                        ['level' => $level],
                    );
                }
            } catch (Throwable) {
                // Breadcrumbs must never break log instrumentation.
            }

            try {
                $this->client->send([[
                    'type' => 'log',
                    'occurred_at' => now()->toIso8601String(),
                    'trace_id' => $this->traceContext->get(),
                    'payload' => [
                        'level' => $level,
                        'message' => $message,
                        'channel' => $this->channelFromContext($context),
                        'context' => $context,
                    ],
                ]]);
            } catch (Throwable) {
                // Monitoring must never break the host application.
            }
        });
    }

    private function passesMinLevel(string $level): bool
    {
        $min = strtolower((string) config('observability.log_min_level', 'info'));
        $minRank = self::LEVEL_RANK[$min] ?? self::LEVEL_RANK['info'];
        $levelRank = self::LEVEL_RANK[$level] ?? self::LEVEL_RANK['info'];

        return $levelRank >= $minRank;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function sanitizeContext(array $context): array
    {
        unset($context['exception']);

        $encoded = json_encode($context);

        if ($encoded !== false && strlen($encoded) > 4000) {
            return ['_truncated' => true];
        }

        return $context;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function channelFromContext(array $context): ?string
    {
        $channel = $context['channel'] ?? null;

        return is_string($channel) && $channel !== '' ? mb_substr($channel, 0, 64) : null;
    }
}
