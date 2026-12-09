<?php

namespace Observability\Laravel\Host\Sections;

use Observability\Laravel\Host\Contracts\HostSnapshotSection;

final class DockerSection implements HostSnapshotSection
{
    public function key(): string
    {
        return 'docker';
    }

    public function collect(): ?array
    {
        if (! function_exists('shell_exec')) {
            return null;
        }

        $output = @shell_exec('docker ps --format "{{.ID}}\t{{.Names}}\t{{.Status}}\t{{.Image}}" 2>'.(PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'));

        if (! is_string($output) || trim($output) === '') {
            return null;
        }

        $containers = [];
        foreach (preg_split('/\r\n|\r|\n/', trim($output)) ?: [] as $line) {
            $parts = explode("\t", $line);
            if (count($parts) < 4) {
                continue;
            }
            $containers[] = [
                'id' => mb_substr($parts[0], 0, 12),
                'name' => $parts[1],
                'status' => $parts[2],
                'image' => $parts[3],
            ];
        }

        return $containers === [] ? null : ['containers' => $containers];
    }
}
