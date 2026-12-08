<?php

namespace Webong\Propane\Workerman;

use Closure;
use Illuminate\Foundation\Application;
use InvalidArgumentException;
use ReflectionMethod;
use Workerman\Timer;

final class WorkerTimers
{
    public static function configured(mixed $timers): array
    {
        if (! is_array($timers)) {
            throw new InvalidArgumentException('Set octane.workerman.timers to an array of invokable classes and intervals in seconds.');
        }

        foreach ($timers as $handler => $interval) {
            if (! is_string($handler) || ! method_exists($handler, '__invoke')
                || ! (new ReflectionMethod($handler, '__invoke'))->isPublic()
                || ! is_numeric($interval) || ! is_finite((float) $interval) || (float) $interval < 0.001) {
                throw new InvalidArgumentException('Each Workerman timer requires an invokable class and an interval of at least 0.001 seconds.');
            }
        }

        return $timers;
    }

    public static function start(Application $app, Closure $run): void
    {
        foreach (self::configured($app['config']->get('octane.workerman.timers', [])) as $handler => $interval) {
            Timer::add((float) $interval, static function () use ($app, $handler, $run): void {
                $run(static fn () => $app->call($handler.'@__invoke'));
            });
        }
    }
}
