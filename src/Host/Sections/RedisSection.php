<?php

namespace Observability\Laravel\Host\Sections;

use Observability\Laravel\Host\Contracts\HostSnapshotSection;
use Throwable;

final class RedisSection implements HostSnapshotSection
{
    public function key(): string
    {
        return 'redis';
    }

    public function collect(): ?array
    {
        try {
            if (! function_exists('app') || ! app()->bound('redis')) {
                return null;
            }

            /** @var mixed $redis */
            $redis = app('redis')->connection();
            $info = method_exists($redis, 'info') ? $redis->info() : null;

            if (! is_array($info)) {
                return null;
            }

            return [
                'redis_version' => $info['redis_version'] ?? ($info['Server']['redis_version'] ?? null),
                'connected_clients' => $this->intVal($info['connected_clients'] ?? ($info['Clients']['connected_clients'] ?? null)),
                'used_memory' => $this->intVal($info['used_memory'] ?? ($info['Memory']['used_memory'] ?? null)),
                'uptime_in_seconds' => $this->intVal($info['uptime_in_seconds'] ?? ($info['Server']['uptime_in_seconds'] ?? null)),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    private function intVal(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
