<?php

namespace Observability\Laravel;

final class SdkIdentity
{
    public const NAME = 'observability-laravel';

    public const VERSION = '0.1.0';

    /**
     * @return array{
     *     name: string,
     *     version: string,
     *     instance_id: string,
     *     hostname: string|null,
     *     runtime: string,
     *     framework: string
     * }
     */
    public static function payload(): array
    {
        return [
            'name' => self::NAME,
            'version' => self::VERSION,
            'instance_id' => self::instanceId(),
            'hostname' => gethostname() ?: null,
            'runtime' => 'php-'.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
            'framework' => 'laravel',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function headers(): array
    {
        $payload = self::payload();

        return array_filter([
            'X-Observability-SDK-Name' => $payload['name'],
            'X-Observability-SDK-Version' => $payload['version'],
            'X-Observability-Instance-Id' => $payload['instance_id'],
            'X-Observability-Hostname' => $payload['hostname'] ?? '',
            'X-Observability-Runtime' => $payload['runtime'],
            'X-Observability-Framework' => $payload['framework'],
        ], static fn (string $value): bool => $value !== '');
    }

    public static function instanceId(): string
    {
        $configured = config('observability.instance_id');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return hash('sha256', implode('|', [
            (string) (gethostname() ?: 'unknown'),
            (string) config('app.name', 'app'),
            PHP_SAPI,
        ]));
    }
}
