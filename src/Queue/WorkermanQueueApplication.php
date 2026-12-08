<?php

namespace Webong\Propane\Queue;

use Closure;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\RedisQueue;
use Illuminate\Queue\Worker;
use Symfony\Component\Console\Output\ConsoleOutput;

final class WorkermanQueueApplication
{
    public static function run(string $basePath, string $pauseFile, array $options, Closure $stopping, bool $threaded = false): int
    {
        $app = require $basePath.'/bootstrap/app.php';
        $paused = static function () use ($pauseFile): bool {
            clearstatcache(true, $pauseFile);

            return is_file($pauseFile);
        };
        $app['events']->listen(Looping::class, static function () use ($app, $paused, $stopping): ?bool {
            if ($stopping()) {
                $app['queue.worker']->shouldQuit = true;

                return false;
            }

            return $paused() ? false : null;
        });

        $connection = $options['connection'];
        $app->afterBootstrapping(LoadConfiguration::class, static function ($app) use ($connection): void {
            // Poll between jobs so an idle Redis worker can observe pause and shutdown.
            $path = 'queue.connections.'.$connection;
            if ($app['config']->get($path.'.driver') === 'redis') {
                $app['config']->set($path.'.block_for', null);
            }
        });

        $kernel = $app->make(Kernel::class);
        $app->instance(WorkermanJobs::WORKER_CONTEXT, true);
        $kernel->bootstrap();

        $definition = $app['config']->get('queue.connections', [])[$connection] ?? [];
        $notifications = null;
        if (WorkermanRedisNotifications::available() && WorkermanRedisNotifications::manages($definition)
            && empty($options['--once'])) {
            $queue = $app['queue']->connection($connection);
            if ($queue instanceof RedisQueue) {
                $notifications = new WorkermanRedisNotifications($queue);
            }
        }

        $interrupted = static fn () => $stopping() || $paused();
        if ($threaded) {
            $app->extend('queue.worker', static fn ($worker) => new WorkermanConcurrentWorker($worker, $stopping, $interrupted, $notifications));
            $app->bind(CallQueuedHandler::class, WorkermanConcurrentHandler::class);
        } elseif ($notifications !== null) {
            $app->extend('queue.worker', static fn ($worker) => $worker::class === Worker::class
                ? new WorkermanQueueWorker($worker, $interrupted, $notifications)
                : $worker);
        }

        return $stopping() ? 0 : $kernel->call('queue:work', $options, new ConsoleOutput);
    }
}
