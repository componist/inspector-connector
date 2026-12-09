<?php

namespace Observability\Laravel\Watchers;

use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Event;
use Observability\Laravel\Client;
use Observability\Laravel\TraceContext;
use Throwable;

final class NotificationWatcher
{
    public function __construct(
        private readonly Client $client,
        private readonly TraceContext $traceContext,
    ) {}

    public function register(): void
    {
        Event::listen(NotificationSent::class, function (NotificationSent $event): void {
            $this->send($event->notification, $event->channel, 'sent');
        });

        Event::listen(NotificationFailed::class, function (NotificationFailed $event): void {
            $this->send($event->notification, $event->channel, 'failed');
        });
    }

    private function send(mixed $notification, mixed $channel, string $status): void
    {
        if (! (bool) config('observability.collectors.notification', true)) {
            return;
        }

        try {
            $this->client->send([[
                'type' => 'notification',
                'occurred_at' => now()->toIso8601String(),
                'trace_id' => $this->traceContext->get(),
                'payload' => [
                    'class' => $this->notificationClass($notification),
                    'channel' => $this->channelName($channel),
                    'status' => $status,
                ],
            ]]);
        } catch (Throwable) {
            // Monitoring must never break the host application.
        }
    }

    private function notificationClass(mixed $notification): string
    {
        if ($notification instanceof Notification) {
            return $notification::class;
        }

        if (is_object($notification)) {
            return $notification::class;
        }

        return 'unknown';
    }

    private function channelName(mixed $channel): ?string
    {
        return is_string($channel) && $channel !== '' ? $channel : null;
    }
}
