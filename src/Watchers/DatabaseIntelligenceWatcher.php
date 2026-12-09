<?php

namespace Observability\Laravel\Watchers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Observability\Laravel\Client;
use Observability\Laravel\Database\ExplainSqlGuard;
use Observability\Laravel\Database\SlowQueryPlanBuffer;
use Throwable;

final class DatabaseIntelligenceWatcher
{
    private int $plansSentThisHour = 0;

    private int $plansHourBucket = 0;

    private ?int $lastSchemaMinute = null;

    private ?int $lastTableStatsMinute = null;

    public function __construct(
        private readonly Client $client,
        private readonly SlowQueryPlanBuffer $slowQueryPlanBuffer,
    ) {}

    public function register(): void
    {
        app()->booted(function (): void {
            try {
                /** @var Schedule $schedule */
                $schedule = app(Schedule::class);
                $schedule->call(fn () => $this->collectAndSend())
                    ->everyMinute()
                    ->name('observability-database-intelligence')
                    ->withoutOverlapping(2);
            } catch (Throwable) {
                // Scheduling must never break boot.
            }
        });
    }

    public function collectAndSend(): void
    {
        try {
            $events = [];
            $connection = DB::connection();
            $driver = $connection->getDriverName();
            $connectionName = $connection->getName();
            $minute = (int) floor(time() / 60);

            if ((bool) config('observability.collectors.db_locks', true)) {
                $lockSample = $this->sampleLocks($connection, $driver);
                if ($lockSample !== null) {
                    $events[] = [
                        'type' => 'db.lock_sample',
                        'occurred_at' => now()->toIso8601String(),
                        'payload' => [
                            'connection' => $connectionName,
                            'driver' => $driver,
                            ...$lockSample,
                        ],
                    ];
                }
            }

            if (
                (bool) config('observability.collectors.db_table_stats', false)
                && $this->shouldRunInterval($this->lastTableStatsMinute, $minute, 15)
            ) {
                $this->lastTableStatsMinute = $minute;
                $tables = $this->sampleTables($connection, $driver);
                if ($tables !== []) {
                    $events[] = [
                        'type' => 'db.table_stats',
                        'occurred_at' => now()->toIso8601String(),
                        'payload' => [
                            'connection' => $connectionName,
                            'driver' => $driver,
                            'tables' => $tables,
                        ],
                    ];
                }
            }

            if (
                (bool) config('observability.collectors.db_schema', false)
                && $this->shouldRunInterval($this->lastSchemaMinute, $minute, 60)
            ) {
                $this->lastSchemaMinute = $minute;
                $schema = $this->sampleSchema($connection, $driver);
                if ($schema !== null) {
                    $events[] = [
                        'type' => 'db.schema_snapshot',
                        'occurred_at' => now()->toIso8601String(),
                        'payload' => [
                            'connection' => $connectionName,
                            'driver' => $driver,
                            ...$schema,
                        ],
                    ];
                }
            }

            if ((bool) config('observability.collectors.db_connections', true)) {
                $connectionSample = $this->sampleConnections($connection, $driver);
                if ($connectionSample !== null) {
                    $events[] = [
                        'type' => 'db.connection_sample',
                        'occurred_at' => now()->toIso8601String(),
                        'payload' => [
                            'connection' => $connectionName,
                            'driver' => $driver,
                            ...$connectionSample,
                        ],
                    ];
                }
            }

            if ((bool) config('observability.collectors.db_replication', true)) {
                $replication = $this->sampleReplication($connection, $driver);
                if ($replication !== null) {
                    $events[] = [
                        'type' => 'db.replication',
                        'occurred_at' => now()->toIso8601String(),
                        'payload' => [
                            'connection' => $connectionName,
                            'driver' => $driver,
                            ...$replication,
                        ],
                    ];
                }
            }

            if ((bool) config('observability.collectors.db_query_plans', false)) {
                foreach ($this->drainExplainPlans() as $planEvent) {
                    $events[] = $planEvent;
                }
            }

            if ($events === []) {
                return;
            }

            $this->client->send($events);
            $this->client->flush();
        } catch (Throwable) {
            // Monitoring must never break the host application.
        }
    }

    private function shouldRunInterval(?int $lastMinute, int $currentMinute, int $everyMinutes): bool
    {
        if ($lastMinute === null) {
            return true;
        }

        return ($currentMinute - $lastMinute) >= max(1, $everyMinutes);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function sampleLocks(mixed $connection, string $driver): ?array
    {
        try {
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $row = $connection->selectOne(
                    "SELECT COUNT(*) AS c FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT'",
                );

                return ['waiting_count' => isset($row->c) ? (int) $row->c : 0];
            }

            if ($driver === 'pgsql') {
                $row = $connection->selectOne(
                    'SELECT COUNT(*) AS c FROM pg_locks WHERE NOT granted',
                );

                return ['waiting_count' => isset($row->c) ? (int) $row->c : 0];
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * @return list<array{name: string, approx_rows: int|null, data_bytes: int|null, index_bytes: int|null}>
     */
    private function sampleTables(mixed $connection, string $driver): array
    {
        try {
            $max = max(1, (int) config('observability.database_intelligence.table_sample_max_tables', 100));

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $rows = $connection->select(
                    'SELECT TABLE_NAME AS name, TABLE_ROWS AS approx_rows,
                            DATA_LENGTH AS data_bytes, INDEX_LENGTH AS index_bytes
                     FROM information_schema.TABLES
                     WHERE TABLE_SCHEMA = DATABASE()
                     ORDER BY TABLE_ROWS DESC
                     LIMIT '.(int) $max,
                );
                $out = [];
                foreach ($rows as $row) {
                    $out[] = [
                        'name' => (string) $row->name,
                        'approx_rows' => isset($row->approx_rows) ? (int) $row->approx_rows : null,
                        'data_bytes' => isset($row->data_bytes) ? (int) $row->data_bytes : null,
                        'index_bytes' => isset($row->index_bytes) ? (int) $row->index_bytes : null,
                    ];
                }

                return $out;
            }

            if ($driver === 'pgsql') {
                $rows = $connection->select(
                    'SELECT relname AS name, COALESCE(n_live_tup, 0) AS approx_rows
                     FROM pg_stat_user_tables
                     ORDER BY n_live_tup DESC
                     LIMIT '.(int) $max,
                );
                $out = [];
                foreach ($rows as $row) {
                    $out[] = [
                        'name' => (string) $row->name,
                        'approx_rows' => isset($row->approx_rows) ? (int) $row->approx_rows : null,
                        'data_bytes' => null,
                        'index_bytes' => null,
                    ];
                }

                return $out;
            }
        } catch (Throwable) {
            return [];
        }

        return [];
    }

    /**
     * @return array{schema_hash: string, snapshot: array{tables: list<array{name: string, columns: list<string>}>}}|null
     */
    private function sampleSchema(mixed $connection, string $driver): ?array
    {
        try {
            $tables = [];

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $rows = $connection->select(
                    'SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name, COLUMN_TYPE AS column_type
                     FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                     ORDER BY TABLE_NAME, ORDINAL_POSITION
                     LIMIT 5000',
                );
                $grouped = [];
                foreach ($rows as $row) {
                    $table = (string) $row->table_name;
                    $grouped[$table][] = (string) $row->column_name.':'.(string) $row->column_type;
                }
                foreach ($grouped as $name => $columns) {
                    $tables[] = ['name' => $name, 'columns' => $columns];
                }
            } elseif ($driver === 'pgsql') {
                $rows = $connection->select(
                    "SELECT table_name, column_name, data_type
                     FROM information_schema.columns
                     WHERE table_schema = 'public'
                     ORDER BY table_name, ordinal_position
                     LIMIT 5000",
                );
                $grouped = [];
                foreach ($rows as $row) {
                    $table = (string) $row->table_name;
                    $grouped[$table][] = (string) $row->column_name.':'.(string) $row->data_type;
                }
                foreach ($grouped as $name => $columns) {
                    $tables[] = ['name' => $name, 'columns' => $columns];
                }
            } else {
                return null;
            }

            $snapshot = ['tables' => $tables];
            $hash = hash('sha256', json_encode($snapshot) ?: '');

            return ['schema_hash' => $hash, 'snapshot' => $snapshot];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, int>|null
     */
    private function sampleConnections(mixed $connection, string $driver): ?array
    {
        try {
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $threads = $connection->selectOne("SHOW STATUS LIKE 'Threads_connected'");
                $running = $connection->selectOne("SHOW STATUS LIKE 'Threads_running'");
                $max = $connection->selectOne("SHOW VARIABLES LIKE 'max_connections'");

                return array_filter([
                    'threads_connected' => isset($threads->Value) ? (int) $threads->Value : null,
                    'threads_running' => isset($running->Value) ? (int) $running->Value : null,
                    'max_connections' => isset($max->Value) ? (int) $max->Value : null,
                    'connections' => isset($threads->Value) ? (int) $threads->Value : null,
                ], fn ($v) => $v !== null);
            }

            if ($driver === 'pgsql') {
                $row = $connection->selectOne('SELECT count(*) AS c FROM pg_stat_activity');

                return ['connections' => isset($row->c) ? (int) $row->c : 0];
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function sampleReplication(mixed $connection, string $driver): ?array
    {
        try {
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                try {
                    $rows = $connection->select('SHOW REPLICA STATUS');
                } catch (Throwable) {
                    $rows = $connection->select('SHOW SLAVE STATUS');
                }
                $row = $rows[0] ?? null;
                if (! is_object($row)) {
                    return ['role' => 'unknown', 'lag_seconds' => null];
                }
                $arr = (array) $row;
                $lag = $arr['Seconds_Behind_Source'] ?? $arr['Seconds_Behind_Master'] ?? null;

                return [
                    'role' => 'replica',
                    'lag_seconds' => is_numeric($lag) ? (float) $lag : null,
                    'io_running' => $arr['Replica_IO_Running'] ?? $arr['Slave_IO_Running'] ?? null,
                    'sql_running' => $arr['Replica_SQL_Running'] ?? $arr['Slave_SQL_Running'] ?? null,
                ];
            }

            if ($driver === 'pgsql') {
                $row = $connection->selectOne(
                    'SELECT EXTRACT(EPOCH FROM replay_lag) AS lag FROM pg_stat_replication LIMIT 1',
                );
                if ($row === null) {
                    return ['role' => 'unknown', 'lag_seconds' => null];
                }

                return [
                    'role' => 'replica_or_primary_with_standbys',
                    'lag_seconds' => isset($row->lag) ? (float) $row->lag : null,
                ];
            }
        } catch (Throwable) {
            return ['role' => 'unknown', 'lag_seconds' => null];
        }

        return null;
    }

    /**
     * @return list<array{type: string, occurred_at: string, payload: array<string, mixed>}>
     */
    private function drainExplainPlans(): array
    {
        $hour = (int) floor(time() / 3600);
        if ($hour !== $this->plansHourBucket) {
            $this->plansHourBucket = $hour;
            $this->plansSentThisHour = 0;
        }

        $maxPerHour = max(1, (int) config('observability.database_intelligence.query_plan_max_per_hour', 30));
        $remaining = $maxPerHour - $this->plansSentThisHour;
        if ($remaining <= 0) {
            return [];
        }

        $events = [];
        foreach ($this->slowQueryPlanBuffer->drain(min(3, $remaining)) as $item) {
            $sql = trim($item['sql']);
            if (! ExplainSqlGuard::isSafe($sql)) {
                continue;
            }

            try {
                $connectionName = $item['connection'] !== '' ? $item['connection'] : null;
                $connection = $connectionName !== null ? DB::connection($connectionName) : DB::connection();
                $driver = $connection->getDriverName();

                $explainSql = in_array($driver, ['mysql', 'mariadb'], true)
                    ? 'EXPLAIN FORMAT=JSON '.$sql
                    : 'EXPLAIN (FORMAT JSON) '.$sql;
                $rows = $connection->select($explainSql);
                $plan = [];
                foreach ($rows as $row) {
                    $plan[] = (array) $row;
                }

                $events[] = [
                    'type' => 'db.query_plan',
                    'occurred_at' => now()->toIso8601String(),
                    'payload' => [
                        'connection' => $item['connection'],
                        'driver' => $driver,
                        'fingerprint' => $item['fingerprint'],
                        'sql' => $sql,
                        'plan' => $plan,
                        'duration_ms' => $item['duration_ms'],
                    ],
                ];
                $this->plansSentThisHour++;
            } catch (Throwable) {
                // EXPLAIN failures are ignored.
            }
        }

        return $events;
    }
}
