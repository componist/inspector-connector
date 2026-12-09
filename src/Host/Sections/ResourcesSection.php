<?php

namespace Observability\Laravel\Host\Sections;

use Observability\Laravel\Host\Contracts\HostSnapshotSection;

/**
 * CPU / RAM / disk / load / network — best-effort, never throws.
 */
final class ResourcesSection implements HostSnapshotSection
{
    public function key(): string
    {
        return 'resources';
    }

    public function collect(): ?array
    {
        $payload = [
            'cpu_percent' => $this->cpuPercent(),
            'memory_used_bytes' => $this->memoryUsed(),
            'memory_total_bytes' => $this->memoryTotal(),
            'disk' => $this->disk(),
            'load' => $this->load(),
            'network' => $this->network(),
        ];

        $payload['memory_percent'] = null;
        if (
            is_int($payload['memory_used_bytes'])
            && is_int($payload['memory_total_bytes'])
            && $payload['memory_total_bytes'] > 0
        ) {
            $payload['memory_percent'] = round(
                ($payload['memory_used_bytes'] / $payload['memory_total_bytes']) * 100,
                2,
            );
        }

        return $payload;
    }

    private function cpuPercent(): ?float
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return null;
        }

        // Prefer load-average heuristic (no sleep) over /proc/stat double-sample.
        if (function_exists('sys_getloadavg')) {
            $load = @sys_getloadavg();
            if (is_array($load) && isset($load[0]) && is_numeric($load[0])) {
                $cores = $this->cpuCount() ?? 1;

                return round(max(0, min(100, ((float) $load[0] / max(1, $cores)) * 100)), 2);
            }
        }

        return null;
    }

    private function cpuCount(): ?int
    {
        if (is_readable('/proc/cpuinfo')) {
            $count = substr_count((string) @file_get_contents('/proc/cpuinfo'), 'processor');

            return $count > 0 ? $count : null;
        }

        return null;
    }

    private function memoryUsed(): ?int
    {
        $total = $this->memoryTotal();
        $available = $this->memoryAvailable();

        if ($total === null || $available === null) {
            return memory_get_usage(true);
        }

        return max(0, $total - $available);
    }

    private function memoryTotal(): ?int
    {
        if (is_readable('/proc/meminfo')) {
            $info = @file_get_contents('/proc/meminfo');
            if (is_string($info) && preg_match('/MemTotal:\s+(\d+)\s+kB/i', $info, $m) === 1) {
                return (int) $m[1] * 1024;
            }
        }

        return null;
    }

    private function memoryAvailable(): ?int
    {
        if (is_readable('/proc/meminfo')) {
            $info = @file_get_contents('/proc/meminfo');
            if (is_string($info) && preg_match('/MemAvailable:\s+(\d+)\s+kB/i', $info, $m) === 1) {
                return (int) $m[1] * 1024;
            }
        }

        return null;
    }

    /**
     * @return list<array{path: string, total_bytes: int|false, free_bytes: int|false, used_percent: float|null}>
     */
    private function disk(): array
    {
        $path = base_path();
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);
        $usedPercent = null;

        if (is_float($total) && $total > 0 && is_float($free)) {
            $usedPercent = round((($total - $free) / $total) * 100, 2);
        }

        return [[
            'path' => $path,
            'total_bytes' => is_float($total) ? (int) $total : false,
            'free_bytes' => is_float($free) ? (int) $free : false,
            'used_percent' => $usedPercent,
        ]];
    }

    /**
     * @return array{1m: float|null, 5m: float|null, 15m: float|null}|null
     */
    private function load(): ?array
    {
        if (! function_exists('sys_getloadavg')) {
            return null;
        }

        $load = @sys_getloadavg();

        if (! is_array($load) || count($load) < 3) {
            return null;
        }

        return [
            '1m' => isset($load[0]) ? round((float) $load[0], 2) : null,
            '5m' => isset($load[1]) ? round((float) $load[1], 2) : null,
            '15m' => isset($load[2]) ? round((float) $load[2], 2) : null,
        ];
    }

    /**
     * @return list<array{interface: string, rx_bytes: int, tx_bytes: int}>
     */
    private function network(): array
    {
        if (! is_readable('/proc/net/dev')) {
            return [];
        }

        $lines = @file('/proc/net/dev', FILE_IGNORE_NEW_LINES) ?: [];
        $result = [];

        foreach ($lines as $line) {
            if (! str_contains($line, ':')) {
                continue;
            }

            [$iface, $rest] = array_map('trim', explode(':', $line, 2));
            $parts = preg_split('/\s+/', $rest) ?: [];

            if ($iface === 'lo' || count($parts) < 9) {
                continue;
            }

            $result[] = [
                'interface' => $iface,
                'rx_bytes' => (int) ($parts[0] ?? 0),
                'tx_bytes' => (int) ($parts[8] ?? 0),
            ];
        }

        return $result;
    }
}
