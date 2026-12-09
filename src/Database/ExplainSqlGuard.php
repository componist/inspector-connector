<?php

namespace Observability\Laravel\Database;

/**
 * Read-only EXPLAIN guardrails (AP-001 / APM-040): no DML, no literals, no multi-statements.
 */
final class ExplainSqlGuard
{
    public static function isSafe(string $sql): bool
    {
        $trimmed = trim($sql);
        if ($trimmed === '' || strlen($trimmed) > 4000) {
            return false;
        }

        if (str_contains($trimmed, ';')) {
            return false;
        }

        if (preg_match('/^\s*(select|with)\b/i', $trimmed) !== 1) {
            return false;
        }

        if (preg_match('/\b(for\s+update|into\s+outfile|load_file\s*\(|into\s+dumpfile|sleep\s*\()/i', $trimmed) === 1) {
            return false;
        }

        if (preg_match('/\b(insert|update|delete|replace|alter|drop|create|truncate|grant|revoke|call|do|handler|lock|unlock)\b/i', $trimmed) === 1) {
            return false;
        }

        // Reject obvious string/number literals — only placeholder SQL is explainable.
        if (preg_match("/'[^']*'|\"[^\"]*\"/", $trimmed) === 1) {
            return false;
        }

        if (preg_match('/=\s*\d+(\.\d+)?(\s|$)/', $trimmed) === 1) {
            return false;
        }

        return true;
    }
}
