<?php

namespace Webong\Propane\Workerman;

use InvalidArgumentException;
use Revolt\EventLoop as Revolt;
use RuntimeException;
use Workerman\Events;

final class EventLoop
{
    public static function resolve(mixed $name, string $setting): ?string
    {
        [$loop, $extension] = match ($name) {
            'auto' => [null, null],
            'select' => [Events\Select::class, null],
            'event' => [Events\Event::class, 'event'],
            'ev' => [Events\Ev::class, 'ev'],
            'fiber' => [Events\Fiber::class, null],
            'swoole' => [Events\Swoole::class, 'swoole'],
            'swow' => [Events\Swow::class, 'swow'],
            default => throw new InvalidArgumentException("Set $setting to auto, select, event, ev, fiber, swoole, or swow."),
        };

        if ($extension !== null && ! extension_loaded($extension)) {
            throw new RuntimeException("The Workerman $name event loop requires the PHP $extension extension.");
        }

        if ($loop === Events\Fiber::class && ! class_exists(Revolt::class)) {
            throw new RuntimeException('Install revolt/event-loop to use the Workerman fiber event loop.');
        }

        return $loop;
    }
}
