<?php

namespace Observability\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Http\Client\Factory as HttpFactory;
use Observability\Laravel\Client;
use Observability\Laravel\SdkIdentity;
use Throwable;

final class TestConnectionCommand extends Command
{
    protected $signature = 'observability:test';

    protected $description = 'Verify Inspector SDK configuration and platform connectivity';

    public function handle(Client $client, HttpFactory $http): int
    {
        $this->forceUnbufferedOutput();

        $enabled = (bool) config('observability.enabled', true);
        $endpointRaw = config('observability.endpoint');
        $endpoint = is_string($endpointRaw) ? $endpointRaw : '';
        $hasKey = $client->projectKeyConfigured();
        $environmentRaw = config('observability.environment');
        $environment = is_string($environmentRaw) && $environmentRaw !== ''
            ? $environmentRaw
            : 'production';
        $timeoutRaw = config('observability.timeout', 2.0);
        $timeout = is_float($timeoutRaw) || is_int($timeoutRaw) ? (float) $timeoutRaw : 2.0;

        $this->emit('Inspector connection test');
        $this->emit('----------------------------');
        $this->emit('enabled:     '.($enabled ? 'yes' : 'no'));
        $this->emit('endpoint:    '.($endpoint !== '' ? $endpoint : '(missing)'));
        $this->emit('project_key: '.($hasKey ? 'set' : '(missing)'));
        $this->emit('environment: '.$environment);
        $this->emit('');

        if (! $enabled) {
            $this->emit('FAIL: OBSERVABILITY_ENABLED is false.', error: true);

            return self::FAILURE;
        }

        if ($endpoint === '') {
            $this->emit('FAIL: OBSERVABILITY_ENDPOINT is missing.', error: true);

            return self::FAILURE;
        }

        if (! $hasKey) {
            $this->emit('FAIL: OBSERVABILITY_PROJECT_KEY is missing.', error: true);

            return self::FAILURE;
        }

        $configOk = $this->probeConfig($http, $client, $environment, $timeout);
        $ingestOk = $this->probeIngest($client);

        if ($configOk && $ingestOk) {
            $this->emit('OK: SDK is connected to the platform.');

            return self::SUCCESS;
        }

        $this->emit('FAIL: Connection test did not fully succeed.', error: true);

        return self::FAILURE;
    }

    private function probeConfig(HttpFactory $http, Client $client, string $environment, float $timeout): bool
    {
        $this->emit('1) Remote config (GET '.$client->configUrl().')');

        $projectKey = config('observability.project_key');
        $token = is_string($projectKey) ? $projectKey : '';

        try {
            $response = $http
                ->timeout($timeout)
                ->withToken($token)
                ->withHeaders(SdkIdentity::headers())
                ->acceptJson()
                ->get($client->configUrl(), [
                    'environment' => $environment,
                    'sdk_name' => SdkIdentity::NAME,
                    'sdk_version' => SdkIdentity::VERSION,
                    'instance_id' => SdkIdentity::instanceId(),
                    'hostname' => gethostname() ?: null,
                ]);

            if ($response->successful()) {
                $version = $response->json('config_version');
                $this->emit('   OK HTTP '.$response->status()
                    .(is_string($version) && $version !== '' ? " (config_version={$version})" : ''));

                return true;
            }

            $this->emit('   FAIL HTTP '.$response->status(), error: true);

            return false;
        } catch (Throwable $exception) {
            $this->emit('   FAIL '.$this->exceptionMessage($exception), error: true);

            return false;
        }
    }

    private function probeIngest(Client $client): bool
    {
        $this->emit('2) Ingest (POST '.$client->endpoint().')');

        $result = $client->sendNow([
            [
                'type' => 'custom',
                'occurred_at' => now()->toIso8601String(),
                'payload' => [
                    'name' => 'observability.test',
                    'kind' => 'custom',
                    'duration_ms' => 0,
                    'attributes' => [
                        'source' => 'observability:test',
                    ],
                ],
            ],
        ]);

        if ($result['ok']) {
            $this->emit('   OK HTTP '.($result['status'] ?? 'n/a').' ('.$result['message'].')');

            return true;
        }

        $status = $result['status'] !== null ? ' HTTP '.$result['status'] : '';
        $this->emit('   FAIL'.$status.': '.$result['message'], error: true);

        return false;
    }

    private function exceptionMessage(Throwable $exception): string
    {
        return $exception->getMessage() !== ''
            ? $exception->getMessage()
            : $exception::class;
    }

    /**
     * Symfony console for local/Pest; raw STDOUT flush for Forge Run Command (non-TTY).
     */
    private function emit(string $message, bool $error = false): void
    {
        if ($error) {
            $this->error($message);
        } elseif ($message === '') {
            $this->newLine();
        } else {
            $this->line($message);
        }

        if (! $this->shouldMirrorToStdout()) {
            return;
        }

        fwrite(STDOUT, $message.PHP_EOL);
        fflush(STDOUT);
    }

    private function shouldMirrorToStdout(): bool
    {
        return defined('STDOUT') && function_exists('stream_isatty') && ! @stream_isatty(STDOUT);
    }

    private function forceUnbufferedOutput(): void
    {
        if (function_exists('stream_set_write_buffer') && defined('STDOUT')) {
            @stream_set_write_buffer(STDOUT, 0);
        }

        if (function_exists('ob_get_level')) {
            while (ob_get_level() > 0) {
                @ob_end_flush();
            }
        }
    }
}
