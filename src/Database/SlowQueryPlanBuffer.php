<?php

namespace Observability\Laravel\Database;

/**
 * In-memory ring of slow SQL for async EXPLAIN sampling.
 * Callers must push placeholder SQL only (`?`); ExplainSqlGuard rejects literals.
 */
final class SlowQueryPlanBuffer
{
    private const MAX_SIZE = 32;

    /** @var list<array{sql: string, connection: string, fingerprint: string, duration_ms: float}> */
    private array $items = [];

    public function push(string $sql, string $connection, string $fingerprint, float $durationMs): void
    {
        $this->items[] = [
            'sql' => mb_substr($sql, 0, 4000),
            'connection' => mb_substr($connection, 0, 64),
            'fingerprint' => mb_substr($fingerprint, 0, 64),
            'duration_ms' => $durationMs,
        ];

        if (count($this->items) > self::MAX_SIZE) {
            $this->items = array_slice($this->items, -self::MAX_SIZE);
        }
    }

    /**
     * @return list<array{sql: string, connection: string, fingerprint: string, duration_ms: float}>
     */
    public function drain(int $limit = 5): array
    {
        if ($this->items === []) {
            return [];
        }

        $chunk = array_splice($this->items, 0, max(1, $limit));

        return array_values($chunk);
    }
}
