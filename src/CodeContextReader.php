<?php

namespace Observability\Laravel;

/**
 * Reads a small window of source lines around a file:line for exception frames.
 * Fail-safe: never throws; caps size for privacy and payload budget (Flare-style).
 */
final class CodeContextReader
{
    public const DEFAULT_RADIUS = 5;

    public const MAX_LINE_CHARS = 240;

    /** Refuse reading multi-megabyte sources into memory. */
    public const MAX_FILE_BYTES = 1_048_576;

    public function __construct(
        private readonly int $defaultRadius = self::DEFAULT_RADIUS,
        private readonly int $maxLineChars = self::MAX_LINE_CHARS,
        private readonly int $maxFileBytes = self::MAX_FILE_BYTES,
    ) {}

    /**
     * @return array{pre_context: list<string>, context_line: string, post_context: list<string>}|null
     */
    public function around(?string $file, ?int $line, ?int $radius = null): ?array
    {
        try {
            return $this->readAround($file, $line, $radius ?? $this->defaultRadius);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array{pre_context: list<string>, context_line: string, post_context: list<string>}|null
     */
    private function readAround(?string $file, ?int $line, int $radius): ?array
    {
        if ($file === null || $file === '' || $line === null || $line < 1) {
            return null;
        }

        if (str_contains($file, "\0")) {
            return null;
        }

        if (! is_file($file) || ! is_readable($file)) {
            return null;
        }

        $size = @filesize($file);

        if ($size === false || $size <= 0 || $size > $this->maxFileBytes) {
            return null;
        }

        $raw = @file_get_contents($file, false, null, 0, $this->maxFileBytes);

        if ($raw === false || $raw === '') {
            return null;
        }

        // Binary / non-text sources (null bytes) are not useful in the UI.
        if (str_contains($raw, "\0")) {
            return null;
        }

        $raw = $this->toUtf8($raw);
        $lines = preg_split("/\r\n|\n|\r/", $raw);

        if ($lines === false || $lines === []) {
            return null;
        }

        // Drop trailing empty line produced by a final newline.
        if ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        if ($lines === []) {
            return null;
        }

        $index = $line - 1;

        if (! array_key_exists($index, $lines)) {
            return null;
        }

        $safeRadius = max(0, $radius);
        $start = max(0, $index - $safeRadius);
        $end = min(count($lines) - 1, $index + $safeRadius);

        $pre = [];
        for ($i = $start; $i < $index; $i++) {
            $pre[] = $this->clip((string) $lines[$i]);
        }

        $post = [];
        for ($i = $index + 1; $i <= $end; $i++) {
            $post[] = $this->clip((string) $lines[$i]);
        }

        return [
            'pre_context' => $pre,
            'context_line' => $this->clip((string) $lines[$index]),
            'post_context' => $post,
        ];
    }

    private function clip(string $line): string
    {
        $line = str_replace("\0", '', $line);

        if ($this->stringLength($line) <= $this->maxLineChars) {
            return $line;
        }

        return $this->stringSlice($line, 0, $this->maxLineChars).'…';
    }

    private function toUtf8(string $raw): string
    {
        if (mb_check_encoding($raw, 'UTF-8')) {
            return $raw;
        }

        $converted = @mb_convert_encoding($raw, 'UTF-8', 'UTF-8, ISO-8859-1, Windows-1252');

        return is_string($converted) ? $converted : $raw;
    }

    private function stringLength(string $value): int
    {
        return function_exists('mb_strlen')
            ? (int) mb_strlen($value, 'UTF-8')
            : strlen($value);
    }

    private function stringSlice(string $value, int $start, int $length): string
    {
        return function_exists('mb_substr')
            ? (string) mb_substr($value, $start, $length, 'UTF-8')
            : substr($value, $start, $length);
    }
}
