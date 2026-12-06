<?php

namespace Observability\Laravel;

use Throwable;

final class ExceptionReporter
{
    public function __construct(
        private readonly Client $client,
    ) {}

    public function report(Throwable $throwable): void
    {
        $frames = [];

        foreach ($throwable->getTrace() as $frame) {
            $frames[] = [
                'file' => $frame['file'] ?? null,
                'line' => $frame['line'] ?? null,
                'function' => $frame['function'],
                'class' => $frame['class'] ?? null,
            ];
        }

        array_unshift($frames, [
            'file' => $throwable->getFile(),
            'line' => $throwable->getLine(),
            'function' => null,
            'class' => $throwable::class,
        ]);

        $this->client->send([
            [
                'type' => 'exception',
                'occurred_at' => now()->toIso8601String(),
                'payload' => [
                    'class' => $throwable::class,
                    'message' => $throwable->getMessage(),
                    'file' => $throwable->getFile(),
                    'line' => $throwable->getLine(),
                    'stacktrace' => $frames,
                ],
            ],
        ]);
    }
}
