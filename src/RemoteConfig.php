<?php

namespace Observability\Laravel;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\Factory as HttpFactory;
use Throwable;

final class RemoteConfig
{
    /**
     * @var array<string, string>
     */
    private const COLLECTOR_MAP = [
        'exception' => 'exceptions',
        'http' => 'http',
        'query' => 'queries',
        'view' => 'views',
        'external_http' => 'external_http',
        'job' => 'jobs',
        'scheduler' => 'scheduler',
        'command' => 'commands',
        'log' => 'logs',
        'cache' => 'cache',
        'mail' => 'mail',
        'notification' => 'notification',
        'listener' => 'listener',
        'webhook' => 'webhook',
        'websocket' => 'websocket',
        'octane' => 'octane',
        'livewire' => 'livewire',
        'middleware' => 'middleware',
        'host' => 'host',
        'host_service' => 'host',
        'db.deadlock' => 'db_deadlocks',
        'db.lock_sample' => 'db_locks',
        'db.table_stats' => 'db_table_stats',
        'db.schema_snapshot' => 'db_schema',
        'db.query_plan' => 'db_query_plans',
        'db.connection_sample' => 'db_connections',
        'db.replication' => 'db_replication',
    ];

    public function __construct(
        private readonly HttpFactory $http,
        private readonly CacheRepository $cache,
        private readonly string $endpoint,
        private readonly string $projectKey,
        private readonly string $environment,
        private readonly float $timeout,
        private readonly int $cacheSeconds,
    ) {}

    /**
     * Fetch platform config and merge into local observability config.
     * Failures are ignored so the host app keeps running with local defaults.
     */
    public function apply(): void
    {
        if ($this->projectKey === '' || ! (bool) config('observability.remote_config.enabled', true)) {
            return;
        }

        $remote = $this->resolve();

        if ($remote === null) {
            return;
        }

        $collectors = is_array($remote['collectors'] ?? null) ? $remote['collectors'] : [];
        $mergedCollectors = config('observability.collectors', []);

        foreach (self::COLLECTOR_MAP as $platformType => $sdkKey) {
            if (array_key_exists($platformType, $collectors)) {
                $mergedCollectors[$sdkKey] = (bool) $collectors[$platformType];
            }
        }

        config(['observability.collectors' => $mergedCollectors]);

        $sampling = is_array($remote['sampling'] ?? null) ? $remote['sampling'] : [];
        $mergedSampling = is_array(config('observability.sampling')) ? config('observability.sampling') : [];

        foreach ($sampling as $type => $rate) {
            if (! is_string($type)) {
                continue;
            }

            if ($type === 'routes' || $type === 'commands') {
                if (is_array($rate)) {
                    $mergedSampling[$type] = $this->normalizePatternRates(
                        is_array($mergedSampling[$type] ?? null) ? $mergedSampling[$type] : [],
                        $rate,
                    );
                }

                continue;
            }

            if (is_numeric($rate)) {
                $mergedSampling[$type] = max(0, min(100, (int) $rate));
            }
        }

        config(['observability.sampling' => $mergedSampling]);

        $thresholds = is_array($remote['thresholds'] ?? null) ? $remote['thresholds'] : [];

        if (isset($thresholds['slow_request_ms'])) {
            config(['observability.slow_request_ms' => (int) $thresholds['slow_request_ms']]);
        }

        if (isset($thresholds['slow_query_ms'])) {
            config(['observability.slow_query_ms' => (int) $thresholds['slow_query_ms']]);
        }

        if (isset($thresholds['slow_external_http_ms'])) {
            config(['observability.slow_external_http_ms' => (int) $thresholds['slow_external_http_ms']]);
        }

        if (isset($remote['config_version']) && is_string($remote['config_version'])) {
            config(['observability.remote_config.version' => $remote['config_version']]);
        }

        if (isset($remote['profile']) && is_string($remote['profile'])) {
            config(['observability.remote_config.profile' => $remote['profile']]);
        }

        if (isset($remote['capture_mode']) && is_string($remote['capture_mode'])) {
            config(['observability.remote_config.capture_mode' => $remote['capture_mode']]);
        }

        $ignore = is_array($remote['ignore'] ?? null) ? $remote['ignore'] : [];
        $localIgnore = is_array(config('observability.ignore')) ? config('observability.ignore') : [];
        $localPaths = is_array($localIgnore['paths'] ?? null) ? $localIgnore['paths'] : [];
        $localCommands = is_array($localIgnore['commands'] ?? null) ? $localIgnore['commands'] : [];
        $localCacheKeys = is_array($localIgnore['cache_keys'] ?? null) ? $localIgnore['cache_keys'] : [];
        $remotePaths = is_array($ignore['paths'] ?? null) ? $ignore['paths'] : [];
        $remoteCommands = is_array($ignore['commands'] ?? null) ? $ignore['commands'] : [];
        $remoteCacheKeys = is_array($ignore['cache_keys'] ?? null) ? $ignore['cache_keys'] : [];

        config([
            'observability.ignore' => [
                'paths' => IgnoreMatcher::union($localPaths, $remotePaths),
                'commands' => IgnoreMatcher::union($localCommands, $remoteCommands),
                'cache_keys' => IgnoreMatcher::union($localCacheKeys, $remoteCacheKeys),
            ],
        ]);
    }

    /**
     * @param  array<mixed, mixed>  $local
     * @param  array<mixed, mixed>  $remote
     * @return array<string, int>
     */
    private function normalizePatternRates(array $local, array $remote): array
    {
        $merged = [];

        foreach ([$local, $remote] as $group) {
            foreach ($group as $pattern => $rate) {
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

                $merged[$pattern] = max(0, min(100, (int) $rate));
            }
        }

        return $merged;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolve(): ?array
    {
        $cacheKey = 'observability.remote_config.'.$this->projectKey.'.'.$this->environment;

        try {
            /** @var array<string, mixed>|null $cached */
            $cached = $this->cache->get($cacheKey);

            if (is_array($cached)) {
                return $cached;
            }
        } catch (Throwable) {
            $cached = null;
        }

        $fetched = $this->fetch();

        if ($fetched === null) {
            return null;
        }

        try {
            $this->cache->put($cacheKey, $fetched, $this->cacheSeconds);
        } catch (Throwable) {
            // Cache failures must not break monitoring bootstrap.
        }

        return $fetched;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetch(): ?array
    {
        try {
            $response = $this->http
                ->timeout($this->timeout)
                ->withToken($this->projectKey)
                ->withHeaders(SdkIdentity::headers())
                ->acceptJson()
                ->get($this->resolveConfigUrl(), [
                    'environment' => $this->environment,
                    'sdk_name' => SdkIdentity::NAME,
                    'sdk_version' => SdkIdentity::VERSION,
                    'instance_id' => SdkIdentity::instanceId(),
                    'hostname' => gethostname() ?: null,
                ]);

            if ($response->failed()) {
                return null;
            }

            /** @var array<string, mixed> $json */
            $json = $response->json();

            return $json;
        } catch (Throwable) {
            return null;
        }
    }

    private function resolveConfigUrl(): string
    {
        if (str_ends_with($this->endpoint, '/ingest')) {
            return substr($this->endpoint, 0, -strlen('/ingest')).'/config';
        }

        return rtrim($this->endpoint, '/').'/config';
    }
}
