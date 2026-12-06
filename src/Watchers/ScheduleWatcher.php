<?php

namespace Observability\Laravel\Watchers;

use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Support\Facades\Event;
use Observability\Laravel\Client;
use Throwable;

final class ScheduleWatcher
{
    public function __construct(
        private readonly Client $client,
    ) {}

    public function register(): void
    {
        Event::listen(ScheduledTaskFinished::class, function (ScheduledTaskFinished $event): void {
            $this->send([
                'type' => 'scheduler',
                'occurred_at' => now()->toIso8601String(),
                'payload' => [
                    'command' => $this->taskName($event->task),
                    'expression' => $event->task->expression,
                    'status' => 'finished',
                    'duration_ms' => (int) round($event->runtime * 1000),
                ],
            ]);
        });

        Event::listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event): void {
            $this->send([
                'type' => 'scheduler',
                'occurred_at' => now()->toIso8601String(),
                'payload' => [
                    'command' => $this->taskName($event->task),
                    'expression' => $event->task->expression,
                    'status' => 'failed',
                    'duration_ms' => $event->runtime !== null ? (int) round($event->runtime * 1000) : null,
                    'exception_message' => $event->exception->getMessage(),
                ],
            ]);
        });
    }

    private function taskName(ScheduledEvent $task): string
    {
        if (is_string($task->description) && $task->description !== '') {
            return $task->description;
        }

        if (is_string($task->command) && $task->command !== '') {
            return $task->command;
        }

        return 'scheduled-task';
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
