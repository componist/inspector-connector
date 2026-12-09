<?php

namespace Observability\Laravel\Host\Sections;

use Observability\Laravel\Host\Contracts\HostSnapshotSection;

final class ProcessesSection implements HostSnapshotSection
{
    public function key(): string
    {
        return 'processes';
    }

    public function collect(): ?array
    {
        if (PHP_OS_FAMILY === 'Windows' || ! function_exists('shell_exec')) {
            return null;
        }

        $output = @shell_exec('ps -eo pid,pcpu,pmem,comm --sort=-pcpu 2>/dev/null | head -n 16');

        if (! is_string($output) || trim($output) === '') {
            return null;
        }

        $lines = preg_split('/\r\n|\r|\n/', trim($output)) ?: [];
        array_shift($lines);
        $processes = [];

        foreach ($lines as $line) {
            if (preg_match('/^\s*(\d+)\s+([\d.]+)\s+([\d.]+)\s+(.+)$/', $line, $m) !== 1) {
                continue;
            }

            $processes[] = [
                'pid' => (int) $m[1],
                'cpu_percent' => (float) $m[2],
                'mem_percent' => (float) $m[3],
                'command' => mb_substr(trim($m[4]), 0, 120),
            ];
        }

        return $processes === [] ? null : ['top' => $processes];
    }
}
