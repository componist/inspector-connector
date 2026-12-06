<?php

namespace Observability\Laravel;

use Illuminate\Support\Str;

final class IgnoreMatcher
{
    public static function normalize(string $value): string
    {
        return ltrim(trim($value), '/');
    }

    /**
     * @param  list<string>  $patterns
     */
    public static function matches(string $value, array $patterns): bool
    {
        $normalized = self::normalize($value);

        if ($normalized === '') {
            return false;
        }

        foreach ($patterns as $pattern) {
            if (! is_string($pattern) || $pattern === '') {
                continue;
            }

            if (Str::is(self::normalize($pattern), $normalized)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<mixed>  $values
     * @return list<string>
     */
    public static function normalizeList(array $values): array
    {
        $unique = [];

        foreach ($values as $value) {
            if (! is_string($value)) {
                continue;
            }

            $normalized = self::normalize($value);

            if ($normalized === '') {
                continue;
            }

            $unique[$normalized] = $normalized;
        }

        return array_values($unique);
    }

    /**
     * @param  list<string>  ...$groups
     * @return list<string>
     */
    public static function union(array ...$groups): array
    {
        $merged = [];

        foreach ($groups as $group) {
            foreach (self::normalizeList($group) as $value) {
                $merged[$value] = $value;
            }
        }

        return array_values($merged);
    }
}
