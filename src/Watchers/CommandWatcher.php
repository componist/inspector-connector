<?php

namespace Observability\Laravel\Watchers;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use Observability\Laravel\Client;
use Observability\Laravel\IgnoreMatcher;
use Throwable;

final class CommandWatcher
{
    /** @var array<string, float> */
    private array $startedAt = [];

    public function __construct(
        private readonly Client $client,
    ) {}

    public function register(): void
    {
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if ($this->shouldIgnore($event->command)) {
                return;
            }

            $this->startedAt[$event->command] = microtime(true);
        });

        Event::listen(CommandFinished::class, function (CommandFinished $event): void {
            if ($this->shouldIgnore($event->command)) {
                return;
            }

            $started = $this->startedAt[$event->command] ?? microtime(true);
            unset($this->startedAt[$event->command]);

            $durationMs = (int) round((microtime(true) - $started) * 1000);
            $exitCode = $event->exitCode;
            $status = $exitCode === 0 ? 'finished' : 'failed';

            $this->send([
                'type' => 'command',
                'occurred_at' => now()->toIso8601String(),
                'payload' => [
                    'command' => $event->command,
                    'status' => $status,
                    'exit_code' => $exitCode,
                    'duration_ms' => $durationMs,
                ],
            ]);
        });
    }

    private function shouldIgnore(string $command): bool
    {
        $configured = config('observability.ignore.commands', []);
        $patterns = is_array($configured) ? IgnoreMatcher::normalizeList($configured) : [];

        if ($patterns === []) {
            $patterns = [
                'schedule:run',
                'schedule:finish',
                'schedule:work',
                'queue:work',
                'queue:listen',
                'horizon',
                'horizon:work',
                'observability:test',
            ];
        }

        return IgnoreMatcher::matches($command, $patterns);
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
}
