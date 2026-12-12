<?php

namespace Observability\Laravel;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;
use Observability\Laravel\Console\TestConnectionCommand;
use Observability\Laravel\Database\DeadlockDetector;
use Observability\Laravel\Database\SlowQueryPlanBuffer;
use Observability\Laravel\Watchers\CacheWatcher;
use Observability\Laravel\Watchers\CommandWatcher;
use Observability\Laravel\Watchers\DatabaseIntelligenceWatcher;
use Observability\Laravel\Watchers\HostMetricsWatcher;
use Observability\Laravel\Watchers\HttpClientWatcher;
use Observability\Laravel\Watchers\JobWatcher;
use Observability\Laravel\Watchers\ListenerWatcher;
use Observability\Laravel\Watchers\LivewireWatcher;
use Observability\Laravel\Watchers\LogWatcher;
use Observability\Laravel\Watchers\MailWatcher;
use Observability\Laravel\Watchers\NotificationWatcher;
use Observability\Laravel\Watchers\OctaneWatcher;
use Observability\Laravel\Watchers\RequestWatcher;
use Observability\Laravel\Watchers\ScheduleWatcher;
use Observability\Laravel\Watchers\ViewWatcher;
use Observability\Laravel\Watchers\WebhookWatcher;
use Observability\Laravel\Watchers\WebsocketWatcher;
use Throwable;

class ObservabilityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/observability.php', 'observability');

        $this->app->singleton(TraceContext::class);
        $this->app->singleton(BreadcrumbBuffer::class);

        $this->app->singleton(Client::class, function (Application $app): Client {
            $raw = $app->make('config')->get('observability');
            $config = is_array($raw) ? $raw : [];
            $endpoint = $config['endpoint'] ?? 'http://localhost/api/v1/ingest';
            $projectKey = $config['project_key'] ?? '';
            $environment = $config['environment'] ?? 'production';
            $timeout = $config['timeout'] ?? 2.0;

            return new Client(
                $app->make(HttpFactory::class),
                is_string($endpoint) ? $endpoint : 'http://localhost/api/v1/ingest',
                is_string($projectKey) ? $projectKey : '',
                is_string($environment) ? $environment : 'production',
                is_float($timeout) || is_int($timeout) ? (float) $timeout : 2.0,
                // Console/queue workers have no HTTP response cycle; flush per send.
                // Web requests buffer until process terminating for non-blocking responses.
                $app->runningInConsole(),
                $app->make(TraceContext::class),
            );
        });

        $this->app->singleton(RemoteConfig::class, function (Application $app): RemoteConfig {
            $raw = $app->make('config')->get('observability');
            $config = is_array($raw) ? $raw : [];
            $endpoint = $config['endpoint'] ?? 'http://localhost/api/v1/ingest';
            $projectKey = $config['project_key'] ?? '';
            $environment = $config['environment'] ?? 'production';
            $timeout = $config['timeout'] ?? 2.0;
            $remoteConfig = is_array($config['remote_config'] ?? null) ? $config['remote_config'] : [];
            $cacheSeconds = $remoteConfig['cache_seconds'] ?? 60;

            return new RemoteConfig(
                $app->make(HttpFactory::class),
                $app->make(CacheRepository::class),
                is_string($endpoint) ? $endpoint : 'http://localhost/api/v1/ingest',
                is_string($projectKey) ? $projectKey : '',
                is_string($environment) ? $environment : 'production',
                is_float($timeout) || is_int($timeout) ? (float) $timeout : 2.0,
                is_int($cacheSeconds) ? $cacheSeconds : 60,
            );
        });

        $this->app->singleton(CodeContextReader::class, function (Application $app): CodeContextReader {
            $raw = $app->make('config')->get('observability.exceptions');
            $exceptions = is_array($raw) ? $raw : [];
            $radius = $exceptions['source_context_radius'] ?? CodeContextReader::DEFAULT_RADIUS;

            return new CodeContextReader(
                defaultRadius: is_int($radius) ? max(0, $radius) : CodeContextReader::DEFAULT_RADIUS,
            );
        });

        $this->app->singleton(ExceptionReporter::class, function (Application $app): ExceptionReporter {
            $raw = $app->make('config')->get('observability.exceptions');
            $exceptions = is_array($raw) ? $raw : [];
            $enabled = $exceptions['source_context'] ?? true;
            $maxContext = $exceptions['source_context_max_frames'] ?? ExceptionReporter::MAX_CONTEXT_FRAMES;
            $maxStack = $exceptions['max_stack_frames'] ?? ExceptionReporter::MAX_STACK_FRAMES;

            return new ExceptionReporter(
                $app->make(Client::class),
                $app->make(CodeContextReader::class),
                sourceContextEnabled: is_bool($enabled) ? $enabled : (bool) $enabled,
                maxContextFrames: is_int($maxContext) ? $maxContext : ExceptionReporter::MAX_CONTEXT_FRAMES,
                maxStackFrames: is_int($maxStack) ? $maxStack : ExceptionReporter::MAX_STACK_FRAMES,
                traceContext: $app->make(TraceContext::class),
                breadcrumbs: $app->make(BreadcrumbBuffer::class),
            );
        });

        $this->app->singleton(FatalErrorReporter::class, function (Application $app): FatalErrorReporter {
            return new FatalErrorReporter(
                $app->make(Client::class),
                $app->make(BreadcrumbBuffer::class),
                $app->make(TraceContext::class),
            );
        });

        $this->app->singleton(Observability::class, function (Application $app): Observability {
            return new Observability(
                $app->make(Client::class),
                $app->make(TraceContext::class),
                $app->make(BreadcrumbBuffer::class),
                $app->make(ExceptionReporter::class),
            );
        });

        $this->app->singleton(CacheWatcher::class);
        $this->app->singleton(ViewWatcher::class);
        $this->app->singleton(RequestWatcher::class);
        $this->app->singleton(HttpClientWatcher::class);
        $this->app->singleton(JobWatcher::class);
        $this->app->singleton(ScheduleWatcher::class);
        $this->app->singleton(CommandWatcher::class);
        $this->app->singleton(LogWatcher::class);
        $this->app->singleton(MailWatcher::class);
        $this->app->singleton(NotificationWatcher::class);
        $this->app->singleton(ListenerWatcher::class);
        $this->app->singleton(WebhookWatcher::class);
        $this->app->singleton(WebsocketWatcher::class);
        $this->app->singleton(OctaneWatcher::class);
        $this->app->singleton(LivewireWatcher::class);
        $this->app->singleton(HostMetricsWatcher::class);
        $this->app->singleton(SlowQueryPlanBuffer::class);
        $this->app->singleton(DatabaseIntelligenceWatcher::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/observability.php' => config_path('observability.php'),
            ], 'observability-config');

            $this->commands([
                TestConnectionCommand::class,
            ]);
        }

        if (! (bool) config('observability.enabled', true)) {
            return;
        }

        $projectKey = config('observability.project_key');

        if (! is_string($projectKey) || $projectKey === '') {
            return;
        }

        // Platform API routes must not instrument themselves: a self-pointing
        // OBSERVABILITY_ENDPOINT would recurse (remote config / terminating flush)
        // and deadlock PHP-FPM workers.
        if ($this->isPlatformTelemetryRequest()) {
            return;
        }

        $this->app->terminating(function (): void {
            try {
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }

                $this->app->make(Client::class)->flush();
            } catch (Throwable) {
                // Monitoring must never break the host application.
            }
        });

        try {
            $this->app->make(RemoteConfig::class)->apply();
        } catch (Throwable) {
            // Remote config must never prevent the host app from booting.
        }

        if ((bool) config('observability.collectors.exceptions', true)) {
            $this->app->make(ExceptionHandler::class)->reportable(function (Throwable $throwable): void {
                try {
                    // Reportable path: exceptions reached the handler unhandled.
                    $this->app->make(ExceptionReporter::class)->report($throwable, handled: false);
                } catch (Throwable) {
                    // Exception reporting must never break the host handler chain.
                }

                try {
                    if (
                        (bool) config('observability.collectors.db_deadlocks', true)
                        && DeadlockDetector::matches($throwable)
                    ) {
                        $details = DeadlockDetector::details($throwable);
                        $this->app->make(Client::class)->send([[
                            'type' => 'db.deadlock',
                            'occurred_at' => now()->toIso8601String(),
                            'force_sample' => true,
                            'payload' => [
                                'connection' => 'default',
                                ...$details,
                            ],
                        ]]);
                    }
                } catch (Throwable) {
                    // Deadlock reporting must never break the host handler chain.
                }
            });

            if ((bool) config('observability.exceptions.fatal_errors', true)) {
                try {
                    $this->app->make(FatalErrorReporter::class)->register();
                } catch (Throwable) {
                    // Fatal registration must never break boot.
                }
            }
        }

        if ((bool) config('observability.collectors.cache', true)) {
            $this->app->make(CacheWatcher::class)->register();
        }

        if ((bool) config('observability.collectors.views', true)) {
            $this->app->make(ViewWatcher::class)->register();
        }

        if (
            (bool) config('observability.collectors.http', true)
            || (bool) config('observability.collectors.queries', true)
            || (bool) config('observability.collectors.cache', true)
            || (bool) config('observability.collectors.middleware', true)
            || (bool) config('observability.collectors.views', true)
        ) {
            if (! $this->app->runningInConsole()) {
                $this->app->make(RequestWatcher::class)->register();
            }
        }

        if ((bool) config('observability.collectors.external_http', true)) {
            $this->app->make(HttpClientWatcher::class)->register();
        }

        if ((bool) config('observability.collectors.jobs', true)) {
            $this->app->make(JobWatcher::class)->register();
        }

        if ((bool) config('observability.collectors.scheduler', true)) {
            $this->app->make(ScheduleWatcher::class)->register();
        }

        if ((bool) config('observability.collectors.commands', true)) {
            $this->app->make(CommandWatcher::class)->register();
        }

        if ((bool) config('observability.collectors.logs', true)) {
            $this->app->make(LogWatcher::class)->register();
        }

        if ((bool) config('observability.collectors.mail', true)) {
            $this->app->make(MailWatcher::class)->register();
        }

        if ((bool) config('observability.collectors.notification', true)) {
            $this->app->make(NotificationWatcher::class)->register();
        }

        if ((bool) config('observability.collectors.listener', true)) {
            $this->app->make(ListenerWatcher::class)->register();
        }

        if (! $this->app->runningInConsole() && (bool) config('observability.collectors.webhook', true)) {
            $this->app->make(WebhookWatcher::class)->register();
        }

        if ((bool) config('observability.collectors.websocket', true)) {
            $this->app->make(WebsocketWatcher::class)->register();
        }

        if ((bool) config('observability.collectors.octane', true)) {
            $this->app->make(OctaneWatcher::class)->register();
        }

        if ((bool) config('observability.collectors.livewire', true)) {
            $this->app->make(LivewireWatcher::class)->register();
        }

        if ((bool) config('observability.collectors.host', true)) {
            $this->app->make(HostMetricsWatcher::class)->register();
        }

        if (
            (bool) config('observability.collectors.db_locks', true)
            || (bool) config('observability.collectors.db_connections', true)
            || (bool) config('observability.collectors.db_replication', true)
            || (bool) config('observability.collectors.db_table_stats', false)
            || (bool) config('observability.collectors.db_query_plans', false)
            || (bool) config('observability.collectors.db_schema', false)
        ) {
            $this->app->make(DatabaseIntelligenceWatcher::class)->register();
        }
    }

    private function isPlatformTelemetryRequest(): bool
    {
        if ($this->app->runningInConsole() || ! $this->app->bound('request')) {
            return false;
        }

        $path = $this->app->make('request')->path();

        return IgnoreMatcher::matches($path, [
            'api/v1/config*',
            'api/v1/ingest*',
            'api/v1/deployments*',
        ]);
    }
}
