<?php

namespace Observability\Laravel\Support;

/**
 * Reads only the Pusher event name and channel from a Reverb frame.
 * The data field is never returned.
 */
final class WebsocketFrame
{
    /**
     * @return array{channel: string, event: string, status: string}|null
     */
    public static function describe(string $message): ?array
    {
        $decoded = json_decode($message, true);

        if (! is_array($decoded)) {
            return null;
        }

        $event = $decoded['event'] ?? null;

        if (! is_string($event) || $event === '') {
            return null;
        }

        if (
            $event === 'pusher:ping'
            || $event === 'pusher:pong'
            || str_starts_with($event, 'pusher_internal:')
        ) {
            return null;
        }

        $channel = self::channel($decoded);
        $status = match ($event) {
            'pusher:subscribe' => 'connected',
            'pusher:unsubscribe' => 'disconnected',
            default => 'message',
        };
        $name = match ($event) {
            'pusher:subscribe' => 'subscribe',
            'pusher:unsubscribe' => 'unsubscribe',
            default => $event,
        };

        return [
            'channel' => mb_substr($channel, 0, 120),
            'event' => mb_substr($name, 0, 255),
            'status' => $status,
        ];
    }

    /**
     * @param  array<mixed>  $decoded
     */
    private static function channel(array $decoded): string
    {
        $channel = $decoded['channel'] ?? null;

        if (is_string($channel) && $channel !== '') {
            return $channel;
        }

        $data = $decoded['data'] ?? null;

        if (is_string($data)) {
            $nested = json_decode($data, true);
            $data = is_array($nested) ? $nested : null;
        }

        if (is_array($data)) {
            $nestedChannel = $data['channel'] ?? null;

            if (is_string($nestedChannel) && $nestedChannel !== '') {
                return $nestedChannel;
            }
        }

        return 'unknown';
    }
}
