# componist/inspector-connector

Laravel SDK for [Inspector](https://github.com/componist/inspector-connector). It attaches to an existing Laravel app and sends exceptions, HTTP, SQL, outbound HTTP calls, jobs, the scheduler, Artisan commands, logs, cache, and Livewire to the Inspector platform.

The SDK stays thin on purpose: no local store, no queue, no outbox. Events live only in the PHP process memory. Network errors and rejected requests are swallowed — the host app keeps running.

## Requirements

- PHP **8.5+**
- Laravel with `illuminate/support` and `illuminate/http` **>= 11**
- A project on the Inspector platform and an API key (`obs_…`)

`Observability\Laravel\ObservabilityServiceProvider` is loaded through Composer package discovery. You do not register it in `bootstrap/providers.php`.

## Installation

```bash
composer require componist/inspector-connector
```

Without a stable release, install straight from GitHub:

```bash
composer config repositories.inspector-connector vcs https://github.com/componist/inspector-connector
composer require componist/inspector-connector:dev-main
```

Publishing the config is optional. Without it, the SDK reads the bundled file and the `OBSERVABILITY_*` variables.

```bash
php artisan vendor:publish --tag=observability-config
```

That writes `config/observability.php` into the host app.

## Configuration

Copy the whole block into the `.env` of the **monitored** app (not the platform, except when dogfooding). Replace the endpoint and `obs_…` project key from the Inspector setup wizard. Canonical template: [`.env.example`](.env.example).

```env
OBSERVABILITY_ENABLED=true
OBSERVABILITY_ENDPOINT=https://your-platform.example/api/v1/ingest
OBSERVABILITY_PROJECT_KEY=obs_...
OBSERVABILITY_ENVIRONMENT=production
OBSERVABILITY_REMOTE_CONFIG=true
```

| Variable | Default | Meaning |
|---|---|---|
| `OBSERVABILITY_ENABLED` | `true` | Master switch. `false` registers no watchers and sends nothing. |
| `OBSERVABILITY_ENDPOINT` | `http://localhost/api/v1/ingest` | `POST` target for batches. The config URL is the same path with `/ingest` replaced by `/config`. |
| `OBSERVABILITY_PROJECT_KEY` | empty | Bearer token. Empty means the SDK stays silent even when `enabled` is true. |
| `OBSERVABILITY_ENVIRONMENT` | `APP_ENV`, otherwise `production` | Environment name on the batch and on the remote-config request. |
| `OBSERVABILITY_TIMEOUT` | `2.0` | HTTP timeout in seconds for ingest and remote config. |
| `OBSERVABILITY_INSTANCE_ID` | Hash of hostname, `app.name`, and PHP SAPI | Stable instance id in headers and the SDK payload. |
| `OBSERVABILITY_REMOTE_CONFIG` | `true` | On boot, `GET /api/v1/config` and overlay local collector and sampling values. |
| `OBSERVABILITY_REMOTE_CONFIG_CACHE` | `60` | Remote-config cache lifetime in seconds. |
| `OBSERVABILITY_LOG_MIN_LEVEL` | `info` | Minimum level for the log collector (`debug` … `emergency`). |
| `OBSERVABILITY_IGNORE_PATHS` | see Ignore section | Comma-separated HTTP path patterns to skip. |
| `OBSERVABILITY_IGNORE_COMMANDS` | see Ignore section | Comma-separated Artisan command patterns to skip. |
| `OBSERVABILITY_EXCEPTION_SOURCE_CONTEXT` | `true` | Attach Flare-style code snippets on exception frames. |
| `OBSERVABILITY_EXCEPTION_SOURCE_RADIUS` | `5` | Lines before/after the failing line. |
| `OBSERVABILITY_EXCEPTION_SOURCE_MAX_FRAMES` | `8` | Max frames that include source context (payload budget). |
| `OBSERVABILITY_EXCEPTION_MAX_STACK_FRAMES` | `60` | Cap on stacktrace length. |

Nothing happens without a project key. Local apps that are not pointed at a platform do not try to send on every request.

### Dogfooding (the platform watches itself)

When `OBSERVABILITY_ENDPOINT` points at the same app, copy this pair instead of the remote endpoint / remote-config lines above:

```env
OBSERVABILITY_ENDPOINT="${APP_URL}/api/v1/ingest"
OBSERVABILITY_REMOTE_CONFIG=false
```

Otherwise remote config and the end-of-request flush call `api/v1/*` on the same workers and can stall PHP-FPM. The SDK skips instrumentation on `api/v1/config`, `api/v1/ingest`, and `api/v1/deployments`, and it does not report outbound calls to its own endpoint URL as external HTTP.

### Verify the connection

```bash
php artisan observability:test
```

The command checks enabled, endpoint, and project key, then:

1. `GET /api/v1/config` — remote config is reachable.
2. `POST /api/v1/ingest` — a `custom` event named `observability.test`, bypassing the buffer.

Exit code `0` means both succeeded. The command collector ignores `observability:test` itself.

## What is captured

Watchers register on boot once the SDK is enabled and a project key is set. Each collector has its own switch. Remote config can override the switches marked `*` and the sampling rates. Cache, middleware, and Livewire follow local config only.

| Env | Default | Event type | Source |
|---|---|---|---|
| `OBSERVABILITY_COLLECT_EXCEPTIONS` | `true` | `exception` | Laravel `reportable` |
| `OBSERVABILITY_COLLECT_HTTP` * | `true` | `http` | `RequestHandled` (web only, not console) |
| `OBSERVABILITY_COLLECT_QUERIES` * | `true` | `query` | `DB::listen` during the request |
| `OBSERVABILITY_COLLECT_EXTERNAL_HTTP` * | `true` | `external_http` | Laravel HTTP client (`ResponseReceived`, `ConnectionFailed`) |
| `OBSERVABILITY_COLLECT_JOBS` * | `true` | `job` | `JobProcessed`, `JobFailed` |
| `OBSERVABILITY_COLLECT_SCHEDULER` * | `true` | `scheduler` | `ScheduledTaskFinished`, `ScheduledTaskFailed` |
| `OBSERVABILITY_COLLECT_COMMANDS` * | `true` | `command` | `CommandFinished` |
| `OBSERVABILITY_COLLECT_LOGS` * | `true` | `log` | `MessageLogged` at or above `OBSERVABILITY_LOG_MIN_LEVEL` |
| `OBSERVABILITY_COLLECT_CACHE` | `true` | `cache` | Hit, miss, write, forget |
| `OBSERVABILITY_COLLECT_MIDDLEWARE` | `true` | `span` (`kind=middleware`) | Route middleware names, without their own duration |
| `OBSERVABILITY_COLLECT_LIVEWIRE` | `true` | `span` (`kind=livewire`) | `component.hydrate` / `component.dehydrate`, only when Livewire is installed |

`*` means the platform can set that switch per environment through remote config. Platform type names include `exception`, `http`, `query`, `external_http`, `job`, `scheduler`, `command`, `log`, `listener`, `webhook`, `websocket`, and `octane`.

Per collector:

- **Exceptions.** Class, message, file, line, code, stack, and optional `previous` chain. The first frame is the throw site. **Source context** (`pre_context`, `context_line`, `post_context`) is attached to readable **application** frames (not `vendor/` / `node_modules/`), typically ±5 lines, max 8 frames, lines capped at 240 characters. If the throw site is in vendor (e.g. `QueryException`) but app frames exist, those app frames get the snippets; if nothing else qualifies, the throw site is used as a last resort. Argument values from the trace are not sent. Toggle via `OBSERVABILITY_EXCEPTION_SOURCE_CONTEXT`.
- **HTTP.** Method, path, status, duration in milliseconds, peak memory. The platform marks slow requests; the SDK does not.
- **SQL.** SQL text, connection name, duration. Bindings are not sent.
- **External HTTP.** Method, URL, host, status, duration, `failed`. Connection failures set `error_message`. Calls to the SDK's own ingest and config URLs are dropped.
- **Jobs.** Job name, queue, connection, status `processed` or `failed`, attempts. Failures include the exception message.
- **Scheduler.** Task name (description, otherwise command), cron expression, status, duration. Failures include the exception message.
- **Commands.** Command name, exit code, status `finished` (0) or `failed`, duration. Ignored via `observability.ignore.commands` (defaults include `schedule:run`, `queue:work`, `horizon`, …).
- **Logs.** Level, message (max 4000 characters), optional channel. The context key `exception` is removed. Context larger than 4000 bytes of JSON becomes `{ "_truncated": true }`.
- **Cache.** Operation `hit`, `miss`, `write`, or `forget`, plus key and store. At most 100 events per request; further events are dropped. The buffer is sent with the HTTP request.
- **Livewire.** Component class and phase `hydrate` or `dehydrate`. If Livewire is not installed, the watcher registers nothing.

Laravel depth (same event types the platform stores):

| Env | Default | Event type | Source |
|---|---|---|---|
| `OBSERVABILITY_COLLECT_LISTENER` * | `true` | `listener` | Application class listeners. Closures are skipped. Framework namespaces (`Illuminate\`, `Laravel\`, `Symfony\`) are skipped. |
| `OBSERVABILITY_COLLECT_WEBHOOK` * | `true` | `webhook` | `RequestHandled` when the path matches `OBSERVABILITY_WEBHOOK_PATHS` |
| `OBSERVABILITY_COLLECT_WEBSOCKET` * | `true` | `websocket` | Reverb `MessageReceived` / `MessageSent`, only if those classes exist |
| `OBSERVABILITY_COLLECT_OCTANE` * | `true` | `octane` | Octane request, tick, and worker events, only if `laravel/octane` is installed |

- **Listeners.** Event class, listener class, status `handled` or `failed`, duration, `queued`. A failure sends `exception_class` only — never the message. Queued listeners (`ShouldQueue`) are reported when the `CallQueuedListener` job finishes. Sync listeners are timed in-process. Sampling default is 25.
- **Webhooks.** Route name (or `webhook`), path without query string, HTTP status, outcome `accepted` / `rejected` / `failed`. Body, headers, and query are not sent. Default path patterns: `webhooks/*`, `webhook/*`, and the same patterns with a prefix segment. Override with `OBSERVABILITY_WEBHOOK_PATHS` (comma-separated `Str::is` patterns), for example `stripe/webhook`.
- **WebSocket.** Channel, event name, direction `in` or `out`, status `message`, `connected` (subscribe), or `disconnected` (unsubscribe). `pusher:ping`, `pusher:pong`, and `pusher_internal:*` are dropped. The frame `data` field is not sent. Sampling default is 25. The platform still strips raw ids from the channel.
- **Octane.** `server` is `swoole`, `roadrunner`, or `frankenphp`; anything else (including OpenSwoole) is sent as `unknown`. Metric is `request`, `tick`, or `worker`. Worker stop is `recycled`, worker error is `failed`. Memory is included. The exception message is not.

## Ignore paths & commands

Drop noisy HTTP transactions and Artisan commands before they leave the host (health checks, Telescope, Horizon workers, …). Matching HTTP paths skip the whole request flush (`http` / `query` / `span` / `cache`). **Exceptions always still report** — there is no SDK switch to silence exception classes. To hide an error *group* in the UI, use the platform status **Ignored** on that group; that is unrelated to these path/command filters.

| Env | Config key | Default |
|---|---|---|
| `OBSERVABILITY_IGNORE_PATHS` | `ignore.paths` | `up,health,health/*,_boost/*,telescope,telescope/*,horizon,horizon/*,livewire/*,_debugbar,_debugbar/*` |
| `OBSERVABILITY_IGNORE_COMMANDS` | `ignore.commands` | `schedule:run,schedule:finish,schedule:work,queue:work,queue:listen,horizon,horizon:work,observability:test` |

Patterns use Laravel `Str::is` wildcards (`*`, `?`). Leading `/` is optional (`/health` and `health` match the same). Remote config `ignore.paths` / `ignore.commands` is **unioned** with the local list (never replaces it). Platform ingest applies the same rules, so UI Quick-Ignore works even on older SDK builds that only send everything.

### Local `.env` (host app)

```env
# Append or override — comma-separated, wildcards ok
OBSERVABILITY_IGNORE_PATHS=up,health,health/*,_boost/*,telescope*,horizon*,livewire/*,_debugbar*,webhooks/stripe
OBSERVABILITY_IGNORE_COMMANDS=schedule:run,queue:work,horizon,horizon:work,observability:test,app:heartbeat
```

Or after `vendor:publish --tag=observability-config`, edit `config/observability.php`:

```php
'ignore' => [
    'paths' => ['health', 'health/*', 'webhooks/stripe', 'api/internal/*'],
    'commands' => ['schedule:run', 'queue:work', 'horizon', 'app:heartbeat'],
],
```

### Platform UI (no redeploy)

In Inspector → project → Performance / Runtime / Sessions: click **Ignorieren** on a row, or edit the lists under **Settings → Erfassung**. The next remote-config fetch merges those patterns into the SDK. Ingest drops matching transactions server-side as a second gate.

### What is *not* ignored

| Still sent | Why |
|---|---|
| `exception` events | Noise filter is for request/command *transactions*, not stack traces |
| Logs on ignored paths | Log watcher is independent of the HTTP flush skip |
| Jobs / scheduler (unless the command name matches `ignore.commands`) | Job class names are not path patterns |

## Sampling

Before send, the SDK decides per event whether to keep it. Rates are `0`–`100`. `100` keeps everything, `0` drops the type. In between the decision is deterministic: `sha256(projectKey|type|traceId)` (an idempotency seed when there is no trace). The same trace is kept or dropped as a whole.

**Exceptions always send** (`DAT-031`): `exception` events bypass the sample rate. `ExceptionReporter` also sets `force_sample` on the active trace so sibling request context is flushed even when the parent HTTP rate would drop it.

**Route / command overrides** (`DAT-030`): nested maps `sampling.routes` / `sampling.commands` (pattern → rate) override the type rate for matching HTTP paths or Artisan command names. Local JSON env:

```env
OBSERVABILITY_SAMPLE_ROUTES={"api/admin*":100,"webhooks/*":10}
OBSERVABILITY_SAMPLE_COMMANDS={"app:sync*":100}
```

Defaults in `config/observability.php`:

| Type | Env | Default |
|---|---|---|
| `exception` | `OBSERVABILITY_SAMPLE_EXCEPTION` | 100 (always kept) |
| `http` | `OBSERVABILITY_SAMPLE_HTTP` | 100 |
| `query` | `OBSERVABILITY_SAMPLE_QUERY` | 100 |
| `external_http` | `OBSERVABILITY_SAMPLE_EXTERNAL_HTTP` | 100 |
| `job` | `OBSERVABILITY_SAMPLE_JOB` | 100 |
| `scheduler` | `OBSERVABILITY_SAMPLE_SCHEDULER` | 100 |
| `command` | `OBSERVABILITY_SAMPLE_COMMAND` | 100 |
| `log` | `OBSERVABILITY_SAMPLE_LOG` | 25 |
| `listener` | `OBSERVABILITY_SAMPLE_LISTENER` | 25 |
| `webhook` | `OBSERVABILITY_SAMPLE_WEBHOOK` | 100 |
| `websocket` | `OBSERVABILITY_SAMPLE_WEBSOCKET` | 25 |
| `octane` | `OBSERVABILITY_SAMPLE_OCTANE` | 100 |
| `cache` | `OBSERVABILITY_SAMPLE_CACHE` | 50 |
| `span` | `OBSERVABILITY_SAMPLE_SPAN` | 100 |
| `custom` | `OBSERVABILITY_SAMPLE_CUSTOM` | 100 |

Remote config overwrites these rates (and optional `routes` / `commands` maps) when the platform sends them. Unknown types with no entry are kept (rate 100). The platform filters again at ingest.

**Vendor cache keys** (`DAT-032`): `ignore.cache_keys` (default `illuminate:*`, `pulse:*`, `horizon*`, …) are dropped in `CacheWatcher` before buffering.
## Remote config

On boot, when `OBSERVABILITY_REMOTE_CONFIG=true` and a project key is set:

```http
GET {endpoint with /ingest removed}/config?environment=production&sdk_name=observability-laravel&sdk_version=0.1.0
Authorization: Bearer obs_...
```

Response fields the SDK applies:

- `collectors` — only the types marked `*` in the table above
- `sampling` — rates clamped to 0–100; optional `routes` / `commands` pattern maps
- `ignore.paths` / `ignore.commands` / `ignore.cache_keys` — unioned with local ignore lists
- `thresholds.slow_request_ms`, `slow_query_ms`, `slow_external_http_ms` — stored in local config; the platform marks slow events
- `config_version`, `profile`, `capture_mode`

The response is stored in the Laravel cache at `observability.remote_config.{projectKey}.{environment}`. A failure (timeout, 4xx/5xx, cache down) changes nothing: the host app boots with the env defaults.

## Transport

`Observability\Laravel\Client` collects events in an in-memory buffer.

- **Web.** Flush runs in the process `terminating` callback. When `fastcgi_finish_request` exists, the response is finished first. The user does not wait on the platform HTTP call.
- **Console and queue.** `runningInConsole()` is true, so every `send()` flushes immediately. Workers have no request lifecycle.

A batch:

```json
{
  "schema_version": "1",
  "environment": "production",
  "sdk": {
    "name": "observability-laravel",
    "version": "0.1.0",
    "instance_id": "…",
    "hostname": "app-1",
    "runtime": "php-8.5",
    "framework": "laravel"
  },
  "sent_at": "2026-12-06T10:00:00+00:00",
  "idempotency_key": "…",
  "events": []
}
```

Auth is `Authorization: Bearer {OBSERVABILITY_PROJECT_KEY}`. The SDK also sets:

- `X-Observability-SDK-Name`
- `X-Observability-SDK-Version`
- `X-Observability-Instance-Id`
- `X-Observability-Hostname`
- `X-Observability-Runtime`
- `X-Observability-Framework`

Events from one web request share an idempotency key (the trace id). The platform can deduplicate a repeated batch. There is no retry and no local database: a failed flush is gone.

## Custom events

Resolve `Observability\Laravel\Observability` from the container. Every method swallows its own send failures.

```php
use Observability\Laravel\Observability;

public function __construct(private Observability $observability) {}

public function checkout(Order $order): void
{
    $this->observability->track('order.placed', [
        'order_id' => $order->id,
        'total_cents' => $order->total_cents,
    ]);
}
```

`track()` sends type `business` with `name` and `properties`.

Measure a section (type `span`):

```php
$result = $this->observability->span('invoice.render', function () use ($invoice) {
    return $this->renderer->render($invoice);
}, ['invoice_id' => $invoice->id], 'internal');
```

The callback always runs, even when the following send fails. Exceptions thrown by the callback are not swallowed.

A span without a measured duration (type `custom`):

```php
$this->observability->customSpanEvent('feature.flag.evaluated', [
    'flag' => 'new-checkout',
    'enabled' => true,
]);
```

Web requests get a trace id (UUID without dashes) while the request watcher is active. `track`, `span`, and `customSpanEvent` attach that id. It is cleared after the request.

## Failure behavior

Monitoring must not take down the host app.

- Exceptions inside the SDK are caught.
- HTTP errors and ingest timeouts are caught.
- Remote-config failures leave the local defaults in place.
- `OBSERVABILITY_ENABLED=false` or an empty project key turns the SDK off before watchers are registered.

## License

MIT.
