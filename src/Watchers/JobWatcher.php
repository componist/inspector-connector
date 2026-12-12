<?php

namespace Observability\Laravel\Watchers;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Observability\Laravel\BreadcrumbBuffer;
use Observability\Laravel\Client;
use Throwable;

final class JobWatcher
{
    /** @var array<string, float> */
    private array $startedAt = [];

    public function __construct(
        private readonly Client $client,
        private readonly ?BreadcrumbBuffer $breadcrumbs = null,
    ) {}

    public function register(): void
    {
        Event::listen(JobProcessing::class, function (JobProcessing $event): void {
            $key = $this->jobKey($event->job);
            $this->startedAt[$key] = microtime(true);

            $jobName = $event->job->resolveName();

            try {
                if ((bool) config('observability.exceptions.breadcrumbs', true)) {
                    $this->breadcrumbs?->clear();
                    $this->breadcrumbs?->leave(
                        'job',
                        'Processing '.$jobName,
                        'queue',
                        [
                            'queue' => (string) $event->job->getQueue(),
                            'connection' => (string) $event->connectionName,
                            'attempts' => $event->job->attempts(),
                        ],
                    );
                }
            } catch (Throwable) {
                // Breadcrumbs must never break job instrumentation.
            }

            $this->send([
                'type' => 'job',
                'occurred_at' => now()->toIso8601String(),
                'payload' => [
                    'job_uuid' => $this->nullableJobUuid($event->job),
                    'job_name' => $jobName,
                    'queue' => $event->job->getQueue(),
                    'connection' => $event->connectionName,
                    'status' => 'processing',
                    'attempts' => $event->job->attempts(),
                ],
            ]);
        });

        Event::listen(JobProcessed::class, function (JobProcessed $event): void {
            $this->send([
                'type' => 'job',
                'occurred_at' => now()->toIso8601String(),
                'payload' => [
                    'job_uuid' => $this->nullableJobUuid($event->job),
                    'job_name' => $event->job->resolveName(),
                    'queue' => $event->job->getQueue(),
                    'connection' => $event->connectionName,
                    'status' => 'processed',
                    'attempts' => $event->job->attempts(),
                    'duration_ms' => $this->resolveDurationMs($event->job, $event->duration ?? null),
                ],
            ]);
        });

        Event::listen(JobFailed::class, function (JobFailed $event): void {
            $this->send([
                'type' => 'job',
                'occurred_at' => now()->toIso8601String(),
                'payload' => [
                    'job_uuid' => $this->nullableJobUuid($event->job),
                    'job_name' => $event->job->resolveName(),
                    'queue' => $event->job->getQueue(),
                    'connection' => $event->connectionName,
                    'status' => 'failed',
                    'attempts' => $event->job->attempts(),
                    'duration_ms' => $this->resolveDurationMs($event->job),
                    'exception_message' => $event->exception->getMessage(),
                ],
            ]);
        });
    }

    private function nullableJobUuid(Job $job): ?string
    {
        $uuid = $job->uuid();

        return is_string($uuid) && $uuid !== '' ? $uuid : null;
    }

    private function jobKey(Job $job): string
    {
        $uuid = $this->nullableJobUuid($job);
        if ($uuid !== null) {
            return $uuid;
        }

        $jobId = $job->getJobId();
        if (is_string($jobId) && $jobId !== '') {
            return $jobId;
        }

        if (is_int($jobId) || is_float($jobId)) {
            return (string) $jobId;
        }

        return 'obj-'.spl_object_id($job);
    }

    private function resolveDurationMs(Job $job, mixed $eventDuration = null): ?int
    {
        $key = $this->jobKey($job);
        $started = $this->startedAt[$key] ?? null;
        unset($this->startedAt[$key]);

        if (is_int($eventDuration) || is_float($eventDuration)) {
            return max(0, (int) round($eventDuration));
        }

        if ($started === null) {
            return null;
        }

        return max(0, (int) round((microtime(true) - $started) * 1000));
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
