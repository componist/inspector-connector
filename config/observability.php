<?php

$decodeSampleMap = static function (mixed $raw): array {
    if (! is_string($raw) || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);

    if (! is_array($decoded)) {
        return [];
    }

    $normalized = [];

    foreach ($decoded as $pattern => $rate) {
        if (! is_string($pattern) || ! is_numeric($rate)) {
            continue;
        }

        $pattern = trim($pattern);

        if ($pattern === '') {
            continue;
        }

        $normalized[$pattern] = max(0, min(100, (int) $rate));
    }

    return $normalized;
};

return [
    'enabled' => env('OBSERVABILITY_ENABLED', true),
    'endpoint' => env('OBSERVABILITY_ENDPOINT', 'http://localhost/api/v1/ingest'),
    'project_key' => env('OBSERVABILITY_PROJECT_KEY'),
    'environment' => env('OBSERVABILITY_ENVIRONMENT', env('APP_ENV', 'production')),
    'instance_id' => env('OBSERVABILITY_INSTANCE_ID'),
    'timeout' => (float) env('OBSERVABILITY_TIMEOUT', 2.0),
    'remote_config' => [
        'enabled' => (bool) env('OBSERVABILITY_REMOTE_CONFIG', true),
        'cache_seconds' => (int) env('OBSERVABILITY_REMOTE_CONFIG_CACHE', 60),
        'version' => null,
        'profile' => null,
        'capture_mode' => null,
    ],
    'collectors' => [
        'exceptions' => (bool) env('OBSERVABILITY_COLLECT_EXCEPTIONS', true),
        'http' => (bool) env('OBSERVABILITY_COLLECT_HTTP', true),
        'queries' => (bool) env('OBSERVABILITY_COLLECT_QUERIES', true),
        'external_http' => (bool) env('OBSERVABILITY_COLLECT_EXTERNAL_HTTP', true),
        'jobs' => (bool) env('OBSERVABILITY_COLLECT_JOBS', true),
        'scheduler' => (bool) env('OBSERVABILITY_COLLECT_SCHEDULER', true),
        'commands' => (bool) env('OBSERVABILITY_COLLECT_COMMANDS', true),
        'logs' => (bool) env('OBSERVABILITY_COLLECT_LOGS', true),
        'cache' => (bool) env('OBSERVABILITY_COLLECT_CACHE', true),
        'mail' => (bool) env('OBSERVABILITY_COLLECT_MAIL', true),
        'notification' => (bool) env('OBSERVABILITY_COLLECT_NOTIFICATION', true),
        'listener' => (bool) env('OBSERVABILITY_COLLECT_LISTENER', true),
        'webhook' => (bool) env('OBSERVABILITY_COLLECT_WEBHOOK', true),
        'websocket' => (bool) env('OBSERVABILITY_COLLECT_WEBSOCKET', true),
        'octane' => (bool) env('OBSERVABILITY_COLLECT_OCTANE', true),
        'middleware' => (bool) env('OBSERVABILITY_COLLECT_MIDDLEWARE', true),
        'livewire' => (bool) env('OBSERVABILITY_COLLECT_LIVEWIRE', true),
        'views' => (bool) env('OBSERVABILITY_COLLECT_VIEWS', true),
        'host' => (bool) env('OBSERVABILITY_COLLECT_HOST', true),
        'db_deadlocks' => (bool) env('OBSERVABILITY_COLLECT_DB_DEADLOCKS', true),
        'db_locks' => (bool) env('OBSERVABILITY_COLLECT_DB_LOCKS', true),
        'db_connections' => (bool) env('OBSERVABILITY_COLLECT_DB_CONNECTIONS', true),
        'db_replication' => (bool) env('OBSERVABILITY_COLLECT_DB_REPLICATION', true),
        'db_table_stats' => (bool) env('OBSERVABILITY_COLLECT_DB_TABLE_STATS', false),
        'db_query_plans' => (bool) env('OBSERVABILITY_COLLECT_DB_QUERY_PLANS', false),
        'db_schema' => (bool) env('OBSERVABILITY_COLLECT_DB_SCHEMA', false),
    ],
    'database_intelligence' => [
        'table_sample_max_tables' => (int) env('OBSERVABILITY_DB_TABLE_SAMPLE_MAX', 100),
        'query_plan_max_per_hour' => (int) env('OBSERVABILITY_DB_QUERY_PLAN_MAX_PER_HOUR', 30),
    ],
    'host' => [
        'php_fpm_status_url' => env('OBSERVABILITY_PHP_FPM_STATUS_URL'),
        'nginx_status_url' => env('OBSERVABILITY_NGINX_STATUS_URL'),
    ],
    /*
     | Exception source context (Flare-style snippets on stack frames).
     | Attaches pre_context / context_line / post_context for app frames.
     */
    'exceptions' => [
        'source_context' => (bool) env('OBSERVABILITY_EXCEPTION_SOURCE_CONTEXT', true),
        'source_context_radius' => (int) env('OBSERVABILITY_EXCEPTION_SOURCE_RADIUS', 5),
        'source_context_max_frames' => (int) env('OBSERVABILITY_EXCEPTION_SOURCE_MAX_FRAMES', 8),
        'max_stack_frames' => (int) env('OBSERVABILITY_EXCEPTION_MAX_STACK_FRAMES', 60),
        // APM-047: shutdown capture for fatal / OOM (best-effort; true OOM may still be incomplete).
        'fatal_errors' => (bool) env('OBSERVABILITY_EXCEPTION_FATAL_ERRORS', true),
        // APM-045: attach ring-buffer trail to exception payloads.
        'breadcrumbs' => (bool) env('OBSERVABILITY_EXCEPTION_BREADCRUMBS', true),
    ],
    'webhooks' => [
        'paths' => array_values(array_filter(array_map(
            static fn (string $path): string => trim($path),
            explode(',', (string) env(
                'OBSERVABILITY_WEBHOOK_PATHS',
                'webhooks,webhooks/*,webhook,webhook/*,*/webhooks,*/webhooks/*,*/webhook,*/webhook/*',
            )),
        ))),
    ],
    'log_min_level' => env('OBSERVABILITY_LOG_MIN_LEVEL', 'info'),
    // Noise filters (union with RemoteConfig ignore when available). Exceptions still report.
    'ignore' => [
        'paths' => array_values(array_filter(array_map(
            static fn (string $path): string => trim($path),
            explode(',', (string) env('OBSERVABILITY_IGNORE_PATHS', 'up,health,health/*,_boost/*,telescope,telescope/*,horizon,horizon/*,livewire/*,_debugbar,_debugbar/*')),
        ))),
        'commands' => array_values(array_filter(array_map(
            static fn (string $command): string => trim($command),
            explode(',', (string) env(
                'OBSERVABILITY_IGNORE_COMMANDS',
                'schedule:run,schedule:finish,schedule:work,queue:work,queue:listen,horizon,horizon:work,observability:test',
            )),
        ))),
        // DAT-032: framework / first-party cache key noise.
        'cache_keys' => array_values(array_filter(array_map(
            static fn (string $key): string => trim($key),
            explode(',', (string) env(
                'OBSERVABILITY_IGNORE_CACHE_KEYS',
                'illuminate:*,framework/*,framework:*,laravel:*,pulse:*,nightwatch*,nightwatch:*,horizon*,horizon:*,telescope:*,livewire:*,filament:*,boost:*,observability:*,inspector:*',
            )),
        ))),
    ],
    // Platform event types; overridden by RemoteConfig when available.
    // Nested maps sampling.routes / sampling.commands (DAT-030).
    'sampling' => [
        'exception' => (int) env('OBSERVABILITY_SAMPLE_EXCEPTION', 100),
        'http' => (int) env('OBSERVABILITY_SAMPLE_HTTP', 100),
        'query' => (int) env('OBSERVABILITY_SAMPLE_QUERY', 100),
        'external_http' => (int) env('OBSERVABILITY_SAMPLE_EXTERNAL_HTTP', 100),
        'job' => (int) env('OBSERVABILITY_SAMPLE_JOB', 100),
        'scheduler' => (int) env('OBSERVABILITY_SAMPLE_SCHEDULER', 100),
        'command' => (int) env('OBSERVABILITY_SAMPLE_COMMAND', 100),
        'log' => (int) env('OBSERVABILITY_SAMPLE_LOG', 25),
        'cache' => (int) env('OBSERVABILITY_SAMPLE_CACHE', 50),
        'mail' => (int) env('OBSERVABILITY_SAMPLE_MAIL', 100),
        'notification' => (int) env('OBSERVABILITY_SAMPLE_NOTIFICATION', 100),
        'listener' => (int) env('OBSERVABILITY_SAMPLE_LISTENER', 25),
        'webhook' => (int) env('OBSERVABILITY_SAMPLE_WEBHOOK', 100),
        'websocket' => (int) env('OBSERVABILITY_SAMPLE_WEBSOCKET', 25),
        'octane' => (int) env('OBSERVABILITY_SAMPLE_OCTANE', 100),
        'span' => (int) env('OBSERVABILITY_SAMPLE_SPAN', 100),
        'view' => (int) env('OBSERVABILITY_SAMPLE_VIEW', 100),
        'custom' => (int) env('OBSERVABILITY_SAMPLE_CUSTOM', 100),
        'host' => (int) env('OBSERVABILITY_SAMPLE_HOST', 100),
        'host_service' => (int) env('OBSERVABILITY_SAMPLE_HOST_SERVICE', 100),
        'backup' => (int) env('OBSERVABILITY_SAMPLE_BACKUP', 100),
        'db.deadlock' => (int) env('OBSERVABILITY_SAMPLE_DB_DEADLOCK', 100),
        'db.lock_sample' => (int) env('OBSERVABILITY_SAMPLE_DB_LOCK', 100),
        'db.table_stats' => (int) env('OBSERVABILITY_SAMPLE_DB_TABLE_STATS', 100),
        'db.schema_snapshot' => (int) env('OBSERVABILITY_SAMPLE_DB_SCHEMA', 100),
        'db.query_plan' => (int) env('OBSERVABILITY_SAMPLE_DB_QUERY_PLAN', 100),
        'db.connection_sample' => (int) env('OBSERVABILITY_SAMPLE_DB_CONNECTION', 100),
        'db.replication' => (int) env('OBSERVABILITY_SAMPLE_DB_REPLICATION', 100),
        'routes' => $decodeSampleMap(env('OBSERVABILITY_SAMPLE_ROUTES', '{}')),
        'commands' => $decodeSampleMap(env('OBSERVABILITY_SAMPLE_COMMANDS', '{}')),
    ],
];
