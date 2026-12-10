<?php

namespace Observability\Laravel\Events;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Events\Dispatcher;
use Observability\Laravel\Watchers\ListenerWatcher;
use ReflectionClass;
use Throwable;

/**
 * Times application listeners without replacing Laravel's dispatch rules.
 * Framework listeners stay on the parent path.
 */
final class ObservedEventDispatcher extends Dispatcher
{
    private ?ListenerWatcher $listenerWatcher = null;

    public static function from(Dispatcher $current): self
    {
        if ($current instanceof self) {
            return $current;
        }

        $observed = new self(app());
        $source = new ReflectionClass(Dispatcher::class);
        $target = new ReflectionClass(self::class);

        foreach ($source->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }

            try {
                $value = $property->getValue($current);
            } catch (Throwable) {
                continue;
            }

            $destination = $target->getProperty($property->getName());
            $destination->setValue($observed, $value);
        }

        return $observed;
    }

    public function setListenerWatcher(ListenerWatcher $listenerWatcher): void
    {
        $this->listenerWatcher = $listenerWatcher;
    }

    /**
     * @param  \Closure|string|array{class-string, string}  $listener
     * @return \Closure
     */
    public function makeListener($listener, $wildcard = false)
    {
        $inner = parent::makeListener($listener, $wildcard);
        $class = $this->listenerClass($listener);
        $watcher = $this->listenerWatcher;

        if ($watcher === null || $class === null || $watcher->ignores($class)) {
            return $inner;
        }

        $queued = $this->listenerIsQueued($class);

        return function ($event, $payload) use ($inner, $class, $queued, $watcher) {
            $eventName = $watcher->eventName($event);

            if ($queued) {
                $watcher->rememberQueuedEvent($class, $eventName);

                return $inner($event, $payload);
            }

            $started = microtime(true);

            try {
                $result = $inner($event, $payload);
                $watcher->report($eventName, $class, 'handled', $started, false, null);

                return $result;
            } catch (Throwable $exception) {
                $watcher->report($eventName, $class, 'failed', $started, false, $exception::class);

                throw $exception;
            }
        };
    }

    private function listenerClass(mixed $listener): ?string
    {
        if (is_string($listener)) {
            $class = str_contains($listener, '@') ? strstr($listener, '@', true) : $listener;

            return is_string($class) && $class !== '' ? $class : null;
        }

        if (is_array($listener) && isset($listener[0]) && is_string($listener[0]) && $listener[0] !== '') {
            return $listener[0];
        }

        return null;
    }

    private function listenerIsQueued(string $class): bool
    {
        try {
            return $this->handlerShouldBeQueued($class) || is_subclass_of($class, ShouldQueue::class);
        } catch (Throwable) {
            return false;
        }
    }
}
