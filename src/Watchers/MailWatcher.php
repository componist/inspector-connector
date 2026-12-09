<?php

namespace Observability\Laravel\Watchers;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Observability\Laravel\Client;
use Observability\Laravel\TraceContext;
use Symfony\Component\Mime\Email;
use Throwable;

final class MailWatcher
{
    /** @var array<int, float> */
    private array $startedAt = [];

    public function __construct(
        private readonly Client $client,
        private readonly TraceContext $traceContext,
    ) {}

    public function register(): void
    {
        Event::listen(MessageSending::class, function (MessageSending $event): void {
            if (! (bool) config('observability.collectors.mail', true)) {
                return;
            }

            $this->startedAt[spl_object_id($event->message)] = microtime(true);
        });

        Event::listen(MessageSent::class, function (MessageSent $event): void {
            if (! (bool) config('observability.collectors.mail', true)) {
                return;
            }

            try {
                $message = $event->message;
                $messageId = spl_object_id($message);
                $started = $this->startedAt[$messageId] ?? null;
                unset($this->startedAt[$messageId]);

                $durationMs = $started !== null
                    ? max(0, (int) round((microtime(true) - $started) * 1000))
                    : null;

                $this->client->send([[
                    'type' => 'mail',
                    'occurred_at' => now()->toIso8601String(),
                    'trace_id' => $this->traceContext->get(),
                    'payload' => [
                        'mailable' => $this->mailableClass($event->data),
                        'status' => 'sent',
                        'to_count' => $this->recipientCount($message),
                        'duration_ms' => $durationMs,
                    ],
                ]]);
            } catch (Throwable) {
                // Monitoring must never break the host application.
            }
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function mailableClass(array $data): string
    {
        $mailable = $data['__laravel_mailable'] ?? null;

        return is_string($mailable) && $mailable !== '' ? $mailable : 'unknown';
    }

    private function recipientCount(Email $message): int
    {
        return count($message->getTo());
    }
}
