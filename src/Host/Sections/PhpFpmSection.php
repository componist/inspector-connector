<?php

namespace Observability\Laravel\Host\Sections;

use Observability\Laravel\Host\Contracts\HostSnapshotSection;

final class PhpFpmSection implements HostSnapshotSection
{
    public function key(): string
    {
        return 'php_fpm';
    }

    public function collect(): ?array
    {
        $statusUrl = config('observability.host.php_fpm_status_url');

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
        foreach (preg_split('/\r\n|\r|\n/', $body) ?: [] as $line) {
            if (! str_contains($line, ':')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode(':', $line, 2));
            $metrics[str_replace(' ', '_', strtolower($key))] = is_numeric($value) ? 0 + $value : $value;
        }

        return $metrics === [] ? null : $metrics;
    }
}
