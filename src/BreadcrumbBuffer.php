<?php

namespace Observability\Laravel;

/**
 * Ring buffer of lightweight trail events attached to exception payloads (APM-045).
 * Never stores bodies, headers, bindings, or other secrets.
 */
final class BreadcrumbBuffer
{
    public const MAX_ITEMS = 50;

    public const MAX_MESSAGE = 500;

    public const MAX_DATA_KEYS = 8;

    public const MAX_DATA_VALUE = 200;

    /** @var list<array{type: string, category: string, message: string, timestamp: string, data?: array<string, mixed>}> */
    private array $items = [];

    /**
     * @param  array<string, mixed>  $data
     */
    public function leave(
        string $type,
        string $message,
        string $category = 'default',
        array $data = [],
    ): void {
        $type = $this->clip($type, 40);
        $category = $this->clip($category, 40);
        $message = $this->clip($message, self::MAX_MESSAGE);

        if ($type === '' || $message === '') {
            return;
        }

        $entry = [
            'type' => $type,
            'category' => $category !== '' ? $category : 'default',
            'message' => $message,
            'timestamp' => $this->nowIso(),
        ];

        $sanitized = $this->sanitizeData($data);

        if ($sanitized !== []) {
            $entry['data'] = $sanitized;
        }

        $this->items[] = $entry;

        if (count($this->items) > self::MAX_ITEMS) {
            $this->items = array_values(array_slice($this->items, -self::MAX_ITEMS));
        }
    }

    /**
     * @return list<array{type: string, category: string, message: string, timestamp: string, data?: array<string, mixed>}>
     */
    public function all(): array
    {
        return $this->items;
    }

    public function clear(): void
    {
        $this->items = [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function sanitizeData(array $data): array
    {
        $out = [];
        $count = 0;

        foreach ($data as $key => $value) {
            if ($count >= self::MAX_DATA_KEYS) {
                break;
            }

            if (! is_string($key) || $key === '') {
                continue;
            }

            $normalizedKey = strtolower($key);

            if (
                str_contains($normalizedKey, 'password')
                || str_contains($normalizedKey, 'secret')
                || str_contains($normalizedKey, 'token')
                || str_contains($normalizedKey, 'authorization')
                || str_contains($normalizedKey, 'cookie')
                || str_contains($normalizedKey, 'binding')
            ) {
                continue;
            }

            if (is_bool($value) || is_int($value) || is_float($value)) {
                $out[$this->clip($key, 40)] = $value;
                $count++;

                continue;
            }

            if (is_string($value)) {
                $out[$this->clip($key, 40)] = $this->clip($value, self::MAX_DATA_VALUE);
                $count++;
            }
        }

        return $out;
    }

    private function clip(string $value, int $max): string
    {
        $value = trim($value);

        if ($value === '' || strlen($value) <= $max) {
            return $value;
        }

        return substr($value, 0, $max).'…';
    }

    private function nowIso(): string
    {
        try {
            if (function_exists('now')) {
                return now()->toIso8601String();
            }
        } catch (\Throwable) {
            // Fall through to gmdate.
        }

        return gmdate('c');
    }
}
