<?php

namespace Observability\Laravel\Database;

use Throwable;

final class DeadlockDetector
{
    public static function matches(Throwable $throwable): bool
    {
        $message = strtolower($throwable->getMessage());
        if (str_contains($message, 'deadlock') || str_contains($message, 'serialization failure')) {
            return true;
        }

        $code = method_exists($throwable, 'getCode') ? (string) $throwable->getCode() : '';
        if ($code === '40001' || $code === '1213') {
            return true;
        }

        if (property_exists($throwable, 'errorInfo') && is_array($throwable->errorInfo)) {
            $sqlState = $throwable->errorInfo[0] ?? null;
            $driverCode = $throwable->errorInfo[1] ?? null;
            if ($sqlState === '40001' || (int) $driverCode === 1213) {
                return true;
            }
        }

        $previous = $throwable->getPrevious();

        return $previous instanceof Throwable ? self::matches($previous) : false;
    }

    /**
     * @return array{sqlstate: string|null, driver_code: int|string|null, message: string}
     */
    public static function details(Throwable $throwable): array
    {
        $sqlState = null;
        $driverCode = null;

        if (property_exists($throwable, 'errorInfo') && is_array($throwable->errorInfo)) {
            $sqlState = is_string($throwable->errorInfo[0] ?? null) ? $throwable->errorInfo[0] : null;
            $driverCode = $throwable->errorInfo[1] ?? null;
        }

        return [
            'sqlstate' => $sqlState ?? ((string) $throwable->getCode() !== '' ? (string) $throwable->getCode() : null),
            'driver_code' => $driverCode,
            'message' => mb_substr($throwable->getMessage(), 0, 500),
        ];
    }
}
