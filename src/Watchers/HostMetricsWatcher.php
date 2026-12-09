<?php

namespace Observability\Laravel\Watchers;

use Illuminate\Console\Scheduling\Schedule;
use Observability\Laravel\Client;
use Observability\Laravel\Host\Contracts\HostSnapshotSection;
use Observability\Laravel\Host\Sections\DatabaseSection;
use Observability\Laravel\Host\Sections\DockerSection;
use Observability\Laravel\Host\Sections\NginxSection;
use Observability\Laravel\Host\Sections\PhpFpmSection;
use Observability\Laravel\Host\Sections\ProcessesSection;
use Observability\Laravel\Host\Sections\RedisSection;
use Observability\Laravel\Host\Sections\ResourcesSection;
use Throwable;

final class HostMetricsWatcher
{
    /** @var list<HostSnapshotSection> */
    private array $sections;

    /**
     * @param  list<HostSnapshotSection>|null  $sections
     */
    public function __construct(
        private readonly Client $client,
        ?array $sections = null,
    ) {
        $this->sections = $sections ?? [
            new ResourcesSection,
            new ProcessesSection,
            new PhpFpmSection,
            new NginxSection,
            new RedisSection,
            new DatabaseSection,
            new DockerSection,
        ];
    }

    public function register(): void
    {
        app()->booted(function (): void {
            try {
                /** @var Schedule $schedule */
                $schedule = app(Schedule::class);
                $schedule->call(fn () => $this->collectAndSend())
                    ->everyMinute()
                    ->name('observability-host-metrics')
                    ->withoutOverlapping(2);
            } catch (Throwable) {
                // Scheduling must never break boot.
            }
        });
    }

    public function collectAndSend(): void
    {
        try {
            $hostname = gethostname() ?: 'unknown-host';
            $resources = null;
            $services = [];

            foreach ($this->sections as $section) {
                try {
                    $data = $section->collect();
                } catch (Throwable) {
                    $data = null;
                }

                if ($data === null) {
                    continue;
                }

                if ($section->key() === 'resources') {
                    $resources = $data;
                } else {
                    $services[$section->key()] = $data;
                }
            }

            $instanceId = config('observability.instance_id');
            $hostPayload = [
                'hostname' => $hostname,
                'php_version' => PHP_VERSION,
                'os' => PHP_OS,
                'os_family' => PHP_OS_FAMILY,
                'laravel_version' => app()->version(),
                'instance_id' => is_string($instanceId) && $instanceId !== '' ? $instanceId : null,
                'collected_at' => now()->toIso8601String(),
            ];

            if (is_array($resources)) {
                $hostPayload = [...$hostPayload, ...$resources];
            }

            $events = [[
                'type' => 'host',
                'occurred_at' => now()->toIso8601String(),
                'payload' => $hostPayload,
            ]];

            if ($services !== []) {
                $events[] = [
                    'type' => 'host_service',
                    'occurred_at' => now()->toIso8601String(),
                    'payload' => [
                        'hostname' => $hostname,
                        ...$services,
                    ],
                ];
            }

            $this->client->send($events);
            $this->client->flush();
        } catch (Throwable) {
            // Monitoring must never break the host application.
        }
    }
}
