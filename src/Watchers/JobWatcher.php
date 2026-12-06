<?php

namespace Observability\Laravel\Watchers;

use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use Observability\Laravel\Client;
use Throwable;

final class JobWatcher
{
    public function __construct(
        private readonly Client $client,
    ) {}

    public function register(): void
    {
        Event::listen(JobProcessed::class, function (JobProcessed $event): void {
            $this->send([
                'type' => 'job',
                'occurred_at' => now()->toIso8601String(),
                'payload' => [
                    'job_name' => $event->job->resolveName(),
                    'queue' => $event->job->getQueue(),
                    'connection' => $event->connectionName,
                    'status' => 'processed',
                    'attempts' => $event->job->attempts(),
                ],
            ]);
        });

        Event::listen(JobFailed::class, function (JobFailed $event): void {
            $this->send([
                'type' => 'job',
                'occurred_at' => now()->toIso8601String(),
                'payload' => [
                    'job_name' => $event->job->resolveName(),
                    'queue' => $event->job->getQueue(),
                    'connection' => $event->connectionName,
                    'status' => 'failed',
                    'attempts' => $event->job->attempts(),
                    'exception_message' => $event->exception->getMessage(),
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
}
