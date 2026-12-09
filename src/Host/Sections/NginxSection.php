<?php

namespace Observability\Laravel\Host\Sections;

use Observability\Laravel\Host\Contracts\HostSnapshotSection;

final class NginxSection implements HostSnapshotSection
{
    public function key(): string
    {
        return 'nginx';
    }

    public function collect(): ?array
    {
        $statusUrl = config('observability.host.nginx_status_url');

        if (! is_string($statusUrl) || $statusUrl === '') {
            return null;
        }

        $context = stream_context_create([
            'http' => [
                'timeout' => 1.5,
                'ignore_errors' => true,
            ],
        ]);
        $body = @file_get_contents($statusUrl, false, $context);

        if (! is_string($body) || $body === '') {
            return null;
        }

        $metrics = [];

        if (preg_match('/Active connections:\s*(\d+)/i', $body, $m) === 1) {
            $metrics['active_connections'] = (int) $m[1];
        }

        if (preg_match('/^\s*(\d+)\s+(\d+)\s+(\d+)\s*$/m', $body, $m) === 1) {
            $metrics['accepts'] = (int) $m[1];
            $metrics['handled'] = (int) $m[2];
            $metrics['requests'] = (int) $m[3];
        }

        if (preg_match('/Reading:\s*(\d+)\s*Writing:\s*(\d+)\s*Waiting:\s*(\d+)/i', $body, $m) === 1) {
            $metrics['reading'] = (int) $m[1];
            $metrics['writing'] = (int) $m[2];
            $metrics['waiting'] = (int) $m[3];
        }

        return $metrics === [] ? null : $metrics;
    }
}
