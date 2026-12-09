<?php

namespace Observability\Laravel\Host\Sections;

use Observability\Laravel\Host\Contracts\HostSnapshotSection;
use Throwable;

final class DatabaseSection implements HostSnapshotSection
{
    public function key(): string
    {
        return 'database';
    }

    public function collect(): ?array
    {
        try {
            if (! function_exists('app') || ! app()->bound('db')) {
                return null;
            }

            $connection = app('db')->connection();
            $driver = $connection->getDriverName();
            $pdo = $connection->getPdo();
            $payload = [
                'driver' => $driver,
                'server_version' => null,
                'connection_status' => 'ok',
            ];

            try {
                $payload['server_version'] = $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION);
            } catch (Throwable) {
                // ignore
            }

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $threads = $connection->selectOne("SHOW STATUS LIKE 'Threads_connected'");
                $running = $connection->selectOne("SHOW STATUS LIKE 'Threads_running'");
                $max = $connection->selectOne("SHOW VARIABLES LIKE 'max_connections'");
                $payload['threads_connected'] = isset($threads->Value) ? (int) $threads->Value : null;
                $payload['threads_running'] = isset($running->Value) ? (int) $running->Value : null;
                $payload['max_connections'] = isset($max->Value) ? (int) $max->Value : null;
                $payload['connections'] = $payload['threads_connected'];
            }

            if ($driver === 'pgsql') {
                $row = $connection->selectOne('SELECT count(*) AS c FROM pg_stat_activity');
                $payload['connections'] = isset($row->c) ? (int) $row->c : null;
            }

            return $payload;
        } catch (Throwable $exception) {
            return [
                'connection_status' => 'error',
                'error' => mb_substr($exception->getMessage(), 0, 200),
            ];
        }
    }
}
