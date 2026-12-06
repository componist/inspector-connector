<?php

namespace Observability\Laravel;

use Observability\Laravel\Contracts\TelemetryTransport;
use Observability\Laravel\Support\FramePathClassifier;
use Throwable;

/**
 * Reports exceptions with Flare-style source context on application frames.
 * Never throws into the host app — reporting failures are swallowed.
 */
final class ExceptionReporter
{
    public const MAX_CONTEXT_FRAMES = 8;

    public const MAX_STACK_FRAMES = 60;

    public const MAX_PREVIOUS_DEPTH = 3;

    private readonly CodeContextReader $codeContext;

    private readonly FramePathClassifier $paths;

    private readonly bool $sourceContextEnabled;

    private readonly int $maxContextFrames;

    private readonly int $maxStackFrames;

    public function __construct(
        private readonly TelemetryTransport $client,
        ?CodeContextReader $codeContext = null,
        ?FramePathClassifier $paths = null,
        bool $sourceContextEnabled = true,
        int $maxContextFrames = self::MAX_CONTEXT_FRAMES,
        int $maxStackFrames = self::MAX_STACK_FRAMES,
    ) {
        $this->codeContext = $codeContext ?? new CodeContextReader;
        $this->paths = $paths ?? new FramePathClassifier;
        $this->sourceContextEnabled = $sourceContextEnabled;
        $this->maxContextFrames = max(0, $maxContextFrames);
        $this->maxStackFrames = max(1, $maxStackFrames);
    }

    public function report(Throwable $throwable): void
    {
        try {
            $this->client->send([
                [
                    'type' => 'exception',
                    'occurred_at' => now()->toIso8601String(),
                    'payload' => $this->payload($throwable),
                ],
            ]);
        } catch (Throwable) {
            // Monitoring must never break the host application.
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(Throwable $throwable): array
    {
        $payload = [
            'class' => $throwable::class,
            'message' => $this->clipMessage($throwable->getMessage()),
            'file' => $throwable->getFile(),
            'line' => $throwable->getLine(),
            'code' => $throwable->getCode(),
            'stacktrace' => $this->framesFor($throwable),
        ];

        $previous = $this->serializePrevious($throwable->getPrevious(), depth: 1);

        if ($previous !== null) {
            $payload['previous'] = $previous;
        }

        return $payload;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function framesFor(Throwable $throwable): array
    {
        $budget = $this->sourceContextEnabled ? $this->maxContextFrames : 0;
        /** @var array<string, true> $seenContextKeys */
        $seenContextKeys = [];
        $frames = [];

        // Throw site: context when not vendor. Vendor throws rely on app frames (+ fallback).
        $throwBuilt = $this->buildFrame(
            file: $throwable->getFile(),
            line: $throwable->getLine(),
            function: null,
            class: $throwable::class,
            type: null,
            budget: $budget,
            preferContext: ! $this->paths->isVendor($throwable->getFile()),
            seenContextKeys: $seenContextKeys,
        );

        $frames[] = $throwBuilt['frame'];
        $budget = $throwBuilt['budget'];
        $seenContextKeys = $throwBuilt['seen'];

        foreach ($throwable->getTrace() as $raw) {
            if (count($frames) >= $this->maxStackFrames) {
                break;
            }

            if (! is_array($raw)) {
                continue;
            }

            $file = isset($raw['file']) && is_string($raw['file']) ? $raw['file'] : null;
            $line = isset($raw['line']) && is_int($raw['line']) ? $raw['line'] : null;
            $function = isset($raw['function']) && is_string($raw['function']) ? $raw['function'] : null;
            $class = isset($raw['class']) && is_string($raw['class']) ? $raw['class'] : null;
            $type = isset($raw['type']) && is_string($raw['type']) ? $raw['type'] : null;

            $built = $this->buildFrame(
                file: $file,
                line: $line,
                function: $function,
                class: $class,
                type: $type,
                budget: $budget,
                preferContext: $this->paths->isApplication($file),
                seenContextKeys: $seenContextKeys,
            );
            $frames[] = $built['frame'];
            $budget = $built['budget'];
            $seenContextKeys = $built['seen'];
        }

        return $this->attachVendorThrowFallback($frames, $throwable);
    }

    /**
     * When every frame lacked snippets (pure vendor failure), still send throw-site code once.
     *
     * @param  list<array<string, mixed>>  $frames
     * @return list<array<string, mixed>>
     */
    private function attachVendorThrowFallback(array $frames, Throwable $throwable): array
    {
        if (! $this->sourceContextEnabled || $frames === []) {
            return $frames;
        }

        foreach ($frames as $frame) {
            if (isset($frame['context_line'])) {
                return $frames;
            }
        }

        $context = $this->codeContext->around($throwable->getFile(), $throwable->getLine());

        if ($context === null) {
            return $frames;
        }

        $frames[0] = [...$frames[0], ...$context];

        return $frames;
    }

    /**
     * @param  array<string, true>  $seenContextKeys
     * @return array{frame: array<string, mixed>, budget: int, seen: array<string, true>}
     */
    private function buildFrame(
        ?string $file,
        ?int $line,
        ?string $function,
        ?string $class,
        ?string $type,
        int $budget,
        bool $preferContext,
        array $seenContextKeys,
    ): array {
        $payload = [
            'file' => $file,
            'line' => $line,
            'function' => $function,
            'class' => $class,
        ];

        if ($type !== null && $type !== '') {
            $payload['type'] = $type;
        }

        if (! $preferContext || $budget < 1 || ! $this->sourceContextEnabled) {
            return ['frame' => $payload, 'budget' => $budget, 'seen' => $seenContextKeys];
        }

        if ($file !== null && $this->paths->isVendor($file)) {
            return ['frame' => $payload, 'budget' => $budget, 'seen' => $seenContextKeys];
        }

        $key = $this->contextKey($file, $line);

        if ($key !== null && isset($seenContextKeys[$key])) {
            return ['frame' => $payload, 'budget' => $budget, 'seen' => $seenContextKeys];
        }

        $context = $this->codeContext->around($file, $line);

        if ($context === null) {
            return ['frame' => $payload, 'budget' => $budget, 'seen' => $seenContextKeys];
        }

        if ($key !== null) {
            $seenContextKeys[$key] = true;
        }

        return [
            'frame' => [...$payload, ...$context],
            'budget' => $budget - 1,
            'seen' => $seenContextKeys,
        ];
    }

    private function contextKey(?string $file, ?int $line): ?string
    {
        if ($file === null || $file === '' || $line === null || $line < 1) {
            return null;
        }

        return $this->paths->normalize($file).':'.$line;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function serializePrevious(?Throwable $previous, int $depth): ?array
    {
        if ($previous === null || $depth > self::MAX_PREVIOUS_DEPTH) {
            return null;
        }

        $payload = [
            'class' => $previous::class,
            'message' => $this->clipMessage($previous->getMessage()),
            'file' => $previous->getFile(),
            'line' => $previous->getLine(),
        ];

        $nested = $this->serializePrevious($previous->getPrevious(), $depth + 1);

        if ($nested !== null) {
            $payload['previous'] = $nested;
        }

        return $payload;
    }

    private function clipMessage(string $message): string
    {
        $max = 4000;

        if (strlen($message) <= $max) {
            return $message;
        }

        return substr($message, 0, $max).'…';
    }
}
